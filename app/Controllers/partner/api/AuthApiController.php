<?php

namespace App\Controllers\partner\api;

use App\Controllers\BaseController;
use App\Models\Seo_model;
use App\Models\Partners_model;
use App\Models\TranslatedPartnerDetails_model;
use App\Services\utility\SlugService;
use Exception;

class AuthApiController extends BaseController
{
    protected $excluded_routes =
    [
        "partner/api/v1",
        "partner/api/v1/index",
        "api/v1/register_provider",
        "api/v1/verify_provider",
        "api/v1/verify_provider_otp",
        "api/v1/resend_provider_otp",
        "partner/api/v1/register",
        "partner/api/v1/verify_user",
        "partner/api/v1/resend_otp",
        "partner/api/v1/verify_otp",
        "partner/api/v1/forgot-password",
        "partner/api/v1/change-password",
        "partner/api/v1/login",
    ];
    protected $validationListTemplate = 'list';
    private  $user_details = [];
    private  $user_data = ['id', 'username', 'phone', 'email', 'fcm_id', 'web_fcm_id', 'image', 'loginType'];
    protected $configIonAuth, $data, $validation;
    protected $seoModel;
    protected $translationModel;
    protected $serviceTranslationModel;
    protected $slugService;

    function __construct()
    {
        helper('api');
        helper("function");
        helper('ResponceServices');
        $this->request = \Config\Services::request();
        $current_uri =  uri_string();
        if (!in_array($current_uri, $this->excluded_routes)) {
            $token = verify_app_request();
            if ($token['error']) {
                header('Content-Type: application/json');
                http_response_code($token['status']);
                print_r(json_encode($token));
                die();
            }
            $this->user_details = $token['data'];
        } else {
            $token = verify_app_request();

            if (!$token['error'] && isset($token['data']) && !empty($token['data'])) {
                $this->user_details = $token['data'];
            }
        }
        $this->configIonAuth = config('IonAuth');
        helper('session');
        session()->remove('identity');
        $this->seoModel = new Seo_model();
        $this->translationModel = new TranslatedPartnerDetails_model();
        $this->serviceTranslationModel = new \App\Models\TranslatedServiceDetails_model();
        $this->slugService = new SlugService();
    }

    public function index()
    {
        $response = \Config\Services::response();
        helper("filesystem");
        $response->setHeader('content-type', 'Text');
        return $response->setBody(file_get_contents(base_url('api-doc.txt')));
    }

