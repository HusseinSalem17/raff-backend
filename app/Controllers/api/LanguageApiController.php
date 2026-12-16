<?php

namespace App\Controllers\api;

use App\Controllers\BaseController;
use App\Libraries\JWT;
use App\Models\Language_model;

class LanguageApiController extends BaseController
{
    protected $request, $trans, $db, $data;
    protected JWT $JWT;
    protected $toDateTime;
    protected $user_details = [];
    protected $excluded_routes =
    [
        "api/v1/index",
        "api/v1",
        "api/v1/get_language_list",
        "api/v1/get_language_json_data",
    ];
    public function __construct()
    {
        helper('api');
        helper("function");
        helper('ResponceServices');
        $this->request = \Config\Services::request();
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
    }

    public function index()
    {
        $response = \Config\Services::response();
        helper("filesystem");
        $response->setHeader('content-type', 'Text');
        return $response->setBody(file_get_contents(base_url('apidocs.txt')));
    }

    /**
     * Get available languages from database
     * 
     * This endpoint fetches languages from the languages table that have
     * corresponding language files for customer_app and web platforms
     * and returns them in a standardized API response format
     * 
     * @return \CodeIgniter\HTTP\Response JSON response with languages data
     */
    public function get_language_list()
    {
        try {
            // Initialize language model for database operations
            $languageModel = new Language_model();

            $languages = $languageModel->select('id, language, code, is_rtl, is_default, image, updated_at, created_at');
            $result = $languages->get()->getResultArray();

            $data = [];
            $default_language = []; // Variable to store default language code

            if (!empty($result)) {
                foreach ($result as $row) {
                    // Check if this language is marked as default
                    // This check should happen regardless of file existence
                    // so that default language is always included in response
                    if ($row['is_default'] == 1) {
                        $default_language['code'] = $row['code'];
                        $default_language['name'] = $row['language'];
                        $default_language['is_rtl'] = $row['is_rtl'];
                        $default_language['image'] = !empty($row['image']) ? base_url(LANGUAGE_IMAGE_URL_PATH . basename($row['image'])) : "";
                        $default_language['created_at'] = $row['created_at'];
                        $default_language['updated_at'] = $row['updated_at'];
                    }

                    // Check if language has files for customer_app and web platforms before including it
                    if ($languageModel->hasLanguageFilesForCustomerPlatforms($row['code'])) {
                        $data[] = [
                            'id' => $row['id'],
                            'language' => $row['language'],
                            'code' => $row['code'],
                            'is_rtl' => $row['is_rtl'],
                            'image' => !empty($row['image']) ? base_url(LANGUAGE_IMAGE_URL_PATH . basename($row['image'])) : "",
                            'created_at' => $row['created_at'],
                            'updated_at' => $row['updated_at'],
                        ];
                    }
                }
            }

            $response = [
                'error' => false,
                'message' => labels(DATA_FETCHED_SUCCESSFULLY, 'Data fetched successfully'),
                'data' => $data ?? [],
                'default_language' => $default_language ?? [] // Add default language code to response
            ];
            return $this->response->setJSON($response);
        } catch (\Throwable $th) {
            throw $th;
            $response = [
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
                'data' => []
            ];

            // Log the error for debugging
            log_the_responce(
                $this->request->header('Authorization') .
                    ' Params passed :: ' . json_encode($_POST) .
                    " Issue => " . $th->getMessage(),
                date("Y-m-d H:i:s") .
                    '--> app/Controllers/api/V1.php - get_language_list()'
            );

            return $this->response->setJSON($response);
        }
    }

    /**
     * Get provider app language JSON data for specific language code
     * 
     * This endpoint fetches language data from JSON files for the provider app platform
     * The files are stored in public/uploads/languages/provider_app/{language_code}/{language_code}.json
     * 
     * @return \CodeIgniter\HTTP\Response JSON response with language data
     */
    public function get_language_json_data()
    {
        try {
            // Get required parameters from request
            $platform = $this->request->getPost('platform');
            $languageCode = $this->request->getPost('language_code');
            $fcm_token = $this->request->getPost('fcm_token');

            // Validate required parameters
            if (empty($platform) || empty($languageCode)) {
                $response = [
                    'error' => true,
                    'message' => labels('platform_language_code_required', 'Platform and language_code are required'),
                    'data' => []
                ];
                return $this->response->setJSON($response);
            }

            // Update FCM token with language_code if fcm_token is provided and user is logged in
            if (!empty($fcm_token) && !empty($this->user_details['id'])) {
                store_users_fcm_id($this->user_details['id'], $fcm_token, $platform, null, $languageCode);
            }

            // Update user's preferred_language in users table if user is logged in
            // Note: users table uses 'preferred_language' column, not 'language_code'
            if (!empty($this->user_details['id'])) {
                update_details(['preferred_language' => $languageCode], ['id' => $this->user_details['id']], 'users');
            }

            // Validate platform parameter
            $supportedPlatforms = ['web', 'customer_app'];
            if (!in_array($platform, $supportedPlatforms)) {
                $response = [
                    'error' => true,
                    'message' => labels('invalid_platform', 'Invalid platform. Supported platforms: ' . implode(', ', $supportedPlatforms)),
                    'data' => []
                ];
                return $this->response->setJSON($response);
            }

            // Construct file path based on platform and language code
            $filePath = FCPATH . 'public/uploads/languages/' . $platform . '/' . strtolower($languageCode) . '/' . strtolower($languageCode) . '.json';

            // Check if file exists
            if (!file_exists($filePath)) {
                $response = [
                    'error' => true,
                    'message' => labels(DATA_NOT_FOUND, 'Data not found') . labels('for', 'for') . $platform,
                    'data' => []
                ];
                return $this->response->setJSON($response);
            }

            // Read file contents
            $fileContent = file_get_contents($filePath);
            if ($fileContent === false) {
                $response = [
                    'error' => true,
                    'message' => labels('unable_to_read_language_file', 'Unable to read language file'),
                    'data' => []
                ];
                return $this->response->setJSON($response);
            }

            // Decode JSON content
            $languageData = json_decode($fileContent, true);

            // Check for JSON decoding errors - both json_last_error and if decode returned null when it shouldn't
            if (json_last_error() !== JSON_ERROR_NONE || ($languageData === null && trim($fileContent) !== '' && trim($fileContent) !== 'null') || isset($languageData['error']) && $languageData['error'] == true) {
                $response = [
                    'error' => true,
                    'message' => labels('file_does_not_exist', 'File Not Exists, Please Upload'),
                    'data' => []
                ];
                return $this->response->setJSON($response);
            }

            // Return successful response with language data
            $response = [
                'error' => false,
                'message' => labels(DATA_FETCHED_SUCCESSFULLY, 'Data fetched successfully'),
                'data' => $languageData,
                'platform' => $platform,
                'language_code' => strtolower($languageCode),
                'file_path' => str_replace(FCPATH, '', base_url($filePath))
            ];
            return $this->response->setJSON($response);
        } catch (\Exception $th) {
            throw $th;
            // Log the error for debugging
            log_the_responce(
                $this->request->header('Authorization') .
                    ' Params passed :: ' . json_encode($_POST) .
                    " Issue => " . $th->getMessage(),
                date("Y-m-d H:i:s") .
                    '--> app/Controllers/api/V1.php - get_language_json_data()'
            );
            $response = [
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
                'data' => []
            ];


            return $this->response->setJSON($response);
        }
    }
}
