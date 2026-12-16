<?php

namespace App\Controllers\api;

require_once ROOTPATH . 'vendor/autoload.php';

use App\Controllers\BaseController;
use App\Libraries\Flutterwave;
use App\Libraries\JWT;
use App\Libraries\Paypal;
use App\Libraries\Paystack;
use App\Libraries\Razorpay;
use App\Libraries\Stripe;
use App\Libraries\StripeMoney;
use App\Libraries\Xendit;
use App\Models\Addresses_model;
use App\Models\Bookmarks_model;
use App\Models\Category_model;
use App\Models\Faqs_model;
use App\Models\Orders_model;
use App\Models\Partner_subscription_model;
use App\Models\Partners_model;
use App\Models\Promo_code_model;
use App\Models\Service_model;
use App\Models\Service_ratings_model;
use App\Models\Slider_model;
use App\Models\Transaction_model;
use App\Services\NotificationService;
use Config\ApiResponseAndNotificationStrings;
use App\Models\Users_model;
use DateTime;
use Razorpay\Api\Api;

class V1 extends BaseController
{
    protected $request, $trans, $db, $orders, $data;
    public $bank_transfer, $paytm;
    protected Paypal $paypal_lib;
    protected Flutterwave $flutterwave;
    protected Paystack $paystack;
    protected Razorpay $razorpay;
    protected Stripe $stripe;
    protected Xendit $xendit;
    protected JWT $JWT;
    private $toDateTime;
    private $builder;
    protected $excluded_routes =
    [
        "api/v1/index",
        "api/v1",
        "api/v1/get_sliders",
        "api/v1/get_services",
        "api/v1/flutterwave",
        "api/v1/get_providers",
        "api/v1/get_home_screen_data",
        "api/v1/get_faqs",
        "api/v1/get_ratings",
        "api/v1/provider_check_availability",
        "api/v1/invoice-download",
        "api/v1/get_paypal_link",
        "api/v1/paypal_transaction_webview",
        "api/v1/app_payment_status",
        "api/v1/ipn",
        "api/v1/get-time-slots",
        "api/v1/get_promo_codes",
        "api/v1/contact_us_api",
        "api/v1/search",
        "api/v1/search_services_providers",
        "api/v1/capturePayment",
        "api/v1/paystack_transaction_webview",
        "api/v1/app_paystack_payment_status",
        "api/v1/flutterwave_webview",
        "api/v1/flutterwave_payment_status",
        "api/v1/get_places_for_app",
        "api/v1/get_place_details_for_app",
        "api/v1/get_places_for_web",
        "api/v1/get_place_details_for_web",
        "api/v1/get_country_codes",
        "api/v1/get_report_reasons",
        "api/v1/xendit_payment_status",
        "api/v1/get_providers_on_map",

    ];
    private $user_details = [];


    public function __construct()
    {
        helper('api');
        helper("function");
        helper('ResponceServices');
        $this->paypal_lib = new Paypal();
        $this->request = \Config\Services::request();
        $this->flutterwave = new Flutterwave();
        $this->paystack = new paystack();
        $this->razorpay = new Razorpay();
        $this->stripe = new Stripe();
        $this->xendit = new Xendit();
        $this->JWT = new JWT();
        $current_uri = uri_string();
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
        $this->trans = new ApiResponseAndNotificationStrings();
    }

    public function index()
    {
        $response = \Config\Services::response();
        helper("filesystem");
        $response->setHeader('content-type', 'Text');
        return $response->setBody(file_get_contents(base_url('apidocs.txt')));
    }

    public function get_home_screen_data()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules([
                'latitude' => 'required',
                'longitude' => 'required',
            ]);
            if (!$validation->withRequest($this->request)->run()) {
                $errors = $validation->getErrors();
                return ApiErrorResponse($errors, false, []);
            }

            // Initialize variables needed for the method
            $sort = $this->request->getPost('sort') ?: 'id';
            $order = $this->request->getPost('order') ?: 'ASC';
            $search = $this->request->getPost('search') ?: '';

            // Get location and distance settings for provider availability check
            // If no providers exist at the location, return empty sections (same logic as sliders)
            $latitude = $this->request->getPost('latitude');
            $longitude = $this->request->getPost('longitude');
            $settings = get_settings('general_settings', true);
            $max_distance = isset($settings['max_serviceable_distance']) ? $settings['max_serviceable_distance'] : null;
            $db = \Config\Database::connect();

            // Check if there are ANY providers available at this location
            // If no providers exist at all within max serviceable distance, return empty sections
            // This ensures users only see sections when providers are available at their location
            if (!empty($latitude) && !empty($longitude) && is_numeric($latitude) && is_numeric($longitude) && !empty($max_distance) && is_numeric($max_distance)) {
                $latitude = (float)$latitude;
                $longitude = (float)$longitude;
                $max_distance = (float)$max_distance;

                // Check if any providers exist at this location
                $has_any_provider_at_location = $this->hasAnyProviderAtLocation($db, $latitude, $longitude, $max_distance);

                if (!$has_any_provider_at_location) {
                    // No providers exist at this location, return empty sections
                    $data = [
                        'sections' => [],
                        'sliders' => $this->getSliders($sort, $order, $search),
                        'categories' => $this->getCategoriesList($db, $sort, $order, $search)
                    ];
                    return response_helper(labels(DATA_NOT_FOUND, 'data not found'), false, $data, 200);
                }
            }

            $where = [];
            $builder = $db->table('sections');
            if ($search) {
                $builder->orWhere(['id' => $search, 'title' => $search]);
            }
            if ($this->request->getPost('id')) {
                $where['id'] = $this->request->getPost('id');
            }
            if ($where) {
                $builder->where($where);
            }
            $total = $builder->select('COUNT(id) as total')->get()->getRowArray()['total'];
            $sections = $builder->select()->where('status', 1)->orderBy('rank', $order)->get()->getResultArray();

            // Get all section translations in one query for efficiency
            $sectionIds = array_column($sections, 'id');
            $allTranslations = get_all_section_translations($sectionIds);

            $disk = fetch_current_file_manager();
            $rows = [];
            foreach ($sections as $row) {
                $partners = [];
                $type = $row['section_type'];
                $description = $row['description'];
                $limit = $row['limit'] ?: 10;
                $offset = $this->request->getPost('offset') ?: 0;
                switch ($type) {
                    case 'categories':
                        $partners = $this->getCategories($row, $db, $disk);
                        $type = 'sub_categories';
                        break;
                    case 'previous_order':
                        $partners = $this->getOrders($row, 'completed', $limit, $offset, $sort, $search);
                        $type = 'previous_order';
                        break;
                    case 'ongoing_order':
                        $partners = $this->getOrders($row, 'started', $limit, $offset, $sort, $search);
                        $type = 'ongoing_order';
                        break;
                    case 'top_rated_partner':
                        $partners = $this->getTopRatedPartners($row, $db, $disk);
                        $type = 'top_rated_partner';
                        break;
                    case 'near_by_provider':
                        $partners = $this->getNearByProviders($row, $db, $disk);
                        $type = 'near_by_provider';
                        break;
                    case 'banner':
                        $partners = $this->getBanners($row, $db, $disk, $sort, $order, $limit, $offset);
                        $type = 'banner';
                        break;
                    default:
                        $partners = $this->getDefaultPartners($row, $db, $disk);
                        $type = 'partners';
                        break;
                }
                $rows[] = $this->formatRow($row, $type, $partners, $description, $allTranslations);
            }
            $data = [
                'sections' => remove_null_values($rows),
                'sliders' => $this->getSliders($sort, $order, $search),
                'categories' => $this->getCategoriesList($db, $sort, $order, $search)
            ];
            $hasData = !empty($rows) || !empty($data['sliders']) || !empty($data['categories']);
            $message = $hasData ? labels(DATA_FETCHED_SUCCESSFULLY, 'data fetched successfully') : labels(DATA_NOT_FOUND, 'data not found');
            $error = !$hasData;

            return response_helper($message, $error, $data, 200);
        } catch (\Exception $th) {
            throw $th;
            log_the_responce($this->request->header('Authorization') . ' Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_home_screen_data()');
            return $this->response->setJSON(['error' => true, 'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong')]);
        }
    }

    public function add_transaction()
    {
        // log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => ", date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - add_transaction()');
        try {
            $validation = service('validation');
            $validation->setRules([
                'order_id' => 'required|numeric',
                'status' => 'required',
            ]);
            if (!$validation->withRequest($this->request)->run()) {
                $errors = $validation->getErrors();
                $response = [
                    'error' => true,
                    'message' => $errors,
                    'data' => [],
                ];
                return $this->response->setJSON($response);
            }
            $transaction_model = new Transaction_model();
            $order_id = (int) $this->request->getVar('order_id');
            $status = $this->request->getVar('status');
            $data['status'] = $status;
            $user = fetch_details('users', ['id' => $this->user_details['id']]);
            if (empty($user)) {
                $response = [
                    'error' => true,
                    'message' => labels(USER_NOT_FOUND, "User not found!"),
                    'data' => [],
                ];
                return $this->response->setJSON($response);
            }
            $order = fetch_details('orders', ['id' => $this->request->getVar('order_id')]);
            if ($this->request->getVar('is_additional_charge') == "1") {
                $transaction_id = $this->request->getVar('transaction_id');
                if ($transaction_id) {
                    $transaction_check_for_additional_charge = fetch_details('transactions', ['order_id' => $this->request->getVar('order_id'), 'id' => $transaction_id]);
                    update_details(['status' => $status], ['id' => $transaction_check_for_additional_charge[0]['id']], 'transactions');
                    $t_id = $transaction_check_for_additional_charge[0]['id'];
                } else {
                    $data = [
                        'transaction_type' => 'transaction',
                        'user_id' => $this->user_details['id'],
                        'partner_id' => "",
                        'order_id' => $order_id,
                        'type' => $this->request->getVar('payment_method'),
                        'txn_id' => "",
                        'amount' => $order[0]['total_additional_charge'] ?? 0,
                        'status' => 'pending',
                        'currency_code' => "",
                        'message' => 'payment for additional charges',
                    ];
                    $t_id = add_transaction($data);
                }
                $fetch_transaction = fetch_details('transactions', ['id' => $t_id]);
                if ($this->request->getVar('is_additional_charge') == 1) {
                    $payment_method = $this->request->getVar('payment_method');
                    if ($payment_method == "paystack") {
                        $response['paystack_link'] = ($payment_method == "paystack") ? base_url() . '/api/v1/paystack_transaction_webview?user_id=' . $this->user_details['id'] . '&order_id=' . $order_id . '&additional_charges_transaction_id=' . $t_id . '&amount=' . (number_format(strval($order[0]['total_additional_charge']), 2)) . '' : "";
                    } else if ($payment_method == "paypal") {
                        $response['paypal_link'] = ($payment_method == "paypal") ? base_url() . '/api/v1/paypal_transaction_webview?user_id=' . $this->user_details['id'] . '&order_id=' . $order_id . '&additional_charges_transaction_id=' . $t_id . '&amount=' . number_format(strval($order[0]['total_additional_charge']), 2) . '' : "";
                    } else if ($payment_method == "flutterwave") {
                        $response['flutterwave_link'] = ($payment_method == "flutterwave") ? base_url() . 'api/v1/flutterwave_webview?user_id=' . $this->user_details['id'] . '&order_id=' . $order_id . '&additional_charges_transaction_id=' . $t_id . '&amount=' . number_format(strval($order[0]['total_additional_charge']), 2) . '' : "";
                    } else if ($payment_method == "xendit") {
                        $response['xendit_link'] = ($payment_method == "xendit") ? $this->xendit_transaction_webview($this->user_details['id'], $order_id, $order[0]['total_additional_charge'], $order[0]['partner_id'], 'additional_charges', $t_id) : "";
                    }
                }

                $response['data'] = $fetch_transaction[0];
            }
            $transaction = fetch_details('transactions', ['order_id' => $this->request->getVar('order_id')]);
            if (!empty($order)) {
                $data['status'] = $status;
                $is_additional_charge = $this->request->getVar('is_additional_charge') == "1";
                $transaction = fetch_details('transactions', [
                    'order_id' => $order[0]['id'],
                    'id' => $transaction_check_for_additional_charge[0]['id'] ?? null,
                    'user_id' => $this->user_details['id']
                ]);
                // log_message('debug', 'Transaction --> ' . var_export($transaction, true));
                if ($is_additional_charge) {
                    if ($this->request->getVar('transaction_id')) {
                        $transaction = fetch_details('transactions', [
                            'order_id' => $order[0]['id'],
                            'id' => $this->request->getVar('transaction_id') ?? null,
                            'user_id' => $this->user_details['id']
                        ]);
                    } else {
                        // Update the transaction that was just created for additional charges
                        $transaction = fetch_details('transactions', [
                            'order_id' => $order[0]['id'],
                            'id' => $t_id,
                            'user_id' => $this->user_details['id']
                        ]);
                        // Update the status of the existing transaction instead of creating a new one
                        if (!empty($transaction)) {
                            update_details(['status' => $status], ['id' => $t_id], 'transactions');
                        }
                    }
                    if ($this->request->getVar('payment_method') == "cod") {
                        update_details(['payment_status_of_additional_charge' => '0', 'payment_method_of_additional_charge' => $this->request->getVar('payment_method')], ['id' => $order_id], 'orders');
                    } else {
                        update_details(['payment_method_of_additional_charge' => $this->request->getVar('payment_method')], ['id' => $order_id], 'orders');
                    }
                    $response['error'] = false;
                    $response['message'] = labels(STATUS_UPDATED, 'Status Updated');
                } else {
                    $update = update_details(['status' => "awaiting"], [
                        'id' => $order_id,
                        'status' => 'awaiting',
                        'user_id' => $this->user_details['id'],
                    ], 'orders');
                    if ($status == "success") {
                        if ($this->request->getPost('is_reorder') === '1') {
                            handleSuccessfulTransaction($transaction, $order, $order_id, $this->user_details['id'], $is_redorder = true);
                        } else {
                            handleSuccessfulTransaction($transaction, $order, $order_id, $this->user_details['id']);
                        }
                    } else {
                        handleFailedTransaction($transaction, $order, $order_id, $this->user_details['id']);
                    }
                    $response['error'] = false;
                    $response['message'] = labels(STATUS_UPDATED, 'Status Updated');
                }
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - add_transaction()');
        }
        return $this->response->setJSON($response);
    }

    public function get_transactions()
    {
        try {
            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 10;
            $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
            $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('soft'))) ? $this->request->getPost('sort') : 'id';
            $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'DESC';
            $user_id = $this->user_details['id'];
            $status = $this->request->getPost('status');
            if (!exists(['id' => $user_id], 'users')) {
                $response = [
                    'error' => true,
                    'message' => labels(INVALID_USER_ID, 'Invalid User Id.'),
                    'data' => [],
                ];
                return $this->response->setJSON($response);
            }
            $where['user_id'] = $user_id;
            if ($status) {
                $where['status'] = $status;
            }
            $res = fetch_details('transactions', $where, ['id', 'user_id', 'order_id', 'type', 'txn_id', 'amount', 'status', 'message', 'transaction_date', 'status'], $limit, $offset, $sort, $order);
            $res_total = fetch_details('transactions', $where, ['id', 'user_id', 'order_id', 'type', 'txn_id', 'amount', 'status', 'message', 'transaction_date', 'status']);

            // Convert transaction_date from UTC (DB) to system timezone so API returns correct local time.
            $settings = get_settings('general_settings', true);
            $timezoneName = $settings['system_timezone'] ?? date_default_timezone_get();
            $systemTz = new \DateTimeZone($timezoneName);
            $utcTz = new \DateTimeZone('UTC');

            // $cash_collection = fetch_details('cash_collection', ['user_id' => $user_id]);
            foreach ($res as &$row) {
                $row['translated_status'] = labels($row['status']);
                $row['translated_message'] = labels($row['message'], $row['message']);
                // Convert transaction_date from UTC to system timezone for correct display (e.g. 3:15 PM local).
                if (!empty($row['transaction_date'])) {
                    try {
                        $utcDate = new \DateTime($row['transaction_date'], $utcTz);
                        $utcDate->setTimezone($systemTz);
                        $row['transaction_date'] = $utcDate->format('Y-m-d H:i:s');
                    } catch (\Exception $e) {
                        // Keep original value if parsing fails; avoid breaking the response.
                    }
                }
            }

            $total = count($res_total);

            if (!empty($res)) {
                $response = [
                    'error' => false,
                    'message' => labels(TRANSACTIONS_RECIEVED_SUCCESSFULLY, 'Transactions recieved successfully.'),
                    'total' => $total,
                    'data' => $res,
                ];
                // return $this->response->setJSON($response);
            } else {
                $response = [
                    'error' => true,
                    'message' => labels(NO_DATA_FOUND, 'No data found'),
                    'data' => [],
                ];
                // return $this->response->setJSON($response);
            }
            // foreach ($cash_collection as &$cc) {
            //     $cc = [
            //         'id' => $cc['id'],
            //         'user_id' => $cc['user_id'],
            //         'order_id' => $cc['order_id'] ?? null,
            //         'type' => 'cash_collection',
            //         'txn_id' => '', // you can fill with unique ref if needed
            //         'amount' => $cc['commison'],
            //         // fix the typo in status field to match “received”
            //         'status' => str_replace('recevied', 'received', $cc['status']),
            //         'message' => $cc['message'],
            //         'transaction_date' => $cc['date'],
            //         'translated_status' => labels($cc['status']),
            //         'translated_message' => labels($cc['status'], $cc['message']),
            //     ];
            // }
            // $merged_data = array_merge($res, $cash_collection);

            // usort($merged_data, function($a, $b) use ($order) {
            //     $a_date = strtotime($a['transaction_date']);
            //     $b_date = strtotime($b['transaction_date']);
            //     return $order === 'DESC' ? $b_date <=> $a_date : $a_date <=> $b_date;
            // });     

            // if (!empty($merged_data)) {
            //     $response = [
            //         'error' => false,
            //         'message' => labels(TRANSACTIONS_RECIEVED_SUCCESSFULLY, 'Transactions received successfully.'),
            //         'total' => count($merged_data),
            //         'data' => $merged_data,
            //     ];
            // } else {
            //     $response = [
            //         'error' => true,
            //         'message' => labels(NO_DATA_FOUND, 'No data found'),
            //         'data' => [],
            //     ];
            // }
            return $this->response->setJSON($response);
        } catch (\Exception $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_transactions()');
            return $this->response->setJSON($response);
        }
    }

    public function add_address()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules([
                'address_id' => 'permit_empty',
                'mobile' => 'permit_empty|numeric',
                'address' => 'permit_empty',
                'city_name' => 'permit_empty',
                'lattitude' => 'permit_empty|numeric',
                'longitude' => 'permit_empty|numeric',
                'area' => 'permit_empty',
                'type' => 'permit_empty',
                'country_code' => 'permit_empty',
                'alternate_mobile' => 'permit_empty|numeric',
                'landmark' => 'permit_empty',
                'pincode' => 'permit_empty|numeric',
                'state' => 'permit_empty',
                'country' => 'permit_empty',
                'is_default' => 'permit_empty',
            ]);

            if (!$validation->withRequest($this->request)->run()) {
                $errors = $validation->getErrors();
                // Convert validation errors array to a single string message
                $errorMessages = [];
                foreach ($errors as $field => $message) {
                    $errorMessages[] = $message;
                }
                $response = [
                    'error' => true,
                    'message' => implode(', ', $errorMessages),
                    'data' => [],
                ];
                return $this->response->setJSON($response);
            }

            // Get only the POST data that was actually sent
            $postData = $this->request->getPost();

            // Initialize data array with user_id
            $data = [
                'user_id' => $this->user_details['id']
            ];

            // Map POST field names to database field names
            $fieldMapping = [
                'type' => 'type',
                'address' => 'address',
                'area' => 'area',
                'mobile' => 'mobile',
                'city_name' => 'city',
                'lattitude' => 'lattitude',
                'longitude' => 'longitude',
                'alternate_mobile' => 'alternate_mobile',
                'pincode' => 'pincode',
                'landmark' => 'landmark',
                'state' => 'state',
                'country' => 'country',
                'is_default' => 'is_default',
            ];

            // Add only the fields that were actually sent in the request
            foreach ($fieldMapping as $postField => $dbField) {
                if (isset($postData[$postField])) {
                    $data[$dbField] = $postData[$postField];
                }
            }

            // Special handling for is_default (set to 0 if not provided)
            if (!isset($data['is_default'])) {
                $data['is_default'] = 0;
            }

            // Update existing address
            if (isset($postData['address_id']) && !empty($postData['address_id'])) {
                if (!exists(['id' => $postData['address_id']], 'addresses')) {
                    return response_helper(labels(ADDRESS_NOT_EXIST, 'address not exist'));
                }

                $address_id = $postData['address_id'];

                if (isset($data['is_default']) && $data['is_default'] == 1) {
                    update_details(['is_default' => '0'], ['user_id' => $this->user_details['id']], 'addresses');
                }

                if (update_details($data, ['id' => $address_id], 'addresses')) {
                    // Get updated address details
                    $updated_address = fetch_details('addresses', ['id' => $address_id])[0];
                    return response_helper(labels(ADDRESS_UPDATED_SUCCESSFULLY, 'address updated successfully'), false, $updated_address);
                }

                return response_helper(labels(ADDRESS_NOT_UPDATED, 'address not updated'), true);
            }

            // Add new address
            if ($address = insert_details($data, 'addresses')) {
                if (isset($data['is_default']) && $data['is_default'] == 1) {
                    update_details(['is_default' => '0'], ['user_id' => $data['user_id'], 'id !=' => $address['id']], 'addresses');
                }

                // Get newly added address details
                $new_address = fetch_details('addresses', ['id' => $address['id']])[0];
                return response_helper(labels(ADDRESS_ADDED_SUCCESSFULLY, 'address added successfully'), false, $new_address);
            }

            return response_helper(labels(ADDRESS_NOT_ADDED, 'address not added'), true);
        } catch (\Exception $th) {
            log_the_responce($this->request->header('Authorization') . ' Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - add_address()');
            return response_helper(labels(SOMETHING_WENT_WRONG, 'Something went wrong'), true);
        }
    }

    public function delete_address()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'address_id' => 'required',
                ]
            );
            if (!$validation->withRequest($this->request)->run()) {
                $errors = $validation->getErrors();
                // Convert validation errors array to a single string message
                $errorMessages = [];
                foreach ($errors as $field => $message) {
                    $errorMessages[] = $message;
                }
                $response = [
                    'error' => true,
                    'message' => implode(', ', $errorMessages),
                    'data' => [],
                ];
                return $this->response->setJSON($response);
            }
            $address_id = $this->request->getPost('address_id');
            $data1 = [];
            if (!exists(['id' => $this->request->getPost('address_id'), 'user_id' => $this->user_details['id']], 'addresses')) {
                return response(labels(ADDRESS_NOT_EXIST, 'address not exist'));
            }
            if (delete_details(['id' => $address_id], 'addresses')) {
                $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 20;
                $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
                $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('soft'))) ? $this->request->getPost('sort') : 'id';
                $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
                $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
                $where = [];
                $where['a.user_id'] = $this->user_details['id'];
                if ($this->request->getPost('address_id')) {
                    $where['a.id'] = $this->request->getPost('address_id');
                }
                if (!empty($address_id)) {
                    $where['a.id'] = $address_id;
                }
                $is_default_counter = fetch_details('addresses', ['user_id' => $this->user_details['id'], 'is_default' => '1']);
                if (empty($is_default_counter)) {
                    $data = fetch_details('addresses', ['user_id' => $this->user_details['id']]);
                    if (!empty($data[0])) {
                        update_details(['is_default' => '1'], ['id' => $data[0]['id']], 'addresses');
                    }
                    $data1 = fetch_details('addresses', ['user_id' => $this->user_details['id']]);
                }
                return response_helper(labels(ADDRESS_DELETED_SUCCESSFULLY, 'Address Deleted successfully'), false, $data1);
            } else {
                return response_helper(labels(ADDRESS_NOT_DELETED, 'Address not deleted'));
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - delete_address()');
            return $this->response->setJSON($response);
        }
    }

    public function get_address($address_id = 0)
    {
        try {
            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 20;
            $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
            $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('soft'))) ? $this->request->getPost('sort') : 'id';
            $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
            $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
            $where = [];
            $where['a.user_id'] = $this->user_details['id'];
            if ($this->request->getPost('address_id')) {
                $where['a.id'] = $this->request->getPost('address_id');
            }
            if (!empty($address_id)) {
                $where['a.id'] = $address_id;
            }
            $address_model = new Addresses_model();
            $address = $address_model->list(true, $search, $limit, $offset, $sort, $order, $where);
            $is_default_counter = array_count_values(array_column($address['data'], 'is_default'));
            if (!isset($is_default_counter['1']) && !empty($address['data'])) {
                update_details(['is_default' => '1'], ['id' => $address['data'][0]['id']], 'addresses');
            }
            if (!empty($address_id)) {
                return remove_null_values($address['data']);
            }
            if (!empty($address['data'])) {
                return response_helper(labels(ADDRESSES_FETCHED_SUCCESSFULLY, 'addresses fetched successfully'), false, remove_null_values($address['data']), 200, ['total' => $address['total']]);
            } else {
                return response_helper(labels(ADDRESS_NOT_FOUND, 'address not found'), false);
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_address()');
            return $this->response->setJSON($response);
        }
    }

    public function validate_promo_code()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'promo_code_id' => 'required',
                    'final_total' => 'required|numeric',
                ]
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
            $promo_code = $this->request->getPost('promo_code_id');
            $final_total = $this->request->getPost('final_total');

            $fetch_promococde = fetch_details('promo_codes', ['id' => $promo_code]);
            $promo_code = validate_promo_code($this->user_details['id'], $fetch_promococde[0]['id'], $final_total);
            if ($promo_code['error'] == false) {
                return response_helper($promo_code['message'], false, remove_null_values($promo_code['data']));
            } else {
                return response_helper($promo_code['message']);
            }
        } catch (\Exception $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            return $this->response->setJSON($response);
        }
    }

    public function get_promo_codes()
    {
        try {
            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 10;
            $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
            $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
            $where = [];
            $partner_id = $this->request->getPost('partner_id');
            $slug = $this->request->getPost('provider_slug');

            if (empty($partner_id) && empty($slug)) {
                return response_helper(labels(PARTNER_ID_OR_PROVIDER_SLUG_IS_REQUIRED, 'Either partner_id or provider_slug is required'));
            }
            if (!empty($partner_id) && $this->request->getPost('partner_id')) {
                $where = ['pc.partner_id' => $partner_id, 'pc.status' => 1, ' start_date <= ' => date('Y-m-d'), '  end_date >= ' => date('Y-m-d')];
            }
            if (!empty($slug) && $this->request->getPost('provider_slug')) {
                $where = ['pd.slug' => $slug, 'pc.status' => 1, ' start_date <= ' => date('Y-m-d'), '  end_date >= ' => date('Y-m-d')];
            }

            // Get current language from request for translations
            $languageCode = get_current_language_from_request();

            $promo_codes_model = new Promo_code_model();
            $promo_codes = $promo_codes_model->list(true, $search, null, null, $limit, $order, $where, $languageCode);

            if (!empty($promo_codes['data'])) {
                // The model now provides translated fields as separate fields
                return response_helper(labels(PROMO_CODES_FETCHED_SUCCESSFULLY, 'promo codes fetched successfully'), false, remove_null_values($promo_codes['data']), 200, ['total' => $promo_codes['total']]);
            } else {
                return response_helper(labels(DATA_NOT_FOUND, 'Data Not Found'));
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_promo_codes()');
            return $this->response->setJSON($response);
        }
    }

    public function get_sliders()
    {
        try {
            $slider = new Slider_model();
            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 10;
            $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
            $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('soft'))) ? $this->request->getPost('sort') : 'id';
            $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
            $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
            $where = [];
            if ($this->request->getPost('id')) {
                $where['id'] = $this->request->getPost('id');
            }
            if ($this->request->getPost('type')) {
                $where['type'] = $this->request->getPost('type');
            }
            if ($this->request->getPost('type_id')) {
                $where['type_id'] = $this->request->getPost('type_id');
            }
            $data = $slider->list(true, $search, $limit, $offset, $sort, $order, $where);
            if (!empty($data['data'])) {
                return response_helper(labels(SLIDERS_FETCHED_SUCCESSFULLY, 'slider fetched successfully'), false, $data['data'], 200, ['total' => $data['total']]);
            } else {
                return response_helper(labels(SLIDERS_NOT_FOUND, 'slider not found'));
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_sliders()');
            return $this->response->setJSON($response);
        }
    }

    /**
     * Get providers/partners with language translation support
     * 
     * This function retrieves provider data and applies translations based on the 
     * Content-Language header. The translation system works as follows:
     * 
     * 1. Reads the Content-Language header from the request
     * 2. Falls back to 'en' if no language is specified
     * 3. Applies translations to translatable fields (company_name, about, long_description)
     * 4. Preserves original values while adding translated versions as additional fields
     * 
     * Translatable fields:
     * - company_name -> translated_company_name
     * - about -> translated_about  
     * - long_description -> translated_long_description
     * 
     * @return \CodeIgniter\HTTP\Response JSON response with translated provider data
     */
    public function get_providers()
    {
        try {
            // Latitude and longitude are now optional
            // If not provided or null (as string), is_Available_at_location will be set to 0
            // If slug or partner_id is passed, data will be returned even if outside max_serviceable_distance

            // Get language code from Content-Language header for translations
            // This allows the API to return translated fields based on the requested language
            $languageCode = get_current_language_from_request();

            $Partners_model = new Partners_model();
            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 0;
            $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
            $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('sort'))) ? $this->request->getPost('sort') : 'pd.id';
            $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
            $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
            $filter = ($this->request->getPost('filter') && !empty($this->request->getPost('filter'))) ? $this->request->getPost('filter') : '';
            $where = $additional_data = [];
            $customer_id = '';
            $city_id = '';
            $token = verify_app_request();
            $settings = get_settings('general_settings', true);
            if (empty($settings)) {
                $response = [
                    'error' => true,
                    'message' => labels(FINISH_THE_GENERAL_SETTINGS_IN_PANEL, 'Finish the general settings in panel'),
                ];
                return $this->response->setJSON($response);
            }

            // Helper function to check if latitude/longitude are valid
            // Returns true if both are provided and not null/empty/"null" string
            $isValidLocation = function ($lat, $lng) {
                return !empty($lat) && $lat !== 'null' && $lat !== null &&
                    !empty($lng) && $lng !== 'null' && $lng !== null;
            };

            // Get latitude and longitude from request
            $latitude = $this->request->getPost('latitude');
            $longitude = $this->request->getPost('longitude');
            $hasValidLocation = $isValidLocation($latitude, $longitude);

            if ($token['error'] == 0) {
                $customer_id = $token['data']['id'];
                $additional_data = [
                    'customer_id' => $customer_id,
                ];
                $settings = get_settings('general_settings', true);
                if (empty($settings)) {
                    $response = [
                        'error' => true,
                        'message' => labels(FINISH_THE_GENERAL_SETTINGS_IN_PANEL, 'Finish the general settings in panel'),
                    ];
                    return $this->response->setJSON($response);
                }
                // Only require max_serviceable_distance if location is provided
                // When slug or partner_id is passed, we'll still return data even without distance check
                if ($hasValidLocation && empty($settings['max_serviceable_distance'])) {
                    $response = [
                        'error' => true,
                        'message' => labels(FIRST_SET_MAX_SERVICEABLE_DISTANCE_IN_PANEL, 'First set Max serviceable distance in panel'),
                    ];
                    return $this->response->setJSON($response);
                }
                // Only add location data if valid
                if ($hasValidLocation) {
                    $additional_data = [
                        'latitude' => $latitude,
                        'longitude' => $longitude,
                        'max_serviceable_distance' => $settings['max_serviceable_distance'],
                    ];
                    if (isset($customer_id)) {
                        // Merge customer_id into $additional_data correctly
                        $additional_data['customer_id'] = $customer_id;
                    }
                }
            }
            $settings = get_settings('general_settings', true);

            // Only add location data if valid and not already set above
            if ($hasValidLocation && empty($additional_data['latitude'])) {
                if (empty($settings)) {
                    $response = [
                        'error' => true,
                        'message' => labels(FINISH_THE_GENERAL_SETTINGS_IN_PANEL, 'Finish the general settings in panel'),
                    ];
                    return $this->response->setJSON($response);
                }
                if (empty($settings['max_serviceable_distance'])) {
                    $response = [
                        'error' => true,
                        'message' => labels(FIRST_SET_MAX_SERVICEABLE_DISTANCE_IN_PANEL, 'First set Max serviceable distance in panel'),
                    ];
                    return $this->response->setJSON($response);
                }
                $additional_data = [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'max_serviceable_distance' => $settings['max_serviceable_distance'],
                ];
                if (isset($customer_id)) {
                    // Merge customer_id into $additional_data correctly
                    $additional_data['customer_id'] = $customer_id;
                }
            }

            // Check if slug or partner_id is passed
            // When these are passed, data should be returned even if outside max_serviceable_distance
            if ($this->request->getPost('partner_id') && !empty($this->request->getPost('partner_id'))) {
                $where['pd.partner_id'] = $this->request->getPost('partner_id');
                $where_condition_for_max_order_limit = '';
                $where['ps.status'] = 'active';
            }
            if ($this->request->getPost('slug') && !empty($this->request->getPost('slug'))) {
                $where['pd.slug'] = $this->request->getPost('slug');
                $where['ps.status'] = 'active';
            }


            $where['ps.status'] = 'active';
            $where['pd.is_approved'] = "1";

            if ($this->request->getPost('category_slug') && !empty($this->request->getPost('category_slug'))) {
                // Fetch category details by slug
                // This handles category lookup by slug instead of ID
                $category_details = fetch_details(
                    table: 'categories',
                    where: ['slug' => $this->request->getPost('category_slug')]
                );

                if (!empty($category_details)) {
                    // Build category ID array including the category and all descendants (n-levels deep)
                    // This ensures we get providers from the main category and all nested subcategories
                    $category_id = getAllDescendantCategoryIds([$category_details[0]['id']]);
                    // Convert category IDs to string format for get_partner_ids function
                    $formatted_ids = array_map('strval', $category_id);

                    // Get partner IDs using the complete category ID array
                    $partner_ids = get_partner_ids('category', 'category_id', $formatted_ids, true);
                    $where['ps.status'] = 'active';
                    if (!empty($partner_ids)) {
                        $partner_ids = array_unique($partner_ids);
                        if ($filter == 'ratings') {
                            $data = $Partners_model->list(true, $search, $limit, $offset, 'pd.ratings', 'desc', $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                        } else if ($filter == 'discount') {
                            $data = $Partners_model->list(true, $search, $limit, $offset, 'maximum_discount_up_to', 'desc', $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                        } else if ($filter == 'popularity') {
                            $data = $Partners_model->list(true, $search, $limit, $offset, 'number_of_orders', 'desc', $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                        } else {
                            $data = $Partners_model->list(true, $search, $limit, $offset, $sort, $order, $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                        }
                    } else {
                        $data = [];
                    }
                } else {
                    return response_helper(labels(CATEGORY_NOT_FOUND, 'Category not found'), true);
                }
            } else if ($this->request->getPost('category_id') && !empty($this->request->getPost('category_id'))) {
                // Build category ID array including the category and all descendants (n-levels deep)
                // This ensures we get providers from the main category and all nested subcategories
                $category_id = getAllDescendantCategoryIds([$this->request->getPost('category_id')]);
                // Convert category IDs to string format for get_partner_ids function
                $formatted_ids = array_map('strval', $category_id);

                // Get partner IDs using the complete category ID array
                $partner_ids = get_partner_ids('category', 'category_id', $formatted_ids, true);
                $where['ps.status'] = 'active';
                $data = (!empty($partner_ids)) ? $Partners_model->list(true, $search, $limit, $offset, $sort, $order, $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode) : [];
                if ((!empty($partner_ids)) && ($filter != '' && $filter == 'ratings')) {
                    $where['ps.status'] = 'active';
                    $data = $Partners_model->list(true, $search, $limit, $offset, ' pd.ratings', 'desc', $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                }
                if ((!empty($partner_ids)) && ($filter != '' && $filter == 'discount')) {
                    $where['ps.status'] = 'active';
                    $data = $Partners_model->list(true, $search, $limit, $offset, ' maximum_discount_up_to', 'desc', $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                }
                if ((!empty($partner_ids)) && ($filter != '' && $filter == 'popularity')) {
                    $where['ps.status'] = 'active';
                    $data = $Partners_model->list(true, $search, $limit, $offset, ' number_of_orders', 'desc', $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                }
                $where_condition_for_max_order_limit = '';
            } else if ($this->request->getPost('service_id') && !empty($this->request->getPost('service_id'))) {
                $where['ps.status'] = 'active';
                $service_id[] = $this->request->getPost('service_id');
                $partner_ids = get_partner_ids('service', 'id', $service_id, true);
                $data = (!empty($partner_ids)) ? $Partners_model->list(true, $search, $limit, $offset, $sort, $order, $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode) :
                    [];
                if ((!empty($partner_ids)) && ($filter != '' && $filter == 'ratings')) {
                    $data = $Partners_model->list(true, $search, $limit, $offset, ' pd.ratings', $order, $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                }
                if ((!empty($partner_ids)) && ($filter != '' && $filter == 'discount')) {
                    $data = $Partners_model->list(true, $search, $limit, $offset, ' maximum_discount_up_to', $order, $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                }
                if ((!empty($partner_ids)) && ($filter != '' && $filter == 'popularity')) {
                    $data = $Partners_model->list(true, $search, $limit, $offset, ' number_of_orders', $order, $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                }
                $where_condition_for_max_order_limit = '';
                $where['ps.status'] = 'active';
            } else if ($this->request->getPost('sub_category_id') && !empty($this->request->getPost('sub_category_id'))) {
                $where['ps.status'] = 'active';
                // Build category ID array including the subcategory and all descendants (n-levels deep)
                // This ensures consistent behavior with category_slug and category_id parameters
                $sub_category_id = getAllDescendantCategoryIds([$this->request->getPost('sub_category_id')]);
                // Convert category IDs to string format for get_partner_ids function
                $formatted_ids = array_map('strval', $sub_category_id);

                // Get partner IDs using the complete category ID array
                $partner_ids = get_partner_ids('category', 'category_id', $formatted_ids, true);
                $data = (!empty($partner_ids)) ? $Partners_model->list(true, $search, $limit, $offset, $sort, $order, $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode) : [];
                if ((!empty($partner_ids)) && ($filter != '' && $filter == 'ratings')) {
                    $data = $Partners_model->list(true, $search, $limit, $offset, 'pd.ratings', $order, $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                }
                if ((!empty($partner_ids)) && ($filter != '' && $filter == 'discount')) {
                    $data = $Partners_model->list(true, $search, $limit, $offset, 'maximum_discount_up_to', $order, $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                }
                if ((!empty($partner_ids)) && ($filter != '' && $filter == 'popularity')) {
                    $data = $Partners_model->list(true, $search, $limit, $offset, 'number_of_orders', $order, $where, 'pd.partner_id', $partner_ids, $additional_data, 'yes', $languageCode);
                }
                $where_condition_for_max_order_limit = '';
                $where['ps.status'] = 'active';
            } elseif ($filter != '' && $filter == 'popularity') {
                $where['ps.status'] = 'active';
                $data = $Partners_model->list(true, $search, $limit, $offset, 'number_of_orders', 'desc', $where, 'partner_id', [], $additional_data, 'yes', $languageCode);
            } elseif ($filter != '' && $filter == 'ratings') {
                $where['ps.status'] = 'active';
                $data = $Partners_model->list(true, $search, $limit, $offset, ' pd.ratings', 'desc', $where, 'pd.partner_id', [], $additional_data, 'yes', $languageCode);
            } elseif ($filter != '' && $filter == 'discount') {
                $data = $Partners_model->list(true, $search, $limit, $offset, 'maximum_discount_up_to', 'desc', $where, 'pd.partner_id', [], $additional_data, 'yes', $languageCode);
            } else {
                // Only add location data if valid
                // If location is invalid, additional_data will remain empty or only contain customer_id
                if ($hasValidLocation) {
                    $additional_data = [
                        'latitude' => $latitude,
                        'longitude' => $longitude,
                        'max_serviceable_distance' => $settings['max_serviceable_distance'],
                    ];
                }
                $where_condition_for_max_order_limit = '';
                $where['ps.status'] = 'active';
                if (isset($customer_id)) {
                    $additional_data['customer_id'] = $customer_id;
                }
                $data = $Partners_model->list(true, $search, $limit, $offset, $sort, $order, $where, 'pd.id', [], $additional_data, 'yes', $languageCode);
            }
            $where['ps.status'] = 'active';

            if (!empty($data['data'])) {
                foreach ($data['data'] as &$item) {
                    foreach (['national_id', 'passport', 'tax_name', 'tax_number', 'bank_name', 'account_number', 'account_name', 'bank_code', 'swift_code', 'type', 'admin_commission'] as $key) {
                        unset($item[$key]);
                    }

                    // Set is_Available_at_location to "0" (as string) if latitude/longitude were not provided or were null
                    // This ensures that when location data is missing, the field is explicitly set to "0" as a string
                    if (!$hasValidLocation) {
                        $item['is_Available_at_location'] = "0";
                    } else {
                        // Ensure is_Available_at_location is always a string ("0" or "1")
                        $item['is_Available_at_location'] = (string)$item['is_Available_at_location'];
                    }

                    // Translated fields are now handled by the Partners_model
                    // The model preserves original fields and adds translated fields as separate fields
                }
                unset($item);
                if ($this->request->getPost('get_promocode') && $this->request->getPost('get_promocode') == "1") {
                    if (!isset($data['data']) || !is_array($data['data'])) {
                        log_message('error', 'Data array is missing or not an array');
                        return labels(DATA_ARRAY_MISSING_OR_NOT_AN_ARRAY, 'Data array is missing or not an array');
                    }
                    foreach ($data['data'] as $key => $provider) {
                        $partner_id = $provider['partner_id'];
                        $where_for_pc = [
                            'pc.partner_id' => $partner_id,
                            'pc.status' => 1,
                            'pc.start_date <=' => date('Y-m-d'),
                            'pc.end_date >=' => date('Y-m-d')
                        ];
                        $promo_codes_model = new Promo_code_model();
                        $promo_codes = $promo_codes_model->list(true, $search, null, null, '', 'DESC', $where_for_pc);
                        if (is_object($data['data'][$key])) {
                            $data['data'][$key] = (array)$data['data'][$key];
                        }
                        $data['data'][$key]['promocode'] = $promo_codes['data'];
                    }
                }
                $response = response_helper(labels(PARTNERS_FETCHED_SUCCESSFULLY, 'partners fetched successfully'), false, remove_null_values($data['data']), 200, ['total' => $data['total']]);
            } else {
                if ($this->request->getPost('get_promocode') && $this->request->getPost('get_promocode') == "1") {
                    if (!isset($data['data']) || !is_array($data['data'])) {
                        log_message('error', 'Data array is missing or not an array');
                        return labels(DATA_ARRAY_MISSING_OR_NOT_AN_ARRAY, 'Data array is missing or not an array');
                    }
                    foreach ($data['data'] as $key => $provider) {
                        $partner_id = $provider['partner_id'];
                        $where_for_pc = [
                            'pc.partner_id' => $partner_id,
                            'pc.status' => 1,
                            'pc.start_date <=' => date('Y-m-d'),
                            'pc.end_date >=' => date('Y-m-d')
                        ];
                        $promo_codes_model = new Promo_code_model();
                        $promo_codes = $promo_codes_model->list(true, $search, null, null, '', 'DESC', $where_for_pc);
                        if (is_object($data['data'][$key])) {
                            $data['data'][$key] = (array)$data['data'][$key];
                        }
                        $data['data'][$key]['promocode'] = $promo_codes;
                    }
                }
                $response = response_helper(labels(PARTNERS_FETCHED_SUCCESSFULLY, 'partners fetched successfully'), false, remove_null_values(isset($data['data']) ? $data['data'] : array()), 200, ['total' => isset($data['total']) ? $data['total'] : 0]);
            }
            return $response;
        } catch (\Exception $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_providers()');
            return $this->response->setJSON($response);
        }
    }

    public function get_services()
    {
        try {
            $Service_model = new Service_model();
            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 10;
            $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
            $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('soft'))) ? $this->request->getPost('sort') : 'id';
            $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
            $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
            $where = $additional_data = [];
            $where = [];
            $where['s.status'] = 1;
            $where['s.approved_by_admin'] = 1;
            $at_store = 0;
            $at_doorstep = 0;

            // Populate additional_data with location information if provided
            // This is needed to calculate is_Available_at_location in Service_model
            // Follows the same pattern as other APIs in V1.php
            // If latitude/longitude are not provided or null (as string), is_Available_at_location will be "0"
            $settings = get_settings('general_settings', true);

            // Helper function to check if latitude/longitude are valid
            // Returns true if both are provided and not null/empty/"null" string
            $isValidLocation = function ($lat, $lng) {
                return !empty($lat) && $lat !== 'null' && $lat !== null &&
                    !empty($lng) && $lng !== 'null' && $lng !== null;
            };

            // Get latitude and longitude from request
            $latitude = $this->request->getPost('latitude');
            $longitude = $this->request->getPost('longitude');
            $hasValidLocation = $isValidLocation($latitude, $longitude);

            // Only add location data if valid
            // If invalid, Service_model will set is_Available_at_location to "0" as string
            if ($hasValidLocation) {
                $additional_data = [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'max_serviceable_distance' => !empty($settings['max_serviceable_distance']) ? $settings['max_serviceable_distance'] : 0,
                ];
            }

            $provider_slug = $this->request->getPost('provider_slug');
            $service_slug = $this->request->getPost('slug');

            if (!empty($provider_slug) && !empty($service_slug)) {
                $provider_details = fetch_details('partner_details', ['slug' => $provider_slug]);
                if (!empty($provider_details)) {
                    $where['s.user_id'] = $provider_details[0]['partner_id'];
                    $where['s.slug'] = $service_slug;
                    $at_store = $provider_details[0]['at_store'] ?? 0;
                    $at_doorstep = $provider_details[0]['at_doorstep'] ?? 0;
                }
            }

            if (!empty($provider_slug)) {
                $where['pd.slug'] = $provider_slug;
                $provider_details = fetch_details('partner_details', ['slug' => $provider_slug]);
                if (!empty($provider_details)) {
                    $at_store = $provider_details[0]['at_store'] ?? 0;
                    $at_doorstep = $provider_details[0]['at_doorstep'] ?? 0;

                    $where['s.user_id'] = $provider_details[0]['partner_id'];
                }
            } else if (!empty($service_slug)) {
                $where['s.slug'] = $service_slug;

                $service_details = fetch_details('services', ['slug' => $service_slug]);
                if (!empty($service_details)) {
                    $provider_details = fetch_details('partner_details', ['partner_id' => $service_details[0]['user_id']]);
                    if (!empty($provider_details)) {
                        $at_store = $provider_details[0]['at_store'] ?? 0;
                        $at_doorstep = $provider_details[0]['at_doorstep'] ?? 0;
                    }
                }
            }

            if ($this->request->getPost('partner_id') && !empty($this->request->getPost('partner_id'))) {
                $partner_details = fetch_details('partner_details', ['partner_id' => $this->request->getPost('partner_id')]);
                if (isset($partner_details[0]['at_store']) && $partner_details[0]['at_store'] == 1) {
                    $at_store = 1;
                }
                if (isset($partner_details[0]['at_doorstep']) && $partner_details[0]['at_doorstep'] == 1) {
                    $at_doorstep = 1;
                }
                $where['s.user_id'] = $this->request->getPost('partner_id');
            }
            if ($this->request->getPost('category_id') && !empty($this->request->getPost('category_id'))) {
                $where['s.category_id'] = $this->request->getPost('category_id');
            }
            if ($this->request->getPost('id') && !empty($this->request->getPost('id'))) {
                $where['s.id'] = $this->request->getPost('id');
            }

            if (isset($this->user_details['id']) && $this->user_details['id']) {
            }

            $data = $Service_model->list(true, $search, $limit, $offset, $sort, $order, $where, $additional_data, '', '', '', $at_store, $at_doorstep);

            if (isset($data['error'])) {
                return response_helper($data['message']);
            }
            if (!empty($data['data'])) {
                // Apply translations to services data
                $data['data'] = apply_translations_to_services_for_api($data['data']);

                // Ensure is_Available_at_location is always a string ("0" or "1")
                // This ensures consistency even if the model returns it as an integer
                foreach ($data['data'] as &$item) {
                    if (isset($item['is_Available_at_location'])) {
                        $item['is_Available_at_location'] = (string)$item['is_Available_at_location'];
                    } else {
                        // Set to "0" if not set (shouldn't happen, but safety check)
                        $item['is_Available_at_location'] = "0";
                    }
                }
                unset($item);

                return response_helper(labels(SERVICES_FETCHED_SUCCESSFULLY, 'services fetched successfully'), false, $data['data'], 200, ['total' => $data['total']]);
            } else {
                return response_helper(labels(SERVICES_NOT_FOUND, 'services not found'));
            }
        } catch (\Exception $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_services()');
            return $this->response->setJSON($response);
        }
    }

    public function manage_cart()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'service_id' => [
                        'rules' => 'required|numeric',
                        'errors' => [
                            'required' => labels(SERVICE_ID_IS_REQUIRED, 'Service ID is required'),
                            'numeric'  => labels(SERVICE_ID_MUST_BE_A_NUMBER, 'Service ID must be a number'),
                        ],
                    ],
                    'qty' => [
                        'rules' => 'required|numeric|greater_than[0]',
                        'errors' => [
                            'required'      => labels(QUANTITY_IS_REQUIRED, 'Quantity is required'),
                            'numeric'       => labels(QUANTITY_MUST_BE_A_NUMBER, 'Quantity must be a number'),
                            'greater_than'  => labels(QUANTITY_MUST_BE_GREATER_THAN_0, 'Quantity must be greater than 0'),
                        ],
                    ],
                    'is_saved_for_later' => [
                        'rules' => 'permit_empty|numeric',
                        'errors' => [
                            'numeric' => labels(SAVED_FOR_LATER_MUST_BE_A_NUMBER, 'Saved for later must be a number'),
                        ],
                    ],
                ]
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
            $service = fetch_details('services', ['id' => $this->request->getPost('service_id')], ['max_quantity_allowed']);
            if (empty($service)) {
                return response_helper(labels(SERVICE_NOT_FOUND, 'service not found'));
            }
            if ($service[0]['max_quantity_allowed'] < $this->request->getPost('qty')) {
                return response_helper(labels(MAX_QUANTITY_ALLOWED, 'max quanity allowed ' . $service[0]['max_quantity_allowed']));
            }
            $current_service_id = $this->request->getPost('service_id');
            $get_service_id = fetch_details('services', ['id' => $current_service_id]);
            $has_booked_before = fetch_details('cart', ['user_id' => $this->user_details['id']], ['id', 'service_id']);
            $cart_data = fetch_details('cart', ['service_id' => $this->request->getPost('service_id'), 'user_id' => $this->user_details['id']], ['id', 'is_saved_for_later']);
            if (exists(['service_id' => $this->request->getPost('service_id'), 'user_id' => $this->user_details['id']], 'cart')) {
                if (update_details(
                    [
                        'qty' => $this->request->getPost('qty'),
                        'is_saved_for_later' => ($this->request->getPost('is_saved_for_later') == '') ? $cart_data[0]['is_saved_for_later']
                            : $this->request->getPost('is_saved_for_later'),
                    ],
                    ['service_id' => $this->request->getPost('service_id'), 'user_id' => $this->user_details['id']],
                    'cart'
                )) {
                    $error = false;
                    $message = labels(CART_UPDATED_SUCCESSFULLY, 'cart updated successfully');
                    $user_id = $this->user_details['id'];
                    $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 0;
                    $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
                    $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('soft'))) ? $this->request->getPost('sort') : 'id';
                    $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
                    $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
                    $where = [];
                    $cart_data = fetch_details('cart', ['user_id' => $user_id]);
                    if (empty($cart_data)) {
                        return response_helper(labels(SERVICE_NOT_FOUND, 'service not found'));
                    } else {
                        $cartData = get_cart_formatted_data($this->user_details['id'], $search, $limit, $offset, $sort, $order, $where, $message, $error);
                        return $cartData;
                    }
                } else {
                    $error = true;
                    $message = labels(CART_NOT_UPDATED, 'cart not updated');
                    return response_helper($message, $error);
                }
            } else {
                if (sizeof($has_booked_before) > 0) {
                    $current_partner_id = $get_service_id[0]['user_id'];
                    $pervious_service_id = $has_booked_before[0]['service_id'];
                    $pervious_user_id = fetch_details('services', ['id' => $pervious_service_id], ['user_id']);
                    if (empty($pervious_user_id)) {
                        $pervious_user_id = 0;
                    } else {
                        $pervious_user_id = fetch_details('services', ['id' => $pervious_service_id], ['user_id'])[0]['user_id'];
                    }
                    if ($current_partner_id == $pervious_user_id) {
                        if (insert_details(['service_id' => $this->request->getPost('service_id'), 'qty' => $this->request->getPost('qty'), 'is_saved_for_later' => ($this->request->getPost('is_saved_for_later' != '')) ? $this->request->getPost('is_saved_for_later') : 0, 'user_id' => $this->user_details['id']], 'cart')) {
                            $error = false;
                            $message = labels(CART_ADDED_SUCCESSFULLY, 'cart added successfully');
                            $user_id = $this->user_details['id'];
                            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 0;
                            $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
                            $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('soft'))) ? $this->request->getPost('sort') : 'id';
                            $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
                            $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
                            $where = [];
                            $cart_data = fetch_details('cart', ['user_id' => $user_id]);
                            if (empty($cart_data)) {
                                return response_helper(labels(SERVICE_NOT_FOUND, 'service not found'));
                            } else {
                                $cartData = get_cart_formatted_data($this->user_details['id'], $search, $limit, $offset, $sort, $order, $where, $message, $error);
                                return $cartData;
                            }
                        } else {
                            $error = true;
                            $message = labels(CART_NOT_ADDED, 'cart not added');
                            return response_helper($message, $error);
                        }
                    } else {
                        $user_id = $this->user_details['id'];
                        delete_details(['user_id' => $user_id], 'cart');
                        insert_details(['service_id' => $this->request->getPost('service_id'), 'qty' => $this->request->getPost('qty'), 'is_saved_for_later' => ($this->request->getPost('is_saved_for_later' != '')) ? $this->request->getPost('is_saved_for_later') : 0, 'user_id' => $this->user_details['id']], 'cart');
                        $error = false;
                        $message = labels(CART_ADDED_SUCCESSFULLY, 'cart added successfully');
                        $cartData = get_cart_formatted_data($this->user_details['id'], '', 10, 0, '', '', '', $message, $error);
                        return $cartData;
                    }
                } else {
                    if (insert_details(
                        [
                            'service_id' => $this->request->getPost('service_id'),
                            'qty' => $this->request->getPost('qty'),
                            'is_saved_for_later' => ($this->request->getPost('is_saved_for_later') != '') ? $this->request->getPost('is_saved_for_later') : '0',
                            'user_id' => $this->user_details['id'],
                        ],
                        'cart'
                    )) {
                        $error = false;
                        $message = labels(CART_ADDED_SUCCESSFULLY, 'cart added successfully');
                        $user_id = $this->user_details['id'];
                        $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 10;
                        $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
                        $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('soft'))) ? $this->request->getPost('sort') : 'id';
                        $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
                        $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
                        $where = [];
                        $cart_data = fetch_details('cart', ['user_id' => $user_id]);
                        if (empty($cart_data)) {
                            return response_helper(labels(SERVICE_NOT_FOUND, 'service not found'));
                        } else {
                            $cartData = get_cart_formatted_data($this->user_details['id'], $search, $limit, $offset, $sort, $order, $where, $message, $error);
                            return $cartData;
                        }
                    } else {
                        $error = true;
                        $message = labels(CART_NOT_ADDED, 'cart not added');
                        return response_helper($message, $error);
                    }
                }
            }
        } catch (\Exception $th) {
            // throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - manage_cart()');
            return $this->response->setJSON($response);
        }
    }

    public function remove_from_cart()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'cart_id' => [
                        'rules'  => 'permit_empty',
                        'errors' => [
                            // no actual "failing" rule here, so nothing needed
                        ],
                    ],
                    'service_id' => [
                        'rules'  => 'permit_empty|numeric',
                        'errors' => [
                            'numeric' => labels(SERVICE_ID_MUST_BE_A_NUMBER, 'Service ID must be a number'),
                        ],
                    ],
                ]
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
            $db = \Config\Database::connect();
            if (!empty($this->request->getPost('provider_id')) && empty($this->request->getPost('service_id'))) {
                $user_id = $this->user_details['id'];
                $providerid = $this->request->getPost('provider_id');
                $cart = fetch_details('cart', ['user_id' => $user_id]);
                $is_provider = true;
                $error = false;
                $message = '';
                foreach ($cart as $row) {
                    $check_service_provider = fetch_details('services', ['id' => $row['service_id']], ['user_id']);
                    if ($check_service_provider[0]['user_id'] != $providerid) {
                        $is_provider = false;
                        $db = \Config\Database::connect();
                        $builder = $db->table('cart');
                        $builder->delete(['id' => $row['id']]);
                    }
                }
                // If all services are from the specified provider, delete the entire cart
                if ($is_provider) {
                    $db = \Config\Database::connect();
                    $builder = $db->table('cart');
                    $builder->delete(['user_id' => $user_id]); // Assuming 'user_id' is the field for identifying the user's cart
                    $message = labels(CART_DELETED_SUCCESSFULLY, 'Cart deleted successfully!');
                } else {
                    $error = true;
                    $message = labels(SOME_ITEMS_WERE_NOT_FROM_THE_SPECIFIED_PROVIDER_AND_HAVE_BEEN_REMOVED_FROM_THE_CART, 'Some items were not from the specified provider and have been removed from the cart!');
                }
                return response_helper($message, $error);
            } else {
                if (!exists(['service_id' => $this->request->getPost('service_id'), 'user_id' => $this->user_details['id']], 'cart')) {
                    return response_helper(labels(SERVICE_NOT_EXIST_IN_CART, 'service not exist in cart'));
                }
                if (delete_details(['service_id' => $this->request->getPost('service_id')], 'cart')) {
                    $error = false;
                    $message = labels(SERVICE_REMOVED_FROM_CART, 'service removed from cart');
                    $user_id = $this->user_details['id'];
                    $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 0;
                    $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
                    $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('soft'))) ? $this->request->getPost('sort') : 'id';
                    $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
                    $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
                    $where = [];
                    $cart_data = fetch_details('cart', ['user_id' => $user_id]);
                    if (empty($cart_data)) {
                        return response_helper($message, $error);
                    } else {
                        $cartData = get_cart_formatted_data($this->user_details['id'], $search, $limit, $offset, $sort, $order, $where, $message, $error);
                        return $cartData;
                    }
                } else {
                    $error = true;
                    $message = labels(SERVICE_NOT_REMOVED_FROM_CART, 'service not removed from cart');
                    return response_helper($message, $error);
                }
            }
        } catch (\Exception $th) {
            // throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - remove_from_cart()');
            return $this->response->setJSON($response);
        }
    }

    public function get_cart()
    {
        try {
            $user_id = $this->user_details['id'];
            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 0;
            $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
            $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('soft'))) ? $this->request->getPost('sort') : 'id';
            $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
            $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
            $where = [];
            $cart_data = fetch_details('cart', ['user_id' => $user_id]);

            $reorder_details = fetch_cart(true, $this->user_details['id'], $search, $limit, $offset, $sort, $order, $where, null, 'yes', $this->request->getPost('order_id'));
            if (empty($cart_data) && empty($reorder_details)) {
                return response_helper(labels(SERVICE_NOT_FOUND, 'service not found'), false);
            } else {
                $cart_details = fetch_cart(true, $this->user_details['id'], $search, $limit, $offset, $sort, $order, $where, []);

                if (!empty($cart_details)) {

                    foreach ($cart_details['data'] as $key => $row) {
                        $check_service_status = fetch_details('services', ['id' => $row['service_id'], 'approved_by_admin' => 1], ['status']);
                        if ($check_service_status[0]['status'] == 0) {
                            unset($cart_details['data'][$key]);
                        }
                    }
                    $check_provider_status = fetch_details('partner_details', ['partner_id' => $cart_details['provider_id']], ['is_approved']);
                    if ($check_provider_status[0]['is_approved'] == 0) {
                        return response_helper(labels(SERVICE_NOT_FOUND, 'service not found'), false);
                    }
                    $is_already_subscribe = fetch_details('partner_subscriptions', ['partner_id' => $cart_details['provider_id']]);
                    if (isset($is_already_subscribe[0]['status']) && $is_already_subscribe[0]['status'] != "active") {
                        return response_helper(labels(SERVICE_NOT_FOUND, 'service not found'), false);
                    }
                    if (!empty($this->request->getPost('order_id'))) {
                        $reorder_details = fetch_cart(true, $this->user_details['id'], $search, $limit, $offset, $sort, $order, $where, null, 'yes', $this->request->getPost('order_id'));

                        if ($check_provider_status[0]['is_approved'] == 0) {
                            return response_helper(labels(SERVICE_NOT_FOUND, 'service not found'), false);
                        }
                        if (empty($reorder_details)) {
                            $response['error'] = false;
                            $response['message'] = labels(ORDER_NOT_FOUND, 'order not found');
                            return $this->response->setJSON($response);
                        }
                    }
                }

                $data = array();

                // Get company name with proper fallback logic
                // company_name should contain default language data
                // translated_company_name should contain requested language data (from header)
                $baseCompanyName = (!empty($cart_details) && isset($cart_details)) ? ($cart_details['company_name'] ?? '') : '';
                $providerId = (!empty($cart_details) && isset($cart_details)) ? $cart_details['provider_id'] : '';

                // Extract first provider ID if multiple (comma-separated)
                $firstProviderId = !empty($providerId) ? (int)explode(',', $providerId)[0] : 0;

                // Get company name with default language fallback
                $companyName = '';
                if (!empty($firstProviderId) && !empty($baseCompanyName)) {
                    $companyName = get_company_name_with_default_language_fallback($firstProviderId, $baseCompanyName);
                } else {
                    $companyName = $baseCompanyName;
                }

                // Get translated company name with requested language fallback
                $translatedCompanyName = '';
                if (!empty($firstProviderId) && !empty($baseCompanyName)) {
                    $translatedCompanyName = get_translated_company_name_with_fallback($firstProviderId, $baseCompanyName);
                } else {
                    $translatedCompanyName = $baseCompanyName;
                }

                $data['cart_data'] = [
                    "data" => (!empty($cart_details) && isset($cart_details)) ? remove_null_values($cart_details['data']) : "",
                    "provider_id" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['provider_id'] : "",
                    "provider_names" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['provider_names'] : "",
                    "translated_provider_names" => (!empty($cart_details) && isset($cart_details)) ? get_translated_partner_field($cart_details['provider_id'], 'username', $cart_details['provider_names']) : "",
                    "service_ids" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['service_ids'] : "",
                    "qtys" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['qtys'] : "",
                    "visiting_charges" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['visiting_charges'] : "",
                    "advance_booking_days" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['advance_booking_days'] : "",
                    "company_name" => $companyName,
                    "translated_company_name" => $translatedCompanyName,
                    "total_duration" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['total_duration'] : "",
                    "is_pay_later_allowed" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['is_pay_later_allowed'] : "",
                    "total_quantity" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['total_quantity'] : "",
                    "sub_total" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['sub_total'] : "",
                    "tax_value" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['tax_value'] : "",
                    "overall_amount" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['overall_amount'] : "",
                    "total" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['total'] : "",
                    "at_store" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['at_store'] : "0",
                    "at_doorstep" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['at_doorstep'] : "0",
                    "is_online_payment_allowed" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['is_online_payment_allowed'] : "0",
                    "sub_total_without_tax" => (!empty($cart_details) && isset($cart_details)) ? $cart_details['sub_total_without_tax'] : "",
                ];
                if ($this->request->getPost('order_id')) {
                    // Get company name with proper fallback logic for reorder data
                    $reorderBaseCompanyName = (!empty($reorder_details) && isset($reorder_details)) ? ($reorder_details['company_name'] ?? '') : '';
                    $reorderProviderId = (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['provider_id'] : '';

                    // Extract first provider ID if multiple (comma-separated)
                    $reorderFirstProviderId = !empty($reorderProviderId) ? (int)explode(',', $reorderProviderId)[0] : 0;

                    // Get company name with default language fallback
                    $reorderCompanyName = '';
                    if (!empty($reorderFirstProviderId) && !empty($reorderBaseCompanyName)) {
                        $reorderCompanyName = get_company_name_with_default_language_fallback($reorderFirstProviderId, $reorderBaseCompanyName);
                    } else {
                        $reorderCompanyName = $reorderBaseCompanyName;
                    }

                    // Get translated company name with requested language fallback
                    $reorderTranslatedCompanyName = '';
                    if (!empty($reorderFirstProviderId) && !empty($reorderBaseCompanyName)) {
                        $reorderTranslatedCompanyName = get_translated_company_name_with_fallback($reorderFirstProviderId, $reorderBaseCompanyName);
                    } else {
                        $reorderTranslatedCompanyName = $reorderBaseCompanyName;
                    }

                    // print_r($reorder_details);
                    // die;
                    $data['reorder_data'] = [
                        "data" => (!empty($reorder_details) && isset($reorder_details)) ? remove_null_values($reorder_details['data']) : "",
                        "provider_id" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['provider_id'] : "",
                        "provider_names" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['provider_names'] : "",
                        "translated_provider_names" => (!empty($reorder_details) && isset($reorder_details)) ? get_translated_partner_field($reorder_details['provider_id'], 'username', $reorder_details['provider_names']) : "",
                        "service_ids" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['service_ids'] : "",
                        "qtys" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['qtys'] : "",
                        "visiting_charges" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['visiting_charges'] : "",
                        "advance_booking_days" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['advance_booking_days'] : "",
                        "company_name" => $reorderCompanyName,
                        "translated_company_name" => $reorderTranslatedCompanyName,
                        "total_duration" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['total_duration'] : "",
                        "is_pay_later_allowed" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['is_pay_later_allowed'] : "",
                        "total_quantity" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['total_quantity'] : "",
                        "sub_total" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['sub_total'] : "",
                        "tax_value" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['tax_value'] : "",
                        "overall_amount" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['overall_amount'] : "",
                        "total" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['total'] : "",
                        "at_store" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['at_store'] : "0",
                        "at_doorstep" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['at_doorstep'] : "0",
                        "is_online_payment_allowed" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['is_online_payment_allowed'] : "0",
                        "sub_total_without_tax" => (!empty($reorder_details) && isset($reorder_details)) ? $reorder_details['sub_total_without_tax'] : "",
                    ];
                } else {
                    $data['reorder_data'] = (object)[];
                }
                return response_helper(
                    labels(CART_FETCHED_SUCCESSFULLY, 'cart fetched successfully'),
                    false,
                    $data,
                    200,
                );
            }
        } catch (\Exception $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_cart()');
            return $this->response->setJSON($response);
        }
    }

    public function local_test_payment()
    {
        if (ENVIRONMENT !== 'development' || !env('LOCAL_DEVELOPMENT', false) || !in_array($this->request->getIPAddress(), ['127.0.0.1', '::1'])) {
            return $this->response->setStatusCode(404)->setJSON(['error'=>true,'message'=>'Not found']);
        }
        $id=(int)$this->request->getPost('order_id');
        $outcome=$this->request->getPost('outcome');
        if (!$id || !in_array($outcome,['success','failed','cancelled'],true)) return $this->response->setStatusCode(400)->setJSON(['error'=>true,'message'=>'Invalid test payment']);
        $db=\Config\Database::connect();
        $db->transBegin();
        $order=$db->query('SELECT * FROM orders WHERE id=? AND user_id=? FOR UPDATE',[$id,$this->user_details['id']])->getRowArray();
        if (!$order) { $db->transRollback(); return $this->response->setStatusCode(404)->setJSON(['error'=>true,'message'=>'Booking not found']); }
        $ref='LOCAL-TEST-'.$id;
        $existing=$db->table('transactions')->where('txn_id',$ref)->get()->getRowArray();
        if ($existing) { $db->transRollback(); return $this->response->setJSON(['error'=>$existing['status']!==$outcome,'message'=>'Test payment already processed','outcome'=>$existing['status'],'test_mode'=>true]); }
        if ($order['payment_method']!=='cod' || (string)$order['payment_status']==='1' || $order['status']==='completed') { $db->transRollback(); return $this->response->setStatusCode(409)->setJSON(['error'=>true,'message'=>'Booking is not eligible for test payment']); }
        $paid=$outcome==='success';
        $db->table('orders')->where('id',$id)->update(['payment_method'=>'local_test','payment_status'=>$paid?'1':'2','status'=>$paid?'awaiting':'cancelled']);
        if(!$paid)$db->table('order_services')->where('order_id',$id)->update(['status'=>'cancelled']);
        $db->table('transactions')->insert(['transaction_type'=>'transaction','user_id'=>$order['user_id'],'partner_id'=>$order['partner_id'],'order_id'=>(string)$id,'type'=>'local_test','txn_id'=>$ref,'amount'=>$order['final_total'],'status'=>$outcome,'currency_code'=>'EGP','message'=>'LOCAL SIMULATION - no money charged','reference'=>$ref]);
        if(!$db->transStatus()){$db->transRollback();return $this->response->setStatusCode(500)->setJSON(['error'=>true,'message'=>'Test payment could not be recorded']);}
        $db->transCommit();
        return $this->response->setJSON(['error'=>false,'outcome'=>$outcome,'test_mode'=>true,'transaction_id'=>$ref,'message'=>'Local test payment recorded. No real charge.']);
    }

    public function place_order()
    {
        try {
            $validation = \Config\Services::validation();
            $rules = [
                'promo_code_id' => 'permit_empty',
                'payment_method' => 'required',
                'status' => 'required',
                'date_of_service' => 'required|valid_date[Y-m-d]',
                'starting_time' => 'required',
            ];
            $at_store = $this->request->getVar('at_store');
            if ($at_store == 1) {
                $rules['address_id'] = 'permit_empty|numeric';
            } else {
                $rules['address_id'] = 'required|numeric';
            }
            $validation->setRules($rules);
            if (!$validation->withRequest($this->request)->run()) {
                $errors = $validation->getErrors();
                $response = [
                    'error' => true,
                    'message' => $errors,
                    'data' => ['type' => 'neworder'],
                ];
                return $this->response->setJSON($response);
            }
            if (empty($this->request->getVar('order_id')) || empty($this->request->getVar('custom_job_request_id'))) {
                $cart_data = fetch_cart(true, $this->user_details['id']);
                if (!empty($cart_data)) {
                    $disabled_services = [];
                    $services_to_remove = [];
                    foreach ($cart_data['data'] as $item) {
                        $service_status = fetch_details('services', ['id' => $item['service_id']], ['status', 'title']);
                        if (!empty($service_status) && $service_status[0]['status'] == 0) {
                            $disabled_services[] = $service_status[0]['title'];
                            $services_to_remove[] = $item['service_id'];
                        }
                    }

                    if (!empty($disabled_services)) {
                        // Remove disabled services from cart
                        foreach ($services_to_remove as $service_id) {
                            delete_details(['service_id' => $service_id, 'user_id' => $this->user_details['id']], 'cart');
                        }

                        // Fetch updated cart data
                        $cart_data = fetch_cart(true, $this->user_details['id']);

                        // Return error if all services were disabled
                        if (empty($cart_data)) {
                            return response_helper(labels(THE_FOLLOWING_SERVICES_ARE_NOT_AVAILABLE_AND_HAVE_BEEN_REMOVED_FROM_CART, 'The following services are not available and have been removed from cart: ' . implode(', ', $disabled_services)), true);
                        }

                        // Return warning that some services were removed
                        return response_helper(labels(THE_FOLLOWING_SERVICES_WERE_REMOVED_FROM_CART_AS_THEY_ARE_NO_LONGER_AVAILABLE, 'The following services were removed from cart as they are no longer available: ' . implode(', ', $disabled_services)), true);
                    }
                }
            }
            if (empty($this->request->getVar('order_id'))  && empty($this->request->getVar('custom_job_request_id'))) {
                if (empty($cart_data)) {
                    return response_helper(labels(PLEASE_ADD_SOME_SERVICE_IN_CART, 'Please add some service in cart'), true);
                }
            }
            if (!empty($this->request->getVar('custom_job_request_id'))) {
                $db = \Config\Database::connect();
                $custom_job_data = $db->table('partner_bids pb')
                    ->select('pb.*, cj.*, cj.id as custom_job_id,pd.visiting_charges, u.username, u.image, c.id as category_id, c.name as category_name, c.image as category_image')
                    ->join('custom_job_requests cj', 'cj.id = pb.custom_job_request_id')
                    ->join('users u', 'u.id = cj.user_id')
                    ->join('partner_details pd', 'pd.partner_id = pb.partner_id')
                    ->join('categories c', 'c.id = cj.category_id')
                    ->where('pb.partner_id', $this->request->getVar('bidder_id'))
                    ->where('cj.id', $this->request->getVar('custom_job_request_id'))
                    ->orderBy('pb.id', 'DESC')
                    ->get()
                    ->getResultArray();
            }
            $db = \Config\Database::connect();
            if ((empty($this->request->getVar('order_id'))) && empty($this->request->getVar('custom_job_request_id'))) {
                $service_ids = $cart_data['service_ids'];
                $quantity = $cart_data['qtys'];
                $total = $cart_data['sub_total'];
            } else if (!empty($this->request->getVar('custom_job_request_id'))) {
                if ($custom_job_data[0]['tax_amount'] == "" || $custom_job_data[0]['tax_amount'] == null) {
                    $total = $custom_job_data[0]['counter_price'];
                } else {
                    $total = $custom_job_data[0]['counter_price'] + $custom_job_data[0]['tax_amount'];
                }
            } else {
                $order = fetch_details('order_services', ['order_id' => $this->request->getPost('order_id')]);
                $service_ids = [];
                foreach ($order as $row) {
                    $service_ids[] = $row['service_id'];
                }
                $all_service_data = array();
                foreach ($service_ids as $row2) {
                    $service_data_array = fetch_details('services', ['id' => $row2]);
                    $service_data = $service_data_array[0];
                    $all_service_data[] = $service_data;
                }
                $quantities = [];
                foreach ($order as $row) {
                    $quantities[] = $row['quantity'];
                }
                $quantity = implode(',', $quantities);
                $total = 0;
                $tax_value = 0;
                $sub_total = 0;
                $duartion = 0;
                $builder = $db->table('order_services os');
                $service_record = $builder
                    ->select('os.id as order_service_id,os.service_id,os.quantity,s.*,s.title as service_name,p.username as partner_name,pd.visiting_charges as visiting_charges,cat.name as category_name')
                    ->join('services s', 'os.service_id=s.id', 'left')
                    ->join('users p', 'p.id=s.user_id', 'left')
                    ->join('categories cat', 'cat.id=s.category_id', 'left')
                    ->join('partner_details pd', 'pd.partner_id=s.user_id', 'left')
                    ->where('os.order_id',  $this->request->getPost('order_id'))->get()->getResultArray();
                foreach ($service_record as $s1) {
                    $taxPercentageData = fetch_details('taxes', ['id' => $s1['tax_id']], ['percentage']);
                    if (!empty($taxPercentageData)) {
                        $taxPercentage = $taxPercentageData[0]['percentage'];
                    } else {
                        $taxPercentage = 0;
                    }
                    if ($s1['discounted_price'] == "0") {
                        $tax_value = ($s1['tax_type'] == "excluded") ? number_format(((($s1['price'] * ($taxPercentage) / 100))), 2) : 0;
                        $price = number_format($s1['price'], 2);
                    } else {
                        $tax_value = ($s1['tax_type'] == "excluded") ? number_format(((($s1['discounted_price'] * ($taxPercentage) / 100))), 2) : 0;
                        $price = number_format($s1['discounted_price'], 2);
                    }
                    $sub_total = $sub_total + (floatval(str_replace(",", "", $price)) + $tax_value) * $s1['quantity'];
                    $duartion = $duartion + $s1['duration'] * $s1['quantity'];
                }
                $total = $sub_total;
            }
            if ($at_store == "1") {
                $visiting_charges = 0;
            } else {
                if (empty($this->request->getPost('order_id'))  && (empty($this->request->getVar('custom_job_request_id')))) {
                    $visiting_charges = $cart_data['visiting_charges'];
                } else if (!empty($this->request->getVar('custom_job_request_id'))) {
                    $visiting_charges = $custom_job_data[0]['visiting_charges'];
                } else {
                    $builder = $db->table('services s');
                    $extra_data = $builder
                        ->select('SUM(IF(s.discounted_price  > 0 , (s.discounted_price * os1.quantity) , (s.price *  os1.quantity))) as subtotal,
                    SUM( os1.quantity) as total_quantity,pd.visiting_charges as visiting_charges,SUM(s.duration *  os1.quantity) as total_duration,pd.advance_booking_days as advance_booking_days,
                    pd.company_name as company_name')
                        ->join('order_services os1', 'os1.service_id = s.id')
                        ->join('partner_details pd', 'pd.partner_id=s.user_id')
                        ->where('os1.order_id',  $this->request->getPost('order_id'))
                        ->whereIn('s.id', $service_ids)->get()->getResultArray();
                    $visiting_charges = $extra_data[0]['visiting_charges'];
                }
            }
            $promo_code = $this->request->getVar('promo_code_id');
            $payment_method = $this->request->getVar('payment_method');
            $address_id = ($at_store == 1) ? 0 : $this->request->getVar('address_id');

            $status = "awaiting";
            $date_of_service = $this->request->getVar('date_of_service');
            $starting_time = ($this->request->getVar('starting_time'));
            // Normalize time string to HH:MM:SS so it matches availability checks everywhere.
            if (preg_match('/^(\d{1,2}):(\d{2})-(\d{2})$/', $starting_time, $matches)) {
                $starting_time = $matches[1] . ':' . $matches[2] . ':' . $matches[3];
            } elseif (preg_match('/^(\d{1,2}):(\d{2})$/', $starting_time, $matches)) {
                $starting_time = $matches[1] . ':' . $matches[2] . ':00';
            }
            $order_note = ($this->request->getVar('order_note')) ? $this->request->getVar('order_note') : "";
            if (empty($this->request->getPost('order_id'))  && empty($this->request->getPost('custom_job_request_id'))) {
                $minutes = strtotime($starting_time) + ($cart_data['total_duration'] * 60);
            } else if (!empty($this->request->getPost('custom_job_request_id'))) {
                $minutes =  strtotime($starting_time) + ($custom_job_data[0]['duration'] * 60);
            } else {
                $minutes = strtotime($starting_time) + ($duartion * 60);
            }
            $ending_time = date('H:i:s', $minutes);
            if ($at_store != 1) {
                if (!exists(['id' => $address_id], 'addresses')) {
                    return response_helper(labels(ADDRESS_NOT_EXIST, 'Address not exist'));
                }
            }
            $final_total = ($total) + ($visiting_charges);
            if (empty($this->request->getPost('order_id'))) {
                $ids = explode(',', $service_ids ?? '');
            } else {
                $ids = $service_ids;
            }
            if (!empty($this->request->getPost('custom_job_request_id'))) {
                $qtys = 1;
                $partner_id = $custom_job_data[0]['partner_id'];
                $current_date = date('Y-m-d');
                $service_total_duration = $custom_job_data[0]['duration'];
                $duartion = $custom_job_data[0]['duration'];
            } else {
                $qtys = explode(',', $quantity ?? '');
                $service_data = fetch_details('services', [], '', '', '', '', '', 'id', $ids);
                $partner_id = $service_data[0]['user_id'];
                $current_date = date('Y-m-d');
                $service_total_duration = 0;
                $service_duration = 0;
                if (empty($this->request->getPost('order_id'))) {
                    foreach ($cart_data['data'] as $main_data) {
                        $service_duration = ($main_data['servic_details']['duration']) * $main_data['qty'];
                        $service_total_duration = $service_total_duration + $service_duration;
                    }
                } else {
                    $service_total_duration = $duartion;
                }
            }
            $availability =  checkPartnerAvailability($partner_id, $date_of_service . ' ' . $starting_time, $service_total_duration, $date_of_service, $starting_time);
            $insert_order = "";
            // Earlier we compared response with string "0" which failed because helper returns boolean false.
            // We now treat false as the only indicator of success so both APIs share the same availability result.
            if (isset($availability) && $availability['error'] === false) {
                $location_data = fetch_details('addresses', ['id' => $address_id]);
                $address['mobile'] = isset($location_data) && !empty($location_data) ? $location_data[0]['mobile'] : '';
                $address['address'] = isset($location_data) && !empty($location_data) ? $location_data[0]['address'] : '';
                $address['area'] = isset($location_data) && !empty($location_data) ? $location_data[0]['area'] : '';
                $address['city'] = isset($location_data) && !empty($location_data) ? $location_data[0]['city'] : '';
                $address['state'] = isset($location_data) && !empty($location_data) ? $location_data[0]['state'] : '';
                $address['country'] = isset($location_data) && !empty($location_data) ? $location_data[0]['country'] : '';
                $address['pincode'] = isset($location_data) && !empty($location_data) ? $location_data[0]['pincode'] : '';
                $city_id = isset($location_data) && !empty($location_data) ? $location_data[0]['city'] : '';
                $outputArray = array(
                    $address['address'],
                    $address['area'],
                    $address['city'],
                    $address['state'],
                    $address['country'],
                    $address['pincode'],
                    $address['mobile']
                );
                $finaladdress = implode(',', $outputArray);
                $service_total_duration = 0;
                $service_duration = 0;
                if (!empty($this->request->getPost('custom_job_request_id'))) {
                    $service_total_duration = $custom_job_data[0]['duration'];
                    $duartion = $custom_job_data[0]['duration'];
                } else {
                    if (empty($this->request->getPost('order_id'))) {
                        foreach ($cart_data['data'] as $main_data) {
                            $service_duration = ($main_data['servic_details']['duration']) * $main_data['qty'];
                            $service_total_duration = $service_total_duration + $service_duration;
                        }
                    } else {
                        $service_total_duration = $duartion;
                    }
                }
                $time_slots = get_slot_for_place_order($partner_id, $date_of_service, $service_total_duration, $starting_time);

                $timestamp = date('Y-m-d H:i:s');
                if ($time_slots['slot_avaialble']) {
                    $duration_minutes = $service_total_duration;
                    if ($time_slots['suborder']) {
                        $end_minutes = strtotime($starting_time) + ((sizeof($time_slots['order_data']) * 30) * 60);
                        $ending_time = date('H:i:s', $end_minutes);
                        $day = date('l', strtotime($date_of_service));
                        $timings = getTimingOfDay($partner_id, $day);
                        $closing_time = $timings['closing_time'];
                        if ($ending_time > $closing_time) {
                            $ending_time = $closing_time;
                        }
                        $start_timestamp = strtotime($starting_time);
                        $ending_timestamp = strtotime($ending_time);
                        $duration_seconds = $ending_timestamp - $start_timestamp;
                        $duration_minutes = $duration_seconds / 60;
                    }
                    $order = [
                        'partner_id' => $partner_id,
                        'user_id' => $this->user_details['id'],
                        'city' => $city_id,
                        'total' => $total,
                        'payment_method' => $payment_method,
                        'address_id' => isset($address_id) ? $address_id : "0",
                        'visiting_charges' => $visiting_charges,
                        'address' => isset($finaladdress) ? $finaladdress : "",
                        'date_of_service' => $date_of_service,
                        'starting_time' => $starting_time,
                        'ending_time' => $ending_time,
                        'duration' => $duration_minutes,
                        'status' => $status,
                        'remarks' => $order_note,
                        'otp' => random_int(100000, 999999),
                        'order_latitude' =>  isset($location_data) && !empty($location_data) ? $location_data[0]['lattitude'] : $this->user_details['latitude'],
                        'order_longitude' => isset($location_data) && !empty($location_data) ? $location_data[0]['longitude'] : $this->user_details['longitude'],
                        'created_at' => $timestamp,
                    ];
                    if (!empty($this->request->getPost('custom_job_request_id'))) {
                        $order['custom_job_request_id'] = $custom_job_data[0]['id'];
                    }
                    if (!empty($promo_code)) {
                        $fetch_promococde = fetch_details('promo_codes', ['id' => $promo_code]);
                        $promo_code = validate_promo_code($this->user_details['id'], $fetch_promococde[0]['id'], $total);
                        if ($promo_code['error']) {
                            return $response['message'] = ($promo_code['message']);
                        }
                        $final_total = $promo_code['data'][0]['final_total'] + $visiting_charges;
                        $order['promo_code'] = $promo_code['data'][0]['promo_code'];
                        $order['promo_discount'] = $promo_code['data'][0]['final_discount'];
                        $order['promocode_id'] = $fetch_promococde[0]['id'];
                    }
                    $order['final_total'] = $final_total;
                    $insert_order = insert_details($order, 'orders');
                }
                if ($time_slots['suborder']) {
                    $next_day_date = date('Y-m-d', strtotime($date_of_service . ' +1 day'));
                    $next_day_slots = get_next_days_slots($closing_time, $date_of_service, $partner_id, $service_total_duration, $current_date);
                    $next_day_available_slots = $next_day_slots['available_slots'];
                    $next_Day_minutes = strtotime($next_day_available_slots[0]) + (($service_total_duration - $duration_minutes) * 60);
                    $next_day_ending_time = date('H:i:s', $next_Day_minutes);
                    $next_day_ending_time = date('H:i:s', $next_Day_minutes);
                    $sub_order = [
                        'partner_id' => $partner_id,
                        'user_id' => $this->user_details['id'],
                        'city' => $city_id,
                        'total' => $total,
                        'payment_method' => $payment_method,
                        'address_id' => isset($address_id) ? $address_id : "",
                        'visiting_charges' => $visiting_charges,
                        'address' => isset($finaladdress) ? $finaladdress : "",
                        'date_of_service' =>   $next_day_date,
                        'starting_time' => isset($next_day_available_slots[0]) ? $next_day_available_slots[0] : 00,
                        'ending_time' => $next_day_ending_time,
                        'duration' => $service_total_duration - $duration_minutes,
                        'status' => $status,
                        'remarks' => "sub_order",
                        'otp' => random_int(100000, 999999),
                        'parent_id' => $insert_order['id'],
                        'order_latitude' =>  isset($location_data) && !empty($location_data) ? $location_data[0]['lattitude'] : $this->user_details['latitude'],
                        'order_longitude' => isset($location_data) && !empty($location_data) ? $location_data[0]['longitude'] : $this->user_details['longitude'],
                        'created_at' => $timestamp,
                    ];
                    if (!empty($this->request->getPost('custom_job_request_id'))) {
                        $sub_order['custom_job_request_id'] = $custom_job_data[0]['id'];
                    }
                    if (!empty($this->request->getVar('promo_code'))) {
                        $fetch_promococde = fetch_details('promo_codes', ['id' => $this->request->getVar('promo_code_id')]);
                        $promo_code = validate_promo_code($this->user_details['id'], $fetch_promococde[0]['id'], $total);
                        if ($promo_code['error']) {
                            return $response['message'] = ($promo_code['message']);
                        }
                        $final_total = $promo_code['data'][0]['final_total'] + $visiting_charges;
                        $sub_order['promo_code'] = $promo_code['data'][0]['promo_code'];
                        $sub_order['promo_discount'] = $promo_code['data'][0]['final_discount'];
                    }
                    $sub_order['final_total'] = $final_total;
                    $sub_order = insert_details($sub_order, 'orders');
                }
                if ($insert_order) {
                    if (!empty($this->request->getPost('custom_job_request_id'))) {
                        if ($custom_job_data[0]['tax_amount'] == "" || $custom_job_data[0]['tax_amount'] == null) {
                            $tax_amount = 0;
                        } else {
                            $tax_amount = $custom_job_data[0]['tax_amount'];
                        }
                        $data = [
                            'order_id' => $insert_order['id'],
                            'service_id' => '-',
                            'service_title' => $custom_job_data[0]['service_title'],
                            'tax_percentage' => $custom_job_data[0]['tax_percentage'] ?? 0,
                            'tax_amount' =>  $custom_job_data[0]['tax_amount'] ?? 0,
                            'price' => $custom_job_data[0]['counter_price'],
                            'discount_price' => 0,
                            'quantity' => 1,
                            'sub_total' =>  strval(str_replace(',', '', number_format(strval(($custom_job_data[0]['counter_price'] * (1) + $tax_amount)), 2))),
                            'status' => $status,
                            'custom_job_request_id' => $custom_job_data[0]['id'],
                        ];
                        insert_details($data, 'order_services');
                        $orderId['order_id'] = $insert_order['id'];
                        $orderId['paystack_link'] = ($payment_method == "paystack") ? base_url() . '/api/v1/paystack_transaction_webview?user_id=' . $this->user_details['id'] . '&order_id=' . $insert_order['id'] . '&amount=' . (number_format(strval($final_total), 2)) . '' : "";
                        $orderId['paypal_link'] = ($payment_method == "paypal") ? base_url() . '/api/v1/paypal_transaction_webview?user_id=' . $this->user_details['id'] . '&order_id=' . $insert_order['id'] . '&amount=' . (number_format(strval($final_total), 2)) . '' : "";

                        $orderId['flutterwave'] = ($payment_method == "flutterwave") ? base_url() . '/api/v1/flutterwave_webview?user_id=' . $this->user_details['id'] . '&order_id=' . $insert_order['id'] . '&amount=' . (number_format(strval($final_total), 2)) . '' : "";

                        $orderId['xendit'] = ($payment_method == "xendit") ? $this->xendit_transaction_webview($this->user_details['id'], $insert_order['id'], $final_total, $partner_id, 'order') : "";
                    } else {
                        for ($i = 0; $i < count($ids); $i++) {
                            $service_details = get_taxable_amount($ids[$i]);
                            // Safe access to quantity array - handles cases where array indices may not match
                            // This prevents "Undefined array key" errors when $qtys array size doesn't match $ids array
                            $quantity_value = isset($qtys[$i]) ? $qtys[$i] : 1;

                            // Store service's tax_type in order_services for this booking (from services.tax_type).
                            $data = [
                                'order_id' => $insert_order['id'],
                                'service_id' => $ids[$i],
                                'service_title' => $service_details['title'],
                                'tax_percentage' => $service_details['tax_percentage'],
                                'tax_amount' => number_format(($service_details['tax_amount']), 2),
                                'price' => $service_details['price'],
                                'discount_price' => $service_details['discounted_price'],
                                'quantity' => $quantity_value,
                                'sub_total' =>  strval(str_replace(',', '', number_format(strval(($service_details['taxable_amount'] * ($quantity_value))), 2))),
                                'status' => $status,
                                'tax_type' => $service_details['tax_type'] ?? null,
                            ];
                            insert_details($data, 'order_services');
                            $orderId['order_id'] = $insert_order['id'];
                            $orderId['paystack_link'] = ($payment_method == "paystack") ? base_url() . '/api/v1/paystack_transaction_webview?user_id=' . $this->user_details['id'] . '&order_id=' . $insert_order['id'] . '&amount=' . (number_format(strval($final_total), 2)) . '' : "";
                            $orderId['paypal_link'] = ($payment_method == "paypal") ? base_url() . '/api/v1/paypal_transaction_webview?user_id=' . $this->user_details['id'] . '&order_id=' . $insert_order['id'] . '&amount=' . (number_format(strval($final_total), 2)) . '' : "";
                            $orderId['flutterwave'] = ($payment_method == "flutterwave") ? base_url() . '/api/v1/flutterwave_webview?user_id=' . $this->user_details['id'] . '&order_id=' . $insert_order['id'] . '&amount=' . (number_format(strval($final_total), 2)) . '' : "";

                            $orderId['xendit'] = ($payment_method == "xendit") ? $this->xendit_transaction_webview($this->user_details['id'], $insert_order['id'], $final_total, $partner_id, 'order') : "";
                        }
                    }
                    if ($payment_method === 'cod') {
                        // Update custom job status if needed
                        if (!empty($this->request->getPost('custom_job_request_id'))) {
                            update_custom_job_status($insert_order['id'], 'booked');
                        }

                        // Prepare context for notification templates
                        $language = get_current_language_from_request();

                        // Prepare context data for notification templates
                        // This context will be used by NotificationService to extract variables
                        // Service names are explicitly included to ensure they're available for templates
                        $notificationContext = [
                            'provider_id' => $partner_id,
                            'user_id' => $this->user_details['id'],
                            'booking_id' => $insert_order['id'],
                            'amount' => $final_total,
                        ];

                        // Send notifications using NotificationService for all channels (FCM, Email, SMS)
                        // This unified approach handles all notification channels consistently
                        // Notifications are queued for background processing
                        try {
                            // Queue notifications to provider (FCM, Email, SMS)
                            // NotificationService automatically checks notification settings and unsubscribe status
                            queue_notification_service(
                                eventType: 'new_booking_received_for_provider',
                                recipients: ['user_id' => $partner_id],
                                context: $notificationContext,
                                options: [
                                    'channels' => ['fcm', 'email', 'sms'], // All channels
                                    'language' => $language,
                                    'platforms' => ['android', 'ios', 'web', 'provider_panel'] // Provider platforms
                                ]
                            );
                            // log_message('info', '[NEW_BOOKING] Provider notification queued, job ID: ' . ($result ?: 'N/A'));

                            // Queue notifications to admin users (group_id = 1) (FCM, Email, SMS)
                            // Admin users should also be notified about new bookings
                            // queue_notification_service(
                            //     eventType: 'new_booking_received_for_provider',
                            //     recipients: [],
                            //     context: $notificationContext,
                            //     options: [
                            //         'user_groups' => [1], // Admin user group
                            //         'channels' => ['fcm', 'email', 'sms'], // All channels
                            //         'language' => $language,
                            //         'platforms' => ['admin_panel'] // Admin panel platform
                            //     ]
                            // );
                            // log_message('info', '[NEW_BOOKING] Admin notification queued, job ID: ' . ($result ?: 'N/A'));

                            // Queue notifications to customer (FCM, Email, SMS)
                            // NotificationService automatically checks notification settings and unsubscribe status
                            queue_notification_service(
                                eventType: 'new_booking_confirmation_to_customer',
                                recipients: ['user_id' => $this->user_details['id']],
                                context: $notificationContext,
                                options: [
                                    'channels' => ['fcm', 'email', 'sms'], // All channels
                                    'language' => $language,
                                    'platforms' => ['android', 'ios', 'web'] // Customer platforms
                                ]
                            );
                            //  log_message('info', '[NEW_BOOKING] Customer notification result: ' . json_encode($result));
                        } catch (\Throwable $notificationError) {
                            // Log error but don't fail the order placement
                            log_message('error', '[NEW_BOOKING] Notification error trace: ' . $notificationError->getTraceAsString());
                        }
                    }


                    $this->checkAndUpdateSubscriptionStatus($partner_id);
                    return response_helper(labels(ORDER_PLACED_SUCCESSFULLY, 'Order Placed successfully'), false, remove_null_values($orderId));
                } else {
                    return response_helper(labels(ORDER_NOT_PLACED, 'order not placed'));
                }
            } else {
                return response_helper($availability['message'], true);
            }
        } catch (\Exception $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - place_order()');
            return $this->response->setJSON($response);
        }
    }

    public function get_orders()
    {
        try {
            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 10;
            $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
            $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('sort'))) ? $this->request->getPost('sort') : 'id';
            $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'DESC';
            $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
            $download_invoice = ($this->request->getPost('download_invoice') && !empty($this->request->getPost('download_invoice'))) ? $this->request->getPost('download_invoice') : 1;
            $where = $additional_data = [];

            // Get the custom_request_order parameter (singular, as sent in the API request)
            $custom_request_order = $this->request->getPost('custom_request_order');

            // Handle custom job request orders (when custom_request_order = 1)
            if ($custom_request_order !== null && $custom_request_order == "1") {
                // Filter for custom job request orders (where custom_job_request_id is not empty)
                $where['o.custom_job_request_id !='] = "";

                // Add optional filters
                if ($this->request->getPost('id') && !empty($this->request->getPost('id'))) {
                    $where['o.id'] = $this->request->getPost('id');
                }
                if ($this->request->getPost('status') && !empty($this->request->getPost('status'))) {
                    $where['o.status'] = $this->request->getPost('status');
                }
                if ($this->user_details['id'] != '') {
                    $where['o.user_id'] = $this->user_details['id'];
                }
                if ($this->request->getPost('slug') && !empty($this->request->getPost('slug'))) {
                    $slug = $this->request->getPost('slug');
                    $get_id = explode('-', $slug);
                    if (count($get_id) == 2 && strtolower($get_id[0]) === 'inv') {
                        $where['o.id'] = $get_id[1];
                    }
                }

                // Fetch custom booking orders
                $orders = new Orders_model();
                $order_detail = $orders->custom_booking_list(true, $search, $limit, $offset, $sort, $order, $where, $download_invoice, '', '', '', '', false);
                if (!empty($order_detail['data'])) {
                    // Translations are now handled in the Orders model
                    return response_helper(labels(CUSTOM_BOOKING_FETCHED_SUCCESSFULLY, 'Custom booking fetched successfully'), false, remove_null_values($order_detail['data']), 200, ['total' => $order_detail['total']]);
                } else {
                    return response_helper(labels(ORDER_NOT_FOUND, 'Order not found'), false, [], 200, ['total' => "0"]);
                }
            }
            // Handle normal orders (when custom_request_order = 0 or not provided)
            else {
                // Build where conditions for normal orders
                if ($this->request->getPost('id') && !empty($this->request->getPost('id'))) {
                    $where['o.id'] = $this->request->getPost('id');
                } else {
                    // Only filter out custom job requests if slug is not provided
                    // When custom_request_order=0, explicitly filter for normal orders
                    if (empty($this->request->getPost('slug'))) {
                        if ($custom_request_order !== null && $custom_request_order == "0") {
                            // Explicitly filter for normal orders (custom_job_request_id is NULL)
                            $where['o.custom_job_request_id'] = NULL;
                        } elseif ($custom_request_order === null) {
                            // If parameter not provided, default to normal orders
                            $where['o.custom_job_request_id'] = NULL;
                        }
                    }
                }

                // Add optional filters
                if ($this->request->getPost('status') && !empty($this->request->getPost('status'))) {
                    $where['o.status'] = $this->request->getPost('status');
                }
                if ($this->user_details['id'] != '') {
                    $where['o.user_id'] = $this->user_details['id'];
                }
                if ($this->request->getPost('slug') && !empty($this->request->getPost('slug'))) {
                    $slug = $this->request->getPost('slug');
                    $get_id = explode('-', $slug);
                    if (count($get_id) == 2 && strtolower($get_id[0]) === 'inv') {
                        $where['o.id'] = $get_id[1];
                    }
                }

                // Fetch normal orders
                $orders = new Orders_model();
                $order_detail = $orders->list(true, $search, $limit, $offset, $sort, $order, $where, $download_invoice, '', '', '', '', false);



                if (!empty($order_detail['data'])) {
                    // Translations are now handled in the Orders model
                    return response_helper(labels(ORDER_FETCHED_SUCCESSFULLY, 'Order fetched successfully'), false, remove_null_values($order_detail['data']), 200, ['total' => $order_detail['total']]);
                } else {
                    return response_helper(labels(ORDER_NOT_FOUND, 'Order not found'), false, [], 200, ['total' => "0"]);
                }
            }
        } catch (\Exception $th) {
            // throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_orders()');
            return $this->response->setJSON($response);
        }
    }

    public function book_mark()
    {
        try {
            $book_marks = new Bookmarks_model();
            $validation = \Config\Services::validation();
            $user_id = $this->user_details['id'];
            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 10;
            $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
            $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('soft'))) ? $this->request->getPost('sort') : 'id';
            $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
            $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
            $where = ['b.user_id' => $user_id];
            $rules = [
                'type' => [
                    "rules" => 'required|in_list[add,remove,list]',
                    "errors" => [
                        "required" => "Type is required",
                        "in_list" => "Type value is incorrect",
                    ],
                ],
            ];
            if ($this->request->getPost('type') == "list") {
                $rules['latitude'] = [
                    "rules" => 'required',
                ];
                $rules['longitude'] = [
                    "rules" => 'required',
                ];
            }
            $validation->setRules($rules);
            if (!$validation->withRequest($this->request)->run()) {
                $errors = $validation->getErrors();
                $response = [
                    'error' => true,
                    'message' => $errors,
                    'data' => [],
                ];
                return $this->response->setJSON($response);
            }
            $type = $this->request->getPost('type');
            if ($type == 'add' || $type == "remove") {
                $validation->setRules(
                    [
                        'partner_id' => 'required',
                    ]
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
            }
            $partner_id = $this->request->getPost('partner_id');
            $is_booked = is_bookmarked($user_id, $partner_id)[0]['total'];
            $partner_details = fetch_details('partner_details', ['partner_id' => $partner_id]);
            $data = [
                'user_id' => $user_id,
                'partner_id' => $partner_id,
            ];
            if ($type == 'add' && !empty($partner_details)) {
                if ($is_booked == 0) {
                    if ($book_marks->save($data)) {
                        return response_helper(labels(ADDED_TO_BOOK_MARKS, 'Added to book marks'), false, [], 200);
                    } else {
                        return response_helper(labels(COULD_NOT_ADD_TO_THE_BOOK_MARKS, 'Could not add to the book marks'), true, [], 200);
                    }
                } else {
                    return response_helper(labels(THIS_PARTNER_IS_ALREADY_BOOKMARKED, 'This partner is already bookmarked'), true, [], 200);
                }
            } else if ($type == 'remove' && !empty($partner_details)) {
                $remove = delete_bookmark($user_id, $partner_id);
                if ($is_booked > 0) {
                    if ($remove) {
                        return response_helper(labels(REMOVED_FROM_BOOK_MARKS, 'Removed from book marks'), false, [], 200);
                    } else {
                        return response_helper(labels(COULD_NOT_REMOVE_FROM_BOOK_MARKS, 'Could not remove form'), true, [], 200);
                    }
                } else {
                    return response_helper(labels(NO_PARTNER_SELECTED, 'No partner selected'), true, [], 200);
                }
            } elseif ($type == "list") {
                $Partners_model = new Partners_model();
                $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 10;
                $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
                $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('sort'))) ? $this->request->getPost('sort') : 'id';
                $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
                $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';
                $where = $additional_data = [];
                $where['is_approved'] = 1;
                $filter = ($this->request->getPost('filter') && !empty($this->request->getPost('filter'))) ? $this->request->getPost('filter') : '';
                $customer_id = $this->user_details['id'];
                $settings = get_settings('general_settings', true);
                if (($this->request->getPost('latitude') && !empty($this->request->getPost('latitude')) && ($this->request->getPost('longitude') && !empty($this->request->getPost('longitude')))) && $customer_id != '') {
                    $additional_data = [
                        'latitude' => $this->request->getPost('latitude'),
                        'longitude' => $this->request->getPost('longitude'),
                        'customer_id' => $customer_id,
                        'max_serviceable_distance' => $settings['max_serviceable_distance'],
                    ];
                }
                $partner_ids = favorite_list($user_id);
                if (!empty($partner_ids)) {
                    $data = $Partners_model->list(true, $search, $limit, $offset, $sort, $order, $where, 'pd.partner_id', $partner_ids, $additional_data);
                }
                $user = ['user_id' => $user_id];
                if (!empty($data['data'])) {
                    for ($i = 0; $i < count($data['data']); $i++) {
                        unset($data['data'][$i]['national_id'], $data['data'][$i]['admin_commission'], $data['data'][$i]['advance_booking_days'], $data['data'][$i]['passport'], $data['data'][$i]['tax_name'], $data['data'][$i]['tax_number'], $data['data'][$i]['bank_name'], $data['data'][$i]['account_number'], $data['data'][$i]['account_name'], $data['data'][$i]['bank_code'], $data['data'][$i]['swift_code'], $data['data'][$i]['type']);
                        array_merge($data['data'][$i], $user);
                    }
                    return response_helper(labels(BOOKMARKS_RETRIEVED_SUCCESSFULLY, 'Bookmarks Retrieved successfully'), false, remove_null_values($data['data']), 200, ['total' => $data['total']]);
                } else {
                    return response_helper(labels(NO_BOOKMARKS_FOUND, 'No Bookmarks found'), false);
                }
                $data = $book_marks->list(true, $search, $limit, $offset, $sort, $order, $where);
                return response_helper(labels(DATA_RETRIEVED_SUCCESSFULLY, 'Data Retrived successfully'), false, remove_null_values($data['data']), 200, ['total' => $data['total']]);
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - book_mark()');
            return $this->response->setJSON($response);
        }
    }

    public function update_order_status()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'order_id' => 'required|numeric',
                    'status' => 'required',
                ]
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
            $order_id = $this->request->getPost('order_id');
            $customer_id = $this->user_details['id'];
            $status = $this->request->getPost('status');
            $date = $this->request->getPost('date');
            $selected_time = $this->request->getPost('time');

            if ($status == "rescheduled") {

                // Pass the actor (customer) user_id so notifications are routed correctly.
                // - Customer updates => notify admin + provider (not customer).
                $validate = validate_status($order_id, $status, $date, $selected_time, null, null, null, $customer_id, get_current_language_from_request());
                $where['o.id'] = $order_id;
                $orders = new Orders_model();
                $order_detail = $orders->list(true, '', 10, 0, 'o.id', 'DESC', $where, '', '', '', '', '', false);
                $response['error'] = $validate['error'];
                $response['message'] = $validate['message'];
                $response['data'] = $order_detail;
                return $this->response->setJSON($response);
            } else {
                // Pass the actor (customer) user_id so notifications are routed correctly.
                // - Customer updates => notify admin + provider (not customer).
                $validate = validate_status($order_id, $status, null, null, null, null, null, $customer_id, get_current_language_from_request());
            }
            if ($validate['error']) {
                $response['error'] = true;
                $response['message'] = $validate['message'];
                return $this->response->setJSON($response);
            } else {
                if ($validate['error']) {
                    $response['error'] = true;
                    $response['message'] = $validate['message'];
                    $response['csrfName'] = csrf_token();
                    $response['csrfHash'] = csrf_hash();
                    $response['data'] = array();
                    return $this->response->setJSON($response);
                }
                if ($status == "awaiting") {
                    $response = [
                        'error' => false,
                        'message' => labels(ORDER_IS_IN_AWAITING, 'Order is in Awaiting!'),
                    ];
                    return $this->response->setJSON($response);
                }
                if ($status == "confirmed") {
                    $response = [
                        'error' => false,
                        'message' => labels(ORDER_IS_CONFIRMED, 'Order is Confirmed!'),
                    ];
                    return $this->response->setJSON($response);
                }
                if ($status == "cancelled") {
                    $orders = new Orders_model();
                    $where['o.id'] = $order_id;
                    $order_detail = $orders->list(true, '', 10, 0, 'o.id', 'DESC', $where, '', '', '', '', '', false);
                    $response = [
                        'error' => false,
                        'message' => labels(BOOKING_IS_CANCELLED, 'Booking is cancelled!'),
                        'data' => $order_detail,
                    ];
                    return $this->response->setJSON($response);
                }
                if ($status == "completed") {
                    $commision = unsettled_commision($this->userId);
                    update_details(['balance' => $commision], ['id' => $this->userId], 'users');
                    $response = [
                        'error' => false,
                        'message' => labels(ORDER_COMPLETED_SUCCESSFULLY, 'Order Completed successfully!'),
                    ];
                    return $this->response->setJSON($response);
                }
            }
        } catch (\Exception $th) {
            // throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - update_order_status()');
            return $this->response->setJSON($response);
        }
    }

    public function get_available_slots()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'partner_id' => [
                        'rules'  => 'required|numeric',
                        'errors' => [
                            'required' => labels(PARTNER_ID_IS_REQUIRED, 'Partner ID is required'),
                            'numeric'  => labels(PARTNER_ID_MUST_BE_A_NUMBER, 'Partner ID must be a number'),
                        ],
                    ],
                    'date' => [
                        'rules'  => 'required|valid_date[Y-m-d]',
                        'errors' => [
                            'required'   => labels(DATE_IS_REQUIRED, 'Date is required'),
                            'valid_date' => labels(DATE_MUST_BE_IN_THE_FORMAT_YYYY_MM_DD, 'Date must be in the format YYYY-MM-DD'),
                        ],
                    ],
                ]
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
            $days = [
                'Mon' => 'monday',
                'Tue' => 'tuesday',
                'Wed' => 'wednesday',
                'Thu' => 'thursday',
                'Fri' => 'friday',
                'Sat' => 'saturday',
                'Sun' => 'sunday',
            ];
            $partner_id = $this->request->getPost('partner_id');
            $date = $this->request->getPost('date');
            $time = $this->request->getPost('date');
            $date = new DateTime($date);
            $date = $date->format('Y-m-d');
            $day = date('D', strtotime($date));
            $whole_day = $days[$day];
            $partner_data = fetch_details('partner_details', ['partner_id' => $partner_id], ['advance_booking_days']);
            $cart_data = fetch_cart(true, $this->user_details['id']);
            $duration = 0;
            if ($this->request->getPost('order_id')) {
                $order = fetch_details('order_services', ['order_id' => $this->request->getPost('order_id')]);
                $service_ids = [];
                foreach ($order as $row) {
                    $service_ids[] = $row['service_id'];
                }
                $total_duration = 0;
                foreach ($service_ids as $row) {
                    $service_data = fetch_details('services', ['id' => $row])[0];
                    $total_duration = $total_duration + $service_data['duration'];
                }
                $time_slots = get_available_slots($partner_id, $date, isset($total_duration) ? $total_duration : 0); //working
            } else if ($this->request->getPost('custom_job_request_id')) {
                $custom_job_data = fetch_details('partner_bids', ['partner_id' => $this->request->getPost('partner_id'), 'custom_job_request_id' => $this->request->getPost('custom_job_request_id')]);
                $time_slots = get_available_slots($partner_id, $date, isset($custom_job_data[0]['duration']) ? $custom_job_data[0]['duration'] : 0); //working
            } else {
                $time_slots = get_available_slots($partner_id, $date, isset($cart_data['total_duration']) ? $cart_data['total_duration'] : 0); //working
            }
            $available_slots = $busy_slots = $time_slots['all_slots'] = [];
            if (isset($time_slots['available_slots']) && !empty($time_slots['available_slots'])) {
                $available_slots = array_map(function ($time_slot) {
                    return ["time" => $time_slot, "is_available" => 1];
                }, $time_slots['available_slots']);
            }
            if (isset($time_slots['busy_slots']) && !empty($time_slots['busy_slots'])) {
                $busy_slots = array_map(function ($time_slot) {
                    return ["time" => $time_slot, "is_available" => 0];
                }, $time_slots['busy_slots']);
            }
            $time_slots['all_slots'] = array_merge($available_slots, $busy_slots);
            array_sort_by_multiple_keys($time_slots['all_slots'], ["time" => SORT_ASC]);
            if ($this->request->getPost('custom_job_request_id')) {
                $remaining_duration = isset($custom_job_data[0]['duration']) ? $custom_job_data[0]['duration'] : 0;
            } else {
                $remaining_duration = isset($cart_data['total_duration']) ? $cart_data['total_duration'] : 0;
            }
            $day = date('l', strtotime($date));
            $timings = getTimingOfDay($partner_id, $day);
            if (empty($timings)) {
                $response = [
                    'error' => true,
                    'message' => labels(PROVIDER_IS_CLOSED, 'Provider is closed!'),
                    'data' => [],
                ];
                return $this->response->setJSON(remove_null_values($response));
            }
            $closing_time = $timings['closing_time'];
            $current_date = date('Y-m-d');
            if ($this->request->getPost('custom_job_request_id')) {
                $next_day_slots = get_next_days_slots($closing_time, $date, $partner_id, isset($custom_job_data[0]['duration']) ? $custom_job_data[0]['duration'] : 0, $current_date);
            } else {
                $next_day_slots = get_next_days_slots($closing_time, $date, $partner_id, isset($cart_data['total_duration']) ? $cart_data['total_duration'] : 0, $current_date);
            }
            if (count($next_day_slots) > 0) {
                $remaining_duration = $remaining_duration - 30;
                $number_of_slot = $remaining_duration / 30;
                $last_slot = count($time_slots['all_slots']) - 1;
                $loop_count = count($time_slots['all_slots']);
                for ($i = $loop_count - 1; $i >= max(0, $loop_count - $number_of_slot); $i--) {
                    if ($time_slots['all_slots'][$i]['is_available'] == "1") {
                        $time_slots['all_slots'][$i]['message'] = labels(ORDER_SCHEDULED_FOR_THE_MULTIPLE_DAYS, 'Order scheduled for the multiple days');
                    }
                }
            }
            $partner_timing = fetch_details('partner_timings', ['partner_id' => $partner_id, "day" => $whole_day]);
            if (!empty($partner_data) && $partner_data[0]['advance_booking_days'] > 0) {
                $allowed_advanced_booking_days = $partner_data[0]['advance_booking_days'];
                $current_date = new DateTime();
                $max_available_date = $current_date->modify("+ $allowed_advanced_booking_days day")->format('Y-m-d');
                if ($date > $max_available_date) {
                    $response = [
                        'error' => true,
                        'message' => labels(YOU_CAN_NOT_CHOOSE_DATE_BEYOND_AVAILABLE_BOOKING_DAYS_WHICH_IS, "You'can not choose date beyond available booking days which is ") . $allowed_advanced_booking_days . labels(DAYS, " days"),
                        'data' => [],
                    ];
                    return $this->response->setJSON(remove_null_values($response));
                }
            } else if (!empty($partner_data) && $partner_data[0]['advance_booking_days'] == 0) {
                $current_date = new DateTime();
                if ($date > $current_date->format('Y-m-d')) {
                    $response = [
                        'error' => true,
                        'message' => labels(ADVANCED_BOOKING_FOR_THIS_PARTNER_IS_NOT_AVAILABLE, "Advanced Booking for this partner is not available"),
                        'data' => [],
                    ];
                    return $this->response->setJSON(remove_null_values($response));
                }
            } else {
                $response = [
                    'error' => true,
                    'message' => labels(NO_PARTNER_FOUND, "No Partner Found"),
                    'data' => [],
                ];
                return $this->response->setJSON(remove_null_values($response));
            }
            if (!empty($time_slots)) {
                $response = [
                    'error' => $time_slots['error'],
                    'message' => ($time_slots['error'] == false) ? 'Found Time slots' : $time_slots['message'],
                    'data' => [
                        'all_slots' => (!empty($time_slots) && $time_slots['error'] == false) ? $time_slots['all_slots'] : [],
                    ],
                ];
                return $this->response->setJSON(remove_null_values($response));
            } else {
                $response = [
                    'error' => true,
                    'message' => labels(NO_SLOT_IS_AVAILABLE_ON_THIS_DATE, 'No slot is available on this date!'),
                    'data' => [],
                ];
                return $this->response->setJSON(remove_null_values($response));
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_available_slots()');
            return $this->response->setJSON($response);
        }
    }

    public function get_ratings()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'partner_id' => 'permit_empty',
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
            $limit = (isset($_POST['limit']) && !empty($_POST['limit'])) ? $_POST['limit'] : 10;
            $offset = (isset($_POST['offset']) && !empty($_POST['offset'])) ? $_POST['offset'] : 0;
            $sort = (isset($_POST['sort']) && !empty($_POST['sort'])) ? $_POST['sort'] : 'id';
            $order = (isset($_POST['order']) && !empty($_POST['order'])) ? $_POST['order'] : 'ASC';
            $search = (isset($_POST['search']) && !empty($_POST['search'])) ? $_POST['search'] : '';
            $partner_id = ($this->request->getPost('partner_id') != '') ? $this->request->getPost('partner_id') : '';
            $defaultSort = 'id';
            $defaultOrder = 'ASC';
            $validSortColumns = ['id', 'rating', 'created_at'];
            if (in_array($sort, $validSortColumns)) {
                $defaultSort = $sort;
            }
            $validOrders = ['ASC', 'DESC'];
            if (in_array($order, $validOrders)) {
                $defaultOrder = $order;
            }

            $service_slug = ($this->request->getPost('slug') != '') ? $this->request->getPost('slug') : '';
            $provider_slug = ($this->request->getPost('provider_slug') != '') ? $this->request->getPost('provider_slug') : '';

            $where = '';
            if (!empty($provider_slug) && !empty($service_slug)) {
                $provider_data = fetch_details('partner_details', ['slug' => $provider_slug]);

                if (!empty($provider_data)) {
                    $partner_id = $provider_data[0]['partner_id'];

                    $service_data = fetch_details('services', [
                        'slug' => $service_slug,
                        'user_id' => $partner_id
                    ]);

                    if (!empty($service_data)) {
                        $service_id = $service_data[0]['id'];
                        $where = "sr.service_id = {$service_id}";
                    } else {
                        return response_helper(labels(SERVICE_NOT_FOUND_FOR_THIS_PROVIDER, 'Service not found for this provider'), true);
                    }
                } else {
                    return response_helper(labels(PROVIDER_NOT_FOUND, 'Provider not found'), true);
                }
            } else if (!empty($provider_slug)) {
                $provider_data = fetch_details('partner_details', ['slug' => $provider_slug]);
                if (!empty($provider_data)) {
                    $partner_id = $provider_data[0]['partner_id'];
                    $where = "(s.user_id = {$partner_id}) OR (pb.partner_id = {$partner_id} AND sr.custom_job_request_id IS NOT NULL)";
                }
            } else if (!empty($service_slug)) {
                $service_data = fetch_details('services', ['slug' => $service_slug]);
                if (!empty($service_data)) {
                    $service_id = $service_data[0]['id'];
                    $where = "sr.service_id = {$service_id}";
                } else {
                    return response_helper(labels(SERVICE_NOT_FOUND, 'Service not found'), true);
                }
            } else if (!empty($this->request->getPost('service_id'))) {
                $where = "(s.user_id = {$partner_id} AND sr.service_id = {$this->request->getPost('service_id')}) OR (pb.partner_id = {$partner_id} AND sr.custom_job_request_id IS NOT NULL)";
            } else {
                $where = "(s.user_id = {$partner_id}) OR (pb.partner_id = {$partner_id} AND sr.custom_job_request_id IS NOT NULL)";
            }


            $ratings = new Service_ratings_model();
            if ($partner_id != '') {
                // Use the new additional_data parameter instead of the old $where approach
                $additional_data = ['partner_id' => $partner_id];
                $data = $ratings->ratings_list(true, $search, $limit, $offset, $sort, $order, [], 'id', [], $additional_data);
            } else if ($provider_slug != '' || $service_slug != '') {
                $data = $ratings->ratings_list(true, $search, $limit, $offset, $sort, $order, $where);
            } else {
                $data = $ratings->ratings_list(true, $search, $limit, $offset, $sort, $order);
            }

            return response_helper(labels(DATA_RETRIEVED_SUCCESSFULLY, 'Data Retrieved successfully'), false, remove_null_values($data['data']), 200, ['total' => $data['total']]);
        } catch (\Exception $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_ratings()');
            return $this->response->setJSON($response);
        }
    }

    public function add_rating()
    {
        try {
            $validation = \Config\Services::validation();
            $ratings_model = new Service_ratings_model();
            $validation->setRules(
                [
                    'rating' => 'required|numeric|greater_than[0]|less_than_equal_to[5]',
                    'comment' => 'permit_empty',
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


            $user_id = $this->user_details['id'];
            $service_id = $this->request->getPost('service_id');
            $custom_job_request_id = $this->request->getPost('custom_job_request_id');
            if ($service_id) {
                $orders = has_ordered($user_id, $service_id);
                if ($orders['error'] == true) {
                    return response_helper($orders['message'], true, [], 200);
                }
            } else if ($custom_job_request_id) {
                $orders = has_ordered($user_id, $service_id, $custom_job_request_id);
                if ($orders['error'] == true) {
                    return response_helper($orders['message'], true, [], 200);
                }
            }
            if (isset($custom_job_request_id)) {
                $rd = fetch_details('services_ratings', ['user_id' => $user_id, 'custom_job_request_id' => $custom_job_request_id]);
            } else {
                $rd = fetch_details('services_ratings', ['user_id' => $user_id, 'service_id' => $service_id]);
            }
            if (empty($rd)) {
                $rating = $this->request->getPost('rating');
                $comment = (isset($_POST['comment']) && $_POST['comment'] != "") ? $this->request->getPost('comment') : "";
                $uploaded_images = $this->request->getFiles('images');
                $data = [];
                if (isset($custom_job_request_id)) {
                    $data['custom_job_request_id'] = $custom_job_request_id;
                } else {
                    $data['service_id'] = $service_id;
                }
                // Merge user_id, rating, and comment into the existing $data array
                // Timestamps (created_at and updated_at) are now handled automatically by Service_ratings_model
                // This ensures consistent timezone usage for both created_at and updated_at
                $data = array_merge($data, [
                    'user_id' => $user_id,
                    'rating' => $rating,
                    'comment' => $comment,
                ]);
                $names = "";
                $image_names['name'] = [];
                $data['images'] = [];
                if (isset($uploaded_images['images'])) {
                    foreach ($uploaded_images['images'] as $images) {
                        $validate_image = valid_image($images);
                        if ($validate_image == true) {
                            return response_helper(labels(INVALID_IMAGE, "Invalid Image"), true, []);
                        }
                        $file = $images;
                        if ($file) {
                            $upload_path = 'public/uploads/ratings/';
                            $error_message = labels(FAILED_TO_CREATE_RATINGS_FOLDERS, 'Failed to create ratings folders');
                            $result = upload_file($file, $upload_path, $error_message, 'ratings');
                            if ($result['error'] === false) {
                                $image = ($result['disk'] === "local_server")
                                    ? $upload_path . $result['file_name']
                                    : $result['file_name'];
                                array_push($image_names['name'], $image);
                            } else {
                                return ErrorResponse($result['message'], true, [], [], 200, csrf_token(), csrf_hash());
                            }
                        }
                    }
                    $names = json_encode($image_names['name']);
                }
                $data['images'] = $names;
                $saved_data = $ratings_model->save($data);
                $disk = fetch_current_file_manager();
                if ($saved_data) {
                    update_ratings($service_id, $rating);
                    // Process images to match the ratings list API format (array instead of string)
                    // If images exist, decode and format them; otherwise set to empty array
                    if (!empty($data['images'])) {
                        $images_array = json_decode($data['images'], true);
                        foreach ($images_array as $key => $img) {
                            if ($disk == 'local_server') {
                                $images_array[$key] = base_url($img);
                            } else if ($disk == "aws_s3") {
                                $images_array[$key] = fetch_cloud_front_url('ratings', $img);
                            } else {
                                $images_array[$key] = base_url($img);
                            }
                        }
                        $data['images'] = ($images_array);
                    } else {
                        // Set images to empty array to match ratings list API format
                        $data['images'] = [];
                    }
                    // Send notifications to provider when customer gives a rating
                    // NotificationService handles FCM, Email, and SMS notifications using templates
                    // This unified approach replaces the old helper functions (send_custom_email, send_custom_sms)
                    try {
                        $customer_details = fetch_details('users', ['id' => $user_id]);
                        $partner_id_result = fetch_details('services', ['id' => $service_id], ['user_id']);
                        $provider_id = !empty($partner_id_result) ? $partner_id_result[0]['user_id'] : null;

                        if ($provider_id) {
                            // Fetch service details for template variables
                            $service_details = fetch_details('services', ['id' => $service_id], ['title']);
                            $service_title = !empty($service_details) ? $service_details[0]['title'] : '';

                            // Prepare context data for notification templates
                            // This context will be used to populate template variables like [[user_name]], [[rating]], [[service_title]], etc.
                            $notificationContext = [
                                'provider_id' => $provider_id,
                                'user_id' => $user_id, // Customer who gave the rating
                                'service_id' => $service_id,
                                'service_title' => $service_title,
                                'rating' => $rating,
                                'user_name' => !empty($customer_details) ? ($customer_details[0]['username'] ?? '') : ''
                            ];

                            // Queue all notifications (FCM, Email, SMS) to provider
                            // NotificationService automatically handles:
                            // - Translation of templates based on user language
                            // - Variable replacement in templates
                            // - Notification settings checking for each channel
                            // - Fetching user email/phone/FCM tokens
                            // - Unsubscribe status checking for email
                            $language = get_current_language_from_request();
                            queue_notification_service(
                                eventType: 'new_rating_given_by_customer',
                                recipients: ['user_id' => $provider_id],
                                context: $notificationContext,
                                options: [
                                    'channels' => ['fcm', 'email', 'sms'], // All channels handled by NotificationService
                                    'language' => $language,
                                    'platforms' => ['android', 'ios', 'provider_panel'] // Provider platforms for FCM
                                ]
                            );

                            // log_message('info', '[NEW_RATING_GIVEN_BY_CUSTOMER] Notification result: ' . json_encode($result));
                        }
                    } catch (\Throwable $notificationError) {
                        // Log error but don't fail the rating save
                        log_message('error', '[NEW_RATING_GIVEN_BY_CUSTOMER] Notification error trace: ' . $notificationError->getTraceAsString());
                    }

                    $rating_data = fetch_details('services_ratings', ['id' => $ratings_model->insertID]);

                    // Format dates to match the ratings list API response format
                    // Convert created_at to rated_on and updated_at to rate_updated_on
                    // Use the same date format as in Service_ratings_model: 'd-m-Y H:i'
                    $data['rated_on'] = date('d-m-Y H:i', strtotime($rating_data[0]['created_at']));
                    $data['rate_updated_on'] = date('d-m-Y H:i', strtotime($rating_data[0]['updated_at']));
                    // Remove the original timestamp fields from response
                    unset($data['created_at']);
                    unset($data['updated_at']);
                    return response_helper(labels(RATING_SAVED, "Rating Saved"), false, remove_null_values($data), 200);
                } else {
                    return response_helper(labels(COULD_NOT_SAVE_RATINGS, "Could not save ratings"), true, [], 200);
                }
            } else {

                // NEW: Process rating images to delete for "rating images" only (ratings folder)
                $imagesToDelete = $this->getImagesToDeleteFromRequest($this->request, 'images_to_delete');

                $disk = fetch_current_file_manager();

                // Get current images from database
                $currentImages = json_decode($rd[0]['images'], true) ?? [];

                // Delete specified rating images before processing uploads
                if (!empty($imagesToDelete)) {
                    $deletionResults = $this->processRatingImageDeletion($imagesToDelete, $disk);

                    // Log deletion results
                    foreach ($deletionResults as $result) {
                        if ($result['result']['error']) {
                            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $result['url'] . " - " . $result['result']['message'], date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - update_rating()');
                        } else {
                            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $result['url'], date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - update_rating()');
                        }
                    }

                    // Update current images list by removing deleted images from database
                    foreach ($imagesToDelete as $imageToDelete) {
                        // Extract the filename from the URL to match against database entries
                        $parsedInfo = $this->parseRatingImageUrl($imageToDelete);
                        if ($parsedInfo['filename']) {
                            // Remove from current images array
                            $currentImages = array_filter($currentImages, function ($img) use ($parsedInfo) {
                                return !str_contains($img, $parsedInfo['filename']);
                            });
                        }
                    }
                    // Re-index array to avoid gaps
                    $currentImages = array_values($currentImages);
                }
                $rating_id = $rd[0]['id'];
                $rating = (isset($_POST['rating'])) ? $this->request->getPost('rating') : "";
                $comment = (isset($_POST['comment'])) ? $this->request->getPost('comment') : "";
                // When updating an existing rating, updated_at is automatically set by Service_ratings_model
                // This ensures consistent timezone usage matching created_at
                $data = [
                    'rating' => ($rating != "") ? $rating : $rd[0]['rating'],
                    'comment' => ($comment != "") ? $comment : $rd[0]['comment'],
                ];

                // Start with the current images (after deletions)
                $finalImages = $currentImages;
                $uploaded_images = $this->request->getFiles('images');
                $path = "public/uploads/ratings/";

                if (isset($uploaded_images['images'])) {
                    // Process new image uploads
                    foreach ($uploaded_images['images'] as $images) {
                        $validate_image = valid_image($images);
                        if ($validate_image == true) {
                            return response_helper(labels(INVALID_IMAGE, "Invalid Image"), true, []);
                        }
                        $file = $images;
                        if ($file) {
                            $upload_path = 'public/uploads/ratings/';
                            $error_message = labels(FAILED_TO_CREATE_RATINGS_FOLDERS, 'Failed to create ratings folders');
                            $result = upload_file($file, $upload_path, $error_message, 'ratings');
                            if ($result['error'] === false) {
                                $image = ($result['disk'] === "local_server")
                                    ? $upload_path . $result['file_name']
                                    : $result['file_name'];
                                // Add new image to the final images array
                                $finalImages[] = $image;
                            } else {
                                return ErrorResponse($result['message'], true, [], [], 200, csrf_token(), csrf_hash());
                            }
                        }
                    }
                }

                // Set the final images array (existing images after deletions + new uploads)
                $data['images'] = json_encode($finalImages);
                $updated_data = $ratings_model->update($rating_id, $data);
                $disk = fetch_current_file_manager();
                if ($updated_data) {
                    update_ratings($service_id, $rating);
                    // Process images to match the ratings list API format (array instead of string)
                    // If images exist, decode and format them; otherwise set to empty array
                    if (!empty($data['images'])) {
                        $images_array = json_decode($data['images'], true);
                        if (!empty($images_array)) {
                            foreach ($images_array as $key => $img) {
                                if ($disk == 'local_server') {
                                    $images_array[$key] = base_url($img);
                                } else if ($disk == "aws_s3") {
                                    $images_array[$key] = fetch_cloud_front_url('ratings', $img);
                                } else {
                                    $images_array[$key] = base_url($img);
                                }
                            }
                            $data['images'] = ($images_array);
                        } else {
                            // Set images to empty array if decoded result is empty
                            $data['images'] = [];
                        }
                    } else {
                        // Set images to empty array to match ratings list API format
                        $data['images'] = [];
                    }
                    // Send notifications to provider when customer updates a rating
                    // NotificationService handles FCM, Email, and SMS notifications using templates
                    // This unified approach replaces the old helper functions (send_custom_email, send_custom_sms)
                    try {
                        $customer_details = fetch_details('users', ['id' => $user_id]);
                        $partner_id_result = fetch_details('services', ['id' => $service_id], ['user_id']);
                        $provider_id = !empty($partner_id_result) ? $partner_id_result[0]['user_id'] : null;

                        if ($provider_id) {
                            // Fetch service details for template variables
                            $service_details = fetch_details('services', ['id' => $service_id], ['title']);
                            $service_title = !empty($service_details) ? $service_details[0]['title'] : '';

                            // Prepare context data for notification templates
                            // This context will be used to populate template variables like [[user_name]], [[rating]], [[service_title]], etc.
                            $notificationContext = [
                                'provider_id' => $provider_id,
                                'user_id' => $user_id, // Customer who gave the rating
                                'service_id' => $service_id,
                                'service_title' => $service_title,
                                'rating' => $rating,
                                'user_name' => !empty($customer_details) ? ($customer_details[0]['username'] ?? '') : ''
                            ];

                            // Queue all notifications (FCM, Email, SMS) to provider
                            // NotificationService automatically handles:
                            // - Translation of templates based on user language
                            // - Variable replacement in templates
                            // - Notification settings checking for each channel
                            // - Fetching user email/phone/FCM tokens
                            // - Unsubscribe status checking for email
                            $language = get_current_language_from_request();
                            queue_notification_service(
                                eventType: 'new_rating_given_by_customer',
                                recipients: ['user_id' => $provider_id],
                                context: $notificationContext,
                                options: [
                                    'channels' => ['fcm', 'email', 'sms'], // All channels handled by NotificationService
                                    'language' => $language,
                                    'platforms' => ['android', 'ios', 'provider_panel'] // Provider platforms for FCM
                                ]
                            );

                            // log_message('info', '[NEW_RATING_GIVEN_BY_CUSTOMER] Notification result (update): ' . json_encode($result));
                        }
                    } catch (\Throwable $notificationError) {
                        // Log error but don't fail the rating update
                        log_message('error', '[NEW_RATING_GIVEN_BY_CUSTOMER] Notification error trace (update): ' . $notificationError->getTraceAsString());
                    }
                    // Add service_id and user_id to response to match the add_rating API response format
                    // These fields are needed for consistency with the create rating response
                    $data['service_id'] = $rd[0]['service_id'] ?? $service_id;
                    $data['user_id'] = $user_id;
                    // Format dates to match the ratings list API response format
                    // Convert created_at to rated_on and updated_at to rate_updated_on
                    // Use the same date format as in Service_ratings_model: 'd-m-Y H:i'
                    // Get the original created_at from the database record for rated_on
                    $data['rated_on'] = $rd[0]['created_at'];
                    $data['rate_updated_on'] = $rd[0]['updated_at'];
                    // Remove the original timestamp fields from response
                    unset($data['updated_at']);
                    return response_helper(labels(RATING_UPDATED_SUCCESSFULLY, "Rating Updated Successfully"), false, remove_null_values($data), 200);
                } else {
                    return response_helper(labels(RATING_COULD_NOT_BE_UPDATED, "Rating couldn't be Updated"), true, [], 200);
                }
            }
        } catch (\Exception $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - add_rating()');
            return $this->response->setJSON($response);
        }
    }

    public function update_rating()
    {
        try {
            $validation = \Config\Services::validation();
            $ratings_model = new Service_ratings_model();
            $validation->setRules(
                [
                    'rating_id' => 'required',
                    'rating' => 'permit_empty',
                    'comment' => 'permit_empty',
                    'image' => 'permit_empty',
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
            $user_id = $this->user_details['id'];
            $rating_id = $this->request->getPost('rating_id');
            $ratings = has_rated($user_id, $rating_id);
            if ($ratings['error']) {
                return response_helper($ratings['message'], true, [], 200);
            }
            $rating = (isset($_POST['rating'])) ? $this->request->getPost('rating') : "";
            $comment = (isset($_POST['comment'])) ? $this->request->getPost('comment') : "";
            if ($rating > 5) {
                return response_helper(labels(CAN_NOT_RATE_MORE_THAN_5, "Can not rate More than 5"), true, [], 200);
            }
            // When updating an existing rating, updated_at is automatically set by Service_ratings_model
            // This ensures consistent timezone usage matching created_at
            $data = [
                'rating' => ($rating != "") ? $rating : $ratings['data'][0]['rating'],
                'comment' => ($comment != "") ? $comment : $ratings['data'][0]['comment'],
            ];
            $data['images'] = [];
            $uploaded_images = $this->request->getFiles('images');
            if (isset($uploaded_images['images'])) {
                if (isset($uploaded_images['images'])) {
                    foreach ($uploaded_images['images'] as $images) {
                        $validate_image = valid_image($images);
                        if ($validate_image == true) {
                            return response_helper(labels(INVALID_IMAGE, "Invalid Image"), true, []);
                        }
                        $file = $images;
                        if ($file) {
                            $upload_path = 'public/uploads/ratings/';
                            $error_message = labels(FAILED_TO_CREATE_RATINGS_FOLDERS, 'Failed to create ratings folders');
                            $result = upload_file($file, $upload_path, $error_message, 'ratings');
                            if ($result['error'] === false) {
                                $image = ($result['disk'] === "local_server")
                                    ? $upload_path . $result['file_name']
                                    : $result['file_name'];
                                array_push($data['images'], $image);
                            } else {
                                return ErrorResponse($result['message'], true, [], [], 200, csrf_token(), csrf_hash());
                            }
                        }
                    }
                    $data['images'] = json_encode($data['images']);
                }
            } else {
                $data['images'] = $ratings['data'][0]['images'];
            }
            $updated_data = $ratings_model->update($rating_id, $data);
            if ($updated_data) {
                return response_helper(labels(RANKING_UPDATED_SUCCESSFULLY, "Ranking Updated Successfully"), false, [], 200);
            } else {
                return response_helper(labels(RANKING_UPDATED_UNSUCCESSFUL, "Ranking Updated UnSuccessful"), true, [], 200);
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - update_rating()');
            return $this->response->setJSON($response);
        }
    }

    public function check_available_slot()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'partner_id' => 'required|numeric',
                    'date' => 'required|valid_date[Y-m-d]',
                    'time' => 'required',
                ]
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
            $partner_id = $this->request->getPost('partner_id');
            $date = $this->request->getPost('date');
            $time = $this->request->getPost('time');

            // Fix invalid time format - convert "12:40-00" to "12:40:00"
            if (preg_match('/^(\d{1,2}):(\d{2})-(\d{2})$/', $time, $matches)) {
                $time = $matches[1] . ':' . $matches[2] . ':' . $matches[3];
            } elseif (preg_match('/^(\d{1,2}):(\d{2})$/', $time, $matches)) {
                $time = $matches[1] . ':' . $matches[2] . ':00';
            }
            if ($this->request->getPost('order_id')) {
                if ($this->request->getPost('custom_job_request_id')) {
                    $custom_job_data = fetch_details('partner_bids', ['partner_id' => $this->request->getPost('partner_id'), 'custom_job_request_id' => $this->request->getPost('custom_job_request_id')]);
                    if (empty($custom_job_data)) {
                        return response_helper(labels(THERE_IS_NO_DATA, "There is no data"), true);
                    }
                    $service_total_duration = $custom_job_data[0]['duration'];
                } else {
                    $order = fetch_details('order_services', ['order_id' => $this->request->getPost('order_id')]);
                    $service_ids = [];
                    foreach ($order as $row) {
                        $service_ids[] = $row['service_id'];
                    }
                    $service_total_duration = 0;
                    foreach ($service_ids as $row) {
                        $service_data = fetch_details('services', ['id' => $row])[0];
                        $service_total_duration = $service_total_duration + $service_data['duration'];
                    }
                }
            } else if ($this->request->getPost('custom_job_request_id')) {
                $custom_job_data = fetch_details('partner_bids', ['partner_id' => $this->request->getPost('partner_id'), 'custom_job_request_id' => $this->request->getPost('custom_job_request_id')]);
                if (empty($custom_job_data)) {
                    return response_helper(labels(THERE_IS_NO_DATA, "There is no data"), true);
                }
                $service_total_duration = $custom_job_data[0]['duration'];
            } else {
                if ($this->request->getPost('is_reorder') == 1) {
                    $cart_data = fetch_cart(true, $this->user_details['id'], '', 0, 0, 'c.id', 'Desc', [], [], 'yes', $this->request->getPost('order_id'));
                } else {
                    $cart_data = fetch_cart(true, $this->user_details['id']);
                }
                if (empty($cart_data)) {
                    return response_helper(labels(PLEASE_ADD_SOME_SERVICE_IN_CART, "Please add some service in cart"), true);
                }
                $service_total_duration = 0;
                $service_duration = 0;
                foreach ($cart_data['data'] as $main_data) {
                    $service_duration = ($main_data['servic_details']['duration']) * $main_data['qty'];
                    $service_total_duration = $service_total_duration + $service_duration;
                }
            }
            $data = checkPartnerAvailability($partner_id, $date . ' ' . $time, $service_total_duration, $date, $time);
            return $this->response->setJSON($data);
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - check_available_slot()');
            return $this->response->setJSON($response);
        }
    }

    public function razorpay_create_order()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'order_id' => 'required|numeric',
                ]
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
            $order_id = $this->request->getPost('order_id');
            if ($this->request->getPost('order_id') && !empty($this->request->getPost('order_id'))) {
                $where['o.id'] = $this->request->getPost('order_id');
            }
            $orders = new Orders_model();
            $order_detail = $orders->list(true, "", null, null, "", "", $where);
            $settings = get_settings('payment_gateways_settings', true);
            if (!empty($order_detail) && !empty($settings)) {
                if ($this->request->getVar('is_additional_charge') == 1) {
                    $price = $order_detail['data'][0]['total_additional_charge'];
                } else {
                    $price = $order_detail['data'][0]['final_total'];
                }
                $currency = $settings['razorpay_currency'];

                $amount = intval($price * 100);
                $create_order = $this->razorpay->create_order($amount, $order_id, $currency);
                if (!empty($create_order)) {
                    $response = [
                        'error' => false,
                        'message' => labels(RAZORPAY_ORDER_CREATED, 'razorpay order created'),
                        'data' => $create_order,
                    ];
                } else {
                    $response = [
                        'error' => true,
                        'message' => labels(RAZORPAY_ORDER_NOT_CREATED, 'razorpay order not created'),
                        'data' => [],
                    ];
                }
            } else {
                $response = [
                    'error' => true,
                    'message' => labels(DETAILS_NOT_FOUND, 'details not found'),
                    'data' => [],
                ];
            }
            return $this->response->setJSON($response);
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - razorpay_create_order()');
            return $this->response->setJSON($response);
        }
    }

    /**
     * Create Stripe PaymentIntent for an order (and optionally for additional charges).
     *
     * Required:
     * - order_id (POST)
     *
     * Optional:
     * - transaction_id (POST) => when present, we treat this as "additional charges" payment
     *   and we attach `additional_charges_transaction_id` into Stripe metadata so the Stripe
     *   webhook can update the correct `transactions` row (same flow as Xendit/Paystack/etc).
     *
     * Notes:
     * - Stripe amount must be in minor units; use `StripeMoney` for correct conversion.
     * - Currency is taken from `payment_gateways_settings.stripe_currency`.
     */
    public function create_stripe_payment_intent()
    {
        try {
            $validation = \Config\Services::validation();

            $transaction_id_raw = $this->request->getPost('transaction_id');

            // Conditional validation
            $rules = [
                'transaction_id' => 'permit_empty|numeric',
            ];

            if (empty($transaction_id_raw)) {
                $rules['order_id'] = 'required|numeric';
            } else {
                $rules['order_id'] = 'permit_empty|numeric';
            }

            $validation->setRules($rules);

            if (!$validation->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => $validation->getErrors(),
                    'data' => [],
                ]);
            }

            $order_id = (int) $this->request->getPost('order_id');
            $transaction_id = !empty($transaction_id_raw) ? (int) $transaction_id_raw : null;

            // =========================
            // If transaction_id exists → derive order_id
            // =========================
            if (!empty($transaction_id)) {
                $tx = fetch_details('transactions', [
                    'id' => $transaction_id,
                    'user_id' => $this->user_details['id'] ?? 0,
                ]);

                if (empty($tx)) {
                    return $this->response->setJSON([
                        'error' => true,
                        'message' => labels(DETAILS_NOT_FOUND, 'details not found'),
                        'data' => [],
                    ]);
                }

                $order_id = (int) $tx[0]['order_id'];
            }

            // =========================
            // Fetch order
            // =========================
            $orders = new Orders_model();
            $where = [
                'o.id' => $order_id,
                'o.user_id' => $this->user_details['id'] ?? 0,
            ];

            $order_detail = $orders->list(true, "", null, null, "", "", $where);

            $settings = get_settings('payment_gateways_settings', true);

            if (empty($order_detail) || empty($order_detail['data'][0]) || empty($settings)) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels(DETAILS_NOT_FOUND, 'details not found'),
                    'data' => [],
                ]);
            }

            // =========================
            // Currency
            // =========================
            $currency = $settings['stripe_currency'] ?? 'USD';

            // =========================
            // Decide amount
            // =========================
            $is_additional_charge = !empty($transaction_id);

            if ($is_additional_charge) {
                $price = $order_detail['data'][0]['total_additional_charge'] ?? 0;
            } else {
                $price = $order_detail['data'][0]['final_total'] ?? 0;
            }

            if (!is_numeric($price) || (float) $price <= 0) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels(DETAILS_NOT_FOUND, 'details not found'),
                    'data' => [],
                ]);
            }

            $amount_minor = StripeMoney::toMinorUnits($price, $currency);

            // =========================
            // Metadata
            // =========================
            $metadata = [
                'order_id' => (string) $order_id,
                'user_id' => (string) ($this->user_details['id'] ?? 0),
            ];

            if ($is_additional_charge) {
                $metadata['additional_charges_transaction_id'] = (string) $transaction_id;
            }

            $company_title = getTranslatedSetting('general_settings', 'company_title');

            $description = $is_additional_charge
                ? 'Payment for additional charges - Order #' . $order_id . ' on ' . $company_title
                : 'Payment for Order #' . $order_id . ' on ' . $company_title;

            // =========================
            // Create Stripe Intent
            // =========================
            $intent = $this->stripe->create_payment_intent([
                'amount' => $amount_minor,
                'metadata' => $metadata,
                'description' => $description,
            ]);

            if (isset($intent['error']) || empty($intent['client_secret'])) {
                $message = $intent['error']['message'] ?? labels(SOMETHING_WENT_WRONG, 'Something went wrong');

                return $this->response->setJSON([
                    'error' => true,
                    'message' => $message,
                    'data' => $intent,
                ]);
            }

            return $this->response->setJSON([
                'error' => false,
                'message' => labels(DATA_FETCHED_SUCCESSFULLY, 'Stripe payment intent created'),
                'data' => $intent,
            ]);
        } catch (\Throwable $th) {

            log_the_responce(
                $this->request->header('Authorization') .
                    ' Params :: ' . json_encode($_POST) .
                    ' Issue => ' . $th->getMessage(),
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - create_stripe_payment_intent()'
            );

            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
                'data' => [],
            ]);
        }
    }


    /**
     * Get Stripe PaymentIntent status/details.
     *
     * This is an SDK + library based alternative to:
     * POST https://api.stripe.com/v1/payment_intents/{payment_intent_id}
     *
     * Required:
     * - payment_intent_id (POST)
     *
     * Returns:
     * - Full Stripe PaymentIntent payload as returned by the SDK wrapper.
     */
    public function get_stripe_payment_status()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules([
                'payment_intent_id' => 'required',
            ]);

            if (!$validation->withRequest($this->request)->run()) {
                $errors = $validation->getErrors();
                return $this->response->setJSON([
                    'error' => true,
                    'message' => $errors,
                    'data' => [],
                ]);
            }

            $payment_intent_id = (string) $this->request->getPost('payment_intent_id');
            $intent = $this->stripe->get_payment_intent($payment_intent_id);

            if (isset($intent['error'])) {
                $message = $intent['error']['message'] ?? labels(SOMETHING_WENT_WRONG, 'Something went wrong');
                return $this->response->setJSON([
                    'error' => true,
                    'message' => $message,
                    'data' => $intent,
                ]);
            }

            return $this->response->setJSON([
                'error' => false,
                'message' => labels(DATA_FETCHED_SUCCESSFULLY, 'Stripe payment intent fetched'),
                'data' => $intent,
            ]);
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce(
                $this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th,
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_stripe_payment_status()'
            );
            return $this->response->setJSON($response);
        }
    }

    public function update_service_status()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'service_id' => 'required|numeric',
                    'status' => 'required',
                ]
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
            $order_id = $this->request->getPost('order_id');
            $service_id = $this->request->getPost('service_id');
            $status = strtolower($this->request->getPost('status'));
            $all_status = ['pending', 'awaiting', 'confirmed', 'rescheduled', 'cancelled', 'completed'];
            if (in_array(strtolower($status), $all_status)) {
                $res = update_details(['status' => $status], ['service_id' => $service_id, 'order_id' => $order_id], 'order_services');
                $data = fetch_details('order_services', ['service_id' => $service_id, 'order_id' => $order_id]);
                if ($res) {
                    $response = [
                        'error' => false,
                        'message' => labels(SERVICE_STATUS_UPDATED_SUCCESSFULLY, 'Service status updated successfully!'),
                        'data' => $data,
                    ];
                    return $this->response->setJSON($response);
                } else {
                    $response = [
                        'error' => true,
                        'message' => labels(SERVICE_STATUS_CANT_BE_CHANGED, 'Service status cant be changed!'),
                        'data' => [],
                    ];
                    return $this->response->setJSON($response);
                }
            } else {
                $response = [
                    'error' => true,
                    'message' => labels(PLEASE_ENTER_VALID_STATUS, 'Please enter valid status!'),
                    'data' => [],
                ];
                return $this->response->setJSON($response);
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - update_service_status()');
            return $this->response->setJSON($response);
        }
    }

    public function get_faqs()
    {
        try {
            // Get language code from request header
            $requested_language = get_current_language_from_request();
            $default_language = get_default_language();

            $Faqs_model = new Faqs_model();
            $TranslatedFaqsModel = new \App\Models\TranslatedFaqsModel();

            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 10;
            $offset = ($this->request->getPost('offset') && !empty($this->request->getPost('offset'))) ? $this->request->getPost('offset') : 0;
            $sort = ($this->request->getPost('sort') && !empty($this->request->getPost('soft'))) ? $this->request->getPost('sort') : 'id';
            $order = ($this->request->getPost('order') && !empty($this->request->getPost('order'))) ? $this->request->getPost('order') : 'ASC';
            $search = ($this->request->getPost('search') && !empty($this->request->getPost('search'))) ? $this->request->getPost('search') : '';

            // Get base FAQ data
            $data = $Faqs_model->list(true, $search, $limit, $offset, $sort, $order);

            if (!empty($data['data'])) {
                // Get all FAQ IDs for batch translation lookup
                $faq_ids = array_column($data['data'], 'id');

                // Initialize translation lookup array
                $translation_lookup = [];

                // Try to fetch translations if translation table exists (backward compatibility)
                try {
                    $db = \Config\Database::connect();
                    $builder = $db->table('translated_faq_details');

                    // Get unique language codes to avoid duplicates
                    $language_codes = array_unique([$default_language, $requested_language]);

                    $translations = $builder->select('faq_id, language_code, question, answer')
                        ->whereIn('faq_id', $faq_ids)
                        ->whereIn('language_code', $language_codes)
                        ->get()
                        ->getResultArray();

                    // Organize translations by FAQ ID and language for easy lookup
                    foreach ($translations as $translation) {
                        // Ensure FAQ ID is treated as integer for consistent array key matching
                        $faq_id_key = (int)$translation['faq_id'];
                        $translation_lookup[$faq_id_key][$translation['language_code']] = [
                            'question' => $translation['question'],
                            'answer' => $translation['answer']
                        ];
                    }
                } catch (\Exception $e) {
                    // Translation table doesn't exist yet, continue without translations
                    log_message('debug', 'Translation table not found, using main table values only. Error: ' . $e->getMessage());
                }

                // Process each FAQ to add translation support
                $processed_data = [];

                foreach ($data['data'] as $faq) {
                    $faq_id = $faq['id'];

                    // Get translations from lookup (avoid individual database queries)
                    $default_translation = isset($translation_lookup[$faq_id][$default_language])
                        ? $translation_lookup[$faq_id][$default_language]
                        : null;
                    $requested_translation = isset($translation_lookup[$faq_id][$requested_language])
                        ? $translation_lookup[$faq_id][$requested_language]
                        : null;

                    // Build response with proper fallback logic
                    $processed_faq = [
                        'id' => $faq['id'],
                        'status' => $faq['status'],
                        'created_at' => $faq['created_at']
                    ];

                    // Question field: Always use default language translation or fallback to main table
                    // This ensures consistent default language content in the main question field
                    if ($default_translation && !empty($default_translation['question'])) {
                        $processed_faq['question'] = $default_translation['question'];
                    } else {
                        $processed_faq['question'] = $faq['question'];
                    }

                    // Answer field: Always use default language translation or fallback to main table
                    // This ensures consistent default language content in the main answer field
                    if ($default_translation && !empty($default_translation['answer'])) {
                        $processed_faq['answer'] = $default_translation['answer'];
                    } else {
                        $processed_faq['answer'] = $faq['answer'];
                    }

                    // Translated question: Fallback hierarchy for requested language
                    // 1. Requested language translation (if exists and not empty)
                    // 2. Default language translation (if exists and not empty)
                    // 3. Main table value (final fallback)
                    if ($requested_translation && !empty($requested_translation['question'])) {
                        $processed_faq['translated_question'] = $requested_translation['question'];
                    } elseif ($default_translation && !empty($default_translation['question'])) {
                        $processed_faq['translated_question'] = $default_translation['question'];
                    } else {
                        $processed_faq['translated_question'] = $faq['question'];
                    }

                    // Translated answer: Fallback hierarchy for requested language
                    // 1. Requested language translation (if exists and not empty)
                    // 2. Default language translation (if exists and not empty)
                    // 3. Main table value (final fallback)
                    if ($requested_translation && !empty($requested_translation['answer'])) {
                        $processed_faq['translated_answer'] = $requested_translation['answer'];
                    } elseif ($default_translation && !empty($default_translation['answer'])) {
                        $processed_faq['translated_answer'] = $default_translation['answer'];
                    } else {
                        $processed_faq['translated_answer'] = $faq['answer'];
                    }

                    $processed_data[] = $processed_faq;
                }

                return response_helper(labels(FAQS_FETCHED_SUCCESSFULLY, 'faqs fetched successfully'), false, remove_null_values($processed_data), 200, ['total' => $data['total']]);
            } else {
                return response_helper(labels(FAQS_NOT_FOUND, 'faqs not found'), false, [], 200, ['total' => 0]);
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_faqs()');
            return $this->response->setJSON($response);
        }
    }

    public function provider_check_availability()
    {
        try {
            $db = \Config\Database::connect();
            $customer_latitude = $this->request->getPost('latitude');
            $customer_longitude = $this->request->getPost('longitude');
            $settings = get_settings('general_settings', true);
            $general_settings = fetch_details('settings', ['variable' => 'general_settings']);
            $builder = $db->table('users u');
            $sql_distance = $having = '';
            $distance = $settings['max_serviceable_distance'];
            if ($this->request->getPost('is_checkout_process') == '1') {
                $limit = $this->request->getPost('limit') ?: 10;
                $offset = $this->request->getPost('offset') ?: 0;
                $sort = $this->request->getPost('sort') ?: 'id';
                $order = $this->request->getPost('order') ?: 'ASC';
                $search = $this->request->getPost('search') ?: '';
                $where = [];
                if (!empty($this->request->getPost('order_id'))) {
                    $order_details = fetch_details('orders', ['id' => ($this->request->getPost('order_id')), 'user_id' => $this->user_details['id']]);
                } else {
                    $cart_details = fetch_cart(true, $this->user_details['id'], $search, $limit, $offset, $sort, $order, $where);
                }

                if (!empty($this->request->getPost('order_id'))) {
                    $provider_data = fetch_details('users', ['id' => $order_details[0]['partner_id']]);
                } else if (!empty($this->request->getPost('custom_job_request_id'))) {
                    $provider_data = fetch_details('users', ['id' => $this->request->getPost('bidder_id')]);
                } else {
                    // print_r($cart_details);
                    // exit;
                    $provider_data = fetch_details('users', ['id' => $cart_details['provider_id']]);
                }
                $provider_latitude = !empty($provider_data[0]['latitude']) ? $provider_data[0]['latitude'] : 0;
                $provider_longitude = !empty($provider_data[0]['longitude']) ? $provider_data[0]['longitude'] : 0;
                $provider_id = !empty($provider_data[0]['id']) ? $provider_data[0]['id'] : 0;

                $customer_longitude = (float) $customer_longitude; // Ensure it's a float
                $customer_latitude = (float) $customer_latitude;   // Ensure it's a float
                $partners = $builder->select("
                                            u.username,
                                            u.city,
                                            u.latitude,
                                            u.longitude,
                                            u.id,
                                            p.company_name,
                                            u.image,
                                            ST_DISTANCE_SPHERE(
                                                POINT(u.longitude, u.latitude), 
                                                POINT($customer_longitude, $customer_latitude)
                                            ) / 1000 AS distance
                                        ")
                    ->join('users_groups ug', 'ug.user_id = u.id')
                    ->join('partner_details p', 'p.partner_id = u.id')
                    ->where('p.is_approved', '1')
                    ->where('ug.group_id', '3')
                    ->where('u.id', $provider_id)
                    ->having('distance <', $distance)  // Fixed `having`
                    ->orderBy('distance')
                    ->get()
                    ->getResultArray();

                foreach ($partners as &$partner) {
                    if (!empty($partner['image'])) {
                        $partner['image'] = base_url() . '/' . $partner['image'];
                    }
                }
                if (!empty($partners)) {
                    $response = [
                        'error' => false,
                        'message' => labels(PROVIDER_IS_AVAILABLE, "Provider is available"),
                        "data" => $partners
                    ];
                } else {
                    $response = [
                        'error' => true,
                        'message' => labels(PROVIDER_IS_NOT_AVAILABLE, "Provider is not available"),
                    ];
                }
            } else {
                // Build the SELECT statement as a string to avoid Query Builder parsing issues with complex subqueries
                // This ensures the subquery is properly formatted and not mangled by CodeIgniter's Query Builder
                $selectString = "u.username, u.city, u.latitude, u.longitude, p.company_name, u.image, u.id, 
                    ST_DISTANCE_SPHERE(POINT({$customer_longitude}, {$customer_latitude}), POINT(u.longitude, u.latitude)) / 1000 as distance,
                    (SELECT COUNT(*) FROM orders o WHERE o.partner_id = u.id AND o.parent_id IS NULL AND o.created_at > ps.purchase_date AND (o.payment_status != 2 OR o.payment_status IS NULL)) as number_of_orders, 
                    ps.max_order_limit, ps.order_type";

                $partners = $builder->select($selectString)
                    ->join('users_groups ug', 'ug.user_id=u.id')
                    ->join('partner_subscriptions ps', 'ps.partner_id = u.id', 'left')
                    ->join('partner_details p', 'p.partner_id=u.id')
                    ->where('ps.status', 'active')
                    ->where('ug.group_id', '3')
                    ->having('(number_of_orders < max_order_limit OR number_of_orders = 0 OR order_type = "unlimited")')
                    ->having('distance < ' . $distance)
                    ->orderBy('distance')
                    ->get()->getResultArray();
                foreach ($partners as &$partner) {
                    // Add translation support for partner company names
                    if (!empty($partner['id'])) {
                        $partnerData = [
                            'company_name' => $partner['company_name'] ?? '',
                            'about' => '',
                            'long_description' => '',
                            'username' => $partner['username'] ?? ''
                        ];
                        $translatedData = $this->getTranslatedPartnerData($partner['id'], $partnerData);
                        $partner['company_name'] = $translatedData['company_name'];
                        $partner['translated_company_name'] = $translatedData['translated_company_name'] ?? $translatedData['company_name'];
                        $partner['translated_username'] = $translatedData['translated_username'] ?? $translatedData['username'];
                    }

                    if (!empty($partner['image'])) {
                        $partner['image'] = base_url() . '/' . $partner['image'];
                    }
                }
                if (!empty($partners)) {
                    $response = [
                        'error' => false,
                        'message' => labels(PROVIDERS_ARE_AVAILABLE, "Providers are available"),
                        "data" => $partners
                    ];
                } else {
                    $response = [
                        'error' => true,
                        'message' => labels(PROVIDERS_ARE_NOT_AVAILABLE, "Providers are not available"),
                    ];
                }
            }
            return $this->response->setJSON($response);
        } catch (\Exception $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - provider_check_availability()');
            return $this->response->setJSON($response);
        }
    }

    public function invoice_download()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'order_id' => ['rules' => 'required', 'errors' => ['required' => labels('order_id_is_required', 'Order ID is required')]],
                ]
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
            $order_id = $this->request->getPost('order_id');
            $userId = $this->user_details['id'];

            $ordersModel = new Orders_model();
            $partnersModel = new Partners_model();
            $usersModel = new Users_model();

            $orders  = $ordersModel->where('id', $order_id)->where('user_id', $userId)->get()->getResultArray();
            if (isset($orders) && empty($orders)) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels(NO_ORDER_FOUND, 'No Order Found'),
                    'data' => []
                ]);
            }
            $orderDetails = $ordersModel->invoice($order_id)['order'];
            $partnerId = $orderDetails['partner_id'];
            $partnerDetails = $partnersModel->from('partner_details pd')->select('pd.company_name, pd.address, u.email, u.phone, u.image')->join('users u', 'u.id = pd.partner_id')->where('pd.partner_id', $partnerId)->get()->getResultArray();

            // Add translation support for partner details in invoice
            if (!empty($partnerDetails[0])) {
                $translatedData = get_translated_partner_field(partnerId: $partnerId, fieldName: 'company_name', defaultValue: $partnerDetails[0]['company_name']);
                $partnerDetails[0]['translated_company_name'] = $translatedData;

                $partnerDetails[0]['image'] = (!empty($partnerDetails[0]['image']) && file_exists(FCPATH . 'public/backend/assets/profiles/' . basename($partnerDetails[0]['image']))) ? base_url('public/backend/assets/profiles/' . basename($partnerDetails[0]['image'])) : '';
            }

            $userDetails = $usersModel->where('id', $userId)->get()->getResultArray();

            $settings = get_settings('general_settings', true);

            $this->data['currency'] = $settings['currency'];
            $this->data['order'] = $orderDetails;
            $this->data['partner_details'] = $partnerDetails[0];
            $this->data['user_details'] = $userDetails[0];
            $this->data['data'] = $settings;

            $currency = $settings['currency'];
            $services = $orderDetails['services'];
            $total =  count($services);

            if (!empty($orderDetails)) {
                $i = 0;
                // Use stored values from order_services: tax_amount stored per unit, no recalculation
                $sum_net_amount = 0;
                $sum_tax_amount = 0;

                foreach ($services as &$service) {
                    $original_price = (float) ($service['price'] ?? 0);
                    $discount_price = (float) ($service['discount_price'] ?? 0);
                    $qty = (int) ($service['quantity'] ?? 1);
                    $currency_symbol = $currency;

                    // Use stored tax_amount from service (per unit); line tax = tax_amount * quantity
                    $stored_tax = (float) ($service['tax_amount'] ?? 0);
                    $line_tax = $stored_tax * $qty;

                    // Unit price (discounted or original); line net = unit price * qty
                    $unitPrice = ($discount_price > 0) ? $discount_price : $original_price;
                    $line_net = $unitPrice * $qty;

                    $sum_net_amount += $service['tax_type'] == 'included' ? $line_net - $line_tax : $service['sub_total'] - $line_tax;
                    $sum_tax_amount += $line_tax;

                    $rows[$i] = [
                        'service_title' => ucwords($service['service_title']),
                        'price' => $currency_symbol . number_format($original_price, 2, '.', ''),
                        'discount' => ($discount_price == 0) ? $currency_symbol . "0.00" : $currency_symbol . number_format(($original_price - $discount_price), 2, '.', ''),
                        'net_amount' => $currency_symbol . number_format($unitPrice, 2, '.', ''),
                        'tax' => ($service['tax_percentage'] ?? '') . '%',
                        'tax_amount' => $currency_symbol . number_format($line_tax, 2, '.', ''),
                        'subtotal' => $currency_symbol . number_format($service['sub_total'], 2, '.', '')
                    ];
                    $i++;
                }

                $array['total'] = $total;
                $array['rows'] = $rows;

                // Order totals: total = sub_total_without_tax, tax = sum of stored tax_amount
                $this->data['order']['total'] = number_format($sum_net_amount, 2, '.', '');
                $this->data['order']['tax'] = number_format($sum_tax_amount, 2, '.', '');
                // sub_total (incl. tax) and overall_amount for consistency with fetch_cart
                $sub_total_incl_tax = $sum_net_amount + $sum_tax_amount;
                $visiting_charges = (float) ($orderDetails['visiting_charges'] ?? 0);
                $this->data['order']['sub_total'] = number_format($sub_total_incl_tax, 2, '.', '');
                $this->data['order']['overall_amount'] = number_format($sub_total_incl_tax + $visiting_charges, 2, '.', '');
                $this->data['rows'] = $rows;
                $this->data['currency'] = $currency;
                try {
                    $html =  view('backend/admin/pages/invoice_from_api', $this->data);
                    $path = "public/uploads/";
                    $mpdf = new \Mpdf\Mpdf([
                        'tempDir' => $path,
                        'defaultFont' => 'dejavusans',
                        'mode' => 'utf-8',
                    ]);
                    $stylesheet = file_get_contents('public/backend/assets/css/vendor/bootstrap-table.css');
                    $mpdf->WriteHTML($stylesheet, 1); // CSS Script goes here.
                    $mpdf->WriteHTML($html);
                    $this->response->setHeader("Content-Type", "application/pdf");
                    $mpdf->Output('order-ID-' . $orderDetails['id'] . "-invoice.pdf", 'I');
                } catch (\Mpdf\MpdfException $e) {
                    print "Creating an mPDF object failed";
                    log_message('error', 'Creating an mPDF object failed with: ' . $e->getMessage());
                }
            } else {
            }
        } catch (\Exception $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - invoice_download()');
            return $this->response->setJSON($response);
        }
    }

    public function get_paypal_link()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'user_id' => 'required|numeric',
                    'order_id' => 'required',
                    'amount' => 'required',
                ]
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
            $user_id = $_POST['user_id'];
            $order_id = $_POST['order_id'];
            $amount = $_POST['amount'];
            $response = [
                'error' => false,
                'message' => labels(ORDER_DETAIL_FOUNDED, 'Order Detail Founded !'),
                'data' => base_url('/api/v1/paypal_transaction_webview?' . 'user_id=' . $user_id . '&order_id=' . $order_id . '&amount=' . intval($amount)),
            ];
            $token = $this->paypal_lib->generate_token();
            return $this->response->setJSON($token);
            print_r($token);
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_paypal_link()');
            return $this->response->setJSON($response);
        }
    }

    public function paypal_transaction_webview()
    {
        try {
            header("Content-Type: html");
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'user_id' => 'required|numeric',
                    'order_id' => 'required',
                    'amount' => 'required',
                ]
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
            $user_id = $_GET['user_id'];
            $order_id = $_GET['order_id'];
            $amount = $_GET['amount'];
            $user = fetch_details('users', ['id' => $user_id]);
            if (empty($user)) {
                echo labels(USER_NOT_FOUND, "user not found");
                return false;
            }
            $order_res = fetch_details('orders', ['id' => $order_id]);
            $data['user'] = $user[0];
            // $data['order'] = $order_res[0];
            $data['payment_type'] = "paypal";
            $encryption = order_encrypt($user_id, $amount, $order_id);
            if (!empty($order_res)) {
                // $data['user'] = $user[0];
                $data['order'] = $order_res[0];
                // $data['payment_type'] = "paypal";
                // $returnURL = base_url() . '/api/v1/app_payment_status';
                // Set variables for paypal form
                $payment_gateways_settings = get_settings('payment_gateways_settings', true);

                // Return URL (success)
                if ($payment_gateways_settings['paypal_website_url'] != "") {
                    // $return_url = $payment_gateways_settings['paypal_website_url'] . "/payment-status?order_id=" . $this->request->getVar('order_id');
                    $return_url = $payment_gateways_settings['paypal_website_url'] . "/payment-status?order_id=" . $this->request->getVar('order_id') . "&payment_status=success";
                } else {
                    // $return_url =  base_url() . '/api/v1/app_payment_status';
                    $return_url = base_url() . '/api/v1/app_payment_status?order_id=' . $encryption . '&payment_status=success';
                }

                // Return URL (cancelled/failed)
                if ($payment_gateways_settings['paypal_website_url'] != "") {
                    // $cancel_url = $payment_gateways_settings['paypal_website_url'] . "/payment-status?order_id=" . $this->request->getVar('order_id');
                    $cancel_url = $payment_gateways_settings['paypal_website_url'] . "/payment-status?order_id=" . $this->request->getVar('order_id') . "&payment_status=cancelled";
                } else {
                    // $cancel_url = base_url() . '/api/v1/app_payment_status?order_id=' . $encryption . '&payment_status=Failed';
                    $cancel_url = base_url() . '/api/v1/app_payment_status?order_id=' . $encryption . '&payment_status=cancelled';
                }
                // $cancelURL = base_url() . '/api/v1/app_payment_status?order_id=' . $encryption . '&payment_status=Failed';

                $notifyURL = base_url() . 'api/webhooks/paypal';
                // $notifyURL = 'https://webhook.site/98f5baf3-83d8-46bb-8d61-9de3e2844115';
                $txn_id = time() . "-" . rand();

                // Get current user ID from the session
                $userID = $data['user']['id'];
                $order_id = $data['order']['id'];
                $payeremail = $data['user']['email'];

                // $this->paypal_lib->add_field('return', $returnURL);
                $this->paypal_lib->add_field('return', $return_url);
                // $this->paypal_lib->add_field('cancel_return', $cancelURL);
                $this->paypal_lib->add_field('cancel_return', $cancel_url);
                $this->paypal_lib->add_field('notify_url', $notifyURL);
                $this->paypal_lib->add_field('item_name', 'Test');

                if (isset($_GET['additional_charges_transaction_id'])) {
                    $this->paypal_lib->add_field('custom', $userID . '|' . $payeremail . '|' . $_GET['additional_charges_transaction_id']);
                } else {
                    $this->paypal_lib->add_field('custom', $userID . '|' . $payeremail);
                }

                $this->paypal_lib->add_field('item_number', $order_id);
                $this->paypal_lib->add_field('amount', $amount);
                // Render paypal form
                $this->paypal_lib->paypal_auto_form();
            } else {
                $data['user'] = $user[0];
                $data['payment_type'] = "paypal";
                // Set variables for paypal form
                $returnURL = base_url() . '/api/v1/app_payment_status';
                $cancelURL = base_url() . '/api/v1/app_payment_status';
                $notifyURL = base_url() . '/api/webhooks/paypal';
                $txn_id = time() . "-" . rand();
                // Get current user ID from the session
                $userID = $data['user']['id'];
                $order_id = $order_id;
                $payeremail = $data['user']['email'];
                $this->paypal_lib->add_field('return', $returnURL);
                $this->paypal_lib->add_field('cancel_return', $cancelURL);
                $this->paypal_lib->add_field('notify_url', $notifyURL);
                $this->paypal_lib->add_field('item_name', 'Online shopping');
                if (isset($_GET['additional_charges_transaction_id'])) {
                    $this->paypal_lib->add_field('custom', $userID . '|' . $payeremail . '|' . $_GET['additional_charges_transaction_id']);
                } else {
                    $this->paypal_lib->add_field('custom', $userID . '|' . $payeremail);
                }
                $this->paypal_lib->add_field('item_number', $order_id);
                $this->paypal_lib->add_field('amount', $amount);
                // Render paypal form7
                $this->paypal_lib->paypal_auto_form();
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - paypal_transaction_webview()');
            return $this->response->setJSON($response);
        }
    }

    public function app_payment_status()
    {
        try {
            $paypalInfo = $_GET;
            if (!empty($paypalInfo) && isset($_GET['st']) && strtolower($_GET['st']) == "completed") {
                $response['error'] = false;
                $response['message'] = labels(PAYMENT_COMPLETED_SUCCESSFULLY, "Payment Completed Successfully");
                $response['data'] = $paypalInfo;
                $response['payment_status'] = "Completed";
            } elseif (!empty($paypalInfo) && isset($_GET['st']) && strtolower($_GET['st']) == "authorized") {
                $response['error'] = false;
                $response['message'] = labels(YOUR_PAYMENT_IS_HAS_BEEN_AUTHORIZED_SUCCESSFULLY_WE_WILL_CAPTURE_YOUR_TRANSACTION_WITHIN_30_MINUTES_ONCE_WE_PROCESS_YOUR_ORDER_AFTER_SUCCESSFUL_CAPTURE_COINS_WILL_BE_CREDITED_AUTOMATICALLY, "Your payment is has been Authorized successfully. We will capture your transaction within 30 minutes, once we process your order. After successful capture coins wil be credited automatically.");
                $response['data'] = $paypalInfo;
            } elseif (!empty($paypalInfo) && isset($_GET['st']) && strtolower($_GET['st']) == "Pending") {
                $response['error'] = false;
                $response['message'] = labels(YOUR_PAYMENT_IS_PENDING_AND_IS_UNDER_PROCESS_WE_WILL_NOTIFY_YOU_ONCE_THE_STATUS_IS_UPDATED, "Your payment is pending and is under process. We will notify you once the status is updated.");
                $response['data'] = $paypalInfo;
                $response['payment_status'] = "Pending";
            } else {
                $order_id = order_decrypt($_GET['order_id']);
                update_details(['payment_status' => 2], ['id' => $order_id[2]], 'orders');
                update_details(['status' => 'cancelled'], ['id' => $order_id[2]], 'orders');
                $data = [
                    'transaction_type' => 'transaction',
                    'user_id' => $order_id[0],
                    'partner_id' => "",
                    'order_id' => $order_id[2],
                    'type' => 'paypal',
                    'txn_id' => "",
                    'amount' => $order_id[1],
                    'status' => 'failed',
                    'currency_code' => "",
                    'message' => 'Booking is cancelled',
                ];
                $insert_id = add_transaction($data);
                $response['error'] = true;
                $response['message'] = labels(PAYMENT_CANCELLED_DECLINED, "Payment Cancelled / Declined");
                $response['payment_status'] = "Failed";
                $response['data'] = $_GET;
            }
            print_r(json_encode($response));
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - app_payment_status()');
            return $this->response->setJSON($response);
        }
    }

    public function checkAndUpdateSubscriptionStatus($partnerId)
    {
        try {
            $partnerSubscriptionModel = new Partner_subscription_model();
            $subscriptionData = $partnerSubscriptionModel
                ->where('partner_id', $partnerId)
                ->where('status', 'active')
                ->where('order_type', 'limited')
                ->where('price !=', 0)
                ->first();
            if (!$subscriptionData) {
                return;
            }
            // Use the proper counting function that excludes failed payments and cancelled orders
            // This function only counts orders with status 'started' or 'completed'
            // Failed payment orders (status='cancelled' or payment_status=2) are excluded
            $subscriptionCount = count_orders_towards_subscription_limit($partnerId, $subscriptionData['updated_at'], [], null);
            if ($subscriptionCount >= $subscriptionData['max_order_limit']) {
                $data['status'] = 'deactive';
                $where['partner_id'] = $partnerId;
                $where['status'] = 'active';
                update_details($data, $where, 'partner_subscriptions');
            }
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - checkAndUpdateSubscriptionStatus()');
            return $this->response->setJSON($response);
        }
    }

    public function verify_transaction()
    {
        $validation = service('validation');
        $validation->setRules([
            'order_id' => 'required|numeric',
        ]);
        if (!$validation->withRequest($this->request)->run()) {
            $errors = $validation->getErrors();
            $response = [
                'error' => true,
                'message' => $errors,
                'data' => [],
            ];
            return $this->response->setJSON($response);
        }
        $transaction_model = new Transaction_model();
        $order_id = (int) $this->request->getVar('order_id');
        $transaction = fetch_details('transactions', ['order_id' => $order_id, 'user_id' => $this->user_details['id']]);
        $settings = get_settings('payment_gateways_settings', true);
        if (!empty($transaction)) {
            $transaction_id = $transaction[0]['txn_id'];
            $payment_gateways = $transaction[0]['type'];
            if ($payment_gateways == 'razorpay') {
                $razorpay = new Razorpay;
                $credentials = $razorpay->get_credentials();
                $secret = $credentials['secret'];
                $api = new Api($credentials['key'], $secret);
                $data = $api->payment->fetch($transaction_id);
                $status = $data->status;
                if ($status == "captured") {
                    $cart_data = fetch_cart(true, $this->user_details['id']);
                    if (!empty($cart_data)) {
                        foreach ($cart_data['data'] as $row) {
                            delete_details(['id' => $row['id']], 'cart');
                        }
                    }
                    $response = [
                        'error' => true,
                        'message' => labels(VERIFIED, 'verified'),
                        'data' => [],
                    ];
                    return $this->response->setJSON($response);
                }
            }
            if ($payment_gateways == "paystack") {
                $curl = curl_init();
                curl_setopt_array($curl, array(
                    CURLOPT_URL => "https://api.paystack.co/transaction/verify/" . $transaction[0]['reference'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_ENCODING => "",
                    CURLOPT_MAXREDIRS => 10,
                    CURLOPT_TIMEOUT => 30,
                    CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                    CURLOPT_CUSTOMREQUEST => "GET",
                    CURLOPT_HTTPHEADER => array(
                        "Authorization: Bearer " . $settings['paystack_secret'],
                        "Cache-Control: no-cache",
                    ),
                ));
                $response = curl_exec($curl);
                $err = curl_error($curl);
                unset($curl);
                $response = [
                    'error' => false,
                    'message' => labels(VERIFIED, 'verified'),
                    'data' => json_decode($response),
                ];
                return $this->response->setJSON($response);
            }
            if ($payment_gateways == "paypal") {
                $curl = curl_init();
                curl_setopt_array($curl, array(
                    CURLOPT_URL => 'https://api-m.sandbox.paypal.com/v2/payments/captures/' . $transaction[0]['txn_id'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_ENCODING => '',
                    CURLOPT_MAXREDIRS => 10,
                    CURLOPT_TIMEOUT => 0,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                    CURLOPT_CUSTOMREQUEST => 'GET',
                    CURLOPT_HTTPHEADER => array(
                        'Authorization: Basic ' . base64_encode($settings['paypal_client_key'] . ':' . $settings['paypal_secret_key']),
                        'Content-Type: application/json',
                        'Cookie: l7_az=ccg14.slc'
                    ),
                ));
                $response1 = curl_exec($curl);
                unset($curl);
                $response = [
                    'error' => false,
                    'message' => labels(VERIFIED, 'verified'),
                    'data' => json_decode($response1),
                ];
                return $this->response->setJSON($response);
                echo $response;
            }
        }
    }

    public function contact_us_api()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'name' => 'required',
                    'subject' => 'required',
                    'message' => 'required',
                    'email' => 'required'
                ]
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
            $name = $_POST['name'];
            $subject = $_POST['subject'];
            $message = $_POST['message'];
            $email = $_POST['email'];
            $admin_contact_query = [
                'name' => $name,
                'subject' => $subject,
                'message' => $message,
                'email' => isset($email) ? $email : "0",
            ];
            insert_details($admin_contact_query, 'admin_contact_query');

            // Send notifications to admin users about the new query
            // Queue notifications using NotificationService for all channels (FCM, Email, SMS)
            try {
                $language = get_current_language_from_request();

                // Prepare context data for notification templates
                // Include logo for email templates
                $notificationContext = [
                    'customer_name' => $name,
                    'customer_email' => $email,
                    'query_subject' => $subject,
                    'query_message' => $message,
                    'include_logo' => true, // Include logo in email templates
                ];

                // Queue notifications to admin users (group_id = 1) via all channels
                queue_notification_service(
                    eventType: 'user_query_submitted',
                    recipients: [],
                    context: $notificationContext,
                    options: [
                        'user_groups' => [1], // Admin user group
                        'channels' => ['fcm', 'email', 'sms'], // All channels
                        'language' => $language,
                        'platforms' => ['admin_panel'] // Admin panel platform for FCM
                    ]
                );
                // log_message('info', '[USER_QUERY] Admin notification result: ' . json_encode($result));
            } catch (\Throwable $notificationError) {
                // Log error but don't fail the query submission
                log_message('error', '[USER_QUERY] Notification error trace: ' . $notificationError->getTraceAsString());
            }

            $response['error'] = false;
            $response['message'] = labels(QUERY_SEND_SUCCESSFULLY, "Query send successfully");
            $response['data'] = $admin_contact_query;
            return $this->response->setJSON($response);
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - contact_us_api()');
            return $this->response->setJSON($response);
        }
    }

    function search_services_providers()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules(
                [
                    'search' => 'required',
                    'latitude' => 'required',
                    'longitude' => 'required',
                    'type' => 'required'
                ]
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
            $search = $this->request->getPost('search') ?? '';
            $latitude = $this->request->getPost('latitude') ?? '';
            $longitude = $this->request->getPost('longitude') ?? '';
            $db = \Config\Database::connect();
            $limit = $this->request->getPost('limit') ?? '5';
            $offset = $this->request->getPost('offset') ?? '0';
            $type = $this->request->getPost('type');
            $data = [];
            if ($type == "provider") {
                $settings = get_settings('general_settings', true);
                if (($this->request->getPost('latitude') && !empty($this->request->getPost('latitude')) && ($this->request->getPost('longitude') && !empty($this->request->getPost('longitude'))))) {
                    $additional_data = [
                        'latitude' => $this->request->getPost('latitude'),
                        'longitude' => $this->request->getPost('longitude'),
                        'max_serviceable_distance' => $settings['max_serviceable_distance'],
                    ];
                }
                $is_latitude_set = "";
                if (isset($additional_data['latitude']) && !empty($additional_data['latitude'])) {
                    $latitude = $this->request->getPost('latitude');
                    $longitude = $this->request->getPost('longitude');
                    $is_latitude_set = " st_distance_sphere(POINT(' $longitude','$latitude'), POINT(`p`.`longitude`, `p`.`latitude` ))/1000  as distance";
                }
                $builder1 = $db->table('users u1');
                $partners1 = $builder1->select("
                    u1.username,
                    u1.city,
                    u1.latitude,
                    u1.longitude,
                    u1.id,
                    pc.minimum_order_amount,
                    pc.discount,
                    COALESCE(tpd.company_name, pd.company_name) AS company_name,
                    u1.image,
                    pd.banner,
                    pc.discount_type,
                    u1.id as partner_id,
                    pd.number_of_ratings as number_of_rating,
                    pd.ratings AS average_rating,
                    pd.ratings as ratings,
                    pd.at_doorstep,
                    pd.at_store,
                    pd.visiting_charges as visiting_charges,
                    pd.slug as provider_slug,
                    (SELECT COUNT(*) 
                        FROM orders o 
                        WHERE o.partner_id = u1.id AND o.parent_id IS NULL AND o.status='completed'
                    ) as number_of_orders,
                    ST_Distance_Sphere(
                        POINT($longitude, $latitude),
                        POINT(u1.longitude, u1.latitude)
                    )/1000 as distance
                ")
                    ->join('users_groups ug1', 'ug1.user_id = u1.id')
                    ->join('partner_details pd', 'pd.partner_id = u1.id')
                    ->join('translated_partner_details tpd', 'tpd.partner_id = pd.partner_id', 'left')
                    ->join('languages l', 'l.code = tpd.language_code AND l.is_default = 1', 'left')
                    ->join('services s', 's.user_id = pd.partner_id', 'left')
                    ->join('services_ratings sr', 'sr.service_id = s.id', 'left')
                    ->join('partner_subscriptions ps', 'ps.partner_id = u1.id')
                    ->join('promo_codes pc', 'pc.partner_id = u1.id', 'left')
                    ->where('ps.status', 'active')
                    ->where('pd.is_approved', '1')
                    ->where('ug1.group_id', '3')
                    ->groupBy('pd.partner_id')
                    ->having('distance < ' . $additional_data['max_serviceable_distance'])
                    ->orderBy('distance')
                    ->limit($limit, $offset);
                if ($search and $search != '') {
                    $searchWhere = [
                        '`pd.id`' => $search,
                        '`tpd.company_name`' => $search,
                        '`pd.company_name`' => $search,
                        '`pd.tax_name`' => $search,
                        '`pd.tax_number`' => $search,
                        '`pd.bank_name`' => $search,
                        '`pd.account_number`' => $search,
                        '`pd.account_name`' => $search,
                        '`pd.bank_code`' => $search,
                        '`pd.swift_code`' => $search,
                        '`pd.created_at`' => $search,
                        '`pd.updated_at`' => $search,
                        '`u1.username`' => $search,
                        '`tpd.username`' => $search,
                    ];

                    if (isset($searchWhere) && !empty($searchWhere)) {
                        $builder1->groupStart();
                        $builder1->orLike($searchWhere);
                        $builder1->groupEnd();
                    }
                }
                $partners1 = $builder1->get()->getResultArray();

                $disk = fetch_current_file_manager();
                for ($i = 0; $i < count($partners1); $i++) {
                    $partners1[$i]['upto'] = $partners1[$i]['minimum_order_amount'];
                    if (!empty($partners1[$i]['image'])) {
                        if ($disk == "local_server") {
                            $banner_image = (file_exists(FCPATH . 'public/backend/assets/profiles/' . $partners1[$i]['banner'])) ? base_url('public/backend/assets/profiles/' . $partners1[$i]['banner']) : ((file_exists(FCPATH . $partners1[$i]['banner'])) ? base_url($partners1[$i]['banner']) : ((!file_exists(FCPATH . "public/uploads/users/partners/" . $partners1[$i]['banner'])) ? base_url("public/backend/assets/profiles/default.png") : base_url("public/uploads/users/partners/" . $partners1[$i]['banner'])));
                        } else if ($disk == "aws_s3") {
                            $banner_image = fetch_cloud_front_url('banner', $partners1[$i]['banner']);
                        } else {
                            $banner_image =  (file_exists(FCPATH . 'public/backend/assets/profiles/' . $partners1[$i]['banner'])) ? base_url('public/backend/assets/profiles/' . $partners1[$i]['banner']) : ((file_exists(FCPATH . $partners1[$i]['banner'])) ? base_url($partners1[$i]['banner']) : ((!file_exists(FCPATH . "public/uploads/users/partners/" . $partners1[$i]['banner'])) ? base_url("public/backend/assets/profiles/default.png") : base_url("public/uploads/users/partners/" . $partners1[$i]['banner'])));
                        }
                        if ($disk == "local_server") {
                            $image = (file_exists(FCPATH . 'public/backend/assets/profiles/' . $partners1[$i]['image'])) ? base_url('public/backend/assets/profiles/' . $partners1[$i]['image']) : ((file_exists(FCPATH . $partners1[$i]['image'])) ? base_url($partners1[$i]['image']) : ((!file_exists(FCPATH . "public/uploads/users/partners/" . $partners1[$i]['image'])) ? base_url("public/backend/assets/profiles/default.png") : base_url("public/uploads/users/partners/" . $partners1[$i]['image'])));
                        } else if ($disk == "aws_s3") {
                            $image = fetch_cloud_front_url('profile', $partners1[$i]['image']);
                        } else {
                            $image = (file_exists(FCPATH . 'public/backend/assets/profiles/' . $partners1[$i]['image'])) ? base_url('public/backend/assets/profiles/' . $partners1[$i]['image']) : ((file_exists(FCPATH . $partners1[$i]['image'])) ? base_url($partners1[$i]['image']) : ((!file_exists(FCPATH . "public/uploads/users/partners/" . $partners1[$i]['image'])) ? base_url("public/backend/assets/profiles/default.png") : base_url("public/uploads/users/partners/" . $partners1[$i]['image'])));
                        }
                        $partners1[$i]['image'] = $image;
                        $partners1[$i]['banner_image'] = $banner_image;
                        unset($partners1[$i]['banner']);
                        if ($partners1[$i]['discount_type'] == 'percentage') {
                            $upto = $partners1[$i]['minimum_order_amount'];
                            unset($partners1[$i]['discount_type']);
                        }
                    }
                    unset($partners1[$i]['minimum_order_amount']);
                    $total_services_of_providers = fetch_details('services', ['user_id' => $partners1[$i]['id'], 'at_store' => $partners1[$i]['at_store'], 'at_doorstep' => $partners1[$i]['at_doorstep']], ['id']);
                    $partners1[$i]['total_services'] = count($total_services_of_providers);
                }
                $ids = [];
                foreach ($partners1 as $key => $row1) {
                    $ids[] = $row1['id'];
                }
                foreach ($ids as $key => $id) {
                    $partner_subscription = fetch_details('partner_subscriptions', ['partner_id' => $id, 'status' => 'active']);
                    if ($partner_subscription) {
                        $subscription_purchase_date = $partner_subscription[0]['updated_at'];
                        // Ignore awaiting / cancelled bookings while checking quota.
                        $consumedOrders = count_orders_towards_subscription_limit($id, $subscription_purchase_date, [], $db);
                        $partners_subscription = $db->table('partner_subscriptions ps');
                        $partners_subscription_data = $partners_subscription->select('ps.*')->where('ps.status', 'active')
                            ->get()
                            ->getResultArray();
                        $subscription_order_limit = $partners_subscription_data[0]['max_order_limit'];
                        if ($partners_subscription_data[0]['order_type'] == "limited") {
                            if ($consumedOrders >= $subscription_order_limit) {
                                unset($ids[$key]);
                            }
                        }
                    } else {
                        unset($ids[$key]);
                    }
                }
                $parent_ids = array_values($ids);
                $parent_ids = implode(", ", $parent_ids);
                // Apply translations to provider data
                foreach ($partners1 as &$partner) {
                    if (!empty($partner['company_name'])) {
                        $partnerTranslations = $this->getPartnerTranslations($partner['id']);
                        if ($partnerTranslations) {
                            $partner['translated_company_name'] = $partnerTranslations['company_name'] ?? $partner['company_name'];
                            $partner['translated_username'] = $partnerTranslations['username'] ?? $partner['username'];
                        } else {
                            $partner['translated_company_name'] = $partner['company_name'];
                            $partner['translated_username'] = $partner['username'];
                        }
                    } else {
                        $partner['translated_company_name'] = '';
                        $partner['translated_username'] = '';
                    }
                }
                unset($partner);

                $data['providers'] = $partners1;
                // for total ------------------------------
                $builder1_total = $db->table('users u1');
                $partners1_total = $builder1_total->Select("u1.username,u1.city,u1.latitude,u1.longitude,u1.id,pc.minimum_order_amount,pc.discount,pd.company_name,u1.image,pd.banner, pc.discount_type,
                   ( count(sr.rating)) as number_of_rating,
                    ( SUM(sr.rating)) as total_rating,
                    ((SUM(sr.rating) / count(sr.rating))) as average_rating,
                    (SELECT COUNT(*) FROM orders o WHERE o.partner_id = u1.id AND o.parent_id IS NULL AND o.status='completed' AND (o.payment_status != 2 OR o.payment_status IS NULL)) as number_of_orders,st_distance_sphere(POINT($longitude, $latitude),
                    POINT(`longitude`, `latitude` ))/1000  as distance")
                    ->join('users_groups ug1', 'ug1.user_id=u1.id')
                    ->join('partner_details pd', 'pd.partner_id=u1.id')
                    ->join('translated_partner_details tpd', 'tpd.partner_id = pd.partner_id', 'left')
                    ->join('services s', 's.user_id=pd.partner_id', 'left')
                    ->join('services_ratings sr', 'sr.service_id = s.id', 'left')
                    ->join('partner_subscriptions ps', 'ps.partner_id=u1.id')
                    ->join('promo_codes pc', 'pc.partner_id=u1.id', 'left')
                    ->where('ps.status', 'active')
                    ->where('ug1.group_id', '3')
                    ->groupBy('pd.partner_id')
                    ->having('distance < ' . $additional_data['max_serviceable_distance'])
                    ->orderBy('distance');
                if ($search and $search != '') {
                    $searchWhere = [
                        '`pd.id`' => $search,
                        '`pd.company_name`' => $search,
                        '`pd.tax_name`' => $search,
                        '`pd.tax_number`' => $search,
                        '`pd.bank_name`' => $search,
                        '`pd.account_number`' => $search,
                        '`pd.account_name`' => $search,
                        '`pd.bank_code`' => $search,
                        '`pd.swift_code`' => $search,
                        '`pd.created_at`' => $search,
                        '`pd.updated_at`' => $search,
                        '`u1.username`' => $search,
                        '`tpd.username`' => $search,
                        '`tpd.company_name`' => $search,
                    ];
                    if (isset($searchWhere) && !empty($searchWhere)) {
                        $builder1_total->groupStart();
                        $builder1_total->orLike($searchWhere);
                        $builder1_total->groupEnd();
                    }
                }
                $partners1_total = $builder1_total->get()->getResultArray();
                for ($i = 0; $i < count($partners1_total); $i++) {
                    $partners1_total[$i]['upto'] = $partners1_total[$i]['minimum_order_amount'];
                    if (!empty($partners1_total[$i]['image'])) {
                        $image = (file_exists(FCPATH . 'public/backend/assets/profiles/' . $partners1_total[$i]['image'])) ? base_url('public/backend/assets/profiles/' . $partners1_total[$i]['image']) : ((file_exists(FCPATH . $partners1_total[$i]['image'])) ? base_url($partners1_total[$i]['image']) : ((!file_exists(FCPATH . "public/uploads/users/partners/" . $partners1_total[$i]['image'])) ? base_url("public/backend/assets/profiles/default.png") : base_url("public/uploads/users/partners/" . $partners1_total[$i]['image'])));
                        $partners1_total[$i]['image'] = $image;
                        $banner_image = (file_exists(FCPATH . 'public/backend/assets/profiles/' . $partners1_total[$i]['banner'])) ? base_url('public/backend/assets/profiles/' . $partners1_total[$i]['banner']) : ((file_exists(FCPATH . $partners1_total[$i]['banner'])) ? base_url($partners1_total[$i]['banner']) : ((!file_exists(FCPATH . "public/uploads/users/partners/" . $partners1_total[$i]['banner'])) ? base_url("public/backend/assets/profiles/default.png") : base_url("public/uploads/users/partners/" . $partners1_total[$i]['banner'])));
                        $partners1_total[$i]['banner_image'] = $banner_image;
                        unset($partners1_total[$i]['banner']);
                        if ($partners1_total[$i]['discount_type'] == 'percentage') {
                            $upto = $partners1_total[$i]['minimum_order_amount'];
                            unset($partners1_total[$i]['discount_type']);
                        }
                    }
                    unset($partners1_total[$i]['minimum_order_amount']);
                }
                $ids = [];
                foreach ($partners1_total as $key => $row1) {
                    $ids[] = $row1['id'];
                }
                foreach ($ids as $key => $id) {
                    $partner_subscription = fetch_details('partner_subscriptions', ['partner_id' => $id, 'status' => 'active']);
                    if ($partner_subscription) {
                        $subscription_purchase_date = $partner_subscription[0]['updated_at'];
                        // Only count bookings that reached started / completed.
                        $consumedOrders = count_orders_towards_subscription_limit($id, $subscription_purchase_date, [], $db);
                        $partners_subscription = $db->table('partner_subscriptions ps');
                        $partners_subscription_data = $partners_subscription->select('ps.*')->where('ps.status', 'active')
                            ->get()
                            ->getResultArray();
                        $subscription_order_limit = $partners_subscription_data[0]['max_order_limit'];
                        if ($partners_subscription_data[0]['order_type'] == "limited") {
                            if ($consumedOrders >= $subscription_order_limit) {
                                unset($ids[$key]);
                            }
                        }
                    } else {
                        unset($ids[$key]);
                    }
                }
                $data['total'] = count($partners1_total);
                //end for total 
            } else if ($type == "service") {
                // services 
                $settings = get_settings('general_settings', true);
                if (($this->request->getPost('latitude') && !empty($this->request->getPost('latitude')) && ($this->request->getPost('longitude') && !empty($this->request->getPost('longitude'))))) {
                    $additional_data = [
                        'latitude' => $this->request->getPost('latitude'),
                        'longitude' => $this->request->getPost('longitude'),
                        'max_serviceable_distance' => $settings['max_serviceable_distance'],
                    ];
                }
                $is_latitude_set = "";
                if (isset($additional_data['latitude']) && !empty($additional_data['latitude'])) {
                    $latitude = $this->request->getPost('latitude');
                    $longitude = $this->request->getPost('longitude');
                    $is_latitude_set = " st_distance_sphere(POINT(' $longitude','$latitude'), POINT(`p`.`longitude`, `p`.`latitude` ))/1000  as distance";
                }
                $multipleWhere = '';
                $db      = \Config\Database::connect();
                $builder = $db->table('services s');
                $services = $builder->select("s.*,s.image as service_image, c.name as category_name, p.username as partner_name, c.parent_id, pd.company_name, pd.slug as provider_slug,
                     pd.at_store as provider_at_store, pd.at_doorstep as provider_at_doorstep, p.city,
                p.latitude, p.longitude, p.id as user_id, pd.banner, p.image as partner_image,
                COALESCE(COUNT(sr.rating), 0) as number_of_rating,
                COALESCE(SUM(sr.rating), 0) as provider_total_rating,
                (SELECT COUNT(*) FROM orders o WHERE o.partner_id = p.id AND o.parent_id IS NULL AND o.status='completed') as number_of_orders, st_distance_sphere(POINT($longitude, $latitude),
                POINT(p.longitude, p.latitude))/1000 as distance, pc.discount, pc.discount_type, pc.minimum_order_amount")
                    ->join('users p', 'p.id=s.user_id', 'left')
                    ->join('partner_details pd', 'pd.partner_id=s.user_id')
                    ->join('partner_subscriptions ps', 'ps.partner_id=s.user_id')
                    ->join('services_ratings sr', 'sr.service_id = s.id', 'left')
                    ->join('promo_codes pc', 'pc.partner_id=p.id', 'left')
                    ->join('categories c', 'c.id=s.category_id', 'left')
                    ->join('translated_service_details tsd', 'tsd.service_id=s.id', 'left')
                    ->where('pd.at_store', 's.at_store', false)
                    ->where('pd.at_doorstep', 's.at_doorstep', false)
                    ->where('s.approved_by_admin', '1', false)
                    ->where('s.status', '1', false)
                    ->where('ps.status', 'active')
                    ->where('pd.is_approved', '1')
                    ->having('distance < ' . $additional_data['max_serviceable_distance'])
                    ->groupBy('s.id');
                if ($search and $search != '') {
                    $multipleWhere = [
                        '`s.id`' => $search,
                        '`s.title`' => $search,
                        '`s.description`' => $search,
                        '`s.status`' => $search,
                        '`s.tags`' => $search,
                        '`s.price`' => $search,
                        '`s.discounted_price`' => $search,
                        '`s.rating`' => $search,
                        '`s.number_of_ratings`' => $search,
                        '`s.max_quantity_allowed`' => $search,
                        '`tsd.title`' => $search,
                        '`tsd.description`' => $search,
                        '`tsd.tags`' => $search,
                        '`tsd.long_description`' => $search
                    ];
                    if (isset($multipleWhere) && !empty($multipleWhere)) {
                        $services->groupStart();
                        $services->orLike($multipleWhere);
                        $services->groupEnd();
                    }
                }
                $service_result = $services->get()->getResultArray();

                // print_r($db->getLastQuery());
                // die;

                $defaultLang = get_default_language();
                $requestLang = get_current_language_from_request();

                $groupedServices = [];
                $groupedServices1 = [];
                $all_providers = [];
                foreach ($service_result as $row) {

                    if ($row['image']) {
                        $image = base_url($row['image']);
                    } else {
                        $image = '';
                    }
                    if ($row['banner']) {
                        $banner_image = base_url($row['banner']);
                    } else {
                        $banner_image = '';
                    }


                    $all_providers[] = $row['user_id'];
                    $providerId = $row['user_id'];
                    $average_rating = $db->table('services s')
                        ->select('(SUM(sr.rating) / COUNT(sr.rating)) as average_rating')
                        ->join('services_ratings sr', 'sr.service_id = s.id')
                        ->where('s.id', $row['id'])
                        ->get()->getRowArray();

                    $row['average_rating'] = isset($average_rating['average_rating']) ? number_format($average_rating['average_rating'], 2) : 0;
                    $rate_data = get_service_ratings($row['id']);
                    $row['total_ratings'] = $rate_data[0]['total_ratings'] ?? 0;
                    $row['rating_5'] = $rate_data[0]['rating_5'] ?? 0;
                    $row['rating_4'] = $rate_data[0]['rating_4'] ?? 0;
                    $row['rating_3'] = $rate_data[0]['rating_3'] ?? 0;
                    $row['rating_2'] = $rate_data[0]['rating_2'] ?? 0;
                    $row['rating_1'] = $rate_data[0]['rating_1'] ?? 0;
                    if (isset($row['service_image']) && !empty($row['service_image']) && check_exists(base_url($row['service_image']))) {
                        $images = base_url($row['service_image']);
                    } else {
                        $images = '';
                    }
                    $row['image_of_the_service'] = $images;
                    $tax_data = fetch_details('taxes', ['id' => $row['tax_id']], ['title', 'percentage']);
                    $taxPercentageData = fetch_details('taxes', ['id' => $row['tax_id']], ['percentage']);
                    if (!empty($taxPercentageData)) {
                        $taxPercentage = $taxPercentageData[0]['percentage'];
                    } else {
                        $taxPercentage = 0;
                    }
                    if (empty($tax_data)) {
                        $row['tax_title'] = "";
                        $row['tax_percentage'] = "";
                    } else {
                        $row['tax_title'] = $tax_data[0]['title'];
                        $row['tax_percentage'] = $tax_data[0]['percentage'];
                    }
                    if ($row['discounted_price'] == "0") {
                        if ($row['tax_type'] == "excluded") {
                            $row['tax_value'] = number_format((intval(($row['price'] * ($taxPercentage) / 100))), 2);
                            $row['price_with_tax']  = strval($row['price'] + ($row['price'] * ($taxPercentage) / 100));
                            $row['original_price_with_tax'] = strval($row['price'] + ($row['price'] * ($taxPercentage) / 100));
                        } else {
                            $row['tax_value'] = "";
                            $row['price_with_tax']  = strval($row['price']);
                            $row['original_price_with_tax'] = strval($row['price']);
                        }
                    } else {
                        if ($row['tax_type'] == "excluded") {
                            $row['tax_value'] = number_format((intval(($row['discounted_price'] * ($taxPercentage) / 100))), 2);
                            $row['price_with_tax']  = strval($row['discounted_price'] + ($row['discounted_price'] * ($taxPercentage) / 100));
                            $row['original_price_with_tax'] = strval($row['price'] + ($row['discounted_price'] * ($taxPercentage) / 100));
                        } else {
                            $row['tax_value'] = "";
                            $row['price_with_tax']  = strval($row['discounted_price']);
                            $row['original_price_with_tax'] = strval($row['price']);
                        }
                    }

                    // original partner detail fields
                    $originalCompanyName = $row['company_name'];
                    $originalUsername = $row['partner_name'];
                    // start with original values
                    $defaultCompanyName    = $originalCompanyName;
                    $translatedCompanyName = $originalCompanyName;
                    $defaultUsername = $originalUsername;
                    $translatedUsername = $originalUsername;
                    $partnerTranslations = $db->table('translated_partner_details')
                        ->select('language_code, company_name, username')
                        ->where('partner_id', $providerId)
                        ->whereIn('language_code', [$defaultLang, $requestLang])
                        ->get()->getResultArray();
                    foreach ($partnerTranslations as $t) {
                        if ($t['language_code'] === $defaultLang && !empty($t['company_name'])) {
                            $defaultCompanyName = $t['company_name'];
                            $defaultUsername = $t['username'];
                        }
                        if ($t['language_code'] === $requestLang && !empty($t['company_name'])) {
                            $translatedCompanyName = $t['company_name'];
                            $translatedUsername = $t['username'];
                        }
                    }

                    // fallback logic
                    if (
                        $translatedCompanyName === $originalCompanyName
                        && $defaultCompanyName !== $originalCompanyName
                    ) {
                        $translatedCompanyName = $defaultCompanyName;
                        $translatedUsername = $defaultUsername;
                    }

                    if (!isset($groupedServices[$providerId])) {
                        $groupedServices[$providerId]['provider']['company_name'] = $defaultCompanyName;
                        $groupedServices[$providerId]['provider']['username'] = $defaultUsername;
                        $groupedServices[$providerId]['provider']['city'] = $row['city'];
                        $groupedServices[$providerId]['provider']['latitude'] = $row['latitude'];
                        $groupedServices[$providerId]['provider']['longitude'] = $row['longitude'];
                        $groupedServices[$providerId]['provider']['id'] = $row['user_id'];
                        $groupedServices[$providerId]['provider']['provider_slug'] = $row['provider_slug'];
                        $groupedServices[$providerId]['provider']['image'] = $image;
                        $groupedServices[$providerId]['provider']['banner_image'] = $banner_image;
                        $groupedServices[$providerId]['provider']['number_of_rating'] = $row['number_of_rating'];
                        $groupedServices[$providerId]['provider']['total_rating'] = $row['provider_total_rating'];
                        $groupedServices[$providerId]['provider']['average_rating'] = $row['average_rating'];
                        $groupedServices[$providerId]['provider']['number_of_orders'] = $row['number_of_orders'];
                        $groupedServices[$providerId]['provider']['distance'] = $row['distance'];
                        $groupedServices[$providerId]['provider']['discount_type'] = $row['discount_type'];
                        $groupedServices[$providerId]['provider']['discount'] = $row['discount'];
                        $groupedServices[$providerId]['provider']['upto'] = $row['minimum_order_amount'];
                        unset($row['minimum_order_amount']);
                        $groupedServices[$providerId]['provider']['services'] = [];
                        $total_services_of_providers = fetch_details('services', ['user_id' => $providerId, 'at_store' => $row['provider_at_store'], 'at_doorstep' => $row['provider_at_doorstep']], ['id']);
                        $groupedServices[$providerId]['provider']['total_services'] = count($total_services_of_providers);
                    }

                    // Add the service to the provider's services array
                    $groupedServices[$providerId]['provider']['services'][] = $row;
                }
                $all_providers = array_unique($all_providers);
                $all_providers = array_slice(($all_providers), $offset, $limit);
                foreach ($service_result as $key => $row) {
                    $providerId = $row['user_id'];
                    if (in_array($providerId, $all_providers)) {
                        $average_rating = $db->table('services s')
                            ->select('(SUM(sr.rating) / COUNT(sr.rating)) as average_rating')
                            ->join('services_ratings sr', 'sr.service_id = s.id')
                            ->where('s.id', $row['id'])
                            ->get()->getRowArray();
                        $row['average_rating'] = isset($average_rating['average_rating']) ? number_format($average_rating['average_rating'], 2) : 0;
                        $rate_data = get_service_ratings($row['id']);
                        $row['total_ratings'] = $rate_data[0]['total_ratings'] ?? 0;
                        $row['rating_5'] = $rate_data[0]['rating_5'] ?? 0;
                        $row['rating_4'] = $rate_data[0]['rating_4'] ?? 0;
                        $row['rating_3'] = $rate_data[0]['rating_3'] ?? 0;
                        $row['rating_2'] = $rate_data[0]['rating_2'] ?? 0;
                        $row['rating_1'] = $rate_data[0]['rating_1'] ?? 0;
                        $disk = fetch_current_file_manager();
                        if ($disk == 'local_server') {
                            $localPath = base_url($row['service_image']);

                            if (check_exists($localPath)) {
                                $images = $localPath;
                            } else {
                                $images = '';
                            }
                        } else if ($disk == "aws_s3") {
                            $images = fetch_cloud_front_url('services', $row['service_image']);
                        } else {
                            $images = $row['service_image'];
                        }
                        if (!empty($row['other_images'])) {
                            $row['other_images'] = array_map(function ($data) use ($row, $disk) {
                                if ($disk === "local_server") {
                                    return base_url($data);
                                } elseif ($disk === "aws_s3") {
                                    return fetch_cloud_front_url('services', $data);
                                }
                            }, json_decode($row['other_images'], true));
                        } else {
                            $row['other_images'] = [];
                        }
                        if (!empty($row['files'])) {
                            $row['files'] = array_map(function ($data) use ($row, $disk) {
                                if ($disk === "local_server") {
                                    return base_url($data);
                                } elseif ($disk === "aws_s3") {
                                    return fetch_cloud_front_url('services', $data);
                                }
                            }, json_decode($row['files'], true));
                        } else {
                            $row['files'] = [];
                        }

                        if ($row['banner']) {
                            $row['banner'] = base_url($row['banner']);
                        }
                        if ($row['partner_image']) {
                            $row['partner_image'] = base_url($row['partner_image']);
                        }
                        $faqsData = json_decode($row['faqs'], true);

                        if (is_array($faqsData)) {
                            $normalizedFaqs = [];

                            foreach ($faqsData as $faq) {
                                // Skip if it’s totally invalid
                                if (!is_array($faq) || empty($faq)) {
                                    continue;
                                }

                                $question = '';
                                $answer   = '';

                                // Case 1: New format (associative)
                                if (isset($faq['question']) && isset($faq['answer'])) {
                                    $question = trim($faq['question']);
                                    $answer   = trim($faq['answer']);
                                }

                                // Case 2: Old format (numeric array like [0 => question, 1 => answer])
                                elseif (isset($faq[0]) && isset($faq[1])) {
                                    $question = trim($faq[0]);
                                    $answer   = trim($faq[1]);
                                }

                                // Case 3: Totally malformed, skip
                                else {
                                    continue;
                                }

                                // Skip blanks
                                if ($question !== '' && $answer !== '') {
                                    $normalizedFaqs[] = [
                                        'question' => $question,
                                        'answer' => $answer,
                                    ];
                                }
                            }

                            $row['faqs'] = $normalizedFaqs;
                        } else {
                            $row['faqs'] = [];
                        }
                        $row['image_of_the_service'] = $images;
                        $row['image'] = $images;
                        unset($row['service_image']);
                        $tax_data = fetch_details('taxes', ['id' => $row['tax_id']], ['title', 'percentage']);
                        $taxPercentageData = fetch_details('taxes', ['id' => $row['tax_id']], ['percentage']);
                        if (!empty($taxPercentageData)) {
                            $taxPercentage = $taxPercentageData[0]['percentage'];
                        } else {
                            $taxPercentage = 0;
                        }
                        if (empty($tax_data)) {
                            $row['tax_title'] = "";
                            $row['tax_percentage'] = "";
                        } else {
                            $row['tax_title'] = $tax_data[0]['title'];
                            $row['tax_percentage'] = $tax_data[0]['percentage'];
                        }
                        if ($row['discounted_price'] == "0") {
                            if ($row['tax_type'] == "excluded") {
                                $row['tax_value'] = number_format((intval(($row['price'] * ($taxPercentage) / 100))), 2);
                                $row['price_with_tax']  = strval($row['price'] + ($row['price'] * ($taxPercentage) / 100));
                                $row['original_price_with_tax'] = strval($row['price'] + ($row['price'] * ($taxPercentage) / 100));
                            } else {
                                $row['tax_value'] = "";
                                $row['price_with_tax']  = strval($row['price']);
                                $row['original_price_with_tax'] = strval($row['price']);
                            }
                        } else {
                            if ($row['tax_type'] == "excluded") {
                                $row['tax_value'] = number_format((intval(($row['discounted_price'] * ($taxPercentage) / 100))), 2);
                                $row['price_with_tax']  = strval($row['discounted_price'] + ($row['discounted_price'] * ($taxPercentage) / 100));
                                $row['original_price_with_tax'] = strval($row['price'] + ($row['discounted_price'] * ($taxPercentage) / 100));
                            } else {
                                $row['tax_value'] = "";
                                $row['price_with_tax']  = strval($row['discounted_price']);
                                $row['original_price_with_tax'] = strval($row['price']);
                            }
                        }


                        if (!isset($groupedServices1[$providerId])) {
                            $originalCompanyName    = $row['company_name'];
                            $defaultCompanyName     = $originalCompanyName;
                            $translatedCompanyName  = $originalCompanyName;
                            $originalUsername = $row['partner_name'];
                            $defaultUsername = $originalUsername;
                            $translatedUsername = $originalUsername;

                            $partnerTranslations = $db->table('translated_partner_details')
                                ->select('language_code, company_name, username')
                                ->where('partner_id', $providerId)
                                ->whereIn('language_code', [$defaultLang, $requestLang])
                                ->get()->getResultArray();

                            foreach ($partnerTranslations as $t) {
                                if ($t['language_code'] === $defaultLang && !empty($t['company_name'])) {
                                    $defaultCompanyName = $t['company_name'];
                                    $defaultUsername = $t['username'];
                                }
                                if ($t['language_code'] === $requestLang && !empty($t['company_name'])) {
                                    $translatedCompanyName = $t['company_name'];
                                    $translatedUsername = $t['username'];
                                }
                            }

                            // fallback if requested language missing
                            if (
                                $translatedCompanyName === $originalCompanyName
                                && $defaultCompanyName !== $originalCompanyName
                            ) {
                                $translatedCompanyName = $defaultCompanyName;
                                $translatedUsername = $defaultUsername;
                            }

                            $groupedServices1[$providerId]['provider']['company_name'] = $defaultCompanyName;
                            $groupedServices1[$providerId]['provider']['username'] = $defaultUsername;
                            $groupedServices1[$providerId]['provider']['city'] = $row['city'];
                            $groupedServices1[$providerId]['provider']['latitude'] = $row['latitude'];
                            $groupedServices1[$providerId]['provider']['longitude'] = $row['longitude'];
                            $groupedServices1[$providerId]['provider']['id'] = $row['user_id'];
                            $groupedServices1[$providerId]['provider']['provider_slug'] = $row['provider_slug'];
                            $groupedServices1[$providerId]['provider']['image'] = $row['partner_image'];
                            $groupedServices1[$providerId]['provider']['banner_image'] = $row['banner'];
                            $groupedServices1[$providerId]['provider']['number_of_rating'] = $row['number_of_rating'];
                            $groupedServices1[$providerId]['provider']['total_rating'] = $row['provider_total_rating'];
                            $groupedServices1[$providerId]['provider']['average_rating'] = $row['average_rating'];
                            $groupedServices1[$providerId]['provider']['number_of_orders'] = $row['number_of_orders'];
                            $groupedServices1[$providerId]['provider']['distance'] = $row['distance'];
                            $groupedServices1[$providerId]['provider']['discount_type'] = $row['discount_type'];
                            $groupedServices1[$providerId]['provider']['discount'] = $row['discount'];
                            $groupedServices1[$providerId]['provider']['upto'] = $row['minimum_order_amount'];
                            $total_services_of_providers = fetch_details('services', ['user_id' => $providerId, 'at_store' => $row['provider_at_store'], 'at_doorstep' => $row['provider_at_doorstep']], ['id']);

                            $groupedServices1[$providerId]['provider']['total_services'] = count($total_services_of_providers);

                            if ($row['discount_type'] == 'percentage') {
                                $groupedServices1[$providerId]['provider']['upto'] =  $row['minimum_order_amount'];
                                unset($groupedServices1[$providerId]['provider']['discount_type']);
                            }
                            unset($row['minimum_order_amount']);
                            $groupedServices1[$providerId]['provider']['services'] = [];
                        }
                        $price = $row['price'];
                        $discountedPrice = $row['discounted_price'];
                        // Calculating the percentage off
                        $percentageOff = (($price - $discountedPrice) / $price) * 100;
                        // Rounding the result to 0 decimal places
                        $percentageOff = round($percentageOff);
                        $row['discount'] = strval($percentageOff);

                        $groupedServices1[$providerId]['provider']['services'][] = $row;
                    }
                }
                // print_r($groupedServices1);
                // die;
                if (!empty($groupedServices1)) {
                    // Apply translations to services data
                    foreach ($groupedServices1 as &$providerGroup) {
                        if (isset($providerGroup['provider']['services']) && is_array($providerGroup['provider']['services'])) {
                            $providerGroup['provider']['services'] = apply_translations_to_services_for_api($providerGroup['provider']['services']);

                            // Update category names with translations
                            $providerGroup['provider']['services'] = update_category_names_in_query_results($providerGroup['provider']['services']);
                        }
                        // Apply translations to provider company name
                        if (!empty($providerGroup['provider']['company_name'])) {
                            $providerTranslations = $this->getPartnerTranslations($providerGroup['provider']['id']);
                            if ($providerTranslations) {
                                $providerGroup['provider']['translated_company_name'] = $providerTranslations['company_name'] ?? $providerGroup['provider']['company_name'];
                                $providerGroup['provider']['translated_username'] = $providerTranslations['username'] ?? $providerGroup['provider']['username'];
                            } else {
                                $providerGroup['provider']['translated_company_name'] = $providerGroup['provider']['company_name'];
                                $providerGroup['provider']['translated_username'] = $providerGroup['provider']['username'];
                            }

                            // Also add translated_company_name to each individual service
                            if (isset($providerGroup['provider']['services']) && is_array($providerGroup['provider']['services'])) {
                                foreach ($providerGroup['provider']['services'] as &$service) {
                                    $service['translated_company_name'] = $providerGroup['provider']['translated_company_name'];
                                    // log_message('info', 'Added translated_company_name to service ID ' . $service['id'] . ': ' . $service['translated_company_name']);
                                    $service['translated_partner_name'] = $providerGroup['provider']['translated_username'];
                                    // log_message('info', 'Added translated_username to service ID ' . $service['id'] . ': ' . $service['translated_username']);
                                }
                                unset($service);
                            }
                        } else {
                            $providerGroup['provider']['translated_company_name'] = '';

                            // Set empty translated_company_name for services if no company name
                            if (isset($providerGroup['provider']['services']) && is_array($providerGroup['provider']['services'])) {
                                foreach ($providerGroup['provider']['services'] as &$service) {
                                    $service['translated_company_name'] = '';
                                    $service['translated_partner_name'] = '';
                                }
                                unset($service);
                            }
                        }
                    }
                    unset($providerGroup);

                    $data['total'] = count($groupedServices);
                    $data['Services'] = array_values($groupedServices1);
                } else {
                    $data['total'] = 0;
                    $data['Services'] = [];
                }
            }
            $response = [
                'error' => false,
                "data" => $data
            ];
            return $this->response->setJSON($response);
        } catch (\Exception $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - search_services_providers()');
            return $this->response->setJSON($response);
        }
    }

    public function capturePayment()
    {
        try {
            $apiEndpoint = 'https://api-m.sandbox.paypal.com';
            $requestData = json_encode([
                "intent" => "CAPTURE",
                "purchase_units" => [],
                "application_context" => [
                    "return_url" => "https://example.com/return",
                    "cancel_url" => "https://example.com/cancel"
                ]
            ]);
            $options = [
                CURLOPT_URL            => $apiEndpoint,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $requestData,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                ],
            ];
            $ch = curl_init();
            curl_setopt_array($ch, $options);
            $response = curl_exec($ch);
            unset($ch);
            echo $response;
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            return $this->response->setJSON($response);
        }
    }

    public function send_chat_message()
    {
        try {
            // Grab request and file once
            $request    = $this->request;
            // $attachment = $request->getFile('attachment');
            $message    = $request->getPost('message') ?? "";
            $receiver_id = $request->getPost('receiver_id');
            $receiver_type = $request->getPost('receiver_type');
            $booking_id    = $request->getPost('booking_id') ?? null;
            $sender_id     = $this->user_details['id'];

            // Try to grab multiple files; fallback to single
            $attachments = $request->getFileMultiple('attachment');
            if (empty($attachments)) {
                $file = $request->getFile('attachment');
                $attachments = $file ? [$file] : [];
            }

            // Check if there's at least one valid file
            $hasAttachment = !empty($attachments) && $attachments[0]->isValid();

            // Only require message if no valid attachment
            if (!$hasAttachment) {
                $validation = \Config\Services::validation();
                $validation->setRules(['message' => 'required']);

                if (!$validation->withRequest($request)->run()) {
                    return $this->response->setJSON([
                        'error'   => true,
                        'message' => $validation->getErrors(),
                        'data'    => [],
                    ]);
                }
            }

            // Handle receiver_id fallback (admin group?)
            if ($receiver_id === null) {
                $user_group = fetch_details('users_groups', ['group_id' => '1']);
                $receiver_id = end($user_group)['group_id'] ?? null;
            }

            // Check if the sender is blocked by the receiver
            if ($receiver_id && is_user_blocked($sender_id, $receiver_id)) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(USER_BLOCKED_MESSAGE, 'User blocked, cannot send messages'),
                    'data'    => [],
                ]);
            }

            // Handle enquiry creation / fetch
            if ($booking_id) {
                $e_id = add_enquiry_for_chat("customer", $sender_id, true, $booking_id);
            } else {
                $criteria = [
                    'customer_id' => $sender_id,
                    'userType'    => 2,
                    'booking_id'  => null,
                ];

                if ($receiver_type == 1) {
                    $criteria['provider_id'] = $receiver_id;
                } else {
                    $criteria['provider_id'] = null;
                }

                $enquiry = fetch_details('enquiries', $criteria, ['id']);

                if (empty($enquiry[0])) {
                    $customer = fetch_details('users', ['id' => $sender_id], ['username'])[0] ?? [];
                    $data = [
                        'title'       => ($customer['username'] ?? 'user') . '_query',
                        'status'      => 1,
                        'userType'    => 2,
                        'customer_id' => $sender_id,
                        'provider_id' => $criteria['provider_id'],
                        'date'        => now(),
                    ];
                    $store = insert_details($data, 'enquiries');
                    $e_id  = $store['id'];
                } else {
                    $e_id = $enquiry[0]['id'];
                }
            }

            // Last message timestamp
            $last_date = getLastMessageDateFromChat($e_id);

            // Attachment check
            $is_file = (!empty($attachments) && $attachments[0]->isValid());
            $attachment_data = $is_file ? $_FILES['attachment'] : null;

            // Insert message
            $data = insert_chat_message_for_chat(
                $sender_id,
                $receiver_id,
                $message,
                $e_id,
                2,
                $receiver_type,
                date('Y-m-d H:i:s'),
                $is_file,
                $attachment_data,
                $booking_id
            );

            // Build notification payload
            $notifType = $booking_id ? 'provider_booking' : ($receiver_type == 1 ? 'provider' : 'admin');
            $new_data  = getSenderReceiverDataForChatNotification($sender_id, $receiver_id, $data['id'], $last_date, $notifType);

            // Enrich chat response with booking/provider info so apps can render context instantly.
            $chatExtras = build_chat_message_details(
                $receiver_type == 1 ? (int) $receiver_id : null,
                $booking_id ? (int) $booking_id : null,
                $receiver_type !== null ? (int) $receiver_type : null,
                (int) $sender_id
            );
            $new_data = array_merge($new_data ?? [], $chatExtras);

            // Determine sender and receiver types for FCM notification template
            // receiver_type: 0 = admin, 1 = provider, 2 = customer
            // sender is always customer (from this API endpoint)
            // Extract sender name from sender_details (handle both array and object formats)
            $sender_name = 'Customer'; // Default fallback
            if (isset($new_data['sender_details'])) {
                if (is_array($new_data['sender_details']) && isset($new_data['sender_details'][0]) && is_array($new_data['sender_details'][0])) {
                    // Array format: [0 => ['username' => ...]]
                    $sender_name = $new_data['sender_details'][0]['username'] ?? 'Customer';
                } elseif (is_array($new_data['sender_details']) && isset($new_data['sender_details']['username'])) {
                    // Single array format: ['username' => ...]
                    $sender_name = $new_data['sender_details']['username'] ?? 'Customer';
                }
            }
            $sender_type = 'customer';

            // Determine receiver type name
            $receiver_type_name = 'admin';
            if ($receiver_type == 1) {
                $receiver_type_name = 'provider';
            } elseif ($receiver_type == 2) {
                $receiver_type_name = 'customer';
            }

            // Get receiver name if available (handle both array and object formats)
            $receiver_name = '';
            if (isset($new_data['receiver_details']) && !empty($new_data['receiver_details'])) {
                if (is_array($new_data['receiver_details']) && isset($new_data['receiver_details'][0]) && is_array($new_data['receiver_details'][0])) {
                    // Array format: [0 => ['username' => ...]]
                    $receiver_name = $new_data['receiver_details'][0]['username'] ?? '';
                } elseif (is_array($new_data['receiver_details']) && isset($new_data['receiver_details']['username'])) {
                    // Single array format: ['username' => ...]
                    $receiver_name = $new_data['receiver_details']['username'] ?? '';
                }
            }

            // Send FCM notification using NotificationService
            // This works for all scenarios: customer to admin, customer to provider, etc.
            // We use only NotificationService for sending notifications (no old notification functions)
            try {
                $language = get_current_language_from_request();

                // Prepare comprehensive context data for notification templates.
                // This includes all fields needed for auto-appending messages to the chat area.
                // NOTE:
                // - Keep keys simple and camelCase so that apps and panels can read them easily.
                // - Include all fields from $new_data and $data to ensure complete payload.
                $notificationContext = [
                    // Template variables for notification title/body (used by NotificationTemplateService)
                    'sender_name' => $sender_name,
                    'receiver_name' => $receiver_name,
                    'receiver_type' => $receiver_type_name,
                    'message_content' => $message,

                    // Core chat message fields (required for auto-appending to chat)
                    'id' => (string)($new_data['id'] ?? $data['id'] ?? ''),
                    'sender_id' => (string)$sender_id,
                    'receiver_id' => (string)$receiver_id,
                    'booking_id' => $booking_id ? (string)$booking_id : '',
                    'message' => $message,
                    'e_id' => (string)($new_data['e_id'] ?? $e_id ?? ''),
                    'sender_type' => (string)($new_data['sender_type'] ?? '2'), // Numeric: 0=admin, 1=provider, 2=customer
                    'receiver_type' => (string)($new_data['receiver_type'] ?? (string)$receiver_type),
                    'created_at' => (string)($new_data['created_at'] ?? $data['created_at'] ?? date('Y-m-d H:i:s')),
                    'updated_at' => (string)($new_data['updated_at'] ?? $data['updated_at'] ?? date('Y-m-d H:i:s')),
                    'last_message_date' => (string)$last_date,
                    'viewer_type' => (string)$notifType,

                    // File attachment fields
                    'file' => isset($new_data['file']) ? (is_array($new_data['file']) ? json_encode($new_data['file']) : $new_data['file']) : '',
                    'file_type' => (string)($new_data['file_type'] ?? ($is_file ? (
                        is_array($_FILES['attachment']['name'] ?? null)
                        ? pathinfo($_FILES['attachment']['name'][0] ?? '', PATHINFO_EXTENSION)
                        : pathinfo($_FILES['attachment']['name'] ?? '', PATHINFO_EXTENSION)
                    ) : '')),

                    // User details fields
                    'username' => (string)($new_data['username'] ?? $new_data['sender_details'][0]['username'] ?? ''),
                    'image' => (string)($new_data['image'] ?? $new_data['sender_details'][0]['image'] ?? ''),
                    'user_id' => (string)($new_data['user_id'] ?? $sender_id),
                    'profile_image' => (string)($new_data['profile_image'] ?? $new_data['sender_details'][0]['image'] ?? ''),

                    // Sender and receiver details (JSON encoded for FCM payload)
                    'sender_details' => isset($new_data['sender_details']) ? json_encode($new_data['sender_details']) : json_encode([]),
                    'receiver_details' => isset($new_data['receiver_details']) ? json_encode($new_data['receiver_details']) : json_encode([]),

                    // Notification type
                    'type' => 'chat',
                ];

                // Add booking_id if present (legacy key used by some templates).
                if ($booking_id) {
                    $notificationContext['booking_id'] = (string)$booking_id;
                }

                // Attach enriched chat metadata so FCM payloads always contain:
                // bookingId, bookingStatus, companyName, translatedName,
                // receiverType, providerId, profile, senderId.
                // These values come from build_chat_message_details() which already
                // composes booking / provider metadata for chat responses.
                if (!empty($chatExtras) && is_array($chatExtras)) {
                    $notificationContext = array_merge($notificationContext, [
                        'bookingId'      => $chatExtras['bookingId']      ?? null,
                        'bookingStatus'  => $chatExtras['bookingStatus']  ?? null,
                        'companyName'    => $chatExtras['companyName']    ?? null,
                        'translatedName' => $chatExtras['translatedName'] ?? null,
                        'receiverType'   => $chatExtras['receiverType']   ?? null,
                        'providerId'     => $chatExtras['providerId']     ?? null,
                        'profile'        => $chatExtras['profile']        ?? null,
                        'senderId'       => $chatExtras['senderId']       ?? null,
                        // Legacy fields for backward compatibility
                        'booking_status' => $chatExtras['bookingStatus'] ?? null,
                        'provider_id'    => $chatExtras['providerId']    ?? null,
                    ]);
                }

                // Determine platforms based on receiver type.
                //
                // IMPORTANT:
                // - Provider panel (web backend) saves its FCM token under platform: `provider_panel`
                //   (see: app/Controllers/partner/Partner.php::save_web_token()).
                // - If we do not include `provider_panel` here, providers logged into the panel
                //   will NEVER receive chat pushes, and `fcm.onMessage()` won't fire in the UI.
                //
                // receiver_type: 0 = admin, 1 = provider, 2 = customer
                $platforms = ['android', 'ios', 'web'];
                if ($receiver_type == 0) {
                    // Admin panel only
                    $platforms = ['admin_panel'];
                } elseif ($receiver_type == 1) {
                    // Provider: mobile apps + web provider panel
                    $platforms = ['android', 'ios', 'provider_panel'];
                }

                /**
                 * Send FCM notification using NotificationService (NO QUEUE).
                 *
                 * Why:
                 * - Chat notifications should feel real-time.
                 * - We want the same unified pipeline used elsewhere (templates, preferences, platforms).
                 * - This mirrors the direct send approach in: app/Controllers/partner/Chats.php
                 */
                $notificationService = new NotificationService();
                $notificationService->send(
                    'new_message',
                    ['user_id' => (int) $receiver_id],
                    $notificationContext,
                    [
                        'channels' => ['fcm'], // FCM only for chat message alerts.
                        'language' => $language,
                        'platforms' => $platforms,
                        // Keep priority high to match the previous queued behavior.
                        'priority' => 'high',
                    ]
                );
            } catch (\Throwable $notificationError) {
                // Log error but don't fail the message sending
                log_message('error', '[NEW_MESSAGE] FCM notification error trace: ' . $notificationError->getTraceAsString());
            }

            return response_helper(labels(SENT_MESSAGE_SUCCESSFULLY, 'Sent message successfully'), false, $new_data ?? [], 200);
        } catch (\Throwable $th) {
            throw $th;
            log_the_responce(
                $this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th,
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - send_chat_message()'
            );

            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function get_chat_history()
    {
        try {

            $validation = service('validation');
            $validation->setRules([
                'type' => 'required',
            ]);
            if (!$validation->withRequest($this->request)->run()) {
                $errors = $validation->getErrors();
                $response = [
                    'error' => true,
                    'message' => $errors,
                    'data' => [],
                ];
                return $this->response->setJSON($response);
            }
            $type = $this->request->getPost('type');
            $e_id = $this->request->getPost('e_id');
            $limit = $this->request->getPost('limit') ?? '5';
            $offset = $this->request->getPost('offset') ?? '0';
            $current_user_id = $this->user_details['id'];


            $user_report = fetch_details('user_reports', [
                'reporter_id' => $current_user_id,
                'reported_user_id' => $this->request->getPost('provider_id')
            ]);
            $is_block_by_user = !empty($user_report) ? 1 : 0;

            // Check if provider blocked user
            $provider_report = fetch_details('user_reports', [
                'reporter_id' => $this->request->getPost('provider_id'),
                'reported_user_id' => $current_user_id
            ]);
            $is_block_by_provider = !empty($provider_report) ? 1 : 0;


            // Set overall blocked status
            $is_blocked = $is_block_by_user == 1 ? 1 : 0;

            $db = \Config\Database::connect();
            if ($type == "0") {
                $e_id_data = fetch_details('enquiries', ['customer_id' => $current_user_id, 'userType' => 2, 'provider_id' => null, 'booking_id' => null]);
                if (!empty($e_id_data)) {
                    $e_id = $e_id_data[0]['id'];
                    $countBuilder = $db->table('chats c');
                    $countBuilder->select('COUNT(*) as total')
                        ->where('c.booking_id', null)
                        ->where('c.e_id', $e_id);
                    $totalRecords = $countBuilder->get()->getRow()->total;
                    $mainBuilder = $db->table('chats c');
                    $mainBuilder->select('c.*')
                        ->where('c.e_id', $e_id)
                        ->where('c.booking_id', null)
                        ->limit($limit, $offset);
                    $chat_record = $mainBuilder->orderBy('c.created_at', 'DESC')->get()->getResultArray();
                    $disk = fetch_current_file_manager();
                    foreach ($chat_record as $key => $row) {
                        if (!empty($chat_record[$key]['file'])) {
                            $decoded_files = json_decode($chat_record[$key]['file'], true);
                            if (is_array($decoded_files)) {
                                $tempFiles = [];
                                foreach ($decoded_files as $data) {
                                    if ($disk == 'local_server') {
                                        $file = base_url($data['file']);
                                    } elseif ($disk == 'aws_s3') {
                                        $file = fetch_cloud_front_url('chat_attachment', $data['file']);
                                    } else {
                                        $file = base_url($data['file']);
                                    }
                                    $tempFiles[] = [
                                        'file' => $file,
                                        'file_type' => $data['file_type'],
                                        'file_name' => $data['file_name'],
                                        'file_size' => $data['file_size'],
                                    ];
                                }
                                $chat_record[$key]['file'] = $tempFiles;
                            } else {
                                $chat_record[$key]['file'] = [];
                            }
                        } else {
                            $chat_record[$key]['file'] = [];
                        }
                    }

                    return response_helper(labels(DATA_FETCHED_SUCCESSFULLY, 'Data fetched successfully'), false, $chat_record, 200, ['total' => $totalRecords, 'is_blocked' => $is_blocked, 'is_block_by_user' => $is_block_by_user, 'is_block_by_provider' => $is_block_by_provider]);
                } else {
                    return response_helper(labels(NO_DATA_FOUND, 'No data Found'), false, [], 200, ['total' => 0, 'is_blocked' => $is_blocked, 'is_block_by_user' => $is_block_by_user, 'is_block_by_provider' => $is_block_by_provider]);
                }
            } else if ($type = "1") {
                $booking_id = $this->request->getPost('booking_id');
                if ($booking_id == null) {
                    $enquiry = fetch_details('enquiries', ['customer_id' => $current_user_id, 'userType' => 2, 'booking_id' => NULL, 'provider_id' => $this->request->getPost('provider_id')]);
                } else {
                    $enquiry = fetch_details('enquiries', ['customer_id' => $current_user_id, 'userType' => 2, 'booking_id' => $booking_id]);
                }
                if (!empty($enquiry)) {
                    if ($enquiry[0]['booking_id'] != null) {
                        $e_id = $enquiry[0]['id'];
                        $booking_id = $enquiry[0]['booking_id'];
                        $countBuilder = $db->table('chats c');
                        $countBuilder->select('COUNT(*) as total')
                            ->where('c.e_id', $e_id)
                            ->where('c.booking_id', $booking_id);
                        $totalRecords = $countBuilder->get()->getRow()->total;
                        $mainBuilder = $db->table('chats c');
                        $mainBuilder->select('c.*')
                            ->where('c.e_id', $e_id)
                            ->where('c.booking_id', $booking_id)
                            ->limit($limit, $offset);
                        $chat_record = $mainBuilder->orderBy('c.created_at', 'DESC')->get()->getResultArray();
                        $disk = fetch_current_file_manager();
                        foreach ($chat_record as $key => $row) {
                            $new_data = getSenderReceiverDataForChatNotification($row['sender_id'], $row['receiver_id'], $row['id'], $row['created_at'], 'provider_booking', 'yes');
                            $chat_record[$key]['sender_details'] = $new_data['sender_details'];
                            $chat_record[$key]['receiver_details'] = $new_data['receiver_details'];
                            if (!empty($chat_record[$key]['file'])) {
                                $decoded_files = json_decode($chat_record[$key]['file'], true);
                                if (is_array($decoded_files)) {
                                    $tempFiles = [];
                                    foreach ($decoded_files as $data) {
                                        if ($disk == 'local_server') {
                                            $file = base_url($data['file']);
                                        } elseif ($disk == 'aws_s3') {
                                            $file = fetch_cloud_front_url('chat_attachment', $data['file']);
                                        } else {
                                            $file = base_url($data['file']);
                                        }
                                        $tempFiles[] = [
                                            'file' => $file,
                                            'file_type' => $data['file_type'],
                                            'file_name' => $data['file_name'],
                                            'file_size' => $data['file_size'],
                                        ];
                                    }
                                    $chat_record[$key]['file'] = $tempFiles;
                                } else {
                                    $chat_record[$key]['file'] = [];
                                }
                            } else {
                                $chat_record[$key]['file'] = [];
                            }
                        }
                        return response_helper(labels(DATA_FETCHED_SUCCESSFULLY, 'Data fetched successfully'), false, $chat_record, 200, ['total' => $totalRecords, 'is_blocked' => $is_blocked, 'is_block_by_user' => $is_block_by_user, 'is_block_by_provider' => $is_block_by_provider]);
                    } else {
                        $e_id = $enquiry[0]['id'];
                        $countBuilder = $db->table('chats c');
                        $countBuilder->select('COUNT(*) as total')
                            ->where('c.e_id', $e_id);
                        $totalRecords = $countBuilder->get()->getRow()->total;
                        $mainBuilder = $db->table('chats c');
                        $mainBuilder->select('c.*')
                            ->where('c.e_id', $e_id)
                            ->limit($limit, $offset);
                        $chat_record = $mainBuilder->orderBy('c.created_at', 'DESC')->get()->getResultArray();
                        $disk = fetch_current_file_manager();
                        foreach ($chat_record as $key => $row) {
                            $new_data = getSenderReceiverDataForChatNotification($row['sender_id'], $row['receiver_id'], $row['id'], $row['created_at'], 'provider_booking', 'yes');
                            $chat_record[$key]['sender_details'] = $new_data['sender_details'];
                            $chat_record[$key]['receiver_details'] = $new_data['receiver_details'];
                            if (!empty($chat_record[$key]['file'])) {
                                $decoded_files = json_decode($chat_record[$key]['file'], true);
                                if (is_array($decoded_files)) {
                                    $tempFiles = [];
                                    foreach ($decoded_files as $data) {
                                        if ($disk == 'local_server') {
                                            $file = base_url($data['file']);
                                        } elseif ($disk == 'aws_s3') {
                                            $file = fetch_cloud_front_url('chat_attachment', $data['file']);
                                        } else {
                                            $file = base_url($data['file']);
                                        }
                                        $tempFiles[] = [
                                            'file' => $file,
                                            'file_type' => $data['file_type'],
                                            'file_name' => $data['file_name'],
                                            'file_size' => $data['file_size'],
                                        ];
                                    }
                                    $chat_record[$key]['file'] = $tempFiles;
                                } else {
                                    $chat_record[$key]['file'] = [];
                                }
                            } else {
                                $chat_record[$key]['file'] = [];
                            }
                        }
                        return response_helper(labels(DATA_FETCHED_SUCCESSFULLY, 'Data fetched successfully'), false, $chat_record, 200, ['total' => $totalRecords, 'is_blocked' => $is_blocked, 'is_block_by_user' => $is_block_by_user, 'is_block_by_provider' => $is_block_by_provider]);
                    }
                } else {
                    return response_helper(labels(NO_DATA_FOUND, 'No data Found'), false, [], 200, ['total' => 0, 'is_blocked' => $is_blocked, 'is_block_by_user' => $is_block_by_user, 'is_block_by_provider' => $is_block_by_provider]);
                }
            }
        } catch (\Throwable $th) {
            throw $th;
            $response['error'] = true;
            $response['message'] = labels(SOMETHING_WENT_WRONG, 'Something went wrong');
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_POST) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_chat_history()');
            return $this->response->setJSON($response);
        }
    }

    public function customer_message_inbox()
    {
        $db = \Config\Database::connect();
        $userId = $this->user_details['id'];
        $readId = (int)$this->request->getPost('read_message_id');
        if ($readId > 0) {
            $message = $db->table('chats')->where(['id'=>$readId,'receiver_id'=>$userId,'receiver_type'=>2,'sender_type'=>1])->get()->getRowArray();
            if (!$message) return $this->response->setStatusCode(404)->setJSON(['error'=>true,'message'=>'Message not found']);
            $db->table('chats')->where(['receiver_id'=>$userId,'receiver_type'=>2,'sender_type'=>1,'sender_id'=>$message['sender_id'],'booking_id'=>$message['booking_id'],'e_id'=>$message['e_id']])
                ->where('id <=', $readId)->update(['customer_read_at'=>date('Y-m-d H:i:s')]);
        }
        $query = $db->table('chats c')->join('users u','u.id=c.sender_id')
            ->join('partner_details pd','pd.partner_id=c.sender_id')
            ->where(['c.receiver_id'=>$userId,'c.receiver_type'=>2,'c.sender_type'=>1])
            ->where('c.customer_read_at', null);
        $count = (clone $query)->countAllResults();
        $latest = $query->select('c.*, pd.company_name, u.image')->orderBy('c.id','DESC')->get(1)->getRowArray();
        $chat = null;
        if ($latest) {
            $translated = $this->getTranslatedPartnerData($latest['sender_id'], ['company_name'=>$latest['company_name'],'username'=>'','about'=>'','long_description'=>'']);
            $chat = ['id'=>(string)$latest['sender_id'],'partner_id'=>(string)$latest['sender_id'],
                'partner_name'=>$latest['company_name'],'translated_partner_name'=>$translated['translated_company_name']??$latest['company_name'],
                'booking_id'=>(string)($latest['booking_id'] ?: '0'),'receiver_type'=>'1','sender_type'=>'1',
                'sender_id'=>(string)$userId,'un_read_chats'=>$count];
        }
        return $this->response->setJSON(['error'=>false,'unread_count'=>$count,
            'latest_message_id'=>(int)($latest['id']??0),'preview'=>$latest['message']??'', 'chat'=>$chat]);
    }

    public function get_chat_providers_list()
    {
        try {
            $limit = $this->request->getPost('limit') ?? 5;
            $offset = $this->request->getPost('offset') ?? 0;
            $filter_type = $this->request->getPost('filter_type') ?? null; // 'booking' or 'pre_booking'
            $order_status_filter = $this->request->getPost('order_status') ?? null; // New filter
            $db = \Config\Database::connect();
            // ------------------ FETCH BOOKING-RELATED CHATS ------------------
            $builder = $db->table('users u');
            $builder->select('u.id, u.username as customer_name, MAX(c.created_at) AS last_chat_date, 
                             c.booking_id, o.id as order_id, o.status as order_status, 
                             pd.partner_id, pd.company_name as partner_name, ps.image')
                ->join('chats c', "(c.sender_id = u.id AND c.sender_type = 2) OR (c.receiver_id = u.id AND c.receiver_type = 2)")
                ->join('orders o', "o.id = c.booking_id")
                ->join('partner_details pd', "pd.partner_id = o.partner_id")
                ->join('users ps', "ps.id = pd.partner_id")
                ->where('o.user_id', $this->user_details['id'])
                ->groupBy('c.booking_id')
                ->orderBy('last_chat_date', 'DESC');
            $bookingChats = $builder->get()->getResultArray();

            // Add blocking info after fetching chats
            foreach ($bookingChats as &$chat) {
                $chat['translated_order_status'] = getTranslatedValue($chat['order_status'], 'panel');
                $user_report = fetch_details('user_reports', ['reporter_id' => $this->user_details['id'], 'reported_user_id' => $chat['partner_id']], ['id']);
                $provider_report = fetch_details('user_reports', ['reporter_id' => $chat['partner_id'], 'reported_user_id' => $this->user_details['id']], ['id']);

                $chat['is_blocked'] = (!empty($user_report) || !empty($provider_report)) ? 1 : 0;
                $chat['is_block_by_user'] = !empty($user_report) ? 1 : 0;
                $chat['is_block_by_provider'] = !empty($provider_report) ? 1 : 0;
            }
            unset($chat);

            // ------------------ FETCH PRE-BOOKING CHATS ------------------
            $subquery = $db->table('users u')
                ->select('u.id, u.username as customer_name, MAX(c.created_at) AS last_chat_date, 
                         c.booking_id, pd.partner_id, pd.company_name as partner_name, ps.image')
                ->join('chats c', "(c.sender_id = u.id AND c.sender_type = 2) OR (c.receiver_id = u.id AND c.receiver_type = 2)")
                ->join('enquiries e', "e.id = c.e_id")
                ->join('partner_details pd', "pd.partner_id = e.provider_id")
                ->join('users ps', "ps.id = pd.partner_id")
                ->where('e.customer_id', $this->user_details['id'])
                ->groupBy('e.provider_id')
                ->orderBy('last_chat_date', 'DESC');
            $preBookingChats = $subquery->get()->getResultArray();

            // Add blocking info after fetching pre-booking chats
            foreach ($preBookingChats as &$chat) {
                $user_report = fetch_details('user_reports', ['reporter_id' => $this->user_details['id'], 'reported_user_id' => $chat['partner_id']], ['id']);
                $provider_report = fetch_details('user_reports', ['reporter_id' => $chat['partner_id'], 'reported_user_id' => $this->user_details['id']], ['id']);

                $chat['is_blocked'] = (!empty($user_report) || !empty($provider_report)) ? 1 : 0;
                $chat['is_block_by_user'] = !empty($user_report) ? 1 : 0;
                $chat['is_block_by_provider'] = !empty($provider_report) ? 1 : 0;
                $chat['order_id'] = null;
                $chat['order_status'] = null;
                $chat['translated_status'] = null;
            }
            unset($chat);

            // ------------------ MERGE ALL CHATS ------------------
            $mergedChats = array_merge($bookingChats, $preBookingChats);

            // ------------------ FORMAT IMAGE PATHS AND ADD TRANSLATIONS ------------------
            foreach ($mergedChats as &$chat) {
                $chat['receiver_type'] = '1';
                $chat['sender_type'] = '1';
                $chat['sender_id'] = (string)$this->user_details['id'];
                $chat['un_read_chats'] = $db->table('chats')->where([
                    'receiver_id'=>$this->user_details['id'], 'receiver_type'=>2,
                    'sender_id'=>$chat['partner_id'], 'sender_type'=>1,
                    'booking_id'=>$chat['booking_id'] ?: null, 'customer_read_at'=>null
                ])->countAllResults();
                // Add translation support for partner names
                if (!empty($chat['partner_id'])) {
                    $partnerData = [
                        'company_name' => $chat['partner_name'] ?? '',
                        'about' => '',
                        'long_description' => '',
                        'username' => $chat['username'] ?? ''
                    ];
                    $translatedData = $this->getTranslatedPartnerData($chat['partner_id'], $partnerData);
                    $chat['partner_name'] = $translatedData['company_name'];
                    $chat['translated_partner_name'] = $translatedData['translated_company_name'] ?? $translatedData['company_name'];
                    $chat['translated_username'] = $translatedData['translated_username'] ?? $translatedData['username'];
                }

                $imagePath = $chat['image'] ?? '';
                $chat['image'] = (file_exists(FCPATH . 'public/backend/assets/profiles/' . $imagePath))
                    ? base_url('public/backend/assets/profiles/' . $imagePath)
                    : ((file_exists(FCPATH . $imagePath))
                        ? base_url($imagePath)
                        : ((!file_exists(FCPATH . "public/uploads/users/partners/" . $imagePath))
                            ? base_url("public/backend/assets/profiles/default.png")
                            : base_url("public/uploads/users/partners/" . $imagePath)
                        )
                    );
            }
            unset($chat);

            // ------------------ APPLY FILTERS ------------------
            if ($filter_type === 'booking') {
                $mergedChats = array_values(array_filter($mergedChats, function ($chat) {
                    return (!empty($chat['booking_id']) && $chat['booking_id'] !== null);
                }));
            } elseif ($filter_type === 'pre_booking') {
                $mergedChats = array_values(array_filter($mergedChats, function ($chat) {
                    return empty($chat['booking_id']);
                }));
            }

            if (!is_null($order_status_filter)) {
                $mergedChats = array_values(array_filter($mergedChats, function ($chat) use ($order_status_filter) {
                    return isset($chat['order_status']) && $chat['order_status'] == $order_status_filter;
                }));
            }

            // ------------------ SORT CHATS BY LAST CHAT DATE ------------------
            usort($mergedChats, function ($a, $b) {
                return strtotime($b['last_chat_date']) <=> strtotime($a['last_chat_date']);
            });

            // ------------------ PAGINATION ------------------
            $totalRecords = count($mergedChats);
            $mergedChats = array_slice($mergedChats, $offset, $limit);

            return response_helper(labels(CHAT_RETRIEVED_SUCCESSFULLY, 'Chats retrieved successfully'), false, $mergedChats, 200, ['total' => $totalRecords]);
        } catch (\Throwable $th) {
            throw $th;
            return $this->response->setJSON(['error' => true, 'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong')]);
        }
    }

    public function paystack_transaction_webview()
    {
        header("Content-Type: text/html");
        $validation = \Config\Services::validation();
        $validation->setRules(
            [
                'user_id' => 'required|numeric',
                'order_id' => 'required',
                'amount' => 'required',
            ]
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
        $user_id = $_GET['user_id'];
        $order_id = $_GET['order_id'];
        $amount = intval(str_replace(',', '', $_GET['amount']));
        $user_data = fetch_details('users', ['id' => $user_id])[0];
        $paystack = new Paystack();
        $paystack_credentials = $paystack->get_credentials();
        $secret_key = $paystack_credentials['secret'];
        $url = "https://api.paystack.co/transaction/initialize";
        $encryption = order_encrypt($user_id, $amount, $order_id);
        $fields = [
            'email' => $user_data['email'],
            'amount' => $amount * 100,
            'currency' => $paystack_credentials['currency'],
            'callback_url' => base_url() . 'api/v1/app_paystack_payment_status?payment_status=Completed',
            'metadata' => [
                'cancel_action' => base_url() . 'api/v1/app_paystack_payment_status?order_id=' . $encryption . '&payment_status=Failed',
                'order_id' => $order_id,
            ]
        ];
        if (isset($_GET['additional_charges_transaction_id'])) {
            $transaction_id = $_GET['additional_charges_transaction_id'];
            $fields['metadata']['additional_charges_transaction_id'] = $transaction_id;
        }
        $fields_string = http_build_query($fields);
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $fields_string);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            "Authorization: Bearer " . $secret_key,
            "Cache-Control: no-cache",
        ));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $result = curl_exec($ch);
        unset($ch);
        $result_data = json_decode($result, true);
        if (isset($result_data['data']['authorization_url'])) {
            header('Location: ' . $result_data['data']['authorization_url']);
            exit;
        } else {
            $response = [
                'error' => true,
                'message' => labels(FAILED_TO_INITIALIZE_TRANSACTION, 'Failed to initialize transaction'),
                'data' => $result_data,
            ];
            return $this->response->setJSON($response);
        }
    }

    public function app_paystack_payment_status()
    {
        $data = $_GET;
        if (isset($data['reference']) && isset($data['trxref']) && isset($data['payment_status'])) {
            $response['error'] = false;
            $response['message'] = labels(PAYMENT_COMPLETED_SUCCESSFULLY, 'Payment Completed Successfully');
            $response['payment_status'] = "Completed";
            $response['data'] = $data;
        } elseif (isset($data['order_id']) && isset($data['payment_status'])) {
            $order_id = order_decrypt($_GET['order_id']);
            update_details(['payment_status' => 2], ['id' => $order_id[2]], 'orders');
            update_details(['status' => 'cancelled'], ['id' => $order_id[2]], 'orders');
            $data = [
                'transaction_type' => 'transaction',
                'user_id' => $order_id[0],
                'partner_id' => "",
                'order_id' => $order_id[2],
                'type' => 'paystack',
                'txn_id' => "",
                'amount' => $order_id[1],
                'status' => 'failed',
                'currency_code' => "",
                'message' => 'Booking is cancelled',
            ];
            add_transaction($data);
            $response['error'] = true;
            $response['message'] = labels(PAYMENT_CANCELLED_DECLINED, 'Payment Cancelled / Declined');
            $response['payment_status'] = "Failed";
            $response['data'] = $_GET;
        }
        print_r(json_encode($response));
    }

    public function flutterwave_webview()
    {
        try {
            header("Content-Type: application/json");
            $validation = \Config\Services::validation();
            $validation->setRules([
                'user_id' => 'required|numeric',
                'order_id' => 'required',
                'amount' => 'required',
            ]);
            if (!$validation->withRequest($this->request)->run()) {
                $errors = $validation->getErrors();
                $response = [
                    'error' => true,
                    'message' => $errors,
                    'data' => [],
                ];
                return $this->response->setJSON($response);
            }
            $settings = get_settings('general_settings', true);
            $logo = base_url("public/uploads/site/" . $settings['logo']);
            $user_id = $this->request->getVar('user_id');
            $user = fetch_details('users', ['id' => $user_id]);
            if (empty($user)) {
                $response = [
                    'error' => true,
                    'message' => labels(USER_NOT_FOUND, 'User not found!'),
                ];
                return $this->response->setJSON($response);
            }
            $flutterwave = new Flutterwave();
            $flutterwave_credentials = $flutterwave->get_credentials();
            $payment_gateways_settings = get_settings('payment_gateways_settings', true);


            if ($payment_gateways_settings['flutterwave_website_url'] != "") {
                $return_url = $payment_gateways_settings['flutterwave_website_url'] . "/payment-status?order_id=" . $this->request->getVar('order_id');
            } else {
                $return_url = base_url('/api/v1/flutterwave_payment_status');
            }
            $currency = $flutterwave_credentials['currency_code'] ?? "NGN";
            $meta_data = [
                'user_id' => $user_id,
                'order_id' => $this->request->getVar('order_id'),
            ];
            if (isset($_GET['additional_charges_transaction_id'])) {
                $transaction_id = $_GET['additional_charges_transaction_id'];
                $meta_data['additional_charges_transaction_id'] = $transaction_id;
            }
            $company_title = getTranslatedSetting('general_settings', 'company_title');
            $data = [
                'tx_ref' => "eDemand-" . time() . "-" . rand(1000, 9999),
                'amount' => $this->request->getVar('amount'),
                'currency' => $currency,
                'redirect_url' => $return_url,
                'payment_options' => 'card',
                'meta' => $meta_data,
                'customer' => [
                    'email' => (!empty($user[0]['email'])) ? $user[0]['email'] : $settings['support_email'],
                    'phonenumber' => $user[0]['phone'] ?? '',
                    'name' => $user[0]['username'] ?? '',
                ],
                'customizations' => [
                    'title' => $company_title . " Payments",
                    'description' => "Online payments on " . $company_title,
                    'logo' => (!empty($logo)) ? $logo : "",
                ],
            ];
            $payment = $flutterwave->create_payment($data);
            if (!empty($payment)) {
                $payment = json_decode($payment, true);
                if (isset($payment['status']) && $payment['status'] == 'success' && isset($payment['data']['link'])) {
                    $response = [
                        'error' => false,
                        'message' => labels(PAYMENT_LINK_GENERATED_FOLLOW_THE_LINK_TO_MAKE_THE_PAYMENT, 'Payment link generated. Follow the link to make the payment!'),
                        'link' => $payment['data']['link'],
                    ];
                    header('Location: ' . $payment['data']['link']);
                    exit;
                } else {
                    $response = [
                        'error' => true,
                        'message' => labels(COULD_NOT_INITIATE_PAYMENT, 'Could not initiate payment. ' . $payment['message']),
                        'link' => "",
                    ];
                }
            } else {
                $response = [
                    'error' => true,
                    'message' => labels(COULD_NOT_INITIATE_PAYMENT_TRY_AGAIN_LATER, 'Could not initiate payment. Try again later!'),
                    'link' => "",
                ];
            }
            print_r(json_encode($response));
        } catch (\Throwable $th) {

            log_message('error', 'Error in Flutterwave Webview: ' . $th->getMessage() . "\n" . $th->getTraceAsString());

            $response = [
                'error' => true,
                'message' => labels(AN_ERROR_OCCURRED_PLEASE_TRY_AGAIN_LATER, 'An error occurred. Please try again later.'),
            ];
            // If you're in development mode, show the exact error message
            if (ENVIRONMENT === 'development') {
                $response['error_message'] = $th->getMessage();
                $response['error_trace'] = $th->getTraceAsString();
            }
            return $this->response->setJSON($response);
        }
    }

    public function flutterwave_payment_status()
    {
        if (isset($_GET['transaction_id']) && !empty($_GET['transaction_id'])) {
            $transaction_id = $_GET['transaction_id'];
            $flutterwave = new Flutterwave();
            $transaction = $flutterwave->verify_transaction($transaction_id);
            if (!empty($transaction)) {
                $transaction = json_decode($transaction, true);
                if ($transaction['status'] == 'error') {
                    $response['error'] = true;
                    $response['message'] = $transaction['message'];
                    $response['amount'] = 0;
                    $response['status'] = "failed";
                    $response['currency'] = "NGN";
                    $response['transaction_id'] = $transaction_id;
                    $response['reference'] = "";
                    print_r(json_encode($response));
                    return false;
                }
                if ($transaction['status'] == 'success' && $transaction['data']['status'] == 'successful') {
                    $response['error'] = false;
                    $response['message'] = labels(PAYMENT_HAS_BEEN_COMPLETED_SUCCESSFULLY, 'Payment has been completed successfully');
                    $response['amount'] = $transaction['data']['amount'];
                    $response['currency'] = $transaction['data']['currency'];
                    $response['status'] = $transaction['data']['status'];
                    $response['transaction_id'] = $transaction['data']['id'];
                    $response['reference'] = $transaction['data']['tx_ref'];
                    print_r(json_encode($response));
                    return false;
                } else if ($transaction['status'] == 'success' && $transaction['data']['status'] != 'successful') {
                    $response['error'] = true;
                    $response['message'] = labels(PAYMENT_IS, "Payment is ") . $transaction['data']['status'];
                    $response['amount'] = $transaction['data']['amount'];
                    $response['currency'] = $transaction['data']['currency'];
                    $response['status'] = $transaction['data']['status'];
                    $response['transaction_id'] = $transaction['data']['id'];
                    $response['reference'] = $transaction['data']['tx_ref'];
                    update_details(['payment_status' => 2, 'status' => 'cancelled'], ['id' => $transaction['meta']['order_id']], 'orders');
                    $data = [
                        'transaction_type' => 'transaction',
                        'user_id' =>  $transaction['meta']['order_id'],
                        'partner_id' => "",
                        'order_id' =>  $transaction['meta']['order_id'],
                        'type' => 'flutterwave',
                        'txn_id' => "",
                        'amount' => $transaction['data']['amount'],
                        'status' => 'failed',
                        'currency_code' => "",
                        'message' => 'Booking is cancelled',
                    ];
                    $insert_id = add_transaction($data);
                    print_r(json_encode($response));
                    return false;
                }
            } else {
                $response['error'] = true;
                $response['message'] = labels(TRANSACTION_NOT_FOUND, 'Transaction not found');
                print_r(json_encode($response));
            }
        } else {
            $response['error'] = true;
            $response['message'] = labels(INVALID_REQUEST, 'Invalid request!');
            print_r(json_encode($response));
            return false;
        }
    }

    public function make_custom_job_request()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules([
                'category_id'               => 'required',
                'service_title'             => 'required',
                'service_short_description' => 'required',
                'min_price'                 => 'required',
                'max_price'                 => 'required',
                'requested_start_date'      => 'required|valid_date[Y-m-d]',
                'requested_start_time'      => 'required',
                'requested_end_date'        => 'required|valid_date[Y-m-d]',
                'requested_end_time'        => 'required',
                'latitude'        => 'required',
                'longitude'        => 'required',
            ]);
            if (!$validation->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => $validation->getErrors(),
                    'data'    => [],
                ]);
            }
            $today = date('Y-m-d');
            $startDate = $this->request->getVar('requested_start_date');
            $endDate = $this->request->getVar('requested_end_date');
            if ($startDate < $today) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(PLEASE_SELECT_AN_UPCOMING_START_DATE, 'Please select an upcoming start date!'),
                ]);
            }
            if ($endDate < $today) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(PLEASE_SELECT_AN_UPCOMING_END_DATE, 'Please select an upcoming end date!'),
                ]);
            }
            $user_id = $this->user_details['id'];
            $data = [
                'user_id'                   => $user_id,
                'category_id'               => $this->request->getVar('category_id'),
                'service_title'             => $this->request->getVar('service_title'),
                'service_short_description' => $this->request->getVar('service_short_description'),
                'min_price'                 => $this->request->getVar('min_price'),
                'max_price'                 => $this->request->getVar('max_price'),
                'requested_start_date'      => $startDate,
                'requested_start_time'      => $this->request->getVar('requested_start_time'),
                'requested_end_date'        => $endDate,
                'requested_end_time'        => $this->request->getVar('requested_end_time'),
                'status'                    => 'pending'
            ];
            $insert = insert_details($data, 'custom_job_requests');
            if ($insert) {
                // Send notification to related providers (existing functionality)
                send_notification_to_related_providers($this->request->getVar('category_id'), $insert, $this->request->getVar('latitude'), $this->request->getVar('longitude'));

                // Send template-based notifications to admin and providers
                try {
                    // log_message('info', '[NEW_CUSTOM_JOB_REQUEST] Starting notification process for custom_job_request_id: ' . $insert['id']);

                    // Get customer information
                    $customerData = fetch_details('users', ['id' => $user_id], ['username']);
                    $customerName = !empty($customerData) ? $customerData[0]['username'] : 'Customer';
                    // log_message('info', '[NEW_CUSTOM_JOB_REQUEST] Customer name: ' . $customerName . ', Customer ID: ' . $user_id);

                    // Get category information
                    $categoryData = fetch_details('categories', ['id' => $this->request->getVar('category_id')], ['name']);
                    $categoryName = !empty($categoryData) ? $categoryData[0]['name'] : 'Category';
                    // log_message('info', '[NEW_CUSTOM_JOB_REQUEST] Category name: ' . $categoryName . ', Category ID: ' . $this->request->getVar('category_id'));

                    // Get currency from settings
                    $currency = get_settings('general_settings', true)['currency'] ?? 'USD';

                    // Prepare context data for the notification template
                    $context = [
                        'customer_name' => $customerName,
                        'customer_id' => $user_id,
                        'custom_job_request_id' => $insert['id'],
                        'service_title' => $this->request->getVar('service_title'),
                        'service_short_description' => $this->request->getVar('service_short_description'),
                        'category_name' => $categoryName,
                        'category_id' => $this->request->getVar('category_id'),
                        'min_price' => number_format($this->request->getVar('min_price'), 2),
                        'max_price' => number_format($this->request->getVar('max_price'), 2),
                        'currency' => $currency,
                        'requested_start_date' => $startDate,
                        'requested_start_time' => $this->request->getVar('requested_start_time'),
                        'requested_end_date' => $endDate,
                        'requested_end_time' => $this->request->getVar('requested_end_time')
                    ];
                    // log_message('info', '[NEW_CUSTOM_JOB_REQUEST] Context prepared: ' . json_encode($context));

                    // Get all admin user IDs (group_id = 1)
                    $db = \Config\Database::connect();
                    $adminUsers = $db->table('users_groups')
                        ->select('user_id')
                        ->where('group_id', 1)
                        ->get()
                        ->getResultArray();

                    // Get provider IDs who match the category (similar to send_notification_to_related_providers logic)
                    $partners = fetch_details('partner_details', ['is_accepting_custom_jobs' => 1], ['partner_id', 'custom_job_categories']);
                    $providerIds = [];
                    foreach ($partners as $partner) {
                        // Ensure custom_job_categories is a valid JSON string
                        $category_ids = !empty($partner['custom_job_categories'])
                            ? json_decode($partner['custom_job_categories'], true)
                            : [];
                        if (is_array($category_ids) && in_array($this->request->getVar('category_id'), $category_ids)) {
                            $providerIds[] = $partner['partner_id'];
                        }
                    }

                    // Combine admin and provider user IDs
                    $recipientUserIds = array_column($adminUsers, 'user_id');
                    // Add provider IDs if not already in the list
                    foreach ($providerIds as $providerId) {
                        if (!in_array($providerId, $recipientUserIds)) {
                            $recipientUserIds[] = $providerId;
                        }
                    }
                    $db->close();

                    // log_message('info', '[NEW_CUSTOM_JOB_REQUEST] Queueing notification to admin users and providers. Total recipients: ' . count($recipientUserIds));

                    // Queue notification to both admin users and providers in a single call
                    queue_notification_service(
                        eventType: 'new_custom_job_request',
                        recipients: [],
                        context: $context,
                        options: [
                            'user_ids' => $recipientUserIds, // Admin users + providers
                            'channels' => ['fcm', 'email', 'sms'] // All channels - service will check preferences
                        ]
                    );
                    // log_message('info', '[NEW_CUSTOM_JOB_REQUEST] Notification result: ' . json_encode($result));
                } catch (\Throwable $notificationError) {
                    // log_message('error', '[NEW_CUSTOM_JOB_REQUEST] Notification error: ' . $notificationError->getMessage());
                    log_message('error', '[NEW_CUSTOM_JOB_REQUEST] Notification error trace: ' . $notificationError->getTraceAsString());
                }
            }
            $response = $insert ?
                ['error' => false, 'message' => labels(REQUEST_SUCCESSFUL, 'Request successful!')] :
                ['error' => true, 'message' => labels(REQUEST_FAILED, 'Request failed!')];
            return $this->response->setJSON($response);
        } catch (\Throwable $th) {
            throw $th;
            log_the_responce(
                $this->request->header('Authorization') . ' Params passed: ' . json_encode($_POST) . " Issue => " . $th,
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - make_custom_job_request()'
            );
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function fetch_my_custom_job_requests()
    {
        try {
            $db = \Config\Database::connect();
            $disk = fetch_current_file_manager();

            // Fetch single custom job request by id when id param is passed
            if (!empty($this->request->getPost('id'))) {
                $job_id = (int) $this->request->getPost('id');
                $data = $db->table('custom_job_requests cj')
                    ->select('cj.*, c.name as category_name, c.parent_id as category_parent_id, c.image as category_image')
                    ->join('categories c', 'c.id = cj.category_id', 'left')
                    ->where('cj.user_id', $this->user_details['id'])
                    ->where('cj.id', $job_id)
                    ->get()
                    ->getResultArray();
                $total = count($data);
                foreach ($data as $index => $row) {
                    $data[$index]['translated_status'] = getTranslatedValue($row['status'], 'panel');
                    if ($disk == 'local_server') {
                        $localPath = base_url('/public/uploads/categories/' . $row['category_image']);
                        $category_image = check_exists($localPath) ? $localPath : '';
                    } else if ($disk == "aws_s3") {
                        $category_image = fetch_cloud_front_url('categories', $row['category_image']);
                    } else {
                        $category_image = $row['category_image'];
                    }
                    $data[$index]['total_bids'] = 0;
                    $data[$index]['bidders'] = [];
                    $data[$index]['category_image'] = $category_image;
                    $biddersBuilder = $db->table('partner_bids pb')
                        ->select('pd.banner as provider_image')
                        ->join('partner_details pd', 'pd.partner_id = pb.partner_id', 'left')
                        ->where('pb.custom_job_request_id', $row['id'])
                        ->get()
                        ->getResultArray();
                    foreach ($biddersBuilder as $index1 => $bidRow) {
                        if ($disk == "local_server") {
                            $biddersBuilder[$index1]['provider_image'] = (file_exists($bidRow['provider_image'])) ? base_url($bidRow['provider_image']) : base_url('public/backend/assets/profiles/default.png');
                        } else if ($disk == "aws_s3") {
                            $biddersBuilder[$index1]['provider_image'] = fetch_cloud_front_url('banner', $bidRow['provider_image']);
                        } else {
                            $biddersBuilder[$index1]['provider_image'] = base_url('public/backend/assets/profiles/default.png');
                        }
                    }
                    $data[$index]['total_bids'] = count($biddersBuilder);
                    $data[$index]['bidders'] = $biddersBuilder;
                }
                if (!empty($data)) {
                    $data = update_category_names_in_query_results($data);
                    return response_helper(labels(MY_CUSTOM_JOBS_FETCHED_SUCCESSFULLY, 'My Custom Jobs fetched successfully'), false, $data, 200, ['total' => $total]);
                }
                return response_helper(labels(MY_CUSTOM_JOBS_NOT_FOUND, 'My Custom Jobs not found'), false);
            }

            // Default: list custom job requests with pagination
            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 10;
            $offset = !empty($this->request->getPost('offset')) ? $this->request->getPost('offset') : 0;
            $sort = !empty($this->request->getPost('sort')) ? $this->request->getPost('sort') : 'id';
            $order = !empty($this->request->getPost('order')) ? $this->request->getPost('order') : 'DESC';
            $builder = $db->table('custom_job_requests cj');
            $total = $builder->select('COUNT(id) as total')->where('user_id', $this->user_details['id'])->get()->getRowArray()['total'];
            $builder->select('cj.*, c.name as category_name, c.parent_id as category_parent_id,c.image as category_image');
            $data = $builder
                ->join('categories c', 'c.id = cj.category_id', 'left')
                ->orderBy($sort, $order)
                ->limit($limit, $offset)
                ->where('cj.user_id', $this->user_details['id'])
                ->get()
                ->getResultArray();

            foreach ($data as $index => $row) {
                $data[$index]['translated_status'] = getTranslatedValue($row['status'], 'panel');
                if ($disk == 'local_server') {
                    $localPath = base_url('/public/uploads/categories/' . $row['category_image']);
                    if (check_exists($localPath)) {
                        $category_image = $localPath;
                    } else {
                        $category_image = '';
                    }
                } else if ($disk == "aws_s3") {
                    $category_image = fetch_cloud_front_url('categories', $row['category_image']);
                } else {
                    $category_image = $row['category_image'];
                }
                $data[$index]['total_bids'] = 0;
                $data[$index]['bidders'] = [];
                $data[$index]['category_image'] = $category_image;
                $biddersBuilder = $db->table('partner_bids pb')
                    ->select('pd.banner as provider_image')
                    ->join('partner_details pd', 'pd.partner_id = pb.partner_id', 'left')
                    ->where('pb.custom_job_request_id', $row['id'])
                    ->get()
                    ->getResultArray();
                foreach ($biddersBuilder as $index1 => $row) {
                    if ($disk == "local_server") {
                        $biddersBuilder[$index1]['provider_image'] = (file_exists($row['provider_image'])) ? base_url($row['provider_image']) : base_url('public/backend/assets/profiles/default.png');
                    } else if ($disk == "aws_s3") {
                        $biddersBuilder[$index1]['provider_image'] = fetch_cloud_front_url('banner', $row['provider_image']);
                    } else {
                        $biddersBuilder[$index1]['provider_image'] = base_url('public/backend/assets/profiles/default.png');
                    }
                }
                $data[$index]['total_bids'] = count($biddersBuilder);
                $data[$index]['bidders'] = $biddersBuilder;
            }
            if (!empty($data)) {
                // Update category names with translations
                $data = update_category_names_in_query_results($data);

                return response_helper(labels(MY_CUSTOM_JOBS_FETCHED_SUCCESSFULLY, 'My Custom Jobs fetched successfully'), false, $data, 200, ['total' => $total]);
            } else {
                return response_helper(labels(MY_CUSTOM_JOBS_NOT_FOUND, 'My Custom Jobs not found'), false);
            }
        } catch (\Throwable $th) {
            log_the_responce(
                $this->request->header('Authorization') . ' Params passed: ' . json_encode($_POST) . " Issue => " . $th,
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - fetch_my_custom_job_requests()'
            );
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function fetch_custom_job_bidders()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules([
                'custom_job_request_id' => 'required',
            ]);
            if (!$validation->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => $validation->getErrors(),
                    'data'    => [],
                ]);
            }
            $limit = !empty($this->request->getPost('limit')) ? $this->request->getPost('limit') : 10;
            $offset = !empty($this->request->getPost('offset')) ? $this->request->getPost('offset') : 0;
            $sort = !empty($this->request->getPost('sort')) ? $this->request->getPost('sort') : 'id';
            $order = !empty($this->request->getPost('order')) ? $this->request->getPost('order') : 'DESC';
            $db = \Config\Database::connect();
            $totalBuilder = $db->table('partner_bids pb')
                ->select('COUNT(pb.id) as total_bidders')
                ->where('pb.custom_job_request_id', $this->request->getPost('custom_job_request_id'))
                ->get()
                ->getRowArray();
            $total = $totalBuilder['total_bidders'];
            $biddersBuilder = $db->table('partner_bids pb')
                ->select('pb.*, pd.company_name as company_name,u.username as provider_name,pd.advance_booking_days,pd.visiting_charges, pd.banner as provider_image,pd.at_store,pd.at_doorstep,u.payable_commision')
                ->join('partner_details pd', 'pd.partner_id = pb.partner_id', 'left')
                ->join('users u', 'u.id = pd.partner_id')
                ->where('pb.custom_job_request_id', $this->request->getPost('custom_job_request_id'))
                ->orderBy($sort, $order)
                ->limit($limit, $offset)
                ->get()
                ->getResultArray();
            $check_payment_gateway = get_settings('payment_gateways_settings', true);
            $disk = fetch_current_file_manager();
            foreach ($biddersBuilder as $index => $row) {
                // Add translation support for partner company names
                if (!empty($row['partner_id'])) {
                    $partnerData = [
                        'company_name' => $row['company_name'] ?? '',
                        'about' => '',
                        'long_description' => '',
                        'username' => $row['username'] ?? ''
                    ];
                    $translatedData = $this->getTranslatedPartnerData($row['partner_id'], $partnerData);
                    $biddersBuilder[$index]['company_name'] = $translatedData['company_name'];
                    $biddersBuilder[$index]['translated_company_name'] = $translatedData['translated_company_name'] ?? $translatedData['company_name'];
                    $biddersBuilder[$index]['translated_username'] = $translatedData['translated_username'] ?? $translatedData['username'];
                }
                $rating_data = $db->table('services_ratings sr')
                    ->select('
                    COUNT(sr.rating) as number_of_rating,
                    SUM(sr.rating) as total_rating,
                    (SUM(sr.rating) / COUNT(sr.rating)) as average_rating
                    ')
                    ->join('services s', 'sr.service_id = s.id', 'left')
                    ->join('custom_job_requests cj', 'sr.custom_job_request_id = cj.id', 'left')
                    ->join('partner_bids pd', 'pd.custom_job_request_id = cj.id', 'left')
                    ->where("(s.user_id = {$row['partner_id']}) OR (pd.partner_id = {$row['partner_id']})")
                    ->get()->getResultArray();
                $biddersBuilder[$index]['rating'] = (($rating_data[0]['average_rating'] != "") ? sprintf('%0.1f', $rating_data[0]['average_rating']) : '0.0');
                if ($disk == "local_server") {
                    $biddersBuilder[$index]['provider_image'] = (file_exists($row['provider_image'])) ? base_url($row['provider_image']) : base_url('public/backend/assets/profiles/default.png');
                } else if ($disk == "aws_s3") {
                    $biddersBuilder[$index]['provider_image'] = fetch_cloud_front_url('banner', $row['provider_image']);
                } else {
                    $biddersBuilder[$index]['provider_image'] =  base_url('public/backend/assets/profiles/default.png');
                }
                $total_orders = $db->table('orders o')->where('partner_id', $row['partner_id'])->where('status', 'completed')->select('count(o.id) as `total`')->where('o.parent_id  IS NULL')->get()->getResultArray()[0]['total'];
                $biddersBuilder[$index]['total_orders'] = $total_orders;
                $biddersBuilder[$index]['is_online_payment_allowed'] = $check_payment_gateway['payment_gateway_setting'];
                $active_partner_subscription = fetch_details('partner_subscriptions', ['partner_id' => $row['partner_id'], 'status' => 'active']);
                if (!empty($active_partner_subscription)) {
                    if ($active_partner_subscription[0]['is_commision'] == "yes") {
                        $commission_threshold = $active_partner_subscription[0]['commission_threshold'];
                    } else {
                        $commission_threshold = 0;
                    }
                } else {
                    $commission_threshold = 0;
                }
                if ($check_payment_gateway['cod_setting'] == 1 && $check_payment_gateway['payment_gateway_setting'] == 0) {
                    $biddersBuilder[$index]['is_pay_later_allowed'] = 1;
                } else if ($check_payment_gateway['cod_setting'] == 0) {
                    $biddersBuilder[$index]['is_pay_later_allowed'] = 0;
                } else {
                    $payable_commission_of_provider = $biddersBuilder[$index]['payable_commision'];
                    if (($payable_commission_of_provider >= $commission_threshold) && $commission_threshold != 0) {
                        $biddersBuilder[$index]['is_pay_later_allowed'] = 0;
                    } else {
                        $biddersBuilder[$index]['is_pay_later_allowed'] = 1;
                    }
                }
                if ($biddersBuilder[$index]['tax_amount'] == "") {
                    $biddersBuilder[$index]['final_total'] =  $biddersBuilder[$index]['counter_price'];
                } else {
                    $biddersBuilder[$index]['final_total'] =  $biddersBuilder[$index]['counter_price'] + ($biddersBuilder[$index]['tax_amount']);
                }
            }
            $data['bidders'] = $biddersBuilder;
            $custom_job = $db->table('custom_job_requests cj')
                ->select('cj.*,c.name as category_name,c.image as category_image')
                ->join('categories c', 'c.id = cj.category_id', 'left')
                ->where('cj.id', $this->request->getPost('custom_job_request_id'))
                ->get()
                ->getResultArray();
            $disk = fetch_current_file_manager();
            foreach ($custom_job as &$job) { // Use a reference to update the array directly
                if ($disk == 'local_server') {
                    $localPath = base_url('/public/uploads/categories/' . $job['category_image']);
                    if (check_exists($localPath)) {
                        $job['category_image'] = $localPath;
                    } else {
                        $job['category_image'] = '';
                    }
                } else if ($disk == "aws_s3") {
                    $job['category_image'] = fetch_cloud_front_url('categories', $job['category_image']);
                } else {
                    $job['category_image'] = $job['category_image'];
                }
            }
            unset($job); // Unset the reference to avoid unintended side effects

            // Update category names with translations
            $custom_job = update_category_names_in_query_results($custom_job);

            $data['custom_job'] = !empty($custom_job[0]) ? $custom_job[0] : [];
            if (!empty($data)) {
                return $this->response->setJSON([
                    'error'   => false,
                    'message' => labels(BIDDERS_FETCHED_SUCCESSFULLY, 'Bidders fetched successfully'),
                    'data'    => $data,
                    'total'   => $total,
                    'status'  => 200
                ]);
            } else {
                return $this->response->setJSON([
                    'error'   => false,
                    'message' => labels(NO_BIDDERS_FOUND, 'No bidders found'),
                    'data'    => [],
                    'total'   => 0,
                    'status'  => 200
                ]);
            }
        } catch (\Throwable $th) {
            throw $th;
            log_the_responce(
                $this->request->header('Authorization') . ' Params passed: ' . json_encode($_POST) . " Issue => " . $th,
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - fetch_custom_job_bidders()'
            );
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public  function  cancle_custom_job_request()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules([
                'custom_job_request_id' => 'required',
            ]);
            if (!$validation->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => $validation->getErrors(),
                    'data'    => [],
                ]);
            }
            $custom_job = fetch_details('custom_job_requests', ['id' => $this->request->getPost('custom_job_request_id')]);
            if ($custom_job[0]['status'] != "pending") {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(YOU_CAN_NOT_CANCEL_SERVICE, 'You can not cancle service'),
                    'data'    => [],
                ]);
            }
            $update = update_details(['status' => 'cancelled'], ['id' => $this->request->getPost('custom_job_request_id')], 'custom_job_requests');
            if ($update) {
                return $this->response->setJSON([
                    'error'   => false,
                    'message' => labels(CUSTOM_JOB_REQUEST_CANCELLED_SUCCESSFULLY, 'Custom Job Request cancelled successfully'),
                    'status'  => 200
                ]);
            }
        } catch (\Throwable $th) {
            log_the_responce(
                $this->request->header('Authorization') . ' Params passed: ' . json_encode($_POST) . " Issue => " . $th,
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - cancle_custom_job_request()'
            );
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function get_places_for_app()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules([
                'input' => 'required',
            ]);
            if (!$validation->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => $validation->getErrors(),
                    'data'    => [],
                ]);
            }
            $rawInput = $this->request->getGet('input');
            if (!preg_match('/^[a-zA-Z0-9\s,.-]+$/', $rawInput)) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels('invalid_input_provided', 'Invalid input provided'),
                ]);
            }
            $key = get_settings('api_key_settings', true);

            // Use Places API key if available, otherwise fall back to map API key
            if (isset($key['google_places_api']) && !empty($key['google_places_api'])) {
                $google_api_key = $key['google_places_api'];
            } else {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(PLACES_API_KEY_NOT_SET, 'Places API key is not set'),
                ]);
            }


            $input = urlencode($rawInput);
            $baseUrl = "https://maps.googleapis.com/maps/api/place/autocomplete/json";
            $url = $baseUrl . "?key=" . $google_api_key . "&input=" . $input;

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            $response = curl_exec($ch);
            unset($ch);
            return $this->response->setJSON([
                'error' => false,
                'data'  => json_decode($response, true) ?? [],
            ]);
        } catch (\Throwable $th) {
            log_the_responce(
                $this->request->header('Authorization') . ' Params passed: ' . json_encode($_POST) . " Issue => " . $th,
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_places_for_app()'
            );
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function get_place_details_for_app()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules([
                'placeid' => 'required',
            ]);
            if (!$validation->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => $validation->getErrors(),
                    'data'    => [],
                ]);
            }
            $rawPlaceId = $this->request->getGet('placeid');

            // Same allowlist validation as the autocomplete version
            if (!preg_match('/^[A-Za-z0-9_-]+$/', $rawPlaceId)) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels('invalid_input_provided', 'Invalid input provided'),
                ]);
            }

            $key = get_settings('api_key_settings', true);

            // Use Places API key if available, otherwise fall back to map API key
            if (isset($key['google_places_api']) && !empty($key['google_places_api'])) {
                $google_api_key = $key['google_places_api'];
            } else {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(PLACES_API_KEY_NOT_SET, 'Places API key is not set'),
                ]);
            }

            $placeId = urlencode($rawPlaceId);

            // Hardcoded safe Google endpoint
            $baseUrl = "https://maps.googleapis.com/maps/api/place/details/json";
            $url = $baseUrl . "?key=" . $google_api_key . "&placeid=" . $placeId;

            // Secure cURL request
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

            $response = curl_exec($ch);
            unset($ch);

            return $this->response->setJSON([
                'error' => false,
                'data'  => json_decode($response, true) ?? [],
            ]);
        } catch (\Throwable $th) {
            log_the_responce(
                $this->request->header('Authorization') . ' Params passed: ' . json_encode($_POST) . " Issue => " . $th,
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_places_for_app()'
            );
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function get_places_for_web()
    {
        try {
            $data = $this->request->getGet();

            $validation = \Config\Services::validation();
            $validation->setRules([
                'input' => 'required',
            ]);
            if (!$validation->run($data)) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => $validation->getErrors(),
                    'data'    => [],
                ]);
            }
            $rawInput   = $this->request->getGet('input');
            // $rawAddress = $this->request->getGet('address') ?? '';

            // Allowlist validation - same rules as used before
            if (!preg_match('/^[A-Za-z0-9\s,.-]+$/', $rawInput)) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels('invalid_input_provided', 'Invalid input provided'),
                ]);
            }

            $key = get_settings('api_key_settings', true);

            // Use Places API key if available, otherwise fall back to map API key
            if (isset($key['google_places_api']) && !empty($key['google_places_api'])) {
                $google_api_key = $key['google_places_api'];
            } else {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(PLACES_API_KEY_NOT_SET, 'Places API key is not set'),
                ]);
            }

            $encodedInput   = urlencode($rawInput);
            // $encodedAddress = urlencode($rawAddress);

            // Hardcoded, safe Google endpoint
            $baseUrl = "https://maps.googleapis.com/maps/api/place/autocomplete/json";
            $url = $baseUrl . "?input={$encodedInput}&key={$google_api_key}";

            // Secure cURL instead of file_get_contents
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            $response = curl_exec($ch);
            unset($ch);

            return $this->response->setJSON([
                'error' => false,
                'data'  => json_decode($response, true) ?? [],
            ]);
        } catch (\Throwable $th) {
            log_the_responce(
                $this->request->header('Authorization') . ' Params passed: ' . json_encode($_POST) . " Issue => " . $th,
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_places_for_web()'
            );
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function get_place_details_for_web()
    {
        try {
            // Safe input retrieval
            $rawLatitude  = $this->request->getGet('latitude') ?? '';
            $rawLongitude = $this->request->getGet('longitude') ?? '';
            $rawPlaceId   = $this->request->getGet('place_id') ?? '';

            if (!empty($rawLatitude) && !preg_match('/^-?\d{1,3}(\.\d+)?$/', $rawLatitude)) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels('please_enter_valid_latitude', 'Please enter valid latitude'),
                ]);
            }

            if (!empty($rawLongitude) && !preg_match('/^-?\d{1,3}(\.\d+)?$/', $rawLongitude)) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels('please_enter_valid_longitude', 'Please enter valid longitude'),
                ]);
            }

            // Google Place IDs follow a Base64URL-like pattern
            if (!empty($rawPlaceId) && !preg_match('/^[A-Za-z0-9_-]+$/', $rawPlaceId)) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels('invalid_input_provided', 'Invalid input provided'),
                ]);
            }

            $key = get_settings('api_key_settings', true);

            // Use Places API key if available, otherwise fall back to map API key
            if (isset($key['google_places_api']) && !empty($key['google_places_api'])) {
                $google_api_key = $key['google_places_api'];
            } else {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => labels(PLACES_API_KEY_NOT_SET, 'Places API key is not set'),
                ]);
            }
            $encodedLatitude  = urlencode($rawLatitude);
            $encodedLongitude = urlencode($rawLongitude);
            $encodedPlaceId   = urlencode($rawPlaceId);

            // Base URL hardcoded to prevent domain manipulation
            $baseUrl = "https://maps.googleapis.com/maps/api/geocode/json";
            $params  = [];

            if (!empty($encodedLatitude) && !empty($encodedLongitude)) {
                $params[] = "latlng={$encodedLatitude},{$encodedLongitude}";
            }

            if (!empty($encodedPlaceId)) {
                $params[] = "place_id={$encodedPlaceId}";
            }

            $params[] = "key={$google_api_key}";
            $finalUrl = $baseUrl . "?" . implode("&", $params);

            // ---- SECURE cURL REQUEST -----------------------------------

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $finalUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            $response = curl_exec($ch);
            unset($ch);

            // ------------------------------------------------------------

            return $this->response->setJSON([
                'error' => false,
                'data'  => json_decode($response, true) ?? [],
            ]);
        } catch (\Throwable $th) {
            log_the_responce(
                $this->request->header('Authorization') . ' Params passed: ' . json_encode($_POST) . " Issue => " . $th,
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_places_for_web()'
            );
            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function get_country_codes()
    {
        try {
            $country_codes = fetch_details('country_codes');
            $disk = fetch_current_file_manager();
            foreach ($country_codes as $key => $country_code) {
                if ($disk == "local_server") {
                    $country_codes[$key]['flag_image'] = base_url('/public/backend/assets/country_flags/' . $country_code['flag_image']);
                } else if ($disk == "aws_s3") {
                    $country_codes[$key]['flag_image'] = fetch_cloud_front_url('country_flags', $country_code['flag_image']);
                }
            }
            return $this->response->setJSON([
                'error' => false,
                'message' => labels(COUNTRY_CODES_FETCHED_SUCCESSFULLY, 'Country codes fetched successfully'),
                'data' => $country_codes,
            ]);
        } catch (\Throwable $th) {
            log_the_responce($this->request->header('Authorization') . ' Params: ' . json_encode($_POST) . " Issue: " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/api/V1.php - get_report_reasons()');
            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function block_user()
    {
        try {

            $validation = \Config\Services::validation();
            $validation->setRules([
                'partner_id' => 'required',
            ]);
            if (!$validation->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error'   => true,
                    'message' => $validation->getErrors(),
                    'data'    => [],
                ]);
            }

            $user_id = $this->user_details['id'];
            $partner_id = $this->request->getPost('partner_id');
            $reason_id = $this->request->getPost('reason_id');
            $additional_info = "";
            $partner_details = fetch_details('partner_details', ['partner_id' => $partner_id]);

            if (empty($partner_details)) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels(PARTNER_NOT_FOUND, 'Partner not found'),
                ]);
            }

            if (isset($reason_id) && !empty($reason_id)) {
                $reasons = fetch_details('reasons_for_report_and_block_chat', ['id' => $reason_id], ['id', 'needs_additional_info', 'type']);
                if (empty($reasons)) {
                    return $this->response->setJSON([
                        'error' => true,
                        'message' => labels(INVALID_REASON_SELECTED, 'Invalid reason selected.'),
                    ]);
                }

                if ($reasons[0]['needs_additional_info'] == "1") {

                    $validation->setRules([
                        'additional_info' => 'required',
                    ]);
                    if (!$validation->withRequest($this->request)->run()) {
                        return $this->response->setJSON([
                            'error'   => true,
                            'message' => $validation->getErrors(),
                            'data'    => [],
                        ]);
                    }

                    $additional_info = $this->request->getPost('additional_info');
                }
            }

            $user_report = fetch_details('user_reports', ['reporter_id' => $user_id, 'reported_user_id' => $partner_id], ['id']);

            if (!empty($user_report)) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels(YOU_HAVE_ALREADY_REPORTED_THIS_USER, 'You have already reported this user.'),
                ]);
            }

            $data = [
                'reporter_id' => $user_id,
                'reported_user_id' => $partner_id,
                'reason_id' => $reason_id ?? 0,
                'additional_info' => $additional_info
            ];

            $user_report_id = insert_details($data, 'user_reports', 'id');
            $user_report_id = $user_report_id['id'];

            // Send notifications for user blocking
            // Using NotificationService for all channels (FCM, Email, SMS)
            try {
                $language = get_current_language_from_request();

                // Get blocker (customer) and blocked user (provider) details
                $blocker_data = fetch_details('users', ['id' => $user_id], ['username']);

                // Get provider name if blocked user is a provider
                $blocked_user_name = 'User';
                $blocked_user_data = fetch_details('users', ['id' => $partner_id], ['username']);
                $partner_details = fetch_details('partner_details', ['partner_id' => $partner_id], ['company_name']);
                if (!empty($partner_details)) {
                    $defaultLanguage = get_default_language();
                    $translationModel = new \App\Models\TranslatedPartnerDetails_model();
                    $translatedPartnerDetails = $translationModel->getTranslatedDetails($partner_id, $defaultLanguage);
                    if (!empty($translatedPartnerDetails) && !empty($translatedPartnerDetails['company_name'])) {
                        $blocked_user_name = $translatedPartnerDetails['company_name'];
                    } else {
                        $blocked_user_name = $partner_details[0]['company_name'] ?? $blocked_user_name;
                    }
                } else {
                    $blocked_user_name = $blocked_user_data[0]['username'] ?? 'User';
                }

                // Get order_id if available from request (when reported from order booking)
                $order_id = $this->request->getPost('order_id');

                // Prepare context data for notification templates.
                // Templates contain the message content, we just provide the variables.
                $notificationContext = [
                    'blocker_name' => $blocker_data[0]['username'] ?? 'Customer',
                    'blocker_type' => 'customer',
                    'blocker_id' => $user_id,
                    'blocked_user_name' => $blocked_user_name,
                    'blocked_user_type' => 'provider',
                    'blocked_user_id' => $partner_id,
                    'user_id' => $user_id, // Customer user ID
                    'provider_id' => $partner_id, // Provider ID (legacy snake_case key)
                    'order_id' => !empty($order_id) ? $order_id : null, // Order ID if reported from order booking
                    'include_logo' => true, // Include logo in email templates
                ];

                // Attach booking / provider metadata for block-user notifications so that
                // all FCM payloads have a consistent structure with chat notifications.
                // This adds: bookingId, bookingStatus, companyName, translatedName,
                // receiverType, providerId, profile, senderId.
                $chatMetaForBlock = build_chat_message_details(
                    (int) $partner_id,
                    !empty($order_id) ? (int) $order_id : null,
                    1, // receiverType = 1 (provider) in customer->provider block flow
                    (int) $user_id
                );
                if (!empty($chatMetaForBlock) && is_array($chatMetaForBlock)) {
                    $notificationContext = array_merge($notificationContext, $chatMetaForBlock);
                }

                // Queue notifications to admin users (group_id = 1) via all channels
                queue_notification_service(
                    eventType: 'user_blocked',
                    recipients: [],
                    context: $notificationContext,
                    options: [
                        'user_groups' => [1], // Admin user group
                        'channels' => ['fcm', 'email', 'sms'], // All channels
                        'language' => $language,
                        'platforms' => ['admin_panel'] // Admin panel platform for FCM
                    ]
                );

                // Queue notifications to the blocked provider via all channels
                queue_notification_service(
                    eventType: 'user_blocked',
                    recipients: ['user_id' => $partner_id],
                    context: $notificationContext,
                    options: [
                        'channels' => ['fcm', 'email', 'sms'], // All channels
                        'language' => $language,
                        'platforms' => ['android', 'ios', 'web', 'provider_panel'] // Provider platforms
                    ]
                );
            } catch (\Throwable $notificationError) {
                // Log error but don't fail the blocking action
                log_message('error', '[USER_BLOCKED] Notification error: ' . $notificationError->getMessage());
            }

            // Queue notifications to admin users about the user report
            // Using NotificationService for all channels (FCM, Email, SMS)
            try {
                $language = get_current_language_from_request();

                // Get reporter and reported user details
                $reporter_data = fetch_details('users', ['id' => $user_id], ['username']);
                $reported_user_data = fetch_details('users', ['id' => $partner_id], ['username']);

                // Get provider name if reported user is a provider
                $reported_user_name = $reported_user_data[0]['username'] ?? 'User';
                $partner_details = fetch_details('partner_details', ['partner_id' => $partner_id], ['company_name']);
                if (!empty($partner_details)) {
                    $defaultLanguage = get_default_language();
                    $translationModel = new \App\Models\TranslatedPartnerDetails_model();
                    $translatedPartnerDetails = $translationModel->getTranslatedDetails($partner_id, $defaultLanguage);
                    if (!empty($translatedPartnerDetails) && !empty($translatedPartnerDetails['company_name'])) {
                        $reported_user_name = $translatedPartnerDetails['company_name'];
                    } else {
                        $reported_user_name = $partner_details[0]['company_name'] ?? $reported_user_name;
                    }
                }

                // Get reason name with translation support
                $report_reason = 'Not specified';
                if (!empty($reason_id)) {
                    $defaultLanguage = get_default_language();
                    $translatedReasonModel = new \App\Models\TranslatedReasonsForReportAndBlockChat_model();
                    $report_reason = $translatedReasonModel->getTranslatedReasonText($reason_id, $language, $defaultLanguage);

                    // Fallback to main table if translation not found
                    if (empty($report_reason)) {
                        $reason_data = fetch_details('reasons_for_report_and_block_chat', ['id' => $reason_id], ['reason']);
                        $report_reason = !empty($reason_data) ? ($reason_data[0]['reason'] ?? 'Not specified') : 'Not specified';
                    }
                }

                // Get order_id if available from request (when reported from order booking)
                $order_id = $this->request->getPost('order_id');

                // Prepare base context data for notification templates.
                $baseContext = [
                    'reporter_name' => $reporter_data[0]['username'] ?? 'Customer',
                    'reporter_type' => 'customer',
                    'reporter_id' => $user_id,
                    'reported_user_name' => $reported_user_name,
                    'reported_user_type' => 'provider',
                    'reported_user_id' => $partner_id,
                    'user_id' => $user_id, // Customer user ID
                    'provider_id' => $partner_id, // Provider ID (legacy snake_case key)
                    'order_id' => !empty($order_id) ? $order_id : null, // Order ID if reported from order booking
                    'report_reason' => $report_reason,
                    'report_reason_id' => $reason_id ?? 0,
                    'additional_info' => $additional_info ?: 'None',
                    'include_logo' => true, // Include logo in email templates
                ];

                // Attach booking / provider metadata for report-user notifications so that
                // all FCM payloads have the same extra fields as chat notifications.
                // This adds: bookingId, bookingStatus, companyName, translatedName,
                // receiverType, providerId, profile, senderId.
                $chatMetaForReport = build_chat_message_details(
                    (int) $partner_id,
                    !empty($order_id) ? (int) $order_id : null,
                    1, // receiverType = 1 (provider) in customer->provider report flow
                    (int) $user_id
                );
                if (!empty($chatMetaForReport) && is_array($chatMetaForReport)) {
                    $baseContext = array_merge($baseContext, $chatMetaForReport);
                }

                // Send notifications to admin users (group_id = 1) via all channels
                $adminContext = array_merge($baseContext, [
                    'notification_message' => 'A user report has been submitted on the platform. ' . $reporter_data[0]['username'] . ' (customer) has reported ' . $reported_user_name . ' (provider).',
                    'action_message' => 'Please review this report and take appropriate action.',
                ]);
                queue_notification_service(
                    eventType: 'user_reported',
                    recipients: [],
                    context: $adminContext,
                    options: [
                        'user_groups' => [1], // Admin user group
                        'channels' => ['fcm', 'email', 'sms'], // All channels
                        'language' => $language,
                        'platforms' => ['admin_panel'] // Admin panel platform for FCM
                    ]
                );

                // Queue notifications to the reported provider via all channels
                $providerContext = array_merge($baseContext, [
                    'notification_message' => 'You have been reported by ' . $reporter_data[0]['username'] . ' (customer).',
                    'action_message' => 'Please review the report details. If you believe this is a mistake, please contact support.',
                ]);
                queue_notification_service(
                    eventType: 'user_reported',
                    recipients: ['user_id' => $partner_id],
                    context: $providerContext,
                    options: [
                        'channels' => ['fcm', 'email', 'sms'], // All channels
                        'language' => $language,
                        'platforms' => ['android', 'ios', 'web', 'provider_panel'] // Provider platforms
                    ]
                );
            } catch (\Throwable $notificationError) {
                // Log error but don't fail the report submission
                log_message('error', '[USER_REPORTED] Notification error: ' . $notificationError->getMessage());
            }

            return $this->response->setJSON([
                'error' => false,
                'message' => labels(PROVIDER_BLOCKED_SUCCESSFULLY, 'Provider Blocked Successfully'),
            ]);
        } catch (\Throwable $th) {
            throw $th;
            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function unblock_user()
    {
        try {
            $customer_id = $this->user_details['id'];
            $partner_id = $this->request->getPost('partner_id');
            $user_details = fetch_details('users', ['id' => $partner_id]);
            if (empty($user_details)) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels(USER_NOT_FOUND, 'User not found'),
                ]);
            }

            $update_user = update_details(['is_blocked' => 0, 'is_block_by_user' => 0], ['sender_id' => $customer_id, 'receiver_id' => $partner_id], 'chats');

            $delete_user_report = delete_details(['reporter_id' => $customer_id, 'reported_user_id' => $partner_id], 'user_reports');

            $user_report = fetch_details('user_reports', ['reporter_id' => $customer_id, 'reported_user_id' => $partner_id], ['id']);

            $provider_report = fetch_details('user_reports', ['reporter_id' => $partner_id, 'reported_user_id' => $customer_id], ['id']);

            $data = [
                "is_blocked" => $user_report || $provider_report ? 1 : 0,
                "is_block_by_user" => $user_report ? 1 : 0,
                "is_block_by_provider" => $provider_report ? 1 : 0,
            ];

            return $this->response->setJSON([
                'error' => false,
                'message' => labels(USER_UNBLOCKED_SUCCESSFULLY, 'User Unblocked Successfully'),
                'data' => $data,
            ]);
        } catch (\Throwable $th) {
            throw $th;
            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function delete_chat_user()
    {
        try {
            $sender_id = $this->user_details['id'];
            $receiver_id = $this->request->getPost('partner_id');
            $booking_id = $this->request->getPost('booking_id');

            if (isset($booking_id) && !empty($booking_id)) {
                $delete_chat = delete_details(['booking_id' => $booking_id], 'chats');
            } else {
                $delete_chat = delete_details(['sender_id' => $sender_id, 'receiver_id' => $receiver_id, 'booking_id' => null], 'chats');
                $delete_chat_reverse = delete_details(['sender_id' => $receiver_id, 'receiver_id' => $sender_id, 'booking_id' => null], 'chats');
            }

            return $this->response->setJSON([
                'error' => false,
                'message' => labels(CHAT_DELETED_SUCCESSFULLY, 'Chat Deleted Successfully'),
            ]);
        } catch (\Throwable $th) {
            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function get_report_reasons()
    {
        try {

            $currentLanguage = get_current_language_from_request();

            $defaultLanguage = get_default_language();

            // If no lang set in session, fallback to default
            if (empty($currentLanguage)) {
                $currentLanguage = $defaultLanguage;
            }

            $db = db_connect();

            // Build query with LEFT JOINs
            $builder = $db->table('reasons_for_report_and_block_chat r');
            $builder->select("
                r.id,
                r.needs_additional_info,
                r.type,
                r.reason AS main_reason,
                cur.reason AS current_reason,
                def.reason AS default_reason
            ");
            $builder->join(
                'translated_reasons_for_report_and_block_chat cur',
                "cur.reason_id = r.id AND cur.language_code = " . $db->escape($currentLanguage),
                'left'
            );
            $builder->join(
                'translated_reasons_for_report_and_block_chat def',
                "def.reason_id = r.id AND def.language_code = " . $db->escape($defaultLanguage),
                'left'
            );

            $results = $builder->get()->getResultArray();

            // Apply fallback logic
            foreach ($results as &$row) {
                // Default "reason" field: prefer default translation, else main table
                $row['reason'] = $row['default_reason'] ?? $row['main_reason'] ?? '';

                // Translated field: prefer current lang, else default, else main
                $row['translated_reason'] = $row['current_reason'] ?? $row['default_reason'] ?? $row['main_reason'] ?? '';

                // remove internal fields before sending response
                unset($row['main_reason'], $row['current_reason'], $row['default_reason']);
            }
            unset($row);

            return $this->response->setJSON([
                'error'   => false,
                'message' => labels(REPORT_REASONS_FETCHED_SUCCESSFULLY, 'Report Reasons Fetched Successfully'),
                'data'    => $results,
            ]);
        } catch (\Throwable $th) {
            throw $th;
            log_the_responce(
                $this->request->header('Authorization') .
                    ' Params: ' . json_encode($_POST) .
                    " Issue: " . $th,
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_report_reasons()'
            );

            return $this->response->setJSON([
                'error'   => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    private function getParentSlugs($parent_id, &$parent_slugs)
    {
        $parent_category = fetch_details('categories', ['id' => $parent_id], ['slug', 'parent_id']);
        if (!empty($parent_category)) {
            $parent_slugs[] = $parent_category[0]['slug'];
            $this->getParentSlugs($parent_category[0]['parent_id'], $parent_slugs);
        }
    }

    public function get_blocked_providers()
    {
        try {
            $user_id = $this->user_details['id'];
            $db = \Config\Database::connect();

            // Get blocked users through user_reports table
            $builder = $db->table('user_reports ur');
            $builder->select('u.id, u.username, u.email, u.phone, u.image, r.id as reason_id, ur.additional_info, ur.created_at as blocked_date, pd.company_name as provider_name')
                ->join('users u', 'u.id = ur.reported_user_id')
                ->join('partner_details pd', 'pd.partner_id = ur.reported_user_id')
                ->join('reasons_for_report_and_block_chat r', 'r.id = ur.reason_id')
                ->where('ur.reporter_id', $user_id);

            $blocked_users = $builder->get()->getResultArray();

            $currentLanguage = get_current_language_from_request();
            $defaultLanguage = get_default_language();

            // Get all reason IDs to fetch translations
            $reasonIds = array_column($blocked_users, 'reason_id');
            $translatedReasonModel = new \App\Models\TranslatedReasonsForReportAndBlockChat_model();
            $translations = [];

            if (!empty($reasonIds)) {
                $translations = $translatedReasonModel->getTranslationsForReasons($reasonIds, $currentLanguage);
            }

            // Create lookup array for translations
            $translationLookup = [];
            foreach ($translations as $translation) {
                $translationLookup[$translation['reason_id']] = $translation['reason'];
            }

            // Get default language translations
            $defaultTranslations = [];
            if (!empty($reasonIds)) {
                $defaultTranslations = $translatedReasonModel->getTranslationsForReasons($reasonIds, $defaultLanguage);
            }

            // Create lookup array for default translations
            $defaultTranslationLookup = [];
            foreach ($defaultTranslations as $translation) {
                $defaultTranslationLookup[$translation['reason_id']] = $translation['reason'];
            }

            // Add translated reason text to each blocked user
            foreach ($blocked_users as &$user) {
                // Set reason field with default language data or main table fallback
                $user['reason'] = $defaultTranslationLookup[$user['reason_id']] ?? $user['reason'] ?? '';

                // Set translated_reason field with current language translation if available
                $currentTranslation = $translationLookup[$user['reason_id']] ?? null;
                $user['translated_reason'] = $currentTranslation;
            }

            // Format image paths and add translations for each user
            foreach ($blocked_users as &$user) {
                // Add translation support for provider names
                if (!empty($user['id'])) {
                    $partnerData = [
                        'company_name' => $user['provider_name'] ?? '',
                        'about' => '',
                        'long_description' => '',

                    ];
                    $translatedData = $this->getTranslatedPartnerData($user['id'], $partnerData);
                    $user['provider_name'] = $translatedData['company_name'];
                    $user['translated_provider_name'] = $translatedData['translated_company_name'] ?? $translatedData['company_name'];
                }

                if (isset($user['image'])) {
                    $imagePath = $user['image'];
                    $user['image'] = (file_exists(FCPATH . 'public/backend/assets/profiles/' . $imagePath))
                        ? base_url('public/backend/assets/profiles/' . $imagePath)
                        : ((file_exists(FCPATH . $imagePath))
                            ? base_url($imagePath)
                            : ((!file_exists(FCPATH . "public/uploads/users/partners/" . $imagePath))
                                ? base_url("public/backend/assets/profiles/default.png")
                                : base_url("public/uploads/users/partners/" . $imagePath)));
                }
            }

            return $this->response->setJSON([
                'error' => false,
                'message' => labels(BLOCKED_USERS_FETCHED_SUCCESSFULLY, 'Blocked Users Fetched Successfully'),
                'data' => $blocked_users ?? []
            ]);
        } catch (\Throwable $th) {
            throw $th;
            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function xendit_payment_status()
    {
        try {
            $status = $_GET['status'] ?? 'failed';
            $order_id = $_GET['order_id'] ?? '';
            if ($status === 'successful') {
                $response = [
                    'error' => false,
                    'message' => labels(PAYMENT_COMPLETED_SUCCESSFULLY, 'Payment Completed Successfully'),
                    'payment_status' => "Completed",
                    'data' => $_GET
                ];
            } else {
                // Handle failed payment
                if (!empty($order_id)) {
                    update_details(['payment_status' => 2, 'status' => 'cancelled'], ['id' => $order_id], 'orders');
                }

                $response = [
                    'error' => true,
                    'message' => labels(PAYMENT_FAILED_OR_CANCELLED, 'Payment Failed or Cancelled'),
                    'payment_status' => "Failed",
                    'data' => $_GET
                ];
            }

            print_r(json_encode($response));
        } catch (\Exception $th) {
            $response = [
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
                'payment_status' => 'Failed'
            ];
            log_the_responce('Xendit Payment Status Error: ' . $th->getMessage(), date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - xendit_payment_status()');
            print_r(json_encode($response));
        }
    }

    public function get_providers_on_map()
    {
        try {
            $validation = \Config\Services::validation();
            $validation->setRules([
                'latitude' => 'required|numeric|greater_than_equal_to[-90]|less_than_equal_to[90]',
                'longitude' => 'required|numeric|greater_than_equal_to[-180]|less_than_equal_to[180]'
            ], [
                'latitude.required' => labels(LATITUDE_IS_REQUIRED, 'Latitude is required'),
                'latitude.numeric' => labels(LATITUDE_MUST_BE_A_NUMBER, 'Latitude must be a number'),
                'latitude.greater_than_equal_to' => labels(LATITUDE_MUST_BE_GREATER_THAN_OR_EQUAL_TO, 'Latitude must be greater than or equal to -90'),
                'latitude.less_than_equal_to' => labels(LATITUDE_MUST_BE_LESS_THAN_OR_EQUAL_TO, 'Latitude must be less than or equal to 90'),
                'longitude.required' => labels(LONGITUDE_IS_REQUIRED, 'Longitude is required'),
                'longitude.numeric' => labels(LONGITUDE_MUST_BE_A_NUMBER, 'Longitude must be a number'),
                'longitude.greater_than_equal_to' => labels(LONGITUDE_MUST_BE_GREATER_THAN_OR_EQUAL_TO, 'Longitude must be greater than or equal to -180'),
                'longitude.less_than_equal_to' => labels(LONGITUDE_MUST_BE_LESS_THAN_OR_EQUAL_TO, 'Longitude must be less than or equal to 180')
            ]);

            if (!$validation->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => $validation->getErrors()
                ]);
            }

            $disk = fetch_current_file_manager();

            $latitude = (float) $this->request->getPost('latitude');
            $longitude = (float) $this->request->getPost('longitude');

            // Get max serviceable distance from settings
            $settings = get_settings('general_settings', true);
            $max_distance = $settings['max_serviceable_distance'];

            $db = \Config\Database::connect();

            // Fetch basic partner details for all approved providers with same conditions as get_providers
            $query = $db->table('partner_details pd')
                ->select('
                pd.id, 
                pd.partner_id, 
                pd.company_name, 
                pd.ratings, 
                u.latitude, 
                u.longitude, 
                pd.slug,
                u.username as provider_name,
                u.image
            ')
                ->join('partner_subscriptions ps', 'ps.partner_id = pd.partner_id')
                ->join('users_groups ug', 'ug.user_id = pd.partner_id')
                ->join('users u', 'u.id = pd.partner_id')
                ->where('ps.status', 'active')
                ->where('pd.is_approved', 1)
                ->where('ug.group_id', 3) // Add user group filter to match get_providers conditions
                ->orderBy('pd.ratings', 'DESC');

            $partners_data = $query->get()->getResultArray();

            // Fetch all service counts in one optimized query with proper filtering
            if (!empty($partners_data)) {
                $partner_ids = array_column($partners_data, 'partner_id');

                // Get partner details to access at_store and at_doorstep values
                $partner_details = $db->table('partner_details')
                    ->select('partner_id, at_store, at_doorstep')
                    ->whereIn('partner_id', $partner_ids)
                    ->get()
                    ->getResultArray();

                // Create lookup for partner details
                $partner_lookup = [];
                foreach ($partner_details as $detail) {
                    $partner_lookup[$detail['partner_id']] = $detail;
                }

                // Count services for each partner with proper filtering (matching get_providers logic)
                // This ensures only services that match the partner's at_store and at_doorstep settings are counted
                $service_lookup = [];
                foreach ($partner_lookup as $partner_id => $partner_detail) {
                    $service_count = $db->table('services')
                        ->where('user_id', $partner_id)
                        ->where('at_store', $partner_detail['at_store'])
                        ->where('at_doorstep', $partner_detail['at_doorstep'])
                        ->where('status', 1)
                        ->where('approved_by_admin', 1)
                        ->countAllResults();

                    $service_lookup[$partner_id] = (string)$service_count;
                }

                // Add dependent fields to each partner and filter by distance and service count
                $filtered_partners = [];
                foreach ($partners_data as &$partner) {
                    // Get translated partner data including company_name, about, and long_description
                    $partnerData = [
                        'company_name' => $partner['company_name'] ?? '',
                        'about' => '',
                        'long_description' => '',
                    ];
                    $translatedData = $this->getTranslatedPartnerData($partner['partner_id'], $partnerData);
                    $partner['company_name'] = $translatedData['company_name'];
                    $partner['translated_company_name'] = $translatedData['translated_company_name'] ?? $translatedData['company_name'];
                    $partner['translated_provider_name'] = get_translated_partner_field($partner['partner_id'], 'username', $partner['provider_name']);
                    $partner['image'] = get_file_url($disk,  $partner['image'] ?? '',  'public/backend/assets/default.png',  'profile');
                    $partner['total_services'] = $service_lookup[$partner['partner_id']] ?? 0;
                    $partner['ratings'] = number_format((float)$partner['ratings'], 1);
                    $partner['distance'] = $this->calculateDistance(
                        (float)$partner['latitude'] ?? 0,
                        (float)$partner['longitude'] ?? 0,
                        (float)$latitude,
                        (float)$longitude,
                        2
                    );

                    // Filter providers based on max serviceable distance and service availability
                    // Only include providers within the serviceable distance AND with at least one service
                    // Also ensure the partner has at least one service delivery option enabled
                    $partner_detail = $partner_lookup[$partner['partner_id']] ?? null;
                    $has_service_option = $partner_detail && ($partner_detail['at_store'] == 1 || $partner_detail['at_doorstep'] == 1);

                    if ($partner['distance'] <= $max_distance && $partner['total_services'] > 0 && $has_service_option) {
                        $filtered_partners[] = $partner;
                    }
                }

                // Use filtered partners instead of original data
                $partners_data = $filtered_partners;
            }

            return $this->response->setJSON([
                'error' => false,
                'message' => labels(PROVIDERS_FETCHED_SUCCESSFULLY, 'Providers fetched successfully'),
                'data' => $partners_data
            ]);
        } catch (\Throwable $th) {
            throw $th;
            log_the_responce(
                $this->request->header('Authorization') . '   Params passed :: ' . json_encode($_GET) . " Issue => " . $th->getMessage(),
                date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - get_providers_on_map()'
            );
            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong')
            ]);
        }
    }

    // Helper functions
    private function getCategories($row, $db, $disk)
    {
        $category_ids = explode(',', $row['category_ids']);
        $partners = $db->table('categories c')
            ->select('c.*')
            ->whereIn('c.id', $category_ids)
            ->where('c.status', 1)
            ->get()
            ->getResultArray();
        foreach ($partners as &$partner) {
            if ($disk == 'local_server') {
                $localPath = base_url('/public/uploads/categories/' . $partner['image']);
                if (check_exists($localPath)) {
                    $category_image = $localPath;
                } else {
                    $category_image = '';
                }
            } else if ($disk == "aws_s3") {
                $category_image = fetch_cloud_front_url('categories', $partner['image']); // Construct the CloudFront URL
            } else {
                $category_image = $partner['image'];
            }
            $partner['image'] = $category_image;
            $partner['discount'] = $partner['upto'] = "";
            $partner['total_providers'] = $this->getTotalProviders($partner['id'], $db);
            $this->unsetFields($partner, ['created_at', 'updated_at', 'deleted_at', 'admin_commission', 'status']);
        }

        // Apply translations to categories using the helper function
        $partners = apply_translations_to_categories_for_api($partners);

        return $partners;
    }

    private function getOrders($row, $status, $limit, $offset, $sort, $search)
    {
        if (empty($this->user_details['id'])) {
            return [];
        }
        $orders = new Orders_model();
        $where = ['o.status' => $status, 'o.user_id' => $this->user_details['id']];
        $order_data = $orders->list(true, $search, $limit, $offset, $sort, "DESC", $where, '', '', '', '', '', false);
        return $order_data['data'] ?? [];
    }

    private function getTopRatedPartners($row, $db, $disk)
    {
        $settings = get_settings('general_settings', true);
        $latitude = $this->request->getPost('latitude');
        $longitude = $this->request->getPost('longitude');
        $max_distance = $settings['max_serviceable_distance'];
        $limit = $row['limit'] ?: 10;
        $is_latitude_set1 = $latitude ? "st_distance_sphere(POINT($longitude, $latitude), POINT(`longitude`, `latitude` ))/1000  as distance" : "";
        $rating_data = $db->table('partner_details pd')
            ->select('p.id, p.username, p.company, pc.minimum_order_amount, p.image,
                    pd.banner, pc.discount, pc.discount_type, pd.company_name,pd.slug,
                    ps.status as subscription_status,' . $is_latitude_set1 . ', COUNT(sr.rating) as number_of_rating,
                    SUM(sr.rating) as total_rating,
                    (SUM(sr.rating) / COUNT(sr.rating)) as average_rating')

            ->join('users p', 'p.id=pd.partner_id')
            ->join('partner_subscriptions ps', 'ps.partner_id=pd.partner_id')
            ->join('users_groups ug', 'ug.user_id = p.id')
            ->join('promo_codes pc', 'pc.partner_id=pd.id', 'left')
            // Services ratings
            ->join('services s', 's.user_id=pd.partner_id', 'left')
            ->join('services_ratings sr', 'sr.service_id = s.id', 'left')
            // Custom services ratings
            ->join('partner_bids pb', 'pb.partner_id=pd.partner_id', 'left')
            ->join('custom_job_requests cj', 'cj.id = pb.custom_job_request_id', 'left')
            ->join('services_ratings sr2', 'sr2.custom_job_request_id = cj.id', 'left')
            ->where('ps.status', 'active')->where('pd.is_approved', '1')
            ->having('distance < ' . $max_distance)
            ->orderBy('pd.ratings', 'desc')
            ->groupBy('p.id')
            ->limit($limit)
            ->get()->getResultArray();

        $rating_data = $this->filterPartnersBySubscription($rating_data, $db);
        foreach ($rating_data as &$partner) {
            // Skip partners without valid ID to prevent errors
            if (empty($partner['id'])) {
                continue;
            }

            // Get translated partner data including company_name, about, and long_description
            $translatedData = $this->getTranslatedPartnerData($partner['id'], $partner);
            // Merge translated data with original partner data to preserve all fields
            $partner = array_merge($partner, $translatedData);

            $partner['image'] = $this->getImagePath($partner['image'] ?? '', 'profile', $disk);
            $partner['banner_image'] = $this->getImagePath($partner['banner'] ?? '', 'banner', $disk);
            $partner['total_services'] = $this->getTotalServices($partner['id'], $db);
            $this->unsetFields($partner, ['minimum_order_amount', 'banner']);
            if (!empty($this->user_details['id'])) {
                $is_bookmarked = is_bookmarked($this->user_details['id'], $partner['id'])[0]['total'];
                if (isset($is_bookmarked) && $is_bookmarked == 1) {
                    $partner['is_bookmarked'] = '1';
                } else if (isset($is_bookmarked) && $is_bookmarked == 0) {
                    $partner['is_bookmarked'] = '0';
                } else {
                    $partner['is_bookmarked'] = '0';
                }
                $rating_data_new = $db->table('services_ratings sr')
                    ->select('
                        COUNT(sr.rating) as number_of_rating,
                        SUM(sr.rating) as total_rating,
                        (SUM(sr.rating) / COUNT(sr.rating)) as average_rating
                    ')
                    ->join('services s', 'sr.service_id = s.id', 'left')
                    ->join('custom_job_requests cj', 'sr.custom_job_request_id = cj.id', 'left')
                    ->join('partner_bids pd', 'pd.custom_job_request_id = cj.id', 'left')
                    ->where("(s.user_id = {$partner['id']}) OR (pd.partner_id = {$partner['id']})")
                    ->get()->getResultArray();
                if (!empty($rating_data_new)) {
                    $partner['ratings'] =  (($rating_data_new[0]['average_rating'] != "") ? sprintf('%0.1f', $rating_data_new[0]['average_rating']) : '0.0');
                }
                $rate_data = get_ratings($partner['id']);
                $partner['1_star'] = $rate_data[0]['rating_1'];
                $partner['2_star'] = $rate_data[0]['rating_2'];
                $partner['3_star'] = $rate_data[0]['rating_3'];
                $partner['4_star'] = $rate_data[0]['rating_4'];
                $partner['5_star'] = $rate_data[0]['rating_5'];
            }
        }
        return $rating_data;
    }

    private function getNearByProviders($row, $db, $disk)
    {
        $settings = get_settings('general_settings', true);
        $latitude = $this->request->getPost('latitude');
        $longitude = $this->request->getPost('longitude');
        $max_distance = $settings['max_serviceable_distance'];
        $limit = $row['limit'] ?: 10;
        $is_latitude_set = $latitude ? "st_distance_sphere(POINT($longitude, $latitude), POINT(`longitude`, `latitude` ))/1000  as distance" : "";
        $rated_provider_limit = !empty($row['limit']) ? $row['limit'] : 10;
        $rating_data = $db->table('partner_details pd')->select('p.id,p.username,p.company,pc.minimum_order_amount,p.image,pd.banner,pc.discount,pc.discount_type,pd.company_name, pd.slug,pd.about,pd.long_description,
                        ps.status as subscription_status,' . $is_latitude_set . ', COUNT(sr.rating) as number_of_rating,
                    SUM(sr.rating) as total_rating,
                    (SUM(sr.rating) / COUNT(sr.rating)) as average_rating')

            ->join('users p', 'p.id=pd.partner_id')
            ->join('partner_subscriptions ps', 'ps.partner_id=pd.partner_id')
            ->join('users_groups ug', 'ug.user_id = p.id')
            ->join('promo_codes pc', 'pc.partner_id=pd.id', 'left')
            // Services ratings
            ->join('services s', 's.user_id=pd.partner_id', 'left')
            ->join('services_ratings sr', 'sr.service_id = s.id', 'left')

            ->where('ps.status', 'active')->where('pd.is_approved', '1')
            ->having('distance < ' . $max_distance)
            ->orderBy('pd.ratings', 'desc')
            ->groupBy('p.id')
            ->limit($rated_provider_limit)->get()->getResultArray();

        $rating_data = $this->filterPartnersBySubscription($rating_data, $db);
        foreach ($rating_data as &$partner) {
            // Skip partners without valid ID to prevent errors
            if (empty($partner['id'])) {
                continue;
            }

            // Get translated partner data including company_name, about, and long_description
            $translatedData = $this->getTranslatedPartnerData($partner['id'], $partner);
            // Merge translated data with original partner data to preserve all fields
            $partner = array_merge($partner, $translatedData);

            $partner['translated_subscription_status'] = getTranslatedValue($partner['subscription_status'], 'panel');

            $partner['image'] = $this->getImagePath($partner['image'] ?? '', 'profile', $disk);
            $partner['banner_image'] = $this->getImagePath($partner['banner'] ?? '', 'banner', $disk);
            $partner['total_services'] = $this->getTotalServices($partner['id'], $db);
            $this->unsetFields($partner, ['minimum_order_amount', 'banner']);
            if (!empty($this->user_details['id'])) {
                $is_bookmarked = is_bookmarked($this->user_details['id'], $partner['id'])[0]['total'];
                if (isset($is_bookmarked) && $is_bookmarked == 1) {
                    $partner['is_bookmarked'] = '1';
                } else if (isset($is_bookmarked) && $is_bookmarked == 0) {
                    $partner['is_bookmarked'] = '0';
                } else {
                    $partner['is_bookmarked'] = '0';
                }
            }
            $rating_data_new = $db->table('services_ratings sr')
                ->select('
                COUNT(sr.rating) as number_of_rating,
                SUM(sr.rating) as total_rating,
                (SUM(sr.rating) / COUNT(sr.rating)) as average_rating
            ')
                ->join('services s', 'sr.service_id = s.id', 'left')
                ->join('custom_job_requests cj', 'sr.custom_job_request_id = cj.id', 'left')
                ->join('partner_bids pd', 'pd.custom_job_request_id = cj.id', 'left')
                ->where("(s.user_id = {$partner['id']}) OR (pd.partner_id = {$partner['id']})")
                ->get()->getResultArray();
            if (!empty($rating_data_new)) {
                $partner['ratings'] =  (($rating_data_new[0]['average_rating'] != "") ? sprintf('%0.1f', $rating_data_new[0]['average_rating']) : '0.0');
            }
            $rate_data = get_ratings($partner['id']);
            $partner['1_star'] = $rate_data[0]['rating_1'];
            $partner['2_star'] = $rate_data[0]['rating_2'];
            $partner['3_star'] = $rate_data[0]['rating_3'];
            $partner['4_star'] = $rate_data[0]['rating_4'];
            $partner['5_star'] = $rate_data[0]['rating_5'];
        }
        return $rating_data;
    }

    private function getBanners($row, $db, $disk, $sort, $order, $limit, $offset)
    {

        // Handle banner section based on banner_type
        if ($row['banner_type'] == "banner_category") {
            // For category banners, check if category is active
            if (empty($row['category_ids'])) {
                return [];
            }

            $category_ids = explode(',', $row['category_ids']);
            $active_categories = $db->table('categories')
                ->select('id')
                ->whereIn('id', $category_ids)
                ->where('status', 1)
                ->get()
                ->getResultArray();

            // If no active categories found, return empty array
            if (empty($active_categories)) {
                return [];
            }

            // Update category_ids with only active categories
            $active_category_ids = array_column($active_categories, 'id');
            $row['category_ids'] = implode(',', $active_category_ids);
        } else if ($row['banner_type'] == "banner_provider") {
            // For provider banners, check if provider is active and has active subscription
            if (empty($row['partners_ids'])) {
                return [];
            }

            $partner_ids = explode(',', $row['partners_ids']);

            // First get all active partners
            $active_partners = $db->table('users u')
                ->select('u.id')
                ->join('partner_details pd', 'pd.partner_id = u.id')
                ->whereIn('u.id', $partner_ids)
                ->where('pd.is_approved', '1')
                ->get()
                ->getResultArray();

            // If no active partners found, return empty array
            if (empty($active_partners)) {
                return [];
            }

            // Get partners with active subscriptions
            $active_partner_ids = array_column($active_partners, 'id');
            $partners_with_subscription = [];

            foreach ($active_partner_ids as $partner_id) {
                $partner_subscription = fetch_details('partner_subscriptions', ['partner_id' => $partner_id, 'status' => 'active']);
                if (!empty($partner_subscription)) {
                    $partners_with_subscription[] = $partner_id;
                }
            }

            // If no partners with active subscriptions found, return empty array
            if (empty($partners_with_subscription)) {
                return [];
            }

            // Update partners_ids with only active partners who have valid subscriptions
            $row['partners_ids'] = implode(',', $partners_with_subscription);
        }

        // Now retrieve banner data with filtered ids
        $builder = $db->table('sections fs');
        $feature_section_record = $builder
            ->select('fs.*, c.name as category_name, c.slug as category_slug, c.parent_id as category_parent_id, pc.slug as parent_category_slug, pd.company_name as provider_name,pd.slug, pd.slug as provider_slug')
            ->join('categories c', 'c.id = fs.category_ids', 'left')
            ->join('categories pc', 'pc.id = c.parent_id', 'left')
            ->join('partner_details pd', 'pd.partner_id = fs.partners_ids', 'left')
            ->where('fs.id', $row['id'])
            ->orderBy($sort, $order)
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();

        // Process each record to add image paths
        foreach ($feature_section_record as &$record) {
            // Add translation support for provider banners
            if ($record['banner_type'] == "banner_provider" && !empty($record['partners_ids'])) {
                // Get translated partner data for provider banners
                $partnerData = [
                    'company_name' => $record['provider_name'] ?? '',
                    'about' => '',
                    'long_description' => ''
                ];

                // Handle case where partners_ids might be a comma-separated string
                $partnerId = $record['partners_ids'];
                if (strpos($partnerId, ',') !== false) {
                    // If it's a comma-separated list, take the first partner ID
                    $partnerIds = explode(',', $partnerId);
                    $partnerId = trim($partnerIds[0]); // Use the first partner ID
                }

                // Validate partner ID before calling translation function
                if (!empty($partnerId) && is_numeric($partnerId)) {
                    $translatedData = $this->getTranslatedPartnerData((int)$partnerId, $partnerData);
                    $record['provider_name'] = $translatedData['translated_company_name'] ?? $translatedData['company_name'];
                    $record['translated_provider_name'] = $translatedData['translated_company_name'] ?? $translatedData['company_name'];
                } else {
                    // Fallback to original data if partner ID is invalid
                    $record['provider_name'] = $partnerData['company_name'];
                    $record['translated_provider_name'] = $partnerData['company_name'];
                }
            }
            if ($disk == "local_server") {
                if (check_exists(base_url('/public/uploads/feature_section/' . $record['app_banner_image']))) {
                    $app_banner_url = base_url('/public/uploads/feature_section/' . $record['app_banner_image']);
                } else {
                    $app_banner_url = 'nothing found';
                }
            } else if ($disk == "aws_s3") {
                $app_banner_url = fetch_cloud_front_url('feature_section', $record['app_banner_image']);
            } else {
                $app_banner_url = base_url('public/backend/assets/profiles/default.png');
            }

            if ($disk == "local_server") {
                if (check_exists(base_url('/public/uploads/feature_section/' . $record['web_banner_image']))) {
                    $web_banner_image_url = base_url('/public/uploads/feature_section/' . $record['web_banner_image']);
                } else {
                    $web_banner_image_url = 'nothing found';
                }
            } else if ($disk == "aws_s3") {
                $web_banner_image_url = fetch_cloud_front_url('feature_section', $record['web_banner_image']);
            } else {
                $web_banner_image_url = base_url('public/backend/assets/profiles/default.png');
            }

            $record['app_banner_image'] = $app_banner_url;
            $record['web_banner_image'] = $web_banner_image_url;
            $record['type'] = $record['banner_type'];

            if ($record['banner_type'] == "banner_category") {
                $record['type_id'] = $record['category_ids'];
                $record['category_slug'] = $record['category_slug'];
                // Get all parent category slugs
                $parent_slugs = [];
                if (!empty($record['category_parent_id'])) {
                    $this->getParentSlugs($record['category_parent_id'], $parent_slugs);
                }

                $record['parent_category_slugs'] = array_reverse($parent_slugs) ?? [];
            } else if ($record['banner_type'] == "banner_provider") {
                $record['type_id'] = $record['partners_ids'];
                $record['provider_slug'] = $record['provider_slug'];
            } else {
                $record['type_id'] = '';
                $record['slug'] = '';
            }
            $record['category_name'] = $record['category_name'] ?? '';
            $record['provider_name'] = $record['provider_name'] ?? '';
        }

        return $feature_section_record;
    }

    private function getDefaultPartners($row, $db, $disk)
    {
        $partners_ids = explode(',', $row['partners_ids']);
        if (empty($partners_ids)) {
            return [];
        }

        $settings = get_settings('general_settings', true);
        $latitude = $this->request->getPost('latitude');
        $longitude = $this->request->getPost('longitude');
        $max_distance = $settings['max_serviceable_distance'];

        // Distance calculation only if lat/lng is provided
        $distance_sql = $latitude && $longitude
            ? "ST_Distance_Sphere(POINT($longitude, $latitude), POINT(`longitude`, `latitude`)) / 1000 AS distance"
            : "NULL as distance";

        // Base query: get partners
        // Only include partners with active subscriptions
        // This ensures only providers with valid subscriptions are returned
        $partners = $db->table('users p')
            ->select("p.id, p.username, p.company, p.image, pd.banner, pd.slug, pd.company_name, pd.about, pd.long_description, pc.minimum_order_amount, pc.discount, pc.discount_type, pd.at_store, pd.at_doorstep, (SELECT COUNT(*) FROM orders o WHERE o.partner_id = p.id AND o.parent_id IS NULL AND o.status='completed' AND (o.payment_status != 2 OR o.payment_status IS NULL)) as number_of_orders, $distance_sql")
            ->join('partner_details pd', 'pd.partner_id = p.id', 'left')
            ->join('partner_subscriptions ps', 'ps.partner_id = p.id', 'inner')
            ->join('promo_codes pc', 'pc.partner_id = p.id', 'left')
            ->whereIn('p.id', $partners_ids)
            ->where('pd.is_approved', '1')
            ->where('ps.status', 'active')
            ->groupBy('p.id');

        if ($latitude && $longitude) {
            $partners->having("distance < $max_distance")->orderBy('distance');
        }

        $partners = $partners->get()->getResultArray();

        if (empty($partners)) {
            return [];
        }

        // Filter by subscription in one shot
        $partners = $this->filterPartnersBySubscription($partners, $db);

        // Collect partner IDs for bulk queries
        $partnerIds = array_column($partners, 'id');

        /** ----------------------------------
         *  Bulk Queries for Enrichment
         * ---------------------------------*/

        // Bulk ratings (avg, total, count)
        $ratings = $db->table('services_ratings r')
            ->select('s.user_id as partner_id, COUNT(r.rating) as number_of_rating, SUM(r.rating) as total_rating, (SUM(r.rating) / COUNT(r.rating)) as average_rating')
            ->join('services s', 'r.service_id = s.id', 'left')
            ->groupBy('s.user_id');


        if (!empty($partnerIds)) {
            $ratings->whereIn('s.user_id', $partnerIds);
        }
        $ratings = $ratings->get()->getResultArray();

        $ratingsMap = array_column($ratings, null, 'partner_id');

        // Bulk rating breakdown (1–5 stars)
        $stars = $db->table('services_ratings r')
            ->select('s.user_id as partner_id,
                SUM(r.rating = 1) as rating_1,
                SUM(r.rating = 2) as rating_2,
                SUM(r.rating = 3) as rating_3,
                SUM(r.rating = 4) as rating_4,
                SUM(r.rating = 5) as rating_5')
            ->join('services s', 's.id = r.service_id', 'left')
            ->groupBy('s.user_id');

        if (!empty($partnerIds)) {
            $stars->whereIn('s.user_id', $partnerIds);
        }
        $stars = $stars->get()->getResultArray();

        $starsMap = array_column($stars, null, 'partner_id');

        // Bulk bookmarks for current user
        $bookmarksMap = [];
        if (!empty($this->user_details['id'])) {
            $bookmarks = $db->table('bookmarks')
                ->select('partner_id')
                ->where('user_id', $this->user_details['id'])
                ->whereIn('partner_id', $partnerIds)
                ->get()
                ->getResultArray();
            $bookmarksMap = array_flip(array_column($bookmarks, 'partner_id'));
        }

        // Bulk total services count
        // Note: We need to count services per partner matching their at_store and at_doorstep settings
        // This matches the logic used in get_providers API (Partners_model->list() method)
        // Since each partner may have different at_store/at_doorstep values, we calculate individually
        $servicesMap = [];
        foreach ($partners as $partner) {
            $pid = $partner['id'];
            // Get partner's at_store and at_doorstep settings from the partner data
            $at_store = $partner['at_store'] ?? 0;
            $at_doorstep = $partner['at_doorstep'] ?? 0;

            // Count services matching the partner's settings and status requirements
            // This matches the logic in Partners_model->list() method (line 613-620)
            $service_count = $db->table('services')
                ->where('user_id', $pid)
                ->where('at_store', $at_store)
                ->where('at_doorstep', $at_doorstep)
                ->where('status', 1)  // Only active services
                ->where('approved_by_admin', 1)  // Only approved services
                ->countAllResults();

            $servicesMap[$pid] = $service_count;
        }

        /** ----------------------------------
         *  Merge all the data into partners
         * ---------------------------------*/
        foreach ($partners as &$partner) {
            $pid = $partner['id'];

            // Skip partners without valid ID to prevent errors
            if (empty($pid)) {
                continue;
            }

            // Translation (company_name, about, long_description)
            $translatedData = $this->getTranslatedPartnerData($pid, $partner);
            // Merge translated data with original partner data to preserve all fields
            $partner = array_merge($partner, $translatedData);

            // Images
            $partner['image'] = $this->getImagePath($partner['image'] ?? '', 'profile', $disk);
            $partner['banner_image'] = $this->getImagePath($partner['banner'] ?? '', 'banner', $disk);

            // Total services
            $partner['total_services'] = $servicesMap[$pid] ?? 0;

            // Bookmarked?
            $partner['is_bookmarked'] = isset($bookmarksMap[$pid]) ? '1' : '0';

            // Ratings
            if (isset($ratingsMap[$pid])) {
                $partner['ratings'] = sprintf('%0.1f', $ratingsMap[$pid]['average_rating']);
            } else {
                $partner['ratings'] = '0.0';
            }

            // Star breakdown
            $partner['1_star'] = $starsMap[$pid]['rating_1'] ?? 0;
            $partner['2_star'] = $starsMap[$pid]['rating_2'] ?? 0;
            $partner['3_star'] = $starsMap[$pid]['rating_3'] ?? 0;
            $partner['4_star'] = $starsMap[$pid]['rating_4'] ?? 0;
            $partner['5_star'] = $starsMap[$pid]['rating_5'] ?? 0;

            // Cleanup
            $this->unsetFields($partner, ['minimum_order_amount', 'banner']);
        }

        return $partners;
    }

    private function formatRow($row, $type, $partners, $description, $allTranslations = [])
    {
        // Apply translation logic to this section using the pre-fetched translations
        $sectionData = [
            'id' => $row['id'],
            'title' => $row['title'] ?? '',
            'description' => $description ?? ''
        ];

        // Get languages for translation logic
        $requestedLanguage = get_current_language_from_request();
        $defaultLanguage = get_default_language();

        // Apply translation logic using the efficient method
        $translatedData = apply_section_translation_logic(
            $sectionData,
            $allTranslations,
            $row['id'],
            $requestedLanguage,
            $defaultLanguage
        );

        return [
            'id' => $row['id'],
            'title' => $translatedData['title'],
            'section_type' => $type,
            'description' => $translatedData['description'],
            'translated_title' => $translatedData['translated_title'],
            'translated_description' => $translatedData['translated_description'],
            'parent_ids' => ($type == 'partners' || $type == "sub_categories" || $type == "near_by_provider" || $type == "top_rated_provider" || $type == "categories" || $type == "previous_order" || $type == "ongoing_order" || $type == "banner") ? implode(", ", array_column($partners, 'id')) : '',
            'partners' => ($type == 'partners' || $type == "near_by_provider" || $type == "top_rated_partner") ? $partners : [],
            'sub_categories' => $type == 'sub_categories' ? $partners : [],
            'previous_order' => $type == 'previous_order' ? $partners : [],
            'ongoing_order' => $type == 'ongoing_order' ? $partners : [],
            'banner' => $type == 'banner' ? $partners : [],
        ];
    }

    private function getImagePath($image, $folder, $disk)
    {
        // If image is empty or null, return default image
        if (empty($image)) {
            if ($disk == "local_server") {
                return base_url("public/backend/assets/profiles/default.png");
            } elseif ($disk == "aws_s3") {
                return fetch_cloud_front_url($folder, 'default.png');
            } else {
                return base_url("public/backend/assets/profiles/default.png");
            }
        }

        if ($disk == "local_server") {
            $image = (file_exists(FCPATH . 'public/backend/assets/profiles/' . $image)) ? base_url('public/backend/assets/profiles/' . $image) : ((file_exists(FCPATH . $image)) ? base_url($image) : ((!file_exists(FCPATH . "public/uploads/users/partners/" . $image)) ? base_url("public/backend/assets/profiles/default.png") : base_url("public/uploads/users/partners/" . $image)));
            return ("$image");
        } elseif ($disk == "aws_s3") {
            return fetch_cloud_front_url($folder, $image);
        } else {
            $image = (file_exists(FCPATH . 'public/backend/assets/profiles/' . $image)) ? base_url('public/backend/assets/profiles/' . $image) : ((file_exists(FCPATH . $image)) ? base_url($image) : ((!file_exists(FCPATH . "public/uploads/users/partners/" . $image)) ? base_url("public/backend/assets/profiles/default.png") : base_url("public/uploads/users/partners/" . $image)));
            return ("$image");
        }
    }

    private function getTotalProviders($category_id, $db)
    {
        // Get user location and max serviceable distance
        $settings = get_settings('general_settings', true);
        $latitude = $this->request->getPost('latitude');
        $longitude = $this->request->getPost('longitude');
        $max_distance = $settings['max_serviceable_distance'];

        $subcategory_data = fetch_details('categories', ['parent_id' => $category_id], ['id']);
        $subcategory_ids = array_column($subcategory_data, 'id');
        $subcategory_ids[] = $category_id;

        // Build the base query
        // Use INNER join with partner_subscriptions to ensure only providers with active subscriptions are counted
        // This ensures only providers with valid subscriptions are included in category provider counts
        $query = $db->table('services as s')
            ->whereIn('s.category_id', $subcategory_ids)
            ->where('pd.is_approved', 1)
            ->where('ps.status', 'active')
            ->join('partner_details pd', 'pd.partner_id = s.user_id')
            ->join('partner_subscriptions ps', 'ps.partner_id = s.user_id', 'inner')
            ->join('users u', 'u.id = s.user_id', 'left');

        // Add distance calculation and filtering if coordinates are provided
        if ($latitude && $longitude) {
            $distance_calculation = "st_distance_sphere(POINT($longitude, $latitude), POINT(u.longitude, u.latitude))/1000 as distance";
            $query->select('s.id as service_id, s.user_id as service_partner_id, ' . $distance_calculation)
                ->having('distance < ' . $max_distance);
        } else {
            $query->select('s.id as service_id, s.user_id as service_partner_id');
        }

        $services = $query->distinct()->get()->getResultArray();
        return count(array_unique(array_column($services, 'service_partner_id')));
    }

    /**
     * Get total services count for a partner
     * 
     * This method matches the service counting logic used in get_providers API
     * It filters services by:
     * - user_id (partner_id)
     * - at_store (must match partner's at_store setting)
     * - at_doorstep (must match partner's at_doorstep setting)
     * - status = 1 (only active services)
     * - approved_by_admin = 1 (only approved services)
     * 
     * @param int $user_id The partner's user ID
     * @param object $db Database connection object
     * @return int Total count of services matching the criteria
     */
    private function getTotalServices($user_id, $db)
    {
        // Get partner's at_store and at_doorstep settings
        // These values determine which services should be counted for this partner
        $partner_detail = $db->table('partner_details')
            ->select('at_store, at_doorstep')
            ->where('partner_id', $user_id)
            ->get()
            ->getRowArray();

        // If partner details not found, return 0
        if (empty($partner_detail)) {
            return 0;
        }

        // Count services matching the partner's settings and status requirements
        // This matches the logic in Partners_model->list() method (line 613-620)
        $service_count = $db->table('services')
            ->where('user_id', $user_id)
            ->where('at_store', $partner_detail['at_store'])
            ->where('at_doorstep', $partner_detail['at_doorstep'])
            ->where('status', 1)  // Only active services
            ->where('approved_by_admin', 1)  // Only approved services
            ->countAllResults();

        return $service_count;
    }

    private function unsetFields(&$array, $fields)
    {
        foreach ($fields as $field) {
            unset($array[$field]);
        }
    }

    private function filterPartnersBySubscription($partners, $db)
    {
        foreach ($partners as $key => $partner) {
            $partner_subscription = $db->table('partner_subscriptions')
                ->where('partner_id', $partner['id'])
                ->where('status', 'active')
                ->orderBy('updated_at', 'DESC')
                ->get()
                ->getRowArray();

            if (!$partner_subscription) {
                // log_message('debug', "Partner {$partner['id']} removed: no active subscription");
                unset($partners[$key]);
                continue;
            }

            if ($partner_subscription['order_type'] === 'unlimited') {
                continue;
            }

            $subscription_purchase_date = $partner_subscription['start_date'] ?? $partner_subscription['updated_at'];
            $subscription_order_limit   = $partner_subscription['max_order_limit'] ?? 0;

            // Count only progressed bookings so failed payments keep the slot available.
            $partner_order_count = count_orders_towards_subscription_limit($partner['id'], $subscription_purchase_date, [], $db);

            if ($partner_order_count >= $subscription_order_limit) {
                // log_message('debug', "Partner {$partner['id']} removed: order limit reached ($partner_order_count / $subscription_order_limit)");
                unset($partners[$key]);
            }
        }

        return array_values($partners);
    }

    private function getSliders($sort, $order, $search)
    {
        $slider = new Slider_model();
        $limit = $this->request->getPost('limit') ?: 50;
        $offset = $this->request->getPost('offset') ?: 0;
        $where = [];
        if ($this->request->getPost('id')) {
            $where['id'] = $this->request->getPost('id');
        }
        if ($this->request->getPost('type')) {
            $where['type'] = $this->request->getPost('type');
        }
        if ($this->request->getPost('type_id')) {
            $where['type_id'] = $this->request->getPost('type_id');
        }
        $data = $slider->list(true, $search, $limit, $offset, $sort, $order, $where)['data'];

        // Get location and distance settings for provider availability check
        // This allows filtering providers based on whether they're available at the user's location
        $latitude = $this->request->getPost('latitude');
        $longitude = $this->request->getPost('longitude');
        $settings = get_settings('general_settings', true);
        $max_distance = isset($settings['max_serviceable_distance']) ? $settings['max_serviceable_distance'] : null;
        $db = \Config\Database::connect();

        // If location coordinates are provided, first check if ANY providers exist at this location
        // If no providers exist at all within max serviceable distance, return empty array (no sliders)
        // This ensures users only see sliders when providers are available at their location
        // Validate that latitude and longitude are numeric and not empty
        if (!empty($latitude) && !empty($longitude) && is_numeric($latitude) && is_numeric($longitude) && !empty($max_distance) && is_numeric($max_distance)) {
            $latitude = (float)$latitude;
            $longitude = (float)$longitude;
            $max_distance = (float)$max_distance;

            // Check if there are ANY providers available at this location
            // If no providers exist at all within max serviceable distance, return empty array
            // This ensures users only see sliders when providers are available at their location
            $has_any_provider_at_location = $this->hasAnyProviderAtLocation($db, $latitude, $longitude, $max_distance);

            if (!$has_any_provider_at_location) {
                // No providers exist at this location, return empty array
                return [];
            }
        }

        // Process all sliders normally if all providers are available (or location check not needed)
        // Filter out provider sliders for providers without active subscriptions
        foreach ($data as $index => $row) {
            if ($row['type'] == "provider") {

                // Only include provider sliders if provider has active subscription
                // This ensures only providers with valid subscriptions are shown in sliders
                $hasActiveSubscription = $db->table('partner_subscriptions')
                    ->where('partner_id', $row['type_id'])
                    ->where('status', 'active')
                    ->countAllResults() > 0;

                // If provider doesn't have active subscription, remove this slider
                if (!$hasActiveSubscription) {
                    unset($data[$index]);
                    continue;
                }

                // Fetch provider details for slug and translation
                $provider = fetch_details('partner_details', ['partner_id' => $row['type_id']], ['slug']);
                $data[$index]['provider_slug'] = $provider[0]['slug'] ?? ''; // Handle possible empty result

                // Add translation support for provider sliders
                if (!empty($provider[0])) {
                    $partnerData = [
                        'company_name' => '',
                        'about' => '',
                        'long_description' => ''
                    ];

                    // Validate partner ID before calling translation function
                    if (!empty($row['type_id']) && is_numeric($row['type_id'])) {
                        $translatedData = $this->getTranslatedPartnerData((int)$row['type_id'], $partnerData);
                        $data[$index]['translated_company_name'] = $translatedData['translated_company_name'] ?? '';
                    } else {
                        $data[$index]['translated_company_name'] = '';
                    }
                }
                $data[$index]['type'] = "Provider";
            }

            if ($row['type'] == "Category" || $row['type'] == "Sub Category") {
                $category_data = fetch_details('categories', ['id' => $row['type_id']], ['slug', 'parent_id']);
                if (!empty($category_data)) {
                    $data[$index]['category_slug'] = $category_data[0]['slug'] ?? '';
                    // Get all parent category slugs recursively
                    $parent_id = $category_data[0]['parent_id'];
                    $parent_slugs = [];

                    if ($data[$index]['category_parent_id'] != "0") {
                        $data[$index]['type'] = "Sub Category";
                    }
                    $this->getParentSlugs($parent_id, $parent_slugs);
                    if (!empty($parent_slugs)) {
                        $data[$index]['parent_category_slugs'] = array_reverse($parent_slugs);
                    }
                }
            }
        }

        // Re-index array after unsetting elements to ensure proper array structure
        $data = array_values($data);

        return remove_null_values($data);
    }

    /**
     * Check if there are ANY providers available at the given location
     * 
     * This method efficiently checks if at least one provider exists within the max serviceable distance
     * Uses database-level distance calculation for efficiency
     * 
     * @param object $db Database connection object
     * @param float $latitude Customer latitude
     * @param float $longitude Customer longitude
     * @param float $max_distance Maximum serviceable distance in km
     * @return bool True if at least one provider exists at location, false otherwise
     */
    private function hasAnyProviderAtLocation($db, $latitude, $longitude, $max_distance)
    {
        // Query to check if any provider exists within max serviceable distance
        // This uses database-level distance calculation for efficiency
        // Only checks for existence (limit 1) to minimize database load
        // Values are already validated as float, so safe for query
        $provider_count = $db->table('partner_details pd')
            ->select('pd.partner_id, st_distance_sphere(POINT(' . (float)$longitude . ', ' . (float)$latitude . '), POINT(u.longitude, u.latitude))/1000 as distance')
            ->join('users u', 'u.id = pd.partner_id', 'left')
            ->join('partner_subscriptions ps', 'ps.partner_id = pd.partner_id', 'left')
            ->join('users_groups ug', 'ug.user_id = pd.partner_id', 'left')
            ->where('pd.is_approved', 1)
            ->where('ps.status', 'active')
            ->where('ug.group_id', 3)
            ->where('u.latitude IS NOT NULL')
            ->where('u.longitude IS NOT NULL')
            ->where('u.latitude !=', 0)
            ->where('u.longitude !=', 0)
            ->groupBy('pd.partner_id')
            ->having('distance <', $max_distance)
            ->limit(1)
            ->get()
            ->getNumRows();

        // Return true if at least one provider exists at this location
        return $provider_count > 0;
    }

    private function getCategoriesList($db, $sort, $order, $search)
    {
        $categories = new Category_model();
        $limit = $this->request->getPost('limit') ?: 10;
        $offset = $this->request->getPost('offset') ?: 0;
        $where = ['parent_id' => 0];
        if ($this->request->getPost('id')) {
            $where['id'] = $this->request->getPost('id');
        }
        if ($this->request->getPost('slug')) {
            $where['slug'] = $this->request->getPost('slug');
        }

        // Get language from Content-Language header for API requests
        $languageCode = get_current_language_from_request();

        $category_data = $categories->list(true, $search, null, null, $sort, $order, $where, $languageCode);
        foreach ($category_data['data'] as $index => $category) {
            $category_data['data'][$index]['total_providers'] = $this->getTotalProviders($category['id'], $db);
            if ($category_data['data'][$index]['total_providers'] == 0) {
                unset($category_data['data'][$index]);
            }
        }
        $category_data['data'] = array_values($category_data['data']);

        // Apply translations to categories using the helper function
        $category_data['data'] = apply_translations_to_categories_for_api($category_data['data']);

        return remove_null_values($category_data['data']);
    }

    private function xendit_transaction_webview($user_id, $order_id, $amount, $partner_id, $type, $additional_charges_transaction_id = null)
    {
        try {

            $user = fetch_details('users', ['id' => $user_id]);
            if (empty($user)) {
                echo labels(USER_NOT_FOUND, 'User not found');
                return false;
            }

            $order_res = fetch_details('orders', ['id' => $order_id]);
            if (empty($order_res)) {
                echo labels(ORDER_NOT_FOUND, 'Order not found');
                return false;
            }

            $settings = get_settings('general_settings', true);
            $payment_gateways_settings = get_settings('payment_gateways_settings', true);

            if ($type == 'additional_charges') {
                $external_id = 'additionalCharges_' . $additional_charges_transaction_id . '_' . $user_id . '_' . time();
            } else {
                $external_id = 'order_' . $order_id . '_' . $user_id . '_' . time();
            }

            // Prepare success and failure URLs
            if (isset($payment_gateways_settings['xendit_website_url']) && !empty($payment_gateways_settings['xendit_website_url'])) {
                $success_url = $payment_gateways_settings['xendit_website_url'] . '/payment-status?status=successful&order_id=' . $order_id;
                $failure_url = $payment_gateways_settings['xendit_website_url'] . '/payment-status?status=failed&order_id=' . $order_id;
            } else {
                $success_url = base_url('api/v1/xendit_payment_status?status=successful&order_id=' . $order_id);
                $failure_url = base_url('api/v1/xendit_payment_status?status=failed&order_id=' . $order_id);
            }

            $company_title = getTranslatedSetting('general_settings', 'company_title');
            // Prepare invoice data for Xendit using SDK
            $invoice_data = [
                'external_id' => $external_id,
                'amount' => floatval($amount),
                'customer_name' => $user[0]['username'],
                'customer_email' => !empty($user[0]['email']) ? $user[0]['email'] : $settings['support_email'],
                'customer_phone' => $user[0]['phone'] ?? '',
                'success_url' => $success_url,
                'failure_url' => $failure_url,
                'description' => 'Payment for Order #' . $order_id . ' on ' . $company_title,
                'metadata' => [
                    'order_id' => $order_id,
                    'user_id' => $user_id,
                ]
            ];

            // Create Xendit invoice using SDK
            $xendit = new Xendit();
            $invoice = $xendit->create_invoice($invoice_data);

            if ($invoice && isset($invoice['invoice_url'])) {

                if ($type == 'order') {
                    $transaction_data = [
                        'transaction_type' => 'transaction',
                        'user_id' => $user_id,
                        'partner_id' => $partner_id,
                        'order_id' => $order_id,
                        'type' => 'xendit',
                        'txn_id' => $external_id,
                        'status' => 'pending',
                        'amount' => 0,
                        'currency_code' => "",
                    ];

                    add_transaction($transaction_data);
                }


                // Log successful invoice creation
                log_the_responce('Xendit invoice created successfully for order: ' . $order_id . ' with external_id: ' . $external_id, 'app/Controllers/api/V1.php - xendit_transaction_webview()');

                // Return Xendit payment link
                return $invoice['invoice_url'];
            } else {
                log_the_responce('Failed to create Xendit invoice for order: ' . $order_id, 'app/Controllers/api/V1.php - xendit_transaction_webview()');
                echo '<html><body><h3>' . labels(ERROR_CREATING_PAYMENT_PLEASE_TRY_AGAIN, 'Error creating payment. Please try again.') . '</h3></body></html>';
                return false;
            }
        } catch (\Exception $th) {
            log_the_responce($this->request->header('Authorization') . '   Params passed :: ' . json_encode($_GET) . " Issue => " . $th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - xendit_transaction_webview()');
            echo '<html><body><h3>' . labels(PAYMENT_SYSTEM_ERROR_PLEASE_TRY_AGAIN, 'Payment system error. Please try again.') . '</h3></body></html>';
            return false;
        }
    }

    /**
     * Calculate distance between two points using Haversine formula, matching ST_Distance_Sphere.
     *
     * @param float $lat1 Latitude of the first point (user)
     * @param float $lon1 Longitude of the first point (user)
     * @param float $lat2 Latitude of the second point (partner)
     * @param float $lon2 Longitude of the second point (partner)
     * @param int $decimals Number of decimal places for the result
     * @return float|null Distance in kilometers, or null if invalid coords
     */
    function calculateDistance($lat1, $lon1, $lat2, $lon2, $decimals = 2)
    {
        // Validate coordinates
        if (
            !is_numeric($lat1) || !is_numeric($lon1) || !is_numeric($lat2) || !is_numeric($lon2) ||
            $lat1 < -90 || $lat1 > 90 || $lon1 < -180 || $lon1 > 180 ||
            $lat2 < -90 || $lat2 > 90 || $lon2 < -180 || $lon2 > 180
        ) {
            return null; // Invalid coords, skip calc
        }

        if ($lat1 == 0 || $lon1 == 0 || $lat2 == 0 || $lon2 == 0) {
            return "0.00";
        }

        // Earth's mean radius in meters (matches ST_Distance_Sphere)
        $earthRadius = 6371000;

        // Convert degrees to radians
        $lat1 = deg2rad($lat1);
        $lon1 = deg2rad($lon1);
        $lat2 = deg2rad($lat2);
        $lon2 = deg2rad($lon2);

        // Haversine formula
        $deltaLat = $lat2 - $lat1;
        $deltaLon = $lon2 - $lon1;

        $a = sin($deltaLat / 2) * sin($deltaLat / 2) +
            cos($lat1) * cos($lat2) * sin($deltaLon / 2) * sin($deltaLon / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        $distance = $earthRadius * $c;

        // Convert to kilometers and round
        return (string)($distance / 1000);
    }

    private function getImagesToDeleteFromRequest($request, $paramName = 'images_to_delete')
    {
        $imagesToDelete = [];

        if ($request->getPost($paramName)) {
            $imagesToDeleteData = $request->getPost($paramName);

            if (is_string($imagesToDeleteData)) {
                $decoded = json_decode($imagesToDeleteData, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $imagesToDelete = $decoded;
                }
            } elseif (is_array($imagesToDeleteData)) {
                $imagesToDelete = $imagesToDeleteData;
            }
        }

        return $imagesToDelete;
    }

    private function processRatingImageDeletion($imageUrls, $disk)
    {
        $deletionResults = [];

        if (empty($imageUrls) || !is_array($imageUrls)) {
            return $deletionResults;
        }

        foreach ($imageUrls as $imageUrl) {
            if (empty($imageUrl)) {
                continue;
            }

            // Extract folder and filename from URL for ratings
            $parsedInfo = $this->parseRatingImageUrl($imageUrl);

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

    private function parseRatingImageUrl($imageUrl)
    {
        $folder = '';
        $filename = '';

        // ONLY allow deletion of rating images (ratings folder)
        if (strpos($imageUrl, 'public/uploads/ratings/') !== false) {
            $folder = 'ratings';
            $filename = basename($imageUrl);
        } else {
            // Try to extract from URL pattern for ratings folder only
            $urlParts = parse_url($imageUrl);
            if (isset($urlParts['path'])) {
                $pathParts = explode('/', trim($urlParts['path'], '/'));
                $filename = end($pathParts);

                // Only allow ratings folder
                if (in_array('ratings', $pathParts)) {
                    $folder = 'ratings';
                }
            }
        }
        return [
            'folder' => $folder,
            'filename' => $filename
        ];
    }

    /**
     * Get translated partner data based on language preference
     * 
     * @param int $partnerId Partner ID
     * @param array $partnerData Original partner data from main table
     * @return array Partner data with translations
     */
    private function getTranslatedPartnerData(int $partnerId, array $partnerData): array
    {
        // Validate partner ID to prevent errors
        if (empty($partnerId) || $partnerId <= 0) {
            log_message('error', 'Invalid partner ID provided to getTranslatedPartnerData: ' . $partnerId);
            return $partnerData; // Return original data if partner ID is invalid
        }

        return get_translated_partner_data_for_api($partnerId, $partnerData);
    }

    /**
     * Get partner translations for a specific language
     * 
     * @param int $partnerId Partner ID
     * @return array|null Partner translations or null if not found
     */
    private function getPartnerTranslations(int $partnerId): ?array
    {
        try {
            $translationModel = new \App\Models\TranslatedPartnerDetails_model();
            $currentLanguage = get_current_language_from_request();
            $defaultLanguage = get_default_language();

            // Try to get translation for current language
            $currentTranslation = $translationModel->getTranslatedDetails($partnerId, $currentLanguage);
            if ($currentTranslation && !empty($currentTranslation['company_name'])) {
                return $currentTranslation;
            }

            // Fallback to default language if current language translation doesn't exist
            if ($currentLanguage !== $defaultLanguage) {
                $defaultTranslation = $translationModel->getTranslatedDetails($partnerId, $defaultLanguage);
                if ($defaultTranslation && !empty($defaultTranslation['company_name'])) {
                    return $defaultTranslation;
                }
            }

            return null;
        } catch (\Exception $e) {
            log_message('error', 'Error getting partner translations: ' . $e->getMessage());
            return null;
        }
    }
}