    public function register()
    {
        try {
            $request = \Config\Services::request();

            $ionAuth    = new \IonAuth\Libraries\IonAuth();
            $validation =  \Config\Services::validation();
            $request = \Config\Services::request();
            $config = new \Config\IonAuth();
            $db      = \Config\Database::connect();

            // Fetch user record by mobile or email based on login_type
            $builder = $db->table('users u');
            $builder->select('u.*,ug.group_id')
                ->join('users_groups ug', 'ug.user_id = u.id')
                ->where('ug.group_id', "3")
                ->where('u.phone', $request->getPost('mobile'))
                ->where('u.email', $request->getPost('email'));
            $user_record = $builder->get()->getResultArray();

            // For new registration $user_record is empty; use login_type from request.
            $loginType = (!empty($user_record) && isset($user_record[0]['loginType']))
                ? $user_record[0]['loginType']
                : $request->getPost('login_type');


            $imagesToDelete = [];
            if ($request->getPost('images_to_delete')) {
                $imagesToDeleteJson = $request->getPost('images_to_delete');
                if (is_string($imagesToDeleteJson)) {
                    $imagesToDelete = json_decode($imagesToDeleteJson, true);
                } elseif (is_array($imagesToDeleteJson)) {
                    $imagesToDelete = $imagesToDeleteJson;
                }
            }

            $disk = fetch_current_file_manager();

            // Get current other_images from database before deletion
            $currentOtherImages = [];
            if (!empty($user_record)) {
                $currentPartnerData = fetch_details('partner_details', ['partner_id' => $user_record[0]['id']], ['other_images']);
                if (!empty($currentPartnerData[0]['other_images'])) {
                    $currentOtherImages = json_decode($currentPartnerData[0]['other_images'], true) ?? [];
                }
            }

            // Delete specified images before processing uploads
            if (!empty($imagesToDelete)) {
                $deletionResults = $this->processImageDeletion($imagesToDelete, $disk);

                // Log deletion results (optional)
                foreach ($deletionResults as $result) {
                    if ($result['result']['error']) {
                        log_the_responce($this->request->header('Authorization') . ' Params passed :: ' . json_encode($_POST) . " Issue => " . $result['result']['message'], date("Y-m-d H:i:s") . '--> app/Controllers/partner/api/V1.php - register()');
                    }
                }

                // Remove deleted images from database array
                foreach ($imagesToDelete as $imageToDelete) {
                    $parsedInfo = $this->parseImageUrl($imageToDelete);
                    if ($parsedInfo['filename']) {
                        $currentOtherImages = array_filter($currentOtherImages, function ($img) use ($parsedInfo) {
                            return !str_contains($img, $parsedInfo['filename']);
                        });
                    }
                }
                // Re-index array to avoid gaps
                $currentOtherImages = array_values($currentOtherImages);
            }

            $isTokenBasedUpdate = !empty($this->user_details['id']);

            // Resolve user id: from existing record or from token when updating as logged-in partner.
            $resolved_user_id = (!empty($user_record) && isset($user_record[0]['id']))
                ? $user_record[0]['id']
                : ($isTokenBasedUpdate ? (int) $this->user_details['id'] : null);

            //update
            $isExistingUser = exists(['phone' => $request->getPost('mobile'), 'email' => $request->getPost('email'), 'loginType' => $loginType], 'users') && !empty($user_record);
            if (($isExistingUser || $isTokenBasedUpdate) && $resolved_user_id) {
                $userdata = fetch_details('users', ['id' => $resolved_user_id], ['id', 'username', 'email', 'balance', 'active', 'first_name', 'last_name', 'company', 'phone', 'country_code', 'fcm_id', 'image', 'city_id', 'city', 'latitude', 'longitude', 'loginType'])[0];
                $group_id = [
                    'group_id' => 3
                ];
                $user_id = $resolved_user_id;


                // loginType itself is never editable by provider
                if ($userdata['loginType'] === 'email') {
                    // Email-based login: Lock email, allow phone/country_code updates
                    $request->setGlobal('post', array_merge($request->getPost(), ['email' => $userdata['email']]));
                } elseif ($userdata['loginType'] === 'phone') {
                    // Phone-based login: Lock phone and country_code, allow email updates
                    $request->setGlobal('post', array_merge($request->getPost(), ['mobile' => $userdata['phone'], 'country_code' => $userdata['country_code']]));
                }

                $partnerData = fetch_details('partner_details', ['partner_id' => $user_id]);

                $partnerData = !empty($partnerData) ? $partnerData[0] : [];

                // Get default language for extracting default values from translated_fields
                $defaultLanguage = get_default_language();

                // Get translated fields from POST request
                $translatedFields = $this->request->getPost('translated_fields');

                // If translated fields are provided as JSON string, decode it
                if (is_string($translatedFields)) {
                    $translatedFields = json_decode($translatedFields, true);
                }

                // Extract default language values from translated_fields for main table storage
                // This ensures the main partner_details table has the default language values
                $defaultCompanyName = '';
                $defaultAbout = '';
                $defaultLongDescription = '';

                if (!empty($translatedFields) && is_array($translatedFields)) {
                    // Get company_name for default language
                    if (isset($translatedFields['company_name'][$defaultLanguage]) && !empty($translatedFields['company_name'][$defaultLanguage])) {
                        $defaultCompanyName = trim($translatedFields['company_name'][$defaultLanguage]);
                    } elseif (isset($translatedFields['company_name']) && is_array($translatedFields['company_name'])) {
                        // Fallback to first available language if default not found
                        $defaultCompanyName = !empty($translatedFields['company_name']) ? trim(reset($translatedFields['company_name'])) : '';
                    }

                    // Get about_provider for default language (maps to 'about' in database)
                    if (isset($translatedFields['about_provider'][$defaultLanguage]) && !empty($translatedFields['about_provider'][$defaultLanguage])) {
                        $defaultAbout = trim($translatedFields['about_provider'][$defaultLanguage]);
                    } elseif (isset($translatedFields['about_provider']) && is_array($translatedFields['about_provider'])) {
                        // Fallback to first available language if default not found
                        $defaultAbout = !empty($translatedFields['about_provider']) ? trim(reset($translatedFields['about_provider'])) : '';
                    }

                    // Get long_description for default language
                    if (isset($translatedFields['long_description'][$defaultLanguage]) && !empty($translatedFields['long_description'][$defaultLanguage])) {
                        $defaultLongDescription = trim($translatedFields['long_description'][$defaultLanguage]);
                    } elseif (isset($translatedFields['long_description']) && is_array($translatedFields['long_description'])) {
                        // Fallback to first available language if default not found
                        $defaultLongDescription = !empty($translatedFields['long_description']) ? trim(reset($translatedFields['long_description'])) : '';
                    }
                }

                // Fallback to direct POST values if translated_fields not provided
                // This maintains backward compatibility
                if (empty($defaultCompanyName)) {
                    $defaultCompanyName = $request->getPost('company_name') ? trim($request->getPost('company_name')) : '';
                }
                if (empty($defaultAbout)) {
                    $defaultAbout = $request->getPost('about') ? trim($request->getPost('about')) : '';
                    // Also check for about_provider as alternative field name
                    if (empty($defaultAbout)) {
                        $defaultAbout = $request->getPost('about_provider') ? trim($request->getPost('about_provider')) : '';
                    }
                }
                if (empty($defaultLongDescription)) {
                    $defaultLongDescription = $request->getPost('long_description') ? trim($request->getPost('long_description')) : '';
                }

                $fields = [
                    'type',
                    'visiting_charges',
                    'advance_booking_days',
                    'number_of_members',
                    'tax_name',
                    'tax_number',
                    'account_number',
                    'account_name',
                    'bank_code',
                    'swift_code',
                    'bank_name',
                    'address',
                    'post_booking_chat' => 'chat',
                    'pre_booking_chat' => 'pre_chat',
                    'at_store',
                    'at_doorstep'
                ];

                foreach ($fields as $requestKey => $partnerKey) {
                    if (is_int($requestKey)) $requestKey = $partnerKey; // When the key is an integer, use it as a string

                    $partner[$partnerKey] = !empty($request->getPost($requestKey))
                        ? $request->getPost($requestKey)
                        : (in_array($partnerKey, ['chat', 'pre_chat', 'at_store', 'at_doorstep']) ? 0 : null);
                }

                // Set translatable fields with default language values for main table
                // These values are stored in partner_details table as fallback
                if (!empty($defaultCompanyName)) {
                    $partner['company_name'] = $defaultCompanyName;
                }
                if (!empty($defaultAbout)) {
                    $partner['about'] = $defaultAbout;
                }
                if (!empty($defaultLongDescription)) {
                    $partner['long_description'] = $defaultLongDescription;
                }

                $disk = fetch_current_file_manager();
                $IdProofs = fetch_details('partner_details', ['partner_id' => $user_id], ['national_id', 'address_id', 'passport', 'banner', 'other_images']);
                $IdProofs = !empty($IdProofs) ? $IdProofs[0] : [];
                $old_image = '';
                $old_banner = '';
                $old_national_id = '';
                $old_address_id = '';
                $old_passport = '';
                $old_other_images = '';
                if (!empty($IdProofs)) {
                    $old_image = $userdata['image'];
                    $old_banner = $IdProofs['banner'];
                    $old_national_id = $IdProofs['national_id'];
                    $old_address_id = $IdProofs['address_id'];
                    $old_passport = $IdProofs['passport'];
                    $old_other_images = $IdProofs['other_images'];
                }
                $paths = [
                    'image' => ['file' => $this->request->getFile('image'), 'path' => 'public/backend/assets/profile/', 'error' => 'Failed to create profile folders', 'folder' => 'profile', 'old_file' => $old_image, 'disk' => $disk,],
                    'banner_image' => ['file' => $this->request->getFile('banner_image'), 'path' => 'public/backend/assets/banner/', 'error' => 'Failed to create banner folders', 'folder' => 'banner', 'old_file' => $old_banner, 'disk' => $disk,],
                    'national_id' => ['file' => $this->request->getFile('national_id'), 'path' => 'public/backend/assets/national_id/', 'error' => 'Failed to create national_id folders', 'folder' => 'national_id', 'old_file' => $old_national_id, 'disk' => $disk,],
                    'address_id' => ['file' => $this->request->getFile('address_id'), 'path' => 'public/backend/assets/address_id/', 'error' => 'Failed to create address_id folders', 'folder' => 'address_id', 'old_file' => $old_address_id, 'disk' => $disk,],
                    'passport' => ['file' => $this->request->getFile('passport'), 'path' => 'public/backend/assets/passport/', 'error' => 'Failed to create passport folders', 'folder' => 'passport', 'old_file' => $old_passport, 'disk' => $disk]
                ];
                // Process single file uploads
                $uploadedFiles = [];

                foreach ($paths as $key => $config) {
                    if (!empty($_FILES[$key]) && isset($_FILES[$key])) {

                        $file = $config['file'];

                        if ($file && $file->isValid()) {

                            if (!empty($config['old_file'])) {
                                delete_file_based_on_server($config['folder'], $config['old_file'], $config['disk']);
                            }
                            $result = upload_file($config['file'], $config['path'], $config['error'], $config['folder']);
                            if ($result['error'] == false) {
                                $uploadedFiles[$key] = [
                                    'url' => $result['file_name'],
                                    'disk' => $result['disk']
                                ];
                            } else {
                                return ErrorResponse($result['message'], true, [], [], 200, csrf_token(), csrf_hash());
                            }
                        } else {

                            $uploadedFiles[$key] = [
                                'url' => $config['old_file'],
                                'disk' => $config['disk']
                            ];
                        }
                    } else {

                        $uploadedFiles[$key] = [
                            'url' => $config['old_file'],
                            'disk' => $config['disk']
                        ];
                    }
                }


                $multipleFiles = $this->request->getFiles('filepond');
                $uploadedOtherImages = [];

                // Start with current images after deletions
                $finalOtherImages = $currentOtherImages;

                if (isset($multipleFiles['other_images'])) {
                    foreach ($multipleFiles['other_images'] as $file) {
                        if ($file->isValid()) {
                            $result = upload_file($file, 'public/uploads/partner/', 'Failed to upload other images', 'partner');
                            if ($result['error'] == false) {
                                $newImage = $result['disk'] === "local_server"
                                    ? 'public/uploads/partner/' . $result['file_name']
                                    : $result['file_name'];
                                // Add new image to final images array
                                $finalOtherImages[] = $newImage;
                            } else {
                                return ErrorResponse($result['message'], true, [], [], 200, csrf_token(), csrf_hash());
                            }
                        }
                    }
                }

                // Set final other_images (existing after deletions + new uploads)
                $other_images = json_encode($finalOtherImages);
                $bannerFile = $this->request->getFile('banner_image');
                $banner = $uploadedFiles['banner_image']['url']
                    ?? (!empty($file)
                        ? 'public/backend/assets/banner/' . $file->getName()
                        : ""
                    );
                $nationalIdFile = $this->request->getFile('national_id');
                $national_id = $uploadedFiles['national_id']['url']
                    ?? (!empty($nationalIdFile)
                        ? 'public/backend/assets/national_id/' . $nationalIdFile->getName()
                        : ""
                    );

                $addressIdFile = $this->request->getFile('address_id');
                $address_id = $uploadedFiles['address_id']['url']
                    ?? (!empty($addressIdFile)
                        ? 'public/backend/assets/address_id/' . $addressIdFile->getName()
                        : ""
                    );

                $passportFile = $this->request->getFile('passport');
                $passport = $uploadedFiles['passport']['url']
                    ?? (!empty($passportFile)
                        ? 'public/backend/assets/passport/' . $passportFile->getName()
                        : ""
                    );

                if (isset($uploadedFiles['banner_image']['disk']) && $uploadedFiles['banner_image']['disk'] == 'local_server') {
                    // Use a proper regex pattern to match and remove repeated instances
                    $uploadedFiles['banner_image']['url'] = preg_replace('#(public/backend/assets/banner/)+#', '', $uploadedFiles['banner_image']['url']);
                    $banner = 'public/backend/assets/banner/' . $uploadedFiles['banner_image']['url'];
                }


                if (isset($uploadedFiles['national_id']['disk']) && $uploadedFiles['national_id']['disk'] == 'local_server') {
                    // Remove all path components from the URL
                    $uploadedFiles['national_id']['url'] = !empty($uploadedFiles['national_id']['url']) ? preg_replace('#(public/backend/assets/national_id/)+#', '', $uploadedFiles['national_id']['url']) : "";
                    $national_id = 'public/backend/assets/national_id/' . $uploadedFiles['national_id']['url'];
                }

                if (isset($uploadedFiles['address_id']['disk']) && $uploadedFiles['address_id']['disk'] == 'local_server') {
                    // Remove all path components from the URL
                    $uploadedFiles['address_id']['url'] = !empty($uploadedFiles['address_id']['url']) ? preg_replace('#(public/backend/assets/address_id/)+#', '', $uploadedFiles['address_id']['url']) : '';
                    $address_id = 'public/backend/assets/address_id/' . $uploadedFiles['address_id']['url'];
                }

                if (isset($uploadedFiles['passport']['disk']) && $uploadedFiles['passport']['disk'] == 'local_server') {
                    // Remove all path components from the URL
                    $uploadedFiles['passport']['url'] = !empty($uploadedFiles['passport']['url']) ? preg_replace('#(public/backend/assets/passport/)+#', '', $uploadedFiles['passport']['url']) : '';
                    $passport = 'public/backend/assets/passport/' . $uploadedFiles['passport']['url'];
                }


                $partner['other_images'] = $other_images;
                $partner['address_id'] = $address_id;
                $partner['national_id'] = $national_id;
                $partner['passport'] = $passport;
                $partner['banner'] = $banner;
                if (!empty($request->getPost('city'))) {
                    $userdata['city'] = $request->getPost('city');
                }
                if (!empty($request->getPost('latitude'))) {
                    // Updated validation to match app-side validation patterns
                    // Latitude: -90 to 90 degrees, max 6 decimal places
                    if (!preg_match('/^-?(90(\.0{1,8})?|[0-8]?\d(\.\d{1,8})?)$/', $this->request->getPost('latitude'))) {
                        $response['error'] = true;
                        $response['message'] = labels(PLEASE_ENTER_VALID_LATITUDE, "Please enter valid latitude");
                        return $this->response->setJSON($response);
                    }
                    $userdata['latitude'] = $request->getPost('latitude');
                }
                if (!empty($request->getPost('longitude'))) {
                    // Updated validation to match app-side validation patterns
                    // Longitude: -180 to 180 degrees, max 6 decimal places
                    if (!preg_match('/^-?(180(\.0{1,8})?|1[0-7]\d(\.\d{1,8})?|[0-9]?\d(\.\d{1,8})?)$/', $this->request->getPost('longitude'))) {
                        $response['error'] = true;
                        $response['message'] = labels(PLEASE_ENTER_VALID_LONGITUDE, "Please enter valid Longitude");
                        return $this->response->setJSON($response);
                    }
                    $userdata['longitude'] = $request->getPost('longitude');
                }

                // Handle multi-language username
                $this->processUsernameField($userdata);

                // CRITICAL: Enforce loginType-based field restrictions
                // loginType determines which authentication method was used during registration
                // These fields must remain locked to prevent security issues and data inconsistencies
                $currentLoginType = $userdata['loginType'];

                if ($currentLoginType === 'email') {
                    // Email-based login: email is LOCKED (used for authentication)
                    // Keep the existing email from database, ignore any updates
                    // Phone and country_code CAN be updated as they're not used for auth
                    if (!empty($request->getPost('mobile'))) {
                        $userdata['phone'] = $request->getPost('mobile');
                    }
                    if (!empty($request->getPost('country_code'))) {
                        $countryCode = $request->getPost('country_code');
                        // Normalize country code (ensure it has + prefix)
                        if (strpos($countryCode, '+') !== 0) {
                            $countryCode = '+' . $countryCode;
                        }
                        $userdata['country_code'] = $countryCode;
                    }
                    // Email stays as is from $userdata (locked)
                } elseif ($currentLoginType === 'phone') {
                    // Phone-based login: phone and country_code are LOCKED (used for authentication)
                    // Keep existing phone and country_code from database, ignore any updates
                    // Email CAN be updated as it's not used for auth
                    if (!empty($request->getPost('email'))) {
                        $userdata['email'] = $request->getPost('email');
                    }
                    // Phone and country_code stay as is from $userdata (locked)
                }
                // loginType itself is NEVER editable by providers - security measure
                // It's set during registration and cannot be changed

                $image = $uploadedFiles['image']['url'] ?? 'public/backend/assets/profile/' . $this->request->getFile('image')->getName();

                if (isset($uploadedFiles['image']['disk']) && $uploadedFiles['image']['disk'] == 'local_server') {
                    $uploadedFiles['image']['url'] = preg_replace('#(public/backend/assets/profile/)+#', '', $uploadedFiles['image']['url']);
                    $image = 'public/backend/assets/profile/' . $uploadedFiles['image']['url'];
                }

                $userdata['image'] = $image ?? $userdata['image'];
                if (!empty($request->getPost('days'))) {
                    $working_days = json_decode($request->getPost('days'), true);
                    $jsonString = $request->getPost('days');
                    $jsonString = html_entity_decode($jsonString);
                    $working_days = json_decode($jsonString, true);
                    $tempRowDaysIsOpen = array();
                    $rowsDays = array();
                    $tempRowDays = array();
                    $tempRowStartTime = array();
                    $tempRowEndTime = array();
                    foreach ($working_days as $row) {
                        $tempRowDaysIsOpen[] = $row['isOpen'];
                        $tempRowDays[] = $row['day'];
                        $tempRowStartTime[] = $row['start_time'];
                        $tempRowEndTime[] = $row['end_time'];
                    }
                    for ($i = 0; $i < count($tempRowStartTime); $i++) {
                        $partner_timing = [];
                        $partner_timing['day'] = $tempRowDays[$i];
                        if (isset($tempRowStartTime[$i])) {
                            $partner_timing['opening_time'] = $tempRowStartTime[$i];
                        }
                        if (isset($tempRowEndTime[$i])) {
                            $partner_timing['closing_time'] = $tempRowEndTime[$i];
                        }
                        $partner_timing['is_open'] = $tempRowDaysIsOpen[$i];
                        $partner_timing['partner_id'] = $userdata['id'];
                        update_details($partner_timing, ['partner_id' =>  $userdata['id'], 'day' => $tempRowDays[$i]], 'partner_timings');
                    }
                }
                $update_user = update_details($userdata, ['id' => $user_id], "users", false);
                $update_partner = update_details($partner, ['partner_id' => $user_id], 'partner_details', false);
                $partner_id = $user_id;

                $this->saveProviderSeoSettings($partner_id);

                // Process partner translations if provided
                $this->processPartnerTranslations($partner_id);

                $disk = fetch_current_file_manager();
                if ($update_user && $update_partner) {
                    $getData = fetch_partner_formatted_data($user_id);
                    $response = [
                        'error' => false,
                        'message' => labels(USER_UPDATED_SUCCESSFULLY, 'User Updated successfully'),
                        'data' => $getData,
                    ];
                    // Get company name from translations or use default
                    $companyName = $request->getPost('company_name') ?: 'Partner';
                   

                    // Send FCM notification to admin users about provider updating their information
                    // The FCM template with key 'provider_update_information' is already configured
                    try {
                        // log_message('info', '[PROVIDER_UPDATE_INFORMATION] Starting FCM notification process for provider_id: ' . $partner_id);

                        // Get provider name with translation support
                        $providerName = get_translated_partner_field($partner_id, 'user_name');
                        if (empty($providerName)) {
                            $providerData = fetch_details('users', ['id' => $partner_id], ['username']);
                            $providerName = !empty($providerData) ? $providerData[0]['username'] : 'Provider';
                        }
                        // log_message('info', '[PROVIDER_UPDATE_INFORMATION] Provider name: ' . $providerName . ', Provider ID: ' . $partner_id);

                        // Prepare context data for the notification template
                        $context = [
                            'provider_name' => $providerName,
                            'provider_id' => $partner_id,
                            'company_name' => $companyName
                        ];
                        // log_message('info', '[PROVIDER_UPDATE_INFORMATION] Context prepared: ' . json_encode($context));

                        // Queue notification to admin users (group_id = 1) via FCM channel
                        // The service will check preferences and configurations to determine if FCM should be sent
                        queue_notification_service(
                            eventType: 'provider_update_information',
                            recipients: [],
                            context: $context,
                            options: [
                                'user_groups' => [1], // Admin user group
                                'channels' => ['fcm'] // FCM channel only - email and SMS are handled above
                            ]
                        );
                        // log_message('info', '[PROVIDER_UPDATE_INFORMATION] FCM notification result: ' . json_encode($result));
                    } catch (\Throwable $notificationError) {
                        // log_message('error', '[PROVIDER_UPDATE_INFORMATION] FCM notification error: ' . $notificationError->getMessage());
                        log_message('error', '[PROVIDER_UPDATE_INFORMATION] FCM notification error trace: ' . $notificationError->getTraceAsString());
                    }

                    return $this->response->setJSON($response);
                } else {
                    $response = [
                        'error' => false,
                        'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
                    ];
                }
                return $this->response->setJSON($response);
            }
            //new provider
            else {
                $validation->setRules(
                    [
                        'company_name' => 'required',
                        'country_code' => 'required',
                        'username' => 'required',
                        'email' => 'required|valid_email|',
                        'mobile' => 'required|numeric|',
                        'password' => 'required|matches[password_confirm]',
                        'password_confirm' => 'required',
                        'login_type' => 'required',
                    ],
                );
                if (!$validation->withRequest($this->request)->run()) {
                    $errors = $validation->getErrors();
                    $response = [
                        'error' => true,
                        'message' => $errors,
                        'data' => []
                    ];
                    return $this->response->setJSON($response);
                }

                // Password strength: must match frontend indicator (number, uppercase, special, min length)
                helper('function');
                $strengthErrors = validate_password_strength($this->request->getPost('password'));
                if (!empty($strengthErrors)) {
                    return $this->response->setJSON([
                        'error' => true,
                        'message' => $strengthErrors,
                        'data' => []
                    ]);
                }

                if (!empty($request->getPost('latitude'))) {
                    // Updated validation to match app-side validation patterns
                    // Latitude: -90 to 90 degrees, max 6 decimal places
                    if (!preg_match('/^-?(90(\.0{1,6})?|[0-8][0-9](\.[0-9]{1,6})?|[0-9](\.[0-9]{1,6})?)$/', $this->request->getPost('latitude'))) {
                        $response['error'] = true;
                        $response['message'] = labels(PLEASE_ENTER_VALID_LATITUDE, "Please enter valid latitude");
                        return $this->response->setJSON($response);
                    }
                    $userdata['latitude'] = $request->getPost('latitude');
                }
                if (!empty($request->getPost('longitude'))) {
                    // Updated validation to match app-side validation patterns
                    // Longitude: -180 to 180 degrees, max 6 decimal places
                    if (!preg_match('/^-?(180(\.0{1,6})?|1[0-7][0-9](\.[0-9]{1,6})?|[0-9]{1,2}(\.[0-9]{1,6})?)$/', $this->request->getPost('longitude'))) {
                        $response['error'] = true;
                        $response['message'] = labels(PLEASE_ENTER_VALID_LONGITUDE, "Please enter valid Longitude");
                        return $this->response->setJSON($response);
                    }
                    $userdata['longitude'] = $request->getPost('longitude');
                }
                $paths = [
                    'profile' => ['file' => $this->request->getFile('image'), 'path' => 'public/backend/assets/profile/', 'error' => 'Failed to create profile folders', 'folder' => 'profile'],
                    'banner_image' => ['file' => $this->request->getFile('banner_image'), 'path' => 'public/backend/assets/banner/', 'error' => 'Failed to create banner folders', 'folder' => 'banner'],
                    'national_id' => ['file' => $this->request->getFile('national_id'), 'path' => 'public/backend/assets/national_id/', 'error' => 'Failed to create national_id folders', 'folder' => 'national_id'],
                    'address_id' => ['file' => $this->request->getFile('address_id'), 'path' => 'public/backend/assets/address_id/', 'error' => 'Failed to create address_id folders', 'folder' => 'address_id'],
                    'passport' => ['file' => $this->request->getFile('passport'), 'path' => 'public/backend/assets/passport/', 'error' => 'Failed to create passport folders', 'folder' => 'passport']
                ];
                // Process uploads
                $uploadedFiles = [];
                foreach ($paths as $key => $upload) {
                    // Check if file exists before uploading
                    if ($upload['file'] && $upload['file']->isValid()) {
                        $result = upload_file($upload['file'], $upload['path'], $upload['error'], $upload['folder']);
                        if ($result['error'] == false) {
                            $uploadedFiles[$key] = [
                                'url' => $result['file_name'],
                                'disk' => $result['disk']
                            ];
                        } else {
                            return ErrorResponse($result['message'], true, [], [], 200, csrf_token(), csrf_hash());
                        }
                    }
                }
                $multipleFiles = $this->request->getFiles('other_images'); // Retrieve all uploaded files
                $otherImagesConfig = [
                    'path' => 'public/uploads/partner/',
                    'error' => labels(FAILED_TO_UPLOAD_OTHER_IMAGES, 'Failed to upload other images'),
                    'folder' => 'partner'
                ];
                $uploadedOtherImages = []; // To store the uploaded image paths
                if (isset($multipleFiles['other_images'])) {
                    $files = $multipleFiles['other_images']; // Array of files for the key 'other_images'
                    foreach ($files as $file) {
                        if ($file->isValid()) {
                            $result = upload_file($file, $otherImagesConfig['path'], $otherImagesConfig['error'], $otherImagesConfig['folder']);
                            if ($result['error'] == false) {
                                if ($result['disk'] === "local_server") {
                                    $uploadedOtherImages[] = $otherImagesConfig['path'] . $result['file_name'];
                                } elseif ($result['disk'] === "aws_s3") {
                                    $uploadedOtherImages[] = $result['file_name'];
                                } else {
                                    $uploadedOtherImages[] = $result['file_name'];
                                }
                            } else {
                                return ErrorResponse($result['message'], true, [], [], 200, csrf_token(), csrf_hash());
                            }
                        }
                    }
                }
                // Prepare the final JSON response for other images
                $other_images = [
                    'other_images' => !empty($uploadedOtherImages) ? json_encode($uploadedOtherImages) : "",
                ];
                $image = $uploadedFiles['profile']['url'] ?? '';
                if (isset($uploadedFiles['profile']['disk']) && $uploadedFiles['profile']['disk'] == 'local_server') {
                    $image = 'public/backend/assets/profile/' . $uploadedFiles['profile']['url'];
                }

                $mobile     = $request->getPost('mobile');
                // loginType must reflect how the user was verified: email OTP => email, phone OTP => phone.
                $loginType  = $request->getPost('login_type');
                $country    = $request->getPost('country_code');

                // Normalize country code (+)
                if (strpos($country, '+') !== 0) {
                    $country = '+' . $country;
                }

                $db       = \Config\Database::connect();
                $builder  = $db->table('users u');
                $builder->select('u.id')
                    ->join('users_groups ug', 'ug.user_id = u.id')
                    ->where('u.phone', $mobile)
                    ->where('u.loginType', $loginType)
                    ->where('ug.group_id', 3);  // only care about partners

                $existingUser = $builder->get()->getResultArray();

                if (!empty($existingUser)) {
                    return $this->response->setJSON([
                        'error'   => true,
                        'message' => labels('user_already_exists', 'User already exists'),
                        'data'    => []
                    ]);
                }

                $additional_data = [
                    'username' => $request->getPost('username') ?? 'user_' . time(),
                    'active' => '1',
                    'phone' =>  $mobile,
                    'latitude' => ($request->getPost('latitude')) ? $request->getPost('latitude') : "",
                    'longitude' => ($request->getPost('longitude')) ? $request->getPost('longitude') : "",
                    'city' => ($request->getPost('city_id')) ? $request->getPost('city_id') : "",
                    'image' => isset($image) ? $image : "",
                    'country_code' => $country,
                    'loginType' => $loginType
                ];

                $group_id = [
                    'group_id' => 3
                ];
                if ($this->request->getPost() && $validation->withRequest($this->request)->run() && $user_id = $ionAuth->register($request->getPost('mobile'), $request->getPost('password'), $request->getPost('email'), $additional_data, $group_id)) {
                    $data = array();
                    $identity = ($request->getPost('login_type') === 'phone') ? $request->getPost('mobile') : $request->getPost('email');
                    // Pass country_code for phone so same number in different countries gets correct user
                    $token = generate_tokens(identity: $identity, user_group: 3, loginType: $request->getPost('login_type'), country_code: $country);


                    if ($request->getPost('fcm_id')) {
                        $additional_data['fcm_id'] = ($request->getPost('fcm_id') && !empty($request->getPost('fcm_id'))) ? $request->getPost('fcm_id') : "";
                        store_users_fcm_id($user_id, $request->getPost('fcm_id'), $request->getPost('platform'));
                    }
                    $token_data['user_id'] = $user_id;
                    $token_data['token'] = $token;
                    if (isset($token_data) && !empty($token_data)) {
                        insert_details($token_data, 'users_tokens');
                    }
                    // update_details(['api_key' => $token], ['username' => $defaultUsername], "users");
                    $data = fetch_details('users', ['id' => $user_id], $this->user_data)[0];
                    $data['login_type'] = $data['loginType'];
                    unset($data['loginType']);
                    $data = remove_null_values($data);
                    $partner_id = $data['id'];
                    $banner = $uploadedFiles['banner_image']['url'] ?? '';
                    $national_id = $uploadedFiles['national_id']['url'] ?? '';
                    $address_id = $uploadedFiles['address_id']['url'] ?? '';
                    $passport = $uploadedFiles['passport']['url'] ?? '';
                    if (isset($uploadedFiles['banner_image']['disk']) && $uploadedFiles['banner_image']['disk'] == 'local_server') {
                        $banner = 'public/backend/assets/banner/' . $uploadedFiles['banner_image']['url'];
                    } else if (isset($uploadedFiles['banner']['disk']) && $uploadedFiles['banner']['disk'] == 'aws_s3') {
                        $banner = 'public/backend/assets/banner/' . $uploadedFiles['banner']['url'];
                    } else {
                        $banner = '';
                    }
                    if (isset($uploadedFiles['national_id']['disk']) && $uploadedFiles['national_id']['disk'] == 'local_server') {
                        $national_id = 'public/backend/assets/national_id/' . $uploadedFiles['national_id']['url'];
                    } else if (isset($uploadedFiles['national_id']['disk']) && $uploadedFiles['national_id']['disk'] == 'aws_s3') {
                        $national_id = 'public/backend/assets/national_id/' . $uploadedFiles['national_id']['url'];
                    } else {
                        $national_id = '';
                    }
                    if (isset($uploadedFiles['address_id']['disk']) && $uploadedFiles['address_id']['disk'] == 'local_server') {
                        $address_id = 'public/backend/assets/address_id/' . $uploadedFiles['address_id']['url'];
                    } else if (isset($uploadedFiles['address_id']['disk']) && $uploadedFiles['address_id']['disk'] == 'aws_s3') {
                        $address_id = 'public/backend/assets/address_id/' . $uploadedFiles['address_id']['url'];
                    } else {
                        $address_id = '';
                    }
                    if (isset($uploadedFiles['passport']['disk']) && $uploadedFiles['passport']['disk'] == 'local_server') {
                        $passport = 'public/backend/assets/passport/' . $uploadedFiles['passport']['url'];
                    } else if (isset($uploadedFiles['passport']['disk']) && $uploadedFiles['passport']['disk'] == 'aws_s3') {
                        $passport = 'public/backend/assets/passport/' . $uploadedFiles['passport']['url'];
                    } else {
                        $passport = '';
                    }
                    // Generate unique slug based on company name using the same function as in Partners.php
                    $slug = $this->slugService->generate(
                        raw: $request->getPost('company_name'),
                        fallback: $request->getPost('company_name'),
                        table: 'partner_details'
                    );
                    $partner = [
                        'company_name' => $request->getPost('company_name'),
                        'about' => ($request->getPost('about')) ? $request->getPost('about') : "", // Store default language value in main table
                        'long_description' => ($request->getPost('long_description')) ? $request->getPost('long_description') : "", // Store default language value in main table
                        'partner_id' => $partner_id,
                        'national_id' => isset($national_id) ? $national_id : "",
                        'address_id' => isset($address_id) ? $address_id : "",
                        'passport' => isset($passport) ? $passport : "",
                        'address' => ($request->getPost('address')) ? $request->getPost('address') : "",
                        'tax_name' => ($request->getPost('tax_name')) ? $request->getPost('tax_name') : "",
                        'tax_number' => ($request->getPost('tax_number')) ? $request->getPost('tax_number') : "",
                        'advance_booking_days' => ($request->getPost('advance_booking_days')) ? $request->getPost('advance_booking_days') : "",
                        'type' => ($request->getPost('type') && !empty($request->getPost('type'))) ? $request->getPost('type') : "",
                        'number_of_members' => ($request->getPost('number_of_members')) ? $request->getPost('number_of_members') : "",
                        'visiting_charges' => ($request->getPost('visiting_charges')) ? $request->getPost('visiting_charges') : "",
                        'account_number' => ($request->getPost('account_number')) ? $request->getPost('account_number') : "",
                        'account_name' => ($request->getPost('account_name')) ? $request->getPost('account_name') : "",
                        'bank_name' => ($request->getPost('bank_name')) ? $request->getPost('bank_name') : "",
                        'bank_code' => ($request->getPost('bank_code')) ? $request->getPost('bank_code') : "",
                        'swift_code' => ($request->getPost('swift_code')) ? $request->getPost('swift_code') : "",
                        'ratings' => 0,
                        'number_of_ratings' => 0,
                        'is_approved' => ((defined('ALLOW_MODIFICATION') && ALLOW_MODIFICATION == 0)) ? 1 : 0,
                        'slug' => $slug,
                        'banner' => isset($banner) ? $banner : "",
                        'other_images' => isset($other_images) ? $other_images : "",
                        'chat' => (isset($_POST['post_booking_chat'])) ? $_POST['post_booking_chat'] : "0",
                        'pre_chat' => (isset($_POST['pre_booking_chat'])) ? $_POST['pre_booking_chat'] : "0",
                        'at_store' => (isset($_POST['at_store'])) ? $_POST['at_store'] : "0",
                        'at_doorstep' => (isset($_POST['at_doorstep'])) ? $_POST['at_doorstep'] : "0",
                    ];

                    insert_details($partner, 'partner_details');

                    if ($request->getPost('days')) {
                        $working_days = json_decode($_POST['days'], true);

                        $tempRowDaysIsOpen = array();
                        $rowsDays = array();
                        $tempRowDays = array();
                        $tempRowStartTime = array();
                        $tempRowEndTime = array();
                        foreach ($working_days as $row) {
                            $tempRowDaysIsOpen[] = $row['isOpen'];
                            $tempRowDays[] = $row['day'];
                            $tempRowStartTime[] = $row['start_time'];
                            $tempRowEndTime[] = $row['end_time'];
                            $rowsDays[] = $tempRowDays;
                        }
                        for ($i = 0; $i < count($tempRowStartTime); $i++) {
                            $partner_timing = [];
                            $partner_timing['day'] = $tempRowDays[$i];
                            if (isset($tempRowStartTime[$i])) {
                                $partner_timing['opening_time'] = $tempRowStartTime[$i];
                            }
                            if (isset($tempRowEndTime[$i])) {
                                $partner_timing['closing_time'] = $tempRowEndTime[$i];
                            }
                            $partner_timing['is_open'] = $tempRowDaysIsOpen[$i];
                            $partner_timing['partner_id'] = $data['id'];
                            insert_details($partner_timing, 'partner_timings');
                        }
                    } else {
                        $tempRowDaysIsOpen = array(0, 0, 0, 0, 0, 0, 0);
                        $rowsDays = array('monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday');
                        $tempRowDays = array('monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday');
                        $tempRowStartTime = array('09:00:00', '09:00:00', '09:00:00', '09:00:00', '09:00:00', '09:00:00', '09:00:00');
                        $tempRowEndTime = array('10:00:00', '10:00:00', '10:00:00', '10:00:00', '10:00:00', '10:00:00', '10:00:00');
                        for ($i = 0; $i < count($tempRowStartTime); $i++) {
                            $partner_timing = [];
                            $partner_timing['day'] = $tempRowDays[$i];
                            if (isset($tempRowStartTime[$i])) {
                                $partner_timing['opening_time'] = $tempRowStartTime[$i];
                            }
                            if (isset($tempRowEndTime[$i])) {
                                $partner_timing['closing_time'] = $tempRowEndTime[$i];
                            }
                            $partner_timing['is_open'] = $tempRowDaysIsOpen[$i];
                            $partner_timing['partner_id'] = $data['id'];
                            insert_details($partner_timing, 'partner_timings');
                        }
                    }

                    $this->saveProviderSeoSettings($partner_id);

                    // Process partner translations if provided
                    $this->processPartnerTranslations($partner_id);

                    $getData = fetch_partner_formatted_data($data['id']);
                    $response = [
                        'error' => false,
                        'token' => $token,
                        'message' => labels(USER_REGISTERED_SUCCESSFULLY, 'User Registered successfully'),
                        'data' => $getData,
                    ];
                    // Get company name from translations or use default
                    $companyName = $request->getPost('company_name') ?: 'Partner';


                    // Send FCM notification to admin users about new provider registration
                    // The FCM template with key 'new_provider_registerd' is already configured
                    try {
                        // log_message('info', '[NEW_PROVIDER_REGISTERED] Starting FCM notification process for provider_id: ' . $partner_id);

                        // Get provider name with translation support
                        $providerName = get_translated_partner_field($partner_id, 'user_name');
                        if (empty($providerName)) {
                            $providerData = fetch_details('users', ['id' => $partner_id], ['username']);
                            $providerName = !empty($providerData) ? $providerData[0]['username'] : 'Provider';
                        }
                        // log_message('info', '[NEW_PROVIDER_REGISTERED] Provider name: ' . $providerName . ', Provider ID: ' . $partner_id);

                        // Prepare context data for the notification template
                        $context = [
                            'provider_name' => $providerName,
                            'provider_id' => $partner_id,
                            'company_name' => $companyName
                        ];
                        // log_message('info', '[NEW_PROVIDER_REGISTERED] Context prepared: ' . json_encode($context));

                        // Queue notification to admin users (group_id = 1) via FCM channel
                        // The service will check preferences and configurations to determine if FCM should be sent
                        queue_notification_service(
                            eventType: 'new_provider_registerd',
                            recipients: [],
                            context: $context,
                            options: [
                                'user_groups' => [1], // Admin user group
                                'channels' => ['fcm', 'email', 'sms'] // FCM channel only - email and SMS are handled above
                            ]
                        );
                        // log_message('info', '[NEW_PROVIDER_REGISTERED] FCM notification result: ' . json_encode($result));
                    } catch (\Throwable $notificationError) {
                        log_message('error', '[NEW_PROVIDER_REGISTERED] FCM notification error trace: ' . $notificationError->getTraceAsString());
                    }

                    return $this->response->setJSON($response);
                } else {
                    $msg = trim(preg_replace('/\r+/', '', preg_replace('/\n+/', '', preg_replace('/\t+/', ' ', strip_tags($ionAuth->errors())))));
                    $response = [
                        'error' => true,
                        'message' => $msg,
                        'data' => []
                    ];
                    return $this->response->setJSON($response);
                }
            }
        } catch (\Exception $th) {
            throw $th;
            log_the_responce(" Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/api/V1.php - get_orders()');
            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function verify_user()
    {
        // 101:- Mobile number already registered and Active
        // 102:- Mobile number is not registered
        // 103:- Mobile number is Deactive (edited) 
        // 104:- Email already registered and Active
        // 105:- Email is not registered
        // 106:- Email is De-active
        // login_type is required so we only conflict when same identity + same loginType (allows phone-login provider when email is taken by email-login provider).
        try {
            $req = service('request');
            $db = \Config\Database::connect();

            $email   = trim($req->getPost('email') ?? '');
            $mobile  = trim($req->getPost('mobile') ?? '');
            $uid     = trim($req->getPost('uid') ?? '');
            $country = trim($req->getPost('country_code') ?? '');
            $loginType = strtolower(trim($req->getPost('login_type') ?? ''));

            // Require login_type so existence check is scoped to that method (email OTP vs phone OTP).
            if (!in_array($loginType, ['phone', 'email'], true)) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels('login_type_required', 'login_type is required (phone or email)')
                ]);
            }

            // must supply either one
            if (!$email && !$mobile) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(ENTER_MOBILE_OR_EMAIL, 'Enter Mobile or Email')
                ]);
            }

            // base query – JUST users + group
            $builder = $db->table('users u')
                ->select('u.id,u.active,u.phone,u.email,u.country_code')
                ->join('users_groups ug', 'ug.user_id = u.id')
                ->where('ug.group_id', 3)
                ->where('u.loginType', $loginType);

            /* ==========================
                EMAIL CHECK
            =========================== */
            if ($email) {
                $user = $builder
                    ->where('u.email', $email)
                    ->get()
                    ->getRowArray();

                $code = "105"; // default not found

                if ($user) {
                    $code = $user['active'] ? "104" : "106";
                }

                $settings = get_settings('general_settings', true);
                return $this->response->setJSON([
                    'error' => false,
                    'message_code' => $code,
                    'authentication_mode' => ($settings['authentication_mode'] ?? 'firebase')
                ]);
            }

            /* ==========================
                MOBILE CHECK
            =========================== */
            if (!$mobile && !$uid) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(ENTER_MOBILE_OR_UID, 'Enter Mobile or uid')
                ]);
            }

            $user = $builder
                ->where('u.phone', $mobile)
                ->where('u.country_code', $country)
                ->get()
                ->getRowArray();

            // default not found
            $code = "102";
            $error = false;

            if ($user) {
                $code = $user['active'] ? "101" : "103";
                $error = true; // matching your original "exists = error=true"
            }

            $settings = get_settings('general_settings', true);
            return $this->response->setJSON([
                'error' => $error,
                'message_code' => $code,
                'authentication_mode' => ($settings['authentication_mode'] ?? 'firebase')
            ]);
        } catch (\Throwable $e) {
            throw $e;
            log_message('error', 'verify_user fail: ' . $e->getMessage());
            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong')
            ]);
        }
    }

    public function resend_otp()
    {

        $validation = \Config\Services::validation();
        $request = \Config\Services::request();
        $mobile       = trim($request->getPost('mobile') ?? '');
        $email        = trim($request->getPost('email') ?? '');
        $country_code = trim($request->getPost('country_code') ?? '');

        $rules = [];
        $messages = [];
        
        if (!empty($mobile) && !empty($email)) {
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(ENTER_MOBILE_OR_EMAIL, 'Enter either Mobile or Email, not both'),
                'data'    => []
            ]);
        }
    
        if (empty($mobile) && empty($email)) {
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(ENTER_MOBILE_OR_EMAIL, 'Enter Mobile or Email'),
                'data'    => []
            ]);
        }
    
        if (!empty($email)) {
            $validation->setRules([
                'email' => 'required|valid_email'
            ], [
                'email' => [
                    'required'    => labels('email_address_required', 'Email address is required.'),
                    'valid_email' => labels('valid_email_address', 'Please enter a valid email address.')
                ]
            ]);
    
            if (!$validation->withRequest($request)->run()) {
                $errors = $validation->getErrors();
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => reset($errors),
                    'data'    => []
                ]);
            }
        }
    
        if (!empty($mobile)) {
            $validation->setRules([
                'mobile' => 'required'
            ], [
                'mobile' => [
                    'required' => labels('mobile_number_required', 'Mobile number is required.')
                ]
            ]);
    
            if (!$validation->withRequest($request)->run()) {
                $errors = $validation->getErrors();
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => reset($errors),
                    'data'    => []
                ]);
            }
        }
        

        if (!empty($mobile)) {

            // Case 1: App sends full number (no separate country code)
            if (empty($country_code)) {
    
                // Starts with +
                if (strpos($mobile, '+') === 0) {
                    if (preg_match('/^\+(\d{1,4})(\d{6,15})$/', $mobile, $matches)) {
                        $country_code = '+' . $matches[1];
                        $mobile       = $matches[2];
                    }
                } 
                // No + but combined
                else {
                    if (preg_match('/^(\d{1,4})(\d{6,15})$/', $mobile, $matches)) {
                        $country_code = '+' . $matches[1];
                        $mobile       = $matches[2];
                    }
                }
            }
    
            // Case 2: Web sends separate country code
            else {
                // Ensure + exists
                if (strpos($country_code, '+') !== 0) {
                    $country_code = '+' . $country_code;
                }
            }
    
            // Final safety check
            if (empty($country_code) || empty($mobile)) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels('invalid_mobile_format', 'Invalid mobile number format.'),
                    'data'    => []
                ]);
            }
        }

        // Generate OTP
        $otp = random_int(100000, 999999);

        // Handle email OTP sending
        if (!empty($email)) {

            $send_otp_response = set_user_otp_email($email, $otp);
    
            return $this->response->setJSON([
                'error'   => $send_otp_response['error'],
                'message' => $send_otp_response['error']
                    ? $send_otp_response['message']
                    : labels(OTP_SEND_SUCCESSFULLY, "OTP sent successfully"),
                'data'    => []
            ]);
        }
    

        // Handle mobile/SMS OTP sending (existing logic)
        if (!empty($mobile)) {

            $authentication_mode = get_settings('general_settings', true);
    
            if (($authentication_mode['authentication_mode'] ?? 'firebase') === "sms_gateway") {
    
                $send_otp_response = set_user_otp($otp, $mobile, $country_code);
    
                return $this->response->setJSON([
                    'error'   => $send_otp_response['error'],
                    'message' => $send_otp_response['error']
                        ? $send_otp_response['message']
                        : labels(OTP_SEND_SUCCESSFULLY, "OTP sent successfully"),
                    'data'    => []
                ]);
            }
    
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels('sms_auth_disabled', 'SMS authentication is disabled.'),
                'data'    => []
            ]);
        }

        // If neither mobile nor email is provided (shouldn't reach here due to validation)
        $response = [
            'error' => true,
            'message' => labels(ENTER_MOBILE_OR_EMAIL, 'Enter Mobile or Email'),
            'data' => [],
        ];
        return $this->response->setJSON($response);
    }

    public function verify_otp()
    {
        $validation = service('validation');

        $email  = $this->request->getPost('email');
        $mobile = $this->request->getPost('mobile');
        
        $rules = [
            'otp' => 'required'
        ];

        if (!empty($email)) {
            $rules['email'] = 'required|valid_email';
        } elseif (!empty($mobile)) {
            $rules['mobile'] = 'required';
        } else {
            return $this->response->setJSON([
                'error'   => true,
                'message' => 'Either email or mobile is required.',
            ]);
        }

        $validation->setRules($rules);

        if (!$validation->withRequest($this->request)->run()) {
            return $this->response->setJSON([
                'error'   => true,
                'message' => $validation->getErrors(),
                'data'    => [],
            ]);
        }

        $otp   = $this->request->getPost('otp');
        $email = $this->request->getPost('email');

        /**
         * -------------------------------------
         * Decide channel & identity dynamically
         * -------------------------------------
         */
        if (!empty($email)) {
            // Email OTP
            $identity = $email;
            $channel  = 'email';
        } else {
            // SMS OTP
            $mobile       = trim($this->request->getPost('mobile') ?? '');
            $country_code = trim($this->request->getPost('country_code') ?? '');
            // Ensure country code starts with +
            if (!empty($country_code)) {
                if (strpos($country_code, '+') !== 0) {
                    $country_code = '+' . ltrim($country_code, '+');
                }
            }

            $identity     = $country_code . $mobile;
            $channel      = 'sms';
        }

        /**
         * -------------------------------------
         * Fetch OTP
         * -------------------------------------
         */
        $otpData = fetch_details('otps', [
            'identity' => $identity,
            'channel'  => $channel,
            'otp'      => $otp,
        ]);

        if (empty($otpData)) {
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(OTP_NOT_VERIFIED, 'OTP not verified'),
            ]);
        }

        /**
         * -------------------------------------
         * Expiry check
         * -------------------------------------
         */
        $timeExpire = checkOTPExpiration($otpData[0]['created_at']);

        if ($timeExpire['error'] == 1) {
            return $this->response->setJSON([
                'error'   => true,
                'message' => $timeExpire['message'],
            ]);
        }

        /**
         * -------------------------------------
         * Success
         * -------------------------------------
         */
        return $this->response->setJSON([
            'error'   => false,
            'message' => labels(OTP_VERIFIED, 'OTP verified'),
        ]);
    }

    public function forgot_password()
    {
        try {

            $validation = service('validation');

            $loginType = trim($this->request->getPost('login_type') ?? 'phone');

            $rules = [
                'login_type'   => 'required|in_list[phone,email]',
                'new_password' => 'required',
            ];

            // add phone fields if phone login
            if ($loginType === 'phone') {
                $rules['mobile_number'] = 'required';
                $rules['country_code']  = 'required';
            }

            // add email field if email login
            if ($loginType === 'email') {
                $rules['email'] = 'required|valid_email';
            }

            $validation = service('validation');
            $validation->setRules($rules);

            if (!$validation->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => $validation->getErrors(),
                    'data'    => []
                ]);
            }

            $mobile  = trim($this->request->getPost('mobile_number') ?? '');
            $email   = trim($this->request->getPost('email') ?? '');
            $code    = trim($this->request->getPost('country_code') ?? '');
            $password = trim($this->request->getPost('new_password') ?? '');

            if (!$mobile && !$email) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels(ENTER_MOBILE_OR_EMAIL, 'Enter Mobile or Email'),
                    'data' => []
                ]);
            }

            $db      = \Config\Database::connect();
            $builder = $db->table('users u')
                ->select('u.*, ug.group_id')
                ->join('users_groups ug', 'ug.user_id = u.id')
                ->where('ug.group_id', 3)
                ->where('u.loginType', $loginType);

            // Figure out lookup
            if ($email) {
                $builder->where('u.email', $email);
            } else {
                $builder->where('u.phone', $mobile)
                    ->where('u.country_code', $code);
            }

            $user = $builder->get()->getRowArray();

            if (empty($user)) {
                return $this->response->setJSON([
                    'error' => false,
                    'message' => labels(USER_DOES_NOT_EXIST, "User does not exist"),
                    "data" => $_POST,
                ]);
            }

            // Convert email request into identity=phone (since config uses phone)
            $identity = $user['phone'];

            // now pass ionAuth the REAL identity (phone)
            $change = $this->ionAuth->resetPassword($identity, $password, $user['id']);

            if ($change) {
                $this->ionAuth->logout();
                return $this->response->setJSON([
                    'error' => false,
                    'message' => labels(FORGOT_PASSWORD_SUCCESSFULLY, "Password reset successfully"),
                    'data' => []
                ]);
            }

            return $this->response->setJSON([
                'error' => true,
                'message' => $this->ionAuth->errors(),
                'data' => []
            ]);
        } catch (\Exception $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/api/V1.php - forgot_password()');
            return $this->response->setJSON($response);
        }
    }

    public function change_password()
    {
        try {
            $validation =  \Config\Services::validation();
            $validation->setRules(
                [
                    'old' => 'required',
                    'new' => 'required',
                ],
                [
                    'old' => [
                        'required' => labels('old_password_required', 'Old password is required')
                    ],
                    'new' => [
                        'required' => labels('new_password_required', 'New password is required')
                    ]
                ]
            );

            // Set custom field labels for better error messages
            $validation->setRule('old', 'old', 'required');
            $validation->setRule('new', 'new', 'required');
            if (!$validation->withRequest($this->request)->run()) {
                $errors = $validation->getErrors();
                $response = [
                    'error' => true,
                    'message' => $errors,
                    'data' => []
                ];
                return $this->response->setJSON($response);
            }
            $user_id = $this->user_details['id'];
            $user_data = fetch_details('users', ['id' => $user_id]);
            $userRow = $user_data[0] ?? null;

            // In demo mode, block only the specific demo partner: phone 9876543210, +91, group 3, login type phone
            if (!empty($userRow) && defined('ALLOW_MODIFICATION') && ALLOW_MODIFICATION == 0 && $this->isDemoRestrictedPartner($userRow)) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(DEMO_MODE_ERROR, 'Modification in demo version is not allowed.')
                ]);
            }

            $identity = $user_data[0]['phone'];
            $change = $this->ionAuth->changePassword($identity, $this->request->getPost('old'), $this->request->getPost('new'), $user_id);
            if ($change) {
                $this->ionAuth->logout();
                return $this->response->setJSON([
                    'error' => false,
                    'message' => labels(PASSWORD_CHANGED_SUCCESSFULLY, "Password changed successfully"),
                    "data" => $_POST,
                ]);
            } else {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels(OLD_PASSWORD_DID_NOT_MATCHED, "Old password did not matched."),
                    "data" => $_POST,
                ]);
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/api/V1.php - change_password()');
            return $this->response->setJSON($response);
        }
    }

    /**
     * Returns true only if the user is the specific demo partner that must be blocked in demo mode:
     * phone 9876543210, country_code +91, group_id 3 (from users_groups), loginType phone.
     * Used by change_password to throw demo error only for this partner.
     *
     * @param array $userRow User row with at least id, phone, country_code, loginType
     * @return bool
     */
    private function isDemoRestrictedPartner(array $userRow): bool
    {
        $phone = $userRow['phone'] ?? '';
        $countryCode = $userRow['country_code'] ?? '';
        $loginType = $userRow['loginType'] ?? '';

        if ($phone !== '1234567890' || $countryCode !== '+91' || $loginType !== 'phone') {
            return false;
        }

        $userId = $userRow['id'] ?? null;
        if (empty($userId)) {
            return false;
        }

        $userGroups = fetch_details('users_groups', ['user_id' => $userId]);
        foreach ($userGroups as $ug) {
            if (isset($ug['group_id']) && (int) $ug['group_id'] === 3) {
                return true;
            }
        }

        return false;
    }

    public function login()
    {
        try {
            $validation = \Config\Services::validation();

            $loginType = $this->request->getPost('login_type'); // phone / email
            $identityPhone = $this->request->getPost('mobile');
            $identityEmail = $this->request->getPost('email');

            switch ($loginType) {
                case 'phone':
                    $identityField   = 'mobile';
                    $dbIdentityField = 'phone';
                    $identityRules   = 'required|numeric';
                    $identityErrors  = [
                        'required' => labels(PHONE_NUMBER_IS_REQUIRED, 'Phone number is required'),
                        'numeric'  => labels(PHONE_NUMBER_MUST_BE_A_NUMBER, 'Phone must be numbers'),
                    ];
                    break;

                case 'email':
                    $identityField  = 'email';
                    $dbIdentityField = 'email';
                    $identityRules  = 'required|valid_email';
                    $identityErrors = [
                        'required'    => labels(EMAIL_IS_REQUIRED, 'Email is required'),
                        'valid_email' => labels(ENTER_VALID_EMAIL, 'Email format is invalid'),
                    ];
                    break;

                default:
                    // Just in case someone posts login_type="pigeon"
                    $identityField  = 'mobile';
                    $dbIdentityField = 'phone';
                    $identityRules  = 'required';
                    $identityErrors = [
                        'required' => labels(PHONE_NUMBER_IS_REQUIRED, 'Phone number is required'),
                    ];
                    break;
            }

            $rules = [
                $identityField => [
                    'rules'  => $identityRules,
                    'errors' => $identityErrors,
                ],
                'password' => [
                    'rules'  => 'required',
                    'errors' => [
                        'required' => labels(PASSWORD_IS_REQUIRED, 'Password is required'),
                    ],
                ],
            ];


            // Run validation
            if (!$validation->setRules($rules)->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => $validation->getErrors(),
                    'data'    => []
                ]);
            }

            $identity = $loginType === 'phone'
                ? $identityPhone
                : $identityEmail;

            $password = $this->request->getPost('password');

            /** ------------------ One DB Query ------------------ **/
            $db = \Config\Database::connect();
            $builder = $db->table('users u');
            $builder->select('u.*, ug.group_id')
                ->join('users_groups ug', 'ug.user_id = u.id')
                ->where("u.$dbIdentityField", $identity)
                ->where('ug.group_id', 3)
                ->where('u.loginType', $loginType);

            $user = $builder->get()->getRowArray();

            // No user
            if (!$user) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(
                        USER_DOES_NOT_EXISTS,
                        'User does not exists !'
                    )
                ]);
            }

            /** ------------------ Country Code Validation ------------------ **/
            $countryCode = $this->request->getPost('country_code') ?? $user['country_code'];
            if (
                !empty($user['country_code']) &&
                $user['country_code'] !== $countryCode &&
                $loginType === 'phone'
            ) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(USER_DOES_NOT_EXISTS, 'User does not exists !')
                ]);
            }

            $ionIdentity = $user['phone'];
            /** ------------------ Try Login ------------------ **/
            // Pass loginType to ensure correct user is authenticated when multiple users share same phone
            $login = $this->ionAuth->login($ionIdentity, $password, false, $countryCode, $loginType);

            if (!$login) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(
                        INCORRECT_LOGIN_CREDENTIALS_PLEASE_CHECK_AND_TRY_AGAIN,
                        'Incorrect login credentials. Please check and try again.'
                    )
                ]);
            }

            /** ------------------ Update Missing User Details ------------------ **/
            // Update country_code first time
            if (empty($user['country_code']) && $countryCode) {
                update_details(['country_code' => $countryCode], ['phone' => $ionIdentity, 'loginType' => $loginType], 'users');
            }

            // FCM
            if ($this->request->getPost('fcm_id')) {
                $language_code = $this->request->getPost('language_code');
                store_users_fcm_id($user['id'], $this->request->getPost('fcm_id'), $this->request->getPost('platform'), null, $language_code);
            }

            // Platform
            if ($this->request->getPost('platform')) {
                update_details(['platform' => $this->request->getPost('platform')], ['phone' => $ionIdentity, 'loginType' => $loginType], 'users');
            }

            /** ------------------ Token + Response Data ------------------ **/
            // Pass country_code for phone so same number in different countries gets correct user
            $token = generate_tokens(identity: $identity, user_group: 3, loginType: $loginType, country_code: $user['country_code'] ?? null);
            insert_details(['user_id' => $user['id'], 'token' => $token], 'users_tokens');

            $formatted = fetch_partner_formatted_data($user['id']);

            return $this->response->setJSON([
                'error'   => false,
                'token'   => $token,
                'message' => labels(USER_LOGGED_SUCCESSFULLY, 'User Logged successfully'),
                'data'    => $formatted,
            ]);
        } catch (\Exception $th) {
            throw $th;
            log_the_responce(
                $this->request->header('Authorization') . ' Params :: ' . json_encode($_POST) . ' Err => ' . $th,
                date("Y-m-d H:i:s") . '--> partner/api/V1.php - login()'
            );
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function update_fcm()
    {
        try {
            $validation =  \Config\Services::validation();
            $validation->setRules(
                [
                    'platform' => 'required'
                ],
                []
            );
            if (!$validation->withRequest($this->request)->run()) {
                $errors = $validation->getErrors();
                $response = [
                    'error' => true,
                    'message' => $errors,
                    'data' => []
                ];
                return $this->response->setJSON($response);
            }
            $fcm_id = $this->request->getPost('fcm_id');
            $platform = $this->request->getPost('platform');
            $result = store_users_fcm_id($this->user_details['id'], $fcm_id, $platform);
            if ($result) {
                // if (update_details(['fcm_id' => $fcm_id, 'platform' => $platform], ['id' => $this->user_details['id']], 'users')) {
                return response_helper(labels(FCM_ID_UPDATED_SUCCESSFULLY, 'fcm id updated succesfully'), false, ['fcm_id' => $fcm_id]);
            } else {
                return response_helper();
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/api/V1.php - update_fcm()');
            return $this->response->setJSON($response);
        }
    }

    public function delete_provider_account()
    {
        try {
            $user_id = $this->user_details['id'];
            if (!exists(['id' => $user_id], 'users')) {
                return response_helper(labels(USER_DOES_NOT_EXIST_PLEASE_ENTER_VALID_USER_ID, 'user does not exist please enter valid user ID!'), true);
            }
            $user_data = fetch_details('users_groups', ['user_id' => $user_id]);
            $disk = fetch_current_file_manager();
            if (!empty($user_data) && isset($user_data[0]['group_id']) && !empty($user_data[0]['group_id']) && $user_data[0]['group_id'] == 3) {
                $partner_data = fetch_details('partner_details', ['partner_id' => $user_id]);
                if (!empty($user_data[0]['image'])) {
                    delete_file_based_on_server('profile', $user_data[0]['image'], $disk);
                }
                if (!empty($partner_details[0]['banner'])) {
                    delete_file_based_on_server('banner', $partner_data[0]['banner'], $disk);
                }
                if (!empty($partner_data[0]['address_id'])) {
                    delete_file_based_on_server('address_id', $partner_data[0]['address_id'], $disk);
                }
                if (!empty($partner_data[0]['passport'])) {
                    delete_file_based_on_server('passport', $partner_data[0]['passport'], $disk);
                }
                if (!empty($partner_data[0]['national_id'])) {
                    delete_file_based_on_server('national_id', $partner_data[0]['national_id'], $disk);
                }
                if (delete_details(['id' => $user_id], 'users') && delete_details(['user_id' => $user_id], 'users_groups')) {
                    delete_details(['user_id' => $user_id], 'users_tokens');
                    delete_details(['partner_id' => $user_id], 'promo_codes');
                    $slider_data = fetch_details('sliders', ['type' => 'services'], 'type_id');
                    foreach ($slider_data as $row) {
                        $data = fetch_details('services', ['id' => $row['type_id']], 'user_id');
                        if ($data[0]['user_id'] == $user_id) {
                            delete_details(['type_id' => $row['type_id']], 'sliders');
                        }
                    }
                    return response_helper(labels(USER_ACCOUNT_DELETED_SUCCESSFULLY, 'User account deleted successfully'), false);
                } else {
                    return response_helper(labels(USER_ACCOUNT_DOES_NOT_DELETE, 'User account does not delete'), true);
                }
            } else {
                return response_helper(labels(THIS_USERS_ACCOUNT_CAN_T_DELETE, "This user's account can't delete "), true);
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/api/V1.php - delete_provider_account()');
            return $this->response->setJSON($response);
        }
    }

    public function get_user_info()
    {
        try {
            $db = \Config\Database::connect();
            $userId = $this->user_details['id'];

            // ------------------------------------
            // 1. Base user + group check + job count
            // ------------------------------------
            $builder = $db->table('users u');
            $builder->select(
                'u.*, ug.group_id, (
                SELECT COUNT(DISTINCT cj.id)
                FROM custom_job_requests cj
                JOIN custom_job_provider cjp ON cjp.custom_job_request_id = cj.id
                WHERE cj.status = "pending"
                AND cjp.partner_id = u.id
                AND NOT EXISTS (
                    SELECT 1 FROM partner_bids pb
                    WHERE pb.custom_job_request_id = cj.id
                    AND pb.partner_id = u.id
                )
            ) AS total_job_request'
            )
                ->join('users_groups ug', 'ug.user_id = u.id')
                ->where('ug.group_id', 3)
                ->where('u.id', $userId);

            $userRow = $builder->get()->getRowArray();

            if (empty($userRow)) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels(USER_DOES_NOT_EXISTS, 'User does not exists !'),
                ]);
            }

            // ------------------------------------
            // 2. Fetch minimal user info
            // ------------------------------------
            $data = fetch_details(
                'users',
                ['id' => $userRow['id']],
                ['id', 'username', 'country_code', 'phone', 'email', 'fcm_id', 'image', 'api_key']
            )[0];

            $getData = fetch_partner_formatted_data($data['id']);

            // ------------------------------------
            // 3. Partner preferences
            // ------------------------------------
            $partnerPrefRaw = fetch_details(
                'partner_details',
                ['partner_id' => $userId],
                ['custom_job_categories', 'is_accepting_custom_jobs']
            );

            $partnerCategories = (!empty($partnerPrefRaw) && !empty($partnerPrefRaw[0]['custom_job_categories']))
                ? json_decode($partnerPrefRaw[0]['custom_job_categories'], true)
                : [];

            // ------------------------------------
            // 4. Grab all pending matching jobs
            //    (partner not yet bid)
            // ------------------------------------
            $builder = $db->table('custom_job_requests cj')
                ->select('cj.*, u.username, u.image, c.id AS category_id, c.name AS category_name, c.image AS category_image')
                ->join('users u', 'u.id=cj.user_id')
                ->join('categories c', 'c.id=cj.category_id')
                ->where('cj.status', 'pending')
                ->where("(SELECT COUNT(1)
                        FROM partner_bids pb
                        WHERE pb.custom_job_request_id=cj.id
                        AND pb.partner_id={$userId}) = 0");

            if (!empty($partnerCategories)) {
                $builder->whereIn('cj.category_id', $partnerCategories);
            }

            $jobs = $builder->orderBy('cj.id', 'DESC')->get()->getResultArray();

            // ------------------------------------
            // 5. Prefetch all accepted provider requests
            //    Single query, not one per loop
            // ------------------------------------
            $providerRows = fetch_details(
                'custom_job_provider',
                ['partner_id' => $userId],
                ['custom_job_request_id']
            );

            $providerRequestIds = array_column($providerRows, 'custom_job_request_id');

            // ------------------------------------
            // 6. Filter in-memory, no DB calls
            // ------------------------------------
            $filteredJobs = array_filter(
                $jobs,
                fn($j) =>
                in_array($j['id'], $providerRequestIds)
            );

            // ------------------------------------
            // 7. Image formatting
            // ------------------------------------
            foreach ($filteredJobs as &$job) {
                $job['image'] = !empty($job['image'])
                    ? base_url("public/backend/assets/profiles/" . $job['image'])
                    : base_url("public/backend/assets/profiles/default.png");
            }

            // add job count
            $getData['provder_information']['total_job_request'] = count($filteredJobs);

            return $this->response->setJSON([
                'error' => false,
                'message' => labels(DATA_FETCHED_SUCCESSFULLY, 'Data fetched successfully'),
                'data' => $getData
            ]);
        } catch (\Throwable $th) {
            log_the_responce(
                $this->request->header('Authorization') . ' Params :: ' . json_encode($_POST) .
                    " Error => " . $th,
                date("Y-m-d H:i:s") . " --> get_user_info()"
            );

            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function get_statistics()
    {
        try {
            $db = \Config\Database::connect();
            $last_monthly_sales = (isset($_POST['last_monthly_sales']) && !empty(trim($_POST['last_monthly_sales']))) ? $this->request->getPost("last_monthly_sales") : 6;
            $partner_id = $this->user_details['id'];
            $categories = $db->table('categories c')->select('c.name as name,count(s.id) as total_services')
                ->where(['s.user_id' => $partner_id])
                ->join('services s', 's.category_id=c.id', 'left')
                ->groupBy('s.category_id')
                ->get()->getResultArray();
            if (!empty($categories)) {
                if ($categories[0]['name'] == '' && $categories[0]['total_services'] == 0) {
                    $this->data['caregories'] = [];
                } else {
                    $this->data['caregories'] = $categories;
                }
            } else {
                $categories = [];
            }
            $monthly_sales = $db->table('orders')
                ->select('MONTHNAME(date_of_service) as month, SUM(final_total) as total_amount')
                ->where('date_of_service BETWEEN CURDATE() - INTERVAL ' . $last_monthly_sales . ' MONTH AND CURDATE()')
                ->where(['partner_id' => $partner_id, 'date_of_service < ' => date("Y-m-d H:i:s"), "status" => "completed"])
                ->groupBy("MONTH(date_of_service)")
                ->get()->getResultArray();
            $month_wise_sales['monthly_sales'] = $monthly_sales;
            $this->data['monthly_earnings'] = $month_wise_sales;
            $total_orders = $db->table('orders o')->select('count(o.id) as `total`')->join('order_services os', 'os.order_id=o.id')
                ->join('users u', 'u.id=o.user_id')
                ->join('users up', 'up.id=o.partner_id')
                ->join('partner_details pd', 'o.partner_id = pd.partner_id')->where(['o.partner_id' => $partner_id])->get()->getResultArray()[0]['total'];
            $total_services = $db->table('services s')->select('count(s.id) as `total`')->where(['user_id' => $partner_id])->get()->getResultArray()[0]['total'];
            $amount = fetch_details('orders', ['partner_id' => $partner_id, 'is_commission_settled' => '0'], ['sum(final_total) as total']);
            $db = \config\Database::connect();
            $builder = $db
                ->table('orders')
                ->select('sum(final_total) as total')
                ->select('SUM(final_total) AS total_sale,DATE_FORMAT(created_at,"%b") AS month_name')
                ->where('partner_id', $partner_id)
                ->where('status', 'completed');
            $data = $builder->groupBy('created_at')->get()->getResultArray();
            $tempRow = array();
            $row1 = array();
            foreach ($data as $key => $row) {
                $tempRow = $row['total'];
                $row1[] = $tempRow;
            }
            $total_balance = unsettled_commision($partner_id);
            $total_ratings = $db->table('partner_details p')->select('count(p.ratings) as `total`')->where(['id' => $partner_id])->get()->getResultArray()[0]['total'];
            $number_or_ratings = $db->table('partner_details p')->select('count(p.number_of_ratings) as `total`')->where(['id' => $partner_id])->get()->getResultArray()[0]['total'];
            $income = $db->table('orders o')->select('count(o.id) as `total`')->where(['partner_id' => $partner_id])->where("created_at >= DATE(now()) - INTERVAL 7 DAY")->get()->getResultArray()[0]['total'];
            $total_cancel = $db->table('orders o')->select('count(o.id) as `total`')->where(['partner_id' => $partner_id])->where(["status" => "cancelled"])->get()->getResultArray()[0]['total'];
            $symbol =   get_currency();
            $this->data['total_services'] = ($total_services != 0) ? $total_services : "0";
            $this->data['total_orders'] = ($total_orders != 0) ? $total_orders : "0";
            $this->data['total_cancelled_orders'] = ($total_cancel != 0) ? $total_cancel : "0";
            $this->data['total_balance'] = ($total_balance != 0) ? strval($total_balance) : "0";
            $this->data['total_ratings'] = ($total_ratings != 0) ? $total_ratings : "0";
            $this->data['number_of_ratings'] = ($number_or_ratings != 0) ? $number_or_ratings : "0";
            $this->data['currency'] = $symbol;
            $this->data['income'] = ($income != 0) ? $income : "0";
            $db = \Config\Database::connect();
            // Fixed: Changed $this->userId to $partner_id to prevent "Cannot access offset of type string on string" error
            $custom_job_categories = fetch_details('partner_details', ['partner_id' => $partner_id], ['custom_job_categories', 'is_accepting_custom_jobs']);
            $partner_categoried_preference = !empty($custom_job_categories) &&
                isset($custom_job_categories[0]['custom_job_categories']) &&
                !empty($custom_job_categories[0]['custom_job_categories']) ?
                json_decode($custom_job_categories[0]['custom_job_categories']) : [];
            $builder = $db->table('custom_job_requests cj')
                ->select('cj.*, u.username, u.image, c.id as category_id, c.name as category_name, c.image as category_image')
                ->join('users u', 'u.id = cj.user_id')
                ->join('categories c', 'c.id = cj.category_id')
                ->where('cj.status', 'pending')
                ->where("(SELECT COUNT(1) FROM partner_bids pb WHERE pb.custom_job_request_id = cj.id AND pb.partner_id = $partner_id) = 0");
            if (!empty($partner_categoried_preference)) {
                $builder->whereIn('cj.category_id', $partner_categoried_preference);
            }
            $builder->orderBy('cj.id', 'DESC');
            $custom_job_requests = $builder->get()->getResultArray();
            $filteredJobs = [];
            foreach ($custom_job_requests as $row) {
                $did_partner_bid = fetch_details('partner_bids', [
                    'custom_job_request_id' => $row['id'],
                    'partner_id' => $partner_id,
                ]);
                if (empty($did_partner_bid)) {
                    $check = fetch_details('custom_job_provider', [
                        'partner_id' => $partner_id,
                        'custom_job_request_id' => $row['id'],
                    ]);
                    if (!empty($check)) {
                        $filteredJobs[] = $row;
                    }
                }
            }
            if (!empty($filteredJobs)) {
                foreach ($filteredJobs as &$job) {
                    if (!empty($job['image'])) {
                        $job['image'] = base_url('public/backend/assets/profiles/' . $job['image']);
                    } else {
                        $job['image'] = base_url('public/backend/assets/profiles/default.png');
                    }
                }
            }
            $this->data['total_open_jobs'] = count($filteredJobs);
            $filteredJobs = array_slice($filteredJobs, 0, 2);

            $this->data['open_jobs'] = $filteredJobs;
            if (!empty($this->data)) {
                $response = [
                    'error' => false,
                    'message' => labels(DATA_FETCHED_SUCCESSFULLY, 'data fetched successfully.'),
                    'data' => $this->data
                ];
                return $this->response->setJSON($response);
            } else {
                $response = [
                    'error' => true,
                    'message' => labels(NO_DATA_FOUND, 'No data found'),
                    'data' => []
                ];
                return $this->response->setJSON($response);
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/api/V1.php - get_statistics()');
            return $this->response->setJSON($response);
        }
    }

    public function logout()
    {
        try {

            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'fcm_id' => 'permit_empty'
                ],
            );
            if (!$validation->withRequest($this->request)->run()) {
                $errors = $validation->getErrors();
                $response = [
                    'error' => true,
                    'message' => $errors,
                    'data' => [],
                ];
                return $this->response->setJSON($response);
            }
            if ($this->request->getPost('fcm_id') != "" || !empty($this->request->getPost('fcm_id'))) {
                $fcm_id = $this->request->getPost('fcm_id');
                $user_fcm_ids = delete_details(['fcm_id' => $fcm_id], 'users_fcm_ids');
            }

            return $this->response->setJSON([
                'error' => false,
                'message' => labels(LOGOUT_SUCCESSFULLY, 'Logout successfully'),

            ]);
        } catch (\Throwable $th) {
            // throw $th;
            log_the_responce($this->request->header('Authorization') . ' Params: ' . json_encode($_POST) . " Issue: " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/api/V1.php - logout()');
            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }


    // Private Helper Methods
    private function processImageDeletion($imageUrls, $disk)
    {
        $deletionResults = [];

        if (empty($imageUrls) || !is_array($imageUrls)) {
            return $deletionResults;
        }

        foreach ($imageUrls as $imageUrl) {
            if (empty($imageUrl)) {
                continue;
            }

            // Extract folder and filename from URL
            $parsedInfo = $this->parseImageUrl($imageUrl);

            if ($parsedInfo['folder'] && $parsedInfo['filename']) {
                $result = delete_file_based_on_server(
                    $parsedInfo['folder'],
                    $parsedInfo['filename'],
                    $disk
                );

                $deletionResults[] = [
                    'url' => $imageUrl,
                    'folder' => $parsedInfo['folder'],
                    'filename' => $parsedInfo['filename'],
                    'result' => $result
                ];
            }
        }

        return $deletionResults;
    }

    private function parseImageUrl($imageUrl)
    {
        $folder = '';
        $filename = '';

        // ONLY allow deletion of "other images" (partner folder)
        // This ensures the images_to_delete parameter only works for other_images
        if (strpos($imageUrl, 'public/uploads/partner/') !== false) {
            $folder = 'partner';
            $filename = basename($imageUrl);
        } else {
            // Try to extract from URL pattern for partner folder only
            $urlParts = parse_url($imageUrl);
            if (isset($urlParts['path'])) {
                $pathParts = explode('/', trim($urlParts['path'], '/'));
                $filename = end($pathParts);

                // Only allow partner folder
                if (in_array('partner', $pathParts)) {
                    $folder = 'partner';
                }
            }
        }

        return [
            'folder' => $folder,
            'filename' => $filename
        ];
    }

    /**
     * Process username field for multi-language support
     * 
     * @param array &$user User data array (passed by reference)
     * @return void
     */
    private function processUsernameField(array &$user): void
    {
        try {
            // Get default language username
            $defaultUsername = $this->getDefaultLanguageUsername();

            // Set the default language username in the main user table
            if (!empty($defaultUsername)) {
                $user['username'] = $defaultUsername;
            }
        } catch (\Exception $e) {
            // Log error but don't break the function
            log_message('error', 'Username processing failed: ' . $e->getMessage());

            // Fallback to direct username if available
            if (!empty($this->request->getPost('username'))) {
                $user['username'] = $this->request->getPost('username');
            }
        }
    }

    private function saveProviderSeoSettings(int $partnerId): void
    {
        try {
            // Get and decode translated fields from POST request
            $translatedFields = $this->request->getPost('translated_fields');
            $translatedFields = $this->decodeTranslatedFields($translatedFields);

            // Determine default language (usually 'en' or first available language)
            $defaultLanguage = get_default_language(); // You can make this configurable from settings

            // Extract default language SEO data from translated_fields
            $defaultSeoData = [];
            if (!empty($translatedFields) && is_array($translatedFields)) {
                // Check if default language data exists in translated_fields
                if (isset($translatedFields['seo_title'][$defaultLanguage])) {
                    $defaultSeoData['title'] = trim((string) $translatedFields['seo_title'][$defaultLanguage]);
                }
                if (isset($translatedFields['seo_description'][$defaultLanguage])) {
                    $defaultSeoData['description'] = trim((string) $translatedFields['seo_description'][$defaultLanguage]);
                }
                if (isset($translatedFields['seo_keywords'][$defaultLanguage])) {
                    $defaultSeoData['keywords'] = $this->parseKeywords($translatedFields['seo_keywords'][$defaultLanguage]);
                }
                if (isset($translatedFields['seo_schema_markup'][$defaultLanguage])) {
                    $defaultSeoData['schema_markup'] = trim((string) $translatedFields['seo_schema_markup'][$defaultLanguage]);
                }
            }

            // Fallback to direct POST parameters if no translated_fields or default language not found
            if (empty($defaultSeoData)) {
                $defaultSeoData = [
                    'title'         => trim((string) $this->request->getPost('seo_title')),
                    'description'   => trim((string) $this->request->getPost('seo_description')),
                    'keywords'      => $this->parseKeywords($this->request->getPost('seo_keywords')),
                    'schema_markup' => trim((string) $this->request->getPost('seo_schema_markup')),
                ];
            }

            // Add partner_id to SEO data
            $defaultSeoData['partner_id'] = $partnerId;

            // Check if any SEO field is filled (excluding partner_id)
            $hasSeoData = array_filter($defaultSeoData, fn($v) => !empty($v) && $v !== $partnerId);

            // Check if all SEO fields are intentionally cleared
            $allFieldsCleared = empty($defaultSeoData['title']) &&
                empty($defaultSeoData['description']) &&
                empty($defaultSeoData['keywords']) &&
                empty($defaultSeoData['schema_markup']);

            // Handle SEO image upload
            $seoImage = $this->request->getFile('seo_og_image');
            $hasImage = $seoImage && $seoImage->isValid();

            // Use Seo_model for provider context
            $this->seoModel->setTableContext('providers');
            $existingSettings = $this->seoModel->getSeoSettingsByReferenceId($partnerId);

            $newSeoData = $defaultSeoData;
            if ($hasImage) {
                try {
                    $uploadResult = upload_file(
                        $seoImage,
                        'public/uploads/seo_settings/provider_seo_settings/',
                        labels(FAILED_TO_UPLOAD_SEO_IMAGE, 'Failed to upload SEO image'),
                        'seo_settings'
                    );
                    if ($uploadResult['error']) {
                        throw new Exception(labels(SEO_IMAGE_UPLOAD_FAILED, 'SEO image upload failed: ' . $uploadResult['message']));
                    }
                    $newSeoData['image'] = $uploadResult['file_name'];
                } catch (\Throwable $t) {
                    throw new Exception(labels(SEO_IMAGE_UPLOAD_FAILED, 'SEO image upload failed') . ': ' . $t->getMessage());
                }
            } else {
                $newSeoData['image'] = $existingSettings['image'] ?? '';
            }

            // If no existing settings, create new if data or image exists
            if (!$existingSettings) {
                if ($hasSeoData || $hasImage) {
                    $result = $this->seoModel->createSeoSettings($newSeoData);
                    if (!empty($result['error'])) {
                        $errors = $result['validation_errors'] ?? [];
                        throw new Exception($result['message'] . (!empty($errors) ? ': ' . json_encode($errors) : ''));
                    }
                }

                // Process SEO translations after creating base SEO settings
                // Include ALL languages (including default) in translations table
                $this->processPartnerSeoTranslations($partnerId, $translatedFields);
                return;
            }

            // If existing settings exist and all fields are cleared (and no new image), delete the record
            if ($existingSettings && $allFieldsCleared && !$hasImage) {
                $result = $this->seoModel->delete($existingSettings['id']);
                if ($result) {
                    // Clean up old image if it exists
                    if (!empty($existingSettings['image'])) {
                        $disk = fetch_current_file_manager();
                        delete_file_based_on_server('provider_seo_settings', $existingSettings['image'], $disk);
                    }
                }
                // Also clean up SEO translations when deleting base SEO settings
                $this->cleanupPartnerSeoTranslations($partnerId);
                return;
            }

            // Compare existing and new settings
            $settingsChanged = false;
            foreach ($newSeoData as $key => $value) {
                $existingValue = $existingSettings[$key] ?? '';
                $newValue = $value ?? '';
                if ($existingValue !== $newValue) {
                    $settingsChanged = true;
                    break;
                }
            }

            // Also check if a new image was uploaded (this forces an update)
            if (!$settingsChanged && $hasImage) {
                $settingsChanged = true;
            }

            if (!$settingsChanged) {
                // Even if base SEO settings haven't changed, process translations
                $this->processPartnerSeoTranslations($partnerId, $translatedFields);
                return;
            }

            // Update existing settings with new data
            $result = $this->seoModel->updateSeoSettings($existingSettings['id'], $newSeoData);
            if (!empty($result['error'])) {
                $errors = $result['validation_errors'] ?? [];
                throw new Exception($result['message'] . (!empty($errors) ? ': ' . json_encode($errors) : ''));
            }

            // Process SEO translations after updating base SEO settings
            $this->processPartnerSeoTranslations($partnerId, $translatedFields);
        } catch (\Exception $e) {
            // Log the error with full details but don't fail the entire registration
            log_message('error', 'SEO settings save failed during registration for partner ' . $partnerId . ': ' . $e->getMessage());
            log_message('error', 'Stack trace: ' . $e->getTraceAsString());
            // Don't re-throw to allow registration to continue, but log the error
        }
    }

    /**
     * Process partner translations if provided in the request
     * 
     * @param int $partnerId The partner ID
     * @return void
     */
    private function processPartnerTranslations(int $partnerId): void
    {
        try {
            // Get translated fields from POST request
            // First, check if data is under 'translated_fields' key
            $translatedFields = $this->request->getPost('translated_fields');

            // If translated fields are provided as JSON string, decode it
            if (is_string($translatedFields)) {
                $translatedFields = json_decode($translatedFields, true);
            }

            // If no translated_fields found, check for data directly in POST
            // This handles cases where data is sent as: company_name[en], about_provider[en], etc.
            if (empty($translatedFields) || !is_array($translatedFields)) {
                $translatedFields = $this->extractTranslatedFieldsFromPost();
            }

            // Process translations if data is provided
            if (!empty($translatedFields) && is_array($translatedFields)) {
                // Validate the translated fields structure
                $validationResult = $this->validateTranslatedFields($translatedFields);

                if (!$validationResult['valid']) {
                    // Log validation errors but don't fail the registration
                    log_message('error', 'Translation validation failed: ' . json_encode($validationResult['errors']));
                    return;
                }

                // Process and store the translations
                $translationResult = $this->processTranslations($partnerId, $translatedFields);

                // Check if translation processing was successful
                if (!$translationResult['success']) {
                    // Log the errors but don't fail the entire registration
                    log_message('error', 'Translation processing failed: ' . json_encode($translationResult['errors']));
                }

                // Log successful translations for debugging
                // if (!empty($translationResult['processed_languages'])) {
                //     log_message('info', 'Successfully processed translations for partner ' . $partnerId . ': ' . json_encode($translationResult['processed_languages']));
                // }
            }
        } catch (\Exception $e) {
            // Log any exceptions but don't fail the registration
            log_message('error', 'Exception in processPartnerTranslations for partner ' . $partnerId . ': ' . $e->getMessage());
        }
    }

    /**
     * Decode translated fields from various input formats
     * 
     * Handles JSON strings, arrays, and null values with multiple fallback strategies
     * for JSON decoding to handle escaping issues.
     * 
     * @param mixed $translatedFields Input data (string, array, or null)
     * @return array|null Decoded array or null if decoding fails
     */
    private function decodeTranslatedFields($translatedFields): ?array
    {
        // Already an array - return as-is
        if (is_array($translatedFields)) {
            return $translatedFields;
        }

        // Null or empty - return null
        if ($translatedFields === null || $translatedFields === '') {
            return null;
        }

        // Not a string - unexpected type
        if (!is_string($translatedFields)) {
            log_message('warning', 'decodeTranslatedFields: Unexpected type: ' . gettype($translatedFields));
            return null;
        }

        // Try multiple JSON decode strategies
        $strategies = [
            // Strategy 1: Direct decode
            function ($str) {
                return json_decode($str, true);
            },

            // Strategy 2: Strip slashes (handles magic quotes or double escaping)
            function ($str) {
                return json_decode(stripslashes($str), true);
            },

            // Strategy 3: Remove outer quotes
            function ($str) {
                return json_decode(trim($str, '"\''), true);
            },

            // Strategy 4: HTML entity decode
            function ($str) {
                return json_decode(html_entity_decode($str, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
            },

            // Strategy 5: Double strip slashes (for triple escaping)
            function ($str) {
                return json_decode(stripslashes(stripslashes($str)), true);
            }
        ];

        // Try each strategy until one succeeds
        foreach ($strategies as $strategy) {
            $decoded = $strategy($translatedFields);

            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }
        }

        // All strategies failed
        log_message('error', 'decodeTranslatedFields: JSON decode failed - ' . json_last_error_msg());
        log_message('error', 'decodeTranslatedFields: First 1000 chars: ' . substr($translatedFields, 0, 1000));
        return null;
    }

    /**
     * Get default language username from multi-language data
     * 
     * @return string Default language username
     */
    private function getDefaultLanguageUsername(): string
    {
        try {
            $translatedFields = $this->request->getPost('translated_fields');

            if (is_string($translatedFields)) {
                $translatedFields = json_decode($translatedFields, true);
            }

            if (
                is_array($translatedFields) &&
                isset($translatedFields['username']) &&
                is_array($translatedFields['username'])
            ) {
                $defaultLanguage = get_default_language();

                // 1️⃣ Default language first
                if (!empty($translatedFields['username'][$defaultLanguage])) {
                    return trim($translatedFields['username'][$defaultLanguage]);
                }

                // 2️⃣ Any non-empty translation
                foreach ($translatedFields['username'] as $username) {
                    if (!empty($username)) {
                        return trim($username);
                    }
                }
            }

            // 3️⃣ HARD fallback — Ion Auth safety net
            return $this->request->getPost('mobile')
                ?: $this->request->getPost('email')
                ?: 'user_' . time();
        } catch (\Throwable $e) {
            log_message('error', '[USERNAME_RESOLVE_FAILED] ' . $e->getMessage());

            return $this->request->getPost('mobile')
                ?: $this->request->getPost('email')
                ?: 'user_' . time();
        }
    }

    /**
     * Extract translated fields from POST data when sent directly (not under translated_fields key)
     * Handles data structure like: {"company_name":{"en":"value"}, "about_provider":{"en":"value"}}
     * 
     * @return array Extracted translated fields in the expected format
     */
    private function extractTranslatedFieldsFromPost(): array
    {
        $translatedFields = [];

        // Define the translatable fields
        $translatableFields = ['username', 'company_name', 'about_provider', 'long_description'];

        // Get all POST data
        $postData = $this->request->getPost();

        // Process each translatable field
        foreach ($translatableFields as $fieldName) {
            $fieldValue = $postData[$fieldName] ?? null;

            // If field value is an array (like {"en":"value"}), use it directly
            if (is_array($fieldValue)) {
                $translatedFields[$fieldName] = $fieldValue;
            }
            // If field value is a JSON string, decode it
            elseif (is_string($fieldValue)) {
                $decoded = json_decode($fieldValue, true);
                if (is_array($decoded)) {
                    $translatedFields[$fieldName] = $decoded;
                }
            }
        }

        return $translatedFields;
    }

    /**
     * Validate translated fields structure
     * 
     * @param array $translatedFields The translated fields data
     * @return array Validation result with success status and errors
     */
    private function validateTranslatedFields(array $translatedFields): array
    {
        $result = [
            'valid' => true,
            'errors' => []
        ];

        // Check if translated fields is an array
        if (!is_array($translatedFields)) {
            $result['valid'] = false;
            $result['errors'][] = 'Translated fields must be an array';
            return $result;
        }

        // Define allowed fields
        $allowedFields = ['username', 'company_name', 'about_provider', 'long_description'];

        // Check each field
        foreach ($translatedFields as $fieldName => $languageData) {
            // Skip fields that are not in the allowed list (like SEO fields)
            // These fields are handled separately, so we just ignore them here
            if (!in_array($fieldName, $allowedFields)) {
                continue;
            }

            // Check if language data is an array
            if (!is_array($languageData)) {
                $result['errors'][] = "Language data for field '{$fieldName}' must be an array";
                continue;
            }

            // Check each language
            foreach ($languageData as $languageCode => $translatedText) {
                // Validate language code
                if (empty($languageCode) || !is_string($languageCode) || strlen($languageCode) > 10) {
                    $result['errors'][] = "Invalid language code '{$languageCode}' for field '{$fieldName}'";
                }

                // Validate translated text
                if (!is_string($translatedText)) {
                    $result['errors'][] = "Translation text for field '{$fieldName}' in language '{$languageCode}' must be a string";
                }
            }
        }

        // If there are any errors, mark as invalid
        if (!empty($result['errors'])) {
            $result['valid'] = false;
        }

        return $result;
    }

    /**
     * Process and store translated fields for a partner
     * 
     * @param int $partnerId The partner ID
     * @param array $translatedFields The translated fields data from POST request
     * @return array Result with success status and any errors
     */
    private function processTranslations(int $partnerId, array $translatedFields): array
    {
        // Initialize result array
        $result = [
            'success' => true,
            'errors' => [],
            'processed_languages' => []
        ];

        // Validate partner ID
        if (empty($partnerId)) {
            $result['success'] = false;
            $result['errors'][] = labels('partner_id_is_required', 'Partner ID is required');
            return $result;
        }

        // Validate translated fields structure
        if (empty($translatedFields) || !is_array($translatedFields)) {
            $result['success'] = false;
            $result['errors'][] = labels('translated_fields_data_is_required_and_must_be_an_array', 'Translated fields data is required and must be an array');
            return $result;
        }

        // Define the fields that can be translated
        $translatableFields = [
            'username',
            'company_name',
            'about_provider', // Maps to 'about' in the database
            'long_description'
        ];

        // Process each translatable field
        foreach ($translatableFields as $fieldName) {
            // Skip if this field doesn't exist in the translated fields
            if (!isset($translatedFields[$fieldName]) || !is_array($translatedFields[$fieldName])) {
                continue;
            }

            // Process each language for this field
            foreach ($translatedFields[$fieldName] as $languageCode => $translatedText) {
                // Validate language code
                if (empty($languageCode) || !is_string($languageCode)) {
                    $result['errors'][] = labels('invalid_language_code_for_field', 'Invalid language code for field') . " '{$fieldName}'";
                    continue;
                }

                // Validate translated text
                if (!is_string($translatedText)) {
                    $result['errors'][] = labels('invalid_translation_text_for_field', 'Invalid translation text for field') . " '{$fieldName}'" . labels('in_language', 'in language') . " '{$languageCode}'";
                    continue;
                }

                // Prepare the data for storage
                $translationData = [];

                // Map field names to database column names
                switch ($fieldName) {
                    case 'username':
                        $translationData['username'] = $translatedText;
                        break;
                    case 'company_name':
                        $translationData['company_name'] = $translatedText;
                        break;
                    case 'about_provider':
                        $translationData['about'] = $translatedText;
                        break;
                    case 'long_description':
                        $translationData['long_description'] = $translatedText;
                        break;
                    default:
                        $result['errors'][] = labels('unknown_field_for_translation', 'Unknown field') . " '{$fieldName}'" . labels('for_translation', 'for translation');
                        continue 2; // Skip to next field
                }

                // Try to save the translation
                try {
                    $saveResult = $this->translationModel->saveTranslatedDetails(
                        $partnerId,
                        $languageCode,
                        $translationData
                    );

                    if ($saveResult) {
                        // Track successfully processed translations
                        $result['processed_languages'][] = [
                            'field' => $fieldName,
                            'language' => $languageCode,
                            'status' => 'saved'
                        ];
                    } else {
                        $result['errors'][] = labels('failed_to_save_translation', 'Failed to save translation') . " '{$fieldName}'" . labels('in_language', 'in language') . " '{$languageCode}'";
                    }
                } catch (\Exception $e) {
                    $result['errors'][] = labels('something_went_wrong_while_saving_translation', 'Something went wrong while saving translation') . " '{$fieldName}'" . labels('in_language', 'in language') . " '{$languageCode}': " . $e->getMessage();
                }
            }
        }

        // If there are any errors, mark as not fully successful
        if (!empty($result['errors'])) {
            $result['success'] = false;
        }

        return $result;
    }

    private function parseKeywords($input): string
    {
        // If input is empty, return empty string
        if (empty($input)) {
            return '';
        }

        // If input is a string, it might be JSON or comma-separated
        if (is_string($input)) {
            // Check if it's a JSON string
            if (json_decode($input, true) !== null) {
                $decoded = json_decode($input, true);
                if (is_array($decoded)) {
                    // Handle array of objects (e.g., [{value: "tag1"}, {value: "tag2"}])
                    $tags = array_map(function ($item) {
                        return is_array($item) && isset($item['value']) ? trim($item['value']) : trim($item);
                    }, $decoded);
                    return implode(',', $tags);
                }
            }
            // Treat as comma-separated string
            return trim($input);
        }

        // If input is an array
        if (is_array($input)) {
            // Handle case where array contains a single JSON string (e.g., ['[{value: "tag1"}, {value: "tag2"}]'])
            if (count($input) === 1 && is_string($input[0]) && json_decode($input[0], true) !== null) {
                $decoded = json_decode($input[0], true);
                if (is_array($decoded)) {
                    $tags = array_map(function ($item) {
                        return is_array($item) && isset($item['value']) ? trim($item['value']) : trim($item);
                    }, $decoded);
                    return implode(',', $tags);
                }
            }
            // Handle array of objects (e.g., [{value: "tag1"}, {value: "tag2"}])
            $tags = array_map(function ($item) {
                return is_array($item) && isset($item['value']) ? trim($item['value']) : trim($item);
            }, $input);
            return implode(',', $tags);
        }

        // Fallback: return empty string for unexpected input
        return '';
    }


    /**
     * Process partner SEO translations from translated_fields data
     * 
     * Extracts SEO fields from translated_fields and stores them
     * in the translated_partner_seo_settings table.
     * 
     * @param int $partnerId Partner ID
     * @param array|null $translatedFields Translated fields data from POST
     * @return void
     */
    private function processPartnerSeoTranslations(int $partnerId, ?array $translatedFields = null): void
    {
        try {
            // Get translated fields from POST if not provided
            if ($translatedFields === null) {
                $translatedFields = $this->request->getPost('translated_fields');
            }

            // Decode translated fields (handles JSON strings, arrays, etc.)
            $translatedFields = $this->decodeTranslatedFields($translatedFields);

            // Early return if no valid data
            if ($translatedFields === null || empty($translatedFields)) {
                return;
            }

            // Early return if no SEO fields present
            if (!$this->hasSeoFields($translatedFields)) {
                return;
            }

            // Load the partner SEO translation model
            $seoTranslationModel = model('TranslatedPartnerSeoSettings_model');

            // Restructure data for the model (convert field[lang] to lang[field] format)
            $restructuredData = $this->restructureTranslatedFieldsForSeoModel($translatedFields);

            // Early return if restructured data is empty
            if (empty($restructuredData)) {
                return;
            }

            // Process and store the SEO translations
            $seoTranslationResult = $seoTranslationModel->processSeoTranslations($partnerId, $restructuredData);

            // Check if processing was successful
            if (!$seoTranslationResult['success']) {
                $errorMsg = 'SEO Translation processing failed for partner ' . $partnerId . ': ' . json_encode($seoTranslationResult['errors']);
                log_message('error', $errorMsg);
                throw new \Exception($errorMsg);
            }

            // Log success if languages were processed
            // if (!empty($seoTranslationResult['processed_languages'])) {
            //     log_message('info', 'Successfully processed partner SEO translations for partner ' . $partnerId . ' in languages: ' . json_encode($seoTranslationResult['processed_languages']));
            // }
        } catch (\Exception $e) {
            // Log error with full details
            log_message('error', 'Exception in processPartnerSeoTranslations for partner ' . $partnerId . ': ' . $e->getMessage());
            log_message('error', 'Stack trace: ' . $e->getTraceAsString());
            // Re-throw for critical errors so caller can handle it
            throw new \Exception('Exception in processPartnerSeoTranslations for partner ' . $partnerId . ': ' . $e->getMessage());
        }
    }

    /**
     * Clean up partner SEO translations when base SEO settings are deleted
     * 
     * Removes all translations from translated_partner_seo_settings
     * for the given partner ID.
     * 
     * @param int $partnerId The partner ID
     * @return void
     */
    private function cleanupPartnerSeoTranslations(int $partnerId): void
    {
        try {
            // Load the partner SEO translation model
            $seoTranslationModel = model('TranslatedPartnerSeoSettings_model');

            // Delete all SEO translations for this partner
            $seoTranslationModel->deletePartnerSeoTranslations($partnerId);

            log_message('info', 'Cleaned up SEO translations for partner ' . $partnerId);
        } catch (\Exception $e) {
            // Log any exceptions but don't fail the operation
            log_message('error', 'Exception in cleanupPartnerSeoTranslations for partner ' . $partnerId . ': ' . $e->getMessage());
        }
    }

    /**
     * Check if translated fields contain SEO fields
     * 
     * @param array $translatedFields Decoded translated fields
     * @return bool True if SEO fields exist and have data
     */
    private function hasSeoFields(array $translatedFields): bool
    {
        $seoFields = ['seo_title', 'seo_description', 'seo_keywords', 'seo_schema_markup'];

        foreach ($seoFields as $field) {
            if (
                isset($translatedFields[$field])
                && is_array($translatedFields[$field])
                && !empty($translatedFields[$field])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Restructure translated fields for SEO model
     * Convert from field[lang] format to lang[field] format
     * 
     * Input format:  field[lang] - e.g., seo_title['en'], seo_title['ar']
     * Output format: lang[field] - e.g., en[seo_title], ar[seo_title]
     * 
     * @param array $translatedFields Translated fields in field[lang] format
     * @return array Restructured data in lang[field] format
     */
    private function restructureTranslatedFieldsForSeoModel(array $translatedFields): array
    {
        $restructured = [];

        // SEO fields we want to process
        $seoFields = ['seo_title', 'seo_description', 'seo_keywords', 'seo_schema_markup'];

        // Get all available languages from the translated fields
        $languages = [];
        foreach ($seoFields as $field) {
            if (isset($translatedFields[$field]) && is_array($translatedFields[$field])) {
                $fieldLanguages = array_keys($translatedFields[$field]);
                $languages = array_merge($languages, $fieldLanguages);
            }
        }
        $languages = array_unique($languages);

        // Restructure data: from field[lang] to lang[field]
        foreach ($languages as $languageCode) {
            $restructured[$languageCode] = [];

            foreach ($seoFields as $field) {
                if (isset($translatedFields[$field][$languageCode]) && !empty($translatedFields[$field][$languageCode])) {
                    $value = $translatedFields[$field][$languageCode];

                    // Special handling for keywords - parse them using parseKeywords function
                    if ($field === 'seo_keywords') {
                        $parsedKeywords = $this->parseKeywords($value);
                        $restructured[$languageCode][$field] = $parsedKeywords;
                    } else {
                        $restructured[$languageCode][$field] = $value;
                    }
                }
            }

            // Only keep languages that have at least one SEO field
            if (empty($restructured[$languageCode])) {
                unset($restructured[$languageCode]);
            }
        }

        return $restructured;
    }
}
