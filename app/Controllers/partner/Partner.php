<?php

namespace App\Controllers\partner;

use Stripe\Exception\AuthenticationException;
use App\Controllers\BaseController;
use App\Libraries\Flutterwave;
use App\Libraries\Paypal;
use App\Libraries\Paystack;
use App\Libraries\Razorpay;
use App\Libraries\Xendit;
use App\Models\Cash_collection_model;
use App\Models\Partners_model;
use App\Models\Service_ratings_model;
use App\Models\Settlement_model;
use App\Libraries\Stripe;
use App\Models\Partner_subscription_model;
use App\Models\Settlement_CashCollection_history_model;
use Exception;
use Yabacon\Paystack\MetadataBuilder;

require APPPATH . 'Views/backend/partner/Razorpay.php';

use Razorpay\Api\Api;

class Partner extends BaseController
{
    protected $db;
    protected $builder;
    protected $stripe_secret_key;
    protected string $stripe_currency;
    protected $validation;
    protected $data;
    protected $stripe;
    protected $session;
    protected $paypal_lib;
    protected Settlement_model $settle_commission;
    protected Cash_collection_model $cash_collection;
    protected Partners_model $partner;
    protected Partner_subscription_model $subscription;

    public function __construct()
    {
        helper('function', 'form', 'url', 'filesystem', 'ResponceServices');
        helper('ResponceServices');
        $this->validation = \Config\Services::validation();
        $this->ionAuth = new \IonAuth\Libraries\IonAuth();
        $user = $this->ionAuth->user()->row();
        $this->data['admin'] = $this->userIsAdmin;
        $this->data['partner'] = $this->userIsPartner;
        $this->settle_commission = new Settlement_model();
        $this->cash_collection = new Cash_collection_model();
        $this->data['settings'] = $this->settings;
        $this->partner = new Partners_model();
        $this->subscription = new Partner_subscription_model();
        $session = session();
        $lang = $session->get('lang');
        if (empty($lang)) {
            $lang = 'en';
        }
        $this->data['current_lang'] = $lang;
        $languages_locale = fetch_details('languages', [], [], null, '0', 'id', 'ASC');
        $available_languages = [];
        $languageModel = new \App\Models\Language_model();

        foreach ($languages_locale as $row) {
            $code = $row['code'];
            // Check if language has files for provider_app platform
            if ($languageModel->hasLanguageFilesForProviderApp($code)) {
                $available_languages[] = $row;
            }
        }
        $this->data['languages_locale'] = $available_languages;
        $profile = '';
        if (!empty($data)) {
            $data = $data[0];
            if ($data['image'] != '') {
                if (check_exists(base_url($data['image']))) {
                    $profile = '<img alt="image" src="' .  base_url($data['image']) . '" class="rounded-circle mr-1">';
                } else {
                    $profile = '<figure class="avatar mb-2 avatar-sm mt-1" data-initial="' . strtoupper($data['username'][0]) . '"></figure>';
                }
            } else {
                $profile = '<figure class="avatar mb-2 avatar-sm mt-1" data-initial="' . strtoupper($data['username'][0]) . '"></figure>';
            }
            $this->data['profile_picture'] = $profile;
        }
        $this->data['profile_picture'] = $profile;
        $this->db      = \Config\Database::connect();
        $this->builder = $this->db->table('settings');
        $this->builder->select('value');
        $this->builder->where('variable', 'payment_gateways_settings');
        $query = $this->builder->get()->getResultArray();
        $settings = [];
        if (count($query) == 1) {
            $settings = $query[0]['value'];
            $settings = json_decode($settings, true) ?: [];
        }
        $this->stripe_secret_key = $settings['stripe_secret_key'] ?? '';
        $this->stripe_currency = $settings['stripe_currency'] ?? 'USD';
    }

    /**
     * Show provider panel maintenance view when provider app maintenance mode is active.
     * When current time is between start and end of the maintenance schedule, partners
     * are redirected here and cannot access other pages until the end time has passed.
     * If maintenance is not active, redirect to dashboard.
     */
    public function maintenance()
    {
        $maintenance = is_provider_app_maintenance_mode();
        if (empty($maintenance['active'])) {
            return redirect()->to(base_url('partner/dashboard'));
        }
        setPageInfo($this->data, labels('provider_panel_maintenance', 'Maintenance') . ' | ' . labels('provider_panel', 'Provider Panel'), 'maintenance');
        $this->data['maintenance_message'] = $maintenance['message'] ?: labels('provider_panel_under_maintenance', 'The provider panel is currently under maintenance. Please try again later.');
        $this->data['maintenance_end_at'] = (int) $maintenance['end_at'];
        return view('backend/partner/template', $this->data);
    }

    public function review()
    {
        if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
            return redirect('partner/profile');
        }
        setPageInfo($this->data, labels('reviews', 'Reviews') . ' | ' . labels('provider_panel', 'Provider Panel'), 'reviews');
        return view('backend/partner/template', $this->data);
    }
    public function review_list()
    {
        if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
            return redirect('partner/profile');
        }
        $uri = service('uri');
        $partner_id = $this->userId;
        $ratings_model = new Service_ratings_model();
        $limit = (isset($_GET['limit']) && !empty($_GET['limit'])) ? $_GET['limit'] : 10;
        $offset = (isset($_GET['offset']) && !empty($_GET['offset'])) ? $_GET['offset'] : 0;
        $sort = (isset($_GET['sort']) && !empty($_GET['sort'])) ? $_GET['sort'] : 'id';
        $order = (isset($_GET['order']) && !empty($_GET['order'])) ? $_GET['order'] : 'ASC';
        $search = (isset($_GET['search']) && !empty($_GET['search'])) ? $_GET['search'] : '';

        $where = ["( s.user_id = {$partner_id} OR pb.partner_id = {$partner_id} )"];

        return json_encode($ratings_model->ratings_list(false, $search, $limit, $offset, $sort, $order, $where));
    }
    public function cash_collection()
    {
        if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
            return redirect('partner/profile');
        }
        setPageInfo($this->data, labels('cash_collection', 'Cash Collection') . ' | ' . labels('provider_panel', 'Provider Panel'), 'cash_collection_history');

        // get currency symbole
        $this->data['currency'] = get_settings('general_settings', true)['currency'];

        return view('backend/partner/template', $this->data);
    }
    public function cash_collection_history_list()
    {
        if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
            return redirect('partner/profile');
        }
        $limit = (isset($_GET['limit']) && !empty($_GET['limit'])) ? $_GET['limit'] : 10;
        $offset = (isset($_GET['offset']) && !empty($_GET['offset'])) ? $_GET['offset'] : 0;
        $sort = (isset($_GET['sort']) && !empty($_GET['sort'])) ? $_GET['sort'] : 'id';
        $order = (isset($_GET['order']) && !empty($_GET['order'])) ? $_GET['order'] : 'ASC';
        $search = (isset($_GET['search']) && !empty($_GET['search'])) ? $_GET['search'] : '';
        $where['c.partner_id'] = $this->userId;
        print_r(json_encode($this->cash_collection->list(false, $search, $limit, $offset, $sort, $order, $where)));
    }
    public function settlement()
    {
        if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
            return redirect('partner/profile');
        }
        setPageInfo($this->data, labels('commission_settlement', 'Commission Settlement') . ' | ' . labels('provider_panel', 'Provider Panel'), 'settlement_history');

        // get currency symbole
        $this->data['currency'] = get_settings('general_settings', true)['currency'];

        return view('backend/partner/template', $this->data);
    }
    public function settlement_list()
    {
        if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
            return redirect('partner/profile');
        }
        try {
            $limit = (isset($_GET['limit']) && !empty($_GET['limit'])) ? $_GET['limit'] : 10;
            $offset = (isset($_GET['offset']) && !empty($_GET['offset'])) ? $_GET['offset'] : 0;
            $sort = (isset($_GET['sort']) && !empty($_GET['sort'])) ? $_GET['sort'] : 'id';
            $order = (isset($_GET['order']) && !empty($_GET['order'])) ? $_GET['order'] : 'ASC';
            $search = (isset($_GET['search']) && !empty($_GET['search'])) ? $_GET['search'] : '';
            $where['provider_id'] = $this->userId;
            print_r(json_encode($this->settle_commission->list(false, $search, $limit, $offset, $sort, $order, $where)));
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = 'Something went wrong';
            return $this->response->setJSON($response);
        }
    }
    public function payment()
    {
        if ($this->isLoggedIn) {
            if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
                return redirect('partner/profile');
            }
            setPageInfo($this->data, labels('payment', 'Payment') . ' | ' . labels('provider_panel', 'Provider Panel'), 'payment');
            return view('backend/partner/template', $this->data);
        } else {
            return redirect('partner/login');
        }
    }
    public function subscription_list()
    {
        if ($this->ionAuth->loggedIn()) {
            if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
                return redirect('partner/profile');
            }

            $user = $this->ionAuth->user()->row();

            // First get the active partner subscription record
            // $active_partner_subscription = fetch_details('partner_subscriptions', ['partner_id' => $user->id, 'status' => 'active']);

            // // Then fetch the subscription details with translations from the main subscriptions table
            // $active_subscription_details = [];
            // if (!empty($active_partner_subscription)) {
            //     $subscriptionModel = new \App\Models\Subscription_model();
            //     $subscription_with_translations = $subscriptionModel->getWithTranslation($active_partner_subscription[0]['subscription_id'], get_current_language());

            //     if ($subscription_with_translations) {
            //         // Merge the partner subscription data with translated subscription data
            //         $active_subscription_details = array_merge($active_partner_subscription[0], $subscription_with_translations);
            //     } else {
            //         $active_subscription_details = $active_partner_subscription;
            //     }
            // }

            // // Only fetch available subscriptions if user doesn't have an active subscription
            // // This ensures we show only the active subscription when one exists
            // $subscription_details = [];
            // if (empty($active_subscription_details)) {
            //     // Fetch available subscriptions with translations for current language
            //     $subscriptionModel = new \App\Models\Subscription_model();
            //     $subscription_details = $subscriptionModel->getAllWithTranslations(get_current_language(), ['status' => 1, 'publish' => 1]);
            // }

            $active_partner_subscription = fetch_details('partner_subscriptions', ['partner_id' => $this->userId, 'status' => 'active']);

            // Then fetch the subscription details with translations from the main subscriptions table
            $active_subscription_details = [];
            if (!empty($active_partner_subscription)) {
                $subscriptionModel = new \App\Models\Subscription_model();
                $subscription_with_translations = $subscriptionModel->getWithTranslation(
                    $active_partner_subscription[0]['subscription_id'],
                    get_current_language()
                );

                if ($subscription_with_translations) {
                    // Keep partner subscription as base
                    $active_subscription_details[0] = $active_partner_subscription[0];

                    // Add translations under a separate namespace
                    $active_subscription_details[0]['translations'] = $subscription_with_translations;
                } else {
                    $active_subscription_details[0] = $active_partner_subscription[0];
                }
            }
            // Fetch available subscriptions with translations for current language
            // Only show published subscriptions (status = 1 and publish = 1)
            $subscriptionModel = new \App\Models\Subscription_model();
            $subscription_details = $subscriptionModel->getAllWithTranslations(get_current_language(), ['status' => 1, 'publish' => 1]);

            $this->data['subscription_details'] = $subscription_details;
            $this->data['active_subscription_details'] = $active_subscription_details;

            $symbol =   get_currency();
            $razorpay = new Razorpay;
            $credentials = $razorpay->get_credentials();
            $key_id = $credentials['key'];
            $secret = $credentials['secret'];
            $data = get_settings('general_settings', true);
            $partner = fetch_details('partner_details', ['partner_id' => $this->userId])[0];
            $this->stripe = new Stripe;
            $stripe_credentials = $this->stripe->get_credentials();

            // Get Xendit credentials for consistency
            $xendit = new Xendit();
            $xendit_credentials = $xendit->get_credentials();

            $this->data['currency'] = $symbol;
            setPageInfo($this->data, labels('subscription', 'Subscription') . ' | ' . labels('provider_panel', 'Provider Panel'), 'subscription');
            $this->data['partner'] = $partner;
            $this->data['data'] = $data;
            $this->data['key_id'] = $key_id;
            $this->data['secret'] = $secret;
            $this->data['stripe_credentials'] = $stripe_credentials;
            $this->data['xendit_credentials'] = $xendit_credentials;
            $current_active_payment_gateway = get_settings('payment_gateways_settings', true);
            // Initialize payment gateway array to avoid undefined variable error when all gateways are disabled
            $payment_gateway = [];
            if (isset($current_active_payment_gateway['paypal_status']) && $current_active_payment_gateway['paypal_status'] === 'enable') {
                $payment_gateway[] = "paypal";
            }
            if (isset($current_active_payment_gateway['razorpayApiStatus']) && $current_active_payment_gateway['razorpayApiStatus'] === 'enable') {
                $payment_gateway[] = "razorpay";
            }
            if (isset($current_active_payment_gateway['paystack_status']) &&  $current_active_payment_gateway['paystack_status'] === 'enable') {
                $payment_gateway[] = "paystack";
            }
            if (isset($current_active_payment_gateway['stripe_status']) &&  $current_active_payment_gateway['stripe_status'] === 'enable') {
                $payment_gateway[] = "stripe";
            }
            if (isset($current_active_payment_gateway['flutterwave_status']) && $current_active_payment_gateway['flutterwave_status']  === 'enable') {
                $payment_gateway[] = "flutterwave";
            }
            if (isset($current_active_payment_gateway['xendit_status']) && $current_active_payment_gateway['xendit_status'] === 'enable') {
                $payment_gateway[] = "xendit";
            }
            $check_payment_gateway = get_settings('payment_gateways_settings', true);
            $payment_gateway_setting =  $check_payment_gateway['payment_gateway_setting'];
            // if ($payment_gateway_setting == 0 || count($payment_gateway) == 0) {
            //     if ($payment_gateway_setting == 0) {
            //         $msg = "online payment option is disabled";
            //     } else if (count($payment_gateway) == 0) {
            //         $msg = "all payment gateways are currently disabled";
            //     }
            //     $this->session = \Config\Services::session();
            //     $_SESSION['toastMessage']  = 'Please contact the admin as ' . $msg;
            //     $_SESSION['toastMessageType']  = 'error';
            //     $this->session->markAsFlashdata('toastMessage');
            //     $this->session->markAsFlashdata('toastMessageType');
            //     return redirect()->to('partner')->withCookies();
            // }
            // echo "<pre>";
            // print_r($subscription_details);
            // exit;
            $this->data['payment_gateway'] = $payment_gateway;
            return view('backend/partner/template', $this->data);
        } else {
            return redirect('partner/login');
        }
    }
    public function make_payment_for_subscription()
    {
        try {
            $subscription_id = $_POST['subscription_id'];
            $subscription_details = fetch_details('subscriptions', ['id' => $subscription_id]);
            $partner_id = $this->ionAuth->user()->row()->id;
            $is_already_subscribe = fetch_details('partner_subscriptions', ['partner_id' => $partner_id, 'status' => 'active']);
            if (!empty($is_already_subscribe)) {
                $errorMessage = labels('already_have_active_subscription', 'Already have an active subscription');

                // Set session variables for toast message display
                $_SESSION['toastMessage'] = $errorMessage;
                $_SESSION['toastMessageType'] = 'error';
                return redirect()->back();
            }

            // Check if this is a free subscription (price = 0)
            // Use strict comparison and check both price and calculated price to be safe
            $subscription_price = floatval($subscription_details[0]['price']);
            $calculated_price = calculate_subscription_price($subscription_details[0]['id']);
            $final_price = floatval($calculated_price[0]['price_with_tax']);

            if ($subscription_price == 0 && $final_price == 0) {
                // Free subscriptions can be assigned even when payment gateway is disabled
                add_subscription($subscription_id, $partner_id);
                $errorMessage = labels('subscription_activated', 'Subscription Activated.');

                // Set session variables for toast message display
                $_SESSION['toastMessage'] = $errorMessage;
                $_SESSION['toastMessageType'] = 'success';
                return redirect()->back();
            } else {
                // For paid subscriptions, providers can always make payments
                // The online payment disabled setting only applies to customers, not providers
                $payment_gateway = isset($_POST['payment_method']) ? $_POST['payment_method'] : '';

                // Validate that a payment method is selected
                if (empty($payment_gateway)) {
                    $errorMessage = labels('please_select_payment_gateway', 'Please select a payment gateway.');
                    session()->setFlashdata('error', $errorMessage);
                    return redirect()->back();
                }

                $price = calculate_subscription_price($subscription_details[0]['id']);
                $data['client_id'] = $this->userId;
                $data['package_id'] = $subscription_details[0]['id'];
                $data['net_amount'] = $price[0]['price_with_tax'];
                if ($payment_gateway == "stripe") {
                    try {
                        \Stripe\Stripe::setApiKey($this->stripe_secret_key);
                        $paymentLink = $this->generatePaymentLink($data);
                        return redirect()->to($paymentLink);
                    } catch (AuthenticationException $e) {
                        $errorMessage = labels('invalid_api_key_provided', 'Invalid API Key provided.');
                        session()->setFlashdata('error', $errorMessage);
                        return redirect()->back();
                    }
                } else if ($payment_gateway == "razorpay") {
                    try {
                        $paymentLink = $this->RazorpaygeneratePaymentLink($data);
                        return redirect()->to($paymentLink);
                    } catch (Exception $e) {
                        $errorMessage = labels('invalid_api_key_provided', 'Invalid API Key provided.');
                        session()->setFlashdata('error', $errorMessage);
                        return redirect()->back();
                    }
                } else if ($payment_gateway == "paystack") {
                    try {
                        $paymentLink = $this->PaystackgeneratePaymentLink($data);
                        return redirect()->to($paymentLink);
                    } catch (AuthenticationException $e) {
                        $errorMessage = labels('invalid_api_key_provided', 'Invalid API Key provided.');
                        session()->setFlashdata('error', $errorMessage);
                        return redirect()->back();
                    }
                } else if ($payment_gateway == "paypal") {
                    $this->PaypalgeneratePaymentLink($data);
                    // No need for redirect here as PaypalgeneratePaymentLink will output the form directly
                    return;
                } else if ($payment_gateway == "flutterwave") {
                    try {
                        $paymentLink = $this->FlutterwavegeneratePaymentLink($data);
                        return redirect()->to($paymentLink);
                    } catch (AuthenticationException $e) {
                        $errorMessage = labels('invalid_api_key_provided', 'Invalid API Key provided.');
                        session()->setFlashdata('error', $errorMessage);
                        return redirect()->back();
                    }
                } else if ($payment_gateway == "xendit") {
                    try {
                        $paymentLink = $this->XenditgeneratePaymentLink($data);
                        return redirect()->to($paymentLink);
                    } catch (Exception $e) {
                        $errorMessage = "Invalid API Key provided.";
                        session()->setFlashdata('error', $errorMessage);
                        return redirect()->back();
                    }
                } else {
                    // Handle case where payment gateway is not recognized
                    $errorMessage = labels('invalid_payment_gateway_selected', 'Invalid payment gateway selected. Please try again.');
                    session()->setFlashdata('error', $errorMessage);
                    return redirect()->back();
                }
            }
        } catch (\Throwable $th) {

            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Partner.php - make_payment_for_subscription()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    /**
     * Create or refresh a pending subscription record for paid plans.
     * This keeps the subscription in "pending" until the payment webhook confirms success.
     */
    private function createPendingSubscriptionRecord(int $subscriptionId, int $transactionId): void
    {
        $settings = get_settings('general_settings', true);
        if (!empty($settings['system_timezone'])) {
            date_default_timezone_set($settings['system_timezone']);
        }

        $subscriptionDetails = fetch_details('subscriptions', ['id' => $subscriptionId]);
        if (empty($subscriptionDetails)) {
            throw new \RuntimeException('Subscription not found.');
        }

        $subscription = $subscriptionDetails[0];
        $taxPercentage = 0;
        if (!empty($subscription['tax_id'])) {
            $taxDetails = fetch_details('taxes', ['id' => $subscription['tax_id']], ['percentage']);
            $taxPercentage = !empty($taxDetails) ? ($taxDetails[0]['percentage'] ?? 0) : 0;
        }

        $timestamp = date("Y-m-d H:i:s");
        $purchaseDate = date('Y-m-d');
        $subscriptionDuration = $subscription['duration'];
        $expiryDate = $purchaseDate;
        if ($subscriptionDuration !== "unlimited") {
            $expiryDate = date('Y-m-d', strtotime($purchaseDate . ' + ' . $subscriptionDuration . ' days'));
        }
        $pendingPayload = [
            'partner_id' => $this->userId,
            'subscription_id' => $subscriptionId,
            'is_payment' => "0",
            'status' => "pending",
            // Store placeholder dates so UI can show upcoming expiry while payment is pending.
            'purchase_date' => $purchaseDate,
            'expiry_date' => $expiryDate,
            'name' => $subscription['name'],
            'description' => $subscription['description'],
            'duration' => $subscription['duration'],
            'price' => $subscription['price'],
            'discount_price' => $subscription['discount_price'],
            'publish' => $subscription['publish'],
            'order_type' => $subscription['order_type'],
            'max_order_limit' => $subscription['max_order_limit'],
            'service_type' => $subscription['service_type'],
            'max_service_limit' => $subscription['max_service_limit'],
            'tax_type' => $subscription['tax_type'],
            'tax_id' => $subscription['tax_id'],
            'is_commision' => $subscription['is_commision'],
            'commission_threshold' => $subscription['commission_threshold'],
            'commission_percentage' => $subscription['commission_percentage'],
            'transaction_id' => $transactionId,
            'tax_percentage' => $taxPercentage,
            'updated_at' => $timestamp,
        ];

        $existingPending = fetch_details('partner_subscriptions', [
            'transaction_id' => $transactionId,
            'partner_id' => $this->userId,
        ]);

        if (!empty($existingPending)) {
            // Refresh pending record to guarantee the latest metadata and pending flags.
            update_details($pendingPayload, ['id' => $existingPending[0]['id']], 'partner_subscriptions');
        } else {
            $pendingPayload['created_at'] = $timestamp;
            insert_details($pendingPayload, 'partner_subscriptions');
        }

        // Persist commission context so limits stay in sync while the payment is pending.
        $commission = ($subscription['is_commision'] === "yes") ? $subscription['commission_percentage'] : 0;
        update_details(['admin_commission' => $commission], ['partner_id' => $this->userId], 'partner_details');
    }
    private function FlutterwavegeneratePaymentLink($param)
    {
        $user_data = fetch_details('users', ['id' => $this->userId])[0];
        $flutterwave = new Flutterwave();
        $flutterwave_credentials = $flutterwave->get_credentials();
        $secret_key = $flutterwave_credentials['secret_key'];
        $data = [
            'transaction_type' => 'transaction',
            'user_id' => $this->userId,
            'partner_id' =>  $this->userId,
            'order_id' =>  "0",
            'type' => 'flutterwave',
            'txn_id' => "0",
            'amount' => $param['net_amount'],
            'status' => 'pending',
            'currency_code' => NULL,
            'subscription_id' => $param['package_id'],
            'message' => 'subscription successfull'
        ];
        $insert_id = add_transaction($data);
        // Store a pending subscription record so the webhook can safely activate it later.
        $this->createPendingSubscriptionRecord($param['package_id'], $insert_id);
        $email = $user_data['email'];
        $amount = $param['net_amount'];
        $request = [
            'tx_ref' => time(),
            'amount' => $amount,
            'currency' => $flutterwave_credentials['currency_code'],
            'payment_options' => 'card',
            'redirect_url' => base_url() . '/partner/flutterwave_callback',
            'customer' => [
                'email' => $email,
                'name' =>  $user_data['username'],
            ],
            'meta' => [
                'subscription_id' => $param['package_id'],
                'price' => $param['net_amount'],
                'transaction_id' => $insert_id,
            ],
            'customizations' => [
                'title' => 'Paying for a subscription',
                'description' => 'subscription'
            ]
        ];
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://api.flutterwave.com/v3/payments',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($request),
            CURLOPT_HTTPHEADER => array(
                'Authorization: Bearer ' . $secret_key,
                'Content-Type: application/json'
            ),
        ));
        $response = curl_exec($curl);
        unset($curl);
        $res = json_decode($response);
        if ($res->status == 'success') {
            $link = $res->data->link;
        } else {
            $link = "";
        }
        return $link;
    }
    public function flutterwave_callback()
    {
        if ($_GET['status'] == 'cancelled') {
            $settings = get_settings('general_settings', true);
            $this->data['company'] = (isset($settings['company_title']) && $settings['company_title'] != "") ? $settings['company_title'] : "eDemand Services";
            setPageInfo($this->data, labels('payment_cancel', 'Payment Cancel') . ' | ' . labels('provider_panel', 'Provider Panel'), 'payment-cancel');
            $this->data['keywords'] = 'Payment Cancel, ';
            $this->data['description'] = 'Payment Cancel | ';
            $this->data['meta_description'] = '';
            return view('backend/partner/template', $this->data);
        } elseif ($_GET['status'] == 'successful') {
            $txid = $_GET['transaction_id'];
            $flutterwave = new Flutterwave();
            $flutterwave_credentials = $flutterwave->get_credentials();
            $secret_key = $flutterwave_credentials['secret_key'];
            $curl = curl_init();
            curl_setopt_array($curl, array(
                CURLOPT_URL => "https://api.flutterwave.com/v3/transactions/{$txid}/verify",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => "",
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => "GET",
                CURLOPT_HTTPHEADER => array(
                    "Content-Type: application/json",
                    "Authorization: Bearer " . $secret_key
                ),
            ));
            $response = curl_exec($curl);
            unset($curl);
            $res = json_decode($response);
            if ($res->status && $res->status != 'error') {
                $amountPaid = $res->data->charged_amount;
                $amountToPay = $res->data->meta->price;
                if ($amountPaid >= $amountToPay) {
                    $settings = get_settings('general_settings', true);
                    $this->data['company'] = (isset($settings['company_title']) && $settings['company_title'] != "") ? $settings['company_title'] : "eDemand Services";
                    setPageInfo($this->data, labels('payment_success', 'Payment Success') . ' | ' . labels('provider_panel', 'Provider Panel'), 'payment-success');
                    $this->data['keywords'] = 'Payment Success, ';
                    $this->data['description'] = 'Payment Success | ';
                    $this->data['meta_description'] = '';
                    header('Refresh: 2; URL=' . base_url() . '/partner/subscription');
                    return view('backend/partner/template', $this->data);
                } else {
                    $settings = get_settings('general_settings', true);
                    $this->data['company'] = (isset($settings['company_title']) && $settings['company_title'] != "") ? $settings['company_title'] : "eDemand Services";
                    setPageInfo($this->data, labels('payment_cancel', 'Payment Cancel') . ' | ' . labels('provider_panel', 'Provider Panel'), 'payment-cancel');
                    $this->data['keywords'] = 'Payment Cancel, ';
                    $this->data['description'] = 'Payment Cancel | ';
                    $this->data['meta_description'] = '';
                    return view('backend/partner/template', $this->data);
                }
            } else {
                $settings = get_settings('general_settings', true);
                $this->data['company'] = (isset($settings['company_title']) && $settings['company_title'] != "") ? $settings['company_title'] : "eDemand Services";
                setPageInfo($this->data, labels('payment_cancel', 'Payment Cancel') . ' | ' . labels('provider_panel', 'Provider Panel'), 'payment-cancel');
                $this->data['keywords'] = 'Payment Cancel, ';
                $this->data['description'] = 'Payment Cancel | ';
                $this->data['meta_description'] = '';
                return view('backend/partner/template', $this->data);
            }
        }
    }
    private function PaystackgeneratePaymentLink($param)
    {
        try {
            $user_data = fetch_details('users', ['id' => $this->userId])[0];
            $paystack = new Paystack();
            $paystack_credentials = $paystack->get_credentials();
            $secret_key = $paystack_credentials['secret'];
            $data = [
                'transaction_type' => 'transaction',
                'user_id' => $this->userId,
                'partner_id' =>  $this->userId,
                'order_id' =>  "0",
                'type' => 'paystack',
                'txn_id' => "0",
                'amount' => $param['net_amount'],
                'status' => 'pending',
                'currency_code' => NULL,
                'subscription_id' => $param['package_id'],
                'message' => 'subscription successfull'
            ];
            $insert_id = add_transaction($data);
            $paystack = new \Yabacon\Paystack($secret_key);
            $metadata = new MetadataBuilder;
            $metadata->withTransactionId($insert_id);
            try {
                $transaction = $paystack->transaction->initialize([
                    'amount'     => $param['net_amount'] * 100,
                    'email'      => $user_data['email'],
                    'reference'  => rand(),
                    'metadata' => $metadata->build()
                ]);
                $authorization_url = $transaction->data->authorization_url;
                $this->createPendingSubscriptionRecord($param['package_id'], $insert_id);
                return $authorization_url;
            } catch (\Yabacon\Paystack\Exception\ApiException $e) {
                $errorMessage = $$e;
                session()->setFlashdata('error', $errorMessage);
                return redirect()->back();
            }
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Partner.php - PaystackgeneratePaymentLink()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    private function RazorpaygeneratePaymentLink($param)
    {
        try {
            $razorpay = new Razorpay;
            $credentials = $razorpay->get_credentials();
            $key_id = $credentials['key'];
            $secret = $credentials['secret'];
            $api = new Api($key_id, $secret);
            $data = [
                'transaction_type' => 'transaction',
                'user_id' => $this->userId,
                'partner_id' =>  $this->userId,
                'order_id' =>  "0",
                'type' => 'razorpay',
                'txn_id' => "0",
                'amount' => $param['net_amount'] * 100,
                'status' => 'pending',
                'currency_code' => NULL,
                'subscription_id' => $param['package_id'],
                'message' => 'subscription successfull'
            ];
            $insert_id = add_transaction($data);
            $checkout = $api->paymentLink->create(array(
                'amount' =>  floatval($param['net_amount']) * 100,
                'currency' => $credentials['currency'],
                'accept_partial' => false,
                'notify' => array('sms' => true, 'email' => true),
                'reminder_enable' => true,
                'notes' => array('policy_name' => 'Subscription', 'transaction_id' => $insert_id),
                'callback_url' => base_url() . '/partner/stripe_success',
                'callback_method' => 'get'
            ));
            $this->createPendingSubscriptionRecord($param['package_id'], $insert_id);
            return $checkout['short_url'];
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Partner.php - RazorpaygeneratePaymentLink()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    public function PaypalgeneratePaymentLink($param)
    {
        try {
            $this->paypal_lib = new \App\Libraries\Paypal();
            $user = fetch_details('users', ['id' => $this->userId]);
            $data['user'] = $user[0];
            $data['payment_type'] = "paypal";
            $data1 = [
                'transaction_type' => 'transaction',
                'user_id' => $this->userId,
                'partner_id' =>  $this->userId,
                'order_id' =>  "0",
                'type' => 'paypal',
                'txn_id' => "0",
                'amount' => $param['net_amount'],
                'status' => 'pending',
                'currency_code' => NULL,
                'subscription_id' => $param['package_id'],
                'message' => 'subscription successfull'
            ];
            $insert_id = add_transaction($data1);
            $this->createPendingSubscriptionRecord($param['package_id'], $insert_id);
            $returnURL = base_url() . '/partner/stripe_success';
            $cancelURL = base_url() . '/partner/cancel';
            $notifyURL = base_url() . '/api/webhooks/paypal';
            $userID = $this->userId;
            $payeremail = $data['user']['email'];
            $this->paypal_lib->add_field('return', $returnURL);
            $this->paypal_lib->add_field('cancel_return', $cancelURL);
            $this->paypal_lib->add_field('notify_url', $notifyURL);
            $this->paypal_lib->add_field('item_name', 'Test');
            $this->paypal_lib->add_field('custom',  $insert_id . '|' . $payeremail . '|subscription');
            $this->paypal_lib->add_field('item_number', (string)$insert_id);
            $this->paypal_lib->add_field('amount', (string)$param['net_amount']);

            return $this->paypal_lib->paypal_auto_form();
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Partner.php - PaypalgeneratePaymentLink()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    private function XenditgeneratePaymentLink($param)
    {
        try {
            // Get user data for payment
            $user_data = fetch_details('users', ['id' => $this->userId])[0];

            // Initialize Xendit library
            $xendit = new Xendit();
            $xendit_credentials = $xendit->get_credentials();

            // Create transaction record first
            $data = [
                'transaction_type' => 'transaction',
                'user_id' => $this->userId,
                'partner_id' => $this->userId,
                'order_id' => "0",
                'type' => 'xendit',
                'txn_id' => "0",
                'amount' => $param['net_amount'],
                'status' => 'pending',
                'currency_code' => NULL,
                'subscription_id' => $param['package_id'],
                'message' => 'subscription successfull'
            ];
            $insert_id = add_transaction($data);

            // Log transaction creation
            log_message('error', 'Xendit subscription - Transaction created with ID: ' . $insert_id . ' for partner: ' . $this->userId . ', subscription: ' . $param['package_id']);

            // Send payment pending notification to provider
            if ($insert_id) {
                send_subscription_payment_status_notification($insert_id, 'pending');
            }

            // Add subscription record with pending payment
            $this->createPendingSubscriptionRecord($param['package_id'], $insert_id);

            // Log subscription creation
            log_message('error', 'Xendit subscription - Subscription record created for partner: ' . $this->userId . ', subscription: ' . $param['package_id']);

            // Prepare Xendit invoice data
            $external_id = 'subscription_' . $param['package_id'] . '_' . $this->userId . '_' . time();
            $invoice_data = [
                'external_id' => $external_id,
                'amount' => floatval($param['net_amount']),
                'customer_name' => $user_data['username'],
                'customer_email' => !empty($user_data['email']) ? $user_data['email'] : 'partner@edemand.com',
                'customer_phone' => $user_data['phone'] ?? '',
                'success_url' => base_url() . 'partner/xendit_subscription_success?external_id=' . $external_id . '&status=success',
                'failure_url' => base_url() . 'partner/xendit_subscription_success?external_id=' . $external_id . '&status=failed',
                'description' => 'Subscription Payment for Partner #' . $this->userId,
                'metadata' => [
                    'subscription_id' => $param['package_id'],
                    'partner_id' => $this->userId,
                    'transaction_id' => $insert_id,
                    'payment_type' => 'subscription'
                ]
            ];

            // Log invoice data preparation
            log_message('error', 'Xendit subscription - Creating invoice with external_id: ' . $external_id . ', transaction_id: ' . $insert_id);

            // Create Xendit invoice
            $invoice = $xendit->create_invoice($invoice_data);

            if ($invoice && isset($invoice['invoice_url'])) {
                // Update transaction with external_id and invoice_id for tracking
                $transaction_update = [
                    'txn_id' => $invoice['external_id']
                ];
                update_details($transaction_update, ['id' => $insert_id], 'transactions');

                // Log successful payment link generation using log_the_responce for consistency
                log_message('error', 'Xendit subscription - Payment link generated successfully for partner: ' . $this->userId . ', external_id: ' . $external_id . ', invoice_url: ' . $invoice['invoice_url']);
                return $invoice['invoice_url'];
            } else {
                // Log failed invoice creation using log_the_responce for consistency
                log_message('error', 'Xendit subscription - Failed to create Xendit invoice for partner: ' . $this->userId);
                throw new Exception('Failed to create payment invoice');
            }
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Partner.php - XenditgeneratePaymentLink()');
            throw new Exception("Xendit payment generation failed: " . $th->getMessage());
        }
    }
    private function generatePaymentLink($param)
    {
        try {
            $this->session       = \Config\Services::session();
            $client_id = $param['client_id'];
            $package_id = $param['package_id'];
            $amount = floatval($param['net_amount']) * 100;
            $this->db      = \Config\Database::connect();

            // Use query builder with parameter binding to prevent SQL injection
            // Get subscription package name using safe parameterized query
            $package_name = $this->db->table('subscriptions')
                ->where('id', $package_id)
                ->get()
                ->getFirstRow();
            $package_name = ($package_name) ? $package_name->name : '';

            // Use query builder with parameter binding to prevent SQL injection
            // Get user details using safe parameterized query
            $result = $this->db->table('users')
                ->where('id', $client_id)
                ->get()
                ->getFirstRow();
            if ($result->strip_id == '') {
                $customer = \Stripe\Customer::create(array(
                    'email' => $result->email,
                    'description' => $result->id
                ));
                $this->db->table('users')->update(['strip_id' => $customer['id']], ['id' => $client_id]);
                $stripid = $customer['id'];
                $email = $result->email;
            } else {
                $stripid = $result->strip_id;
                $email = $result->email;
            }
            $this->session->remove('POSTDATA');
            $this->session->set('POSTDATA', $param);
            $data = [
                'transaction_type' => 'transaction',
                'user_id' => $this->userId,
                'partner_id' =>  $this->userId,
                'order_id' =>  "0",
                'type' => 'stripe',
                'txn_id' => "0",
                'amount' => $param['net_amount'],
                'status' => 'pending',
                'currency_code' => NULL,
                'subscription_id' => $package_id,
                'message' => 'subscription successfull'
            ];
            $insert_id = add_transaction($data);

            // Send payment pending notification to provider
            if ($insert_id) {
                send_subscription_payment_status_notification($insert_id, 'pending');
            }

            $metadata = ['transaction_id' => $insert_id];
            $checkout_payment = \Stripe\Checkout\Session::create([
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'price_data' => [
                        'currency' => $this->stripe_currency,
                        'unit_amount' => $amount,
                        'product_data' => [
                            'name' => $package_name,
                        ],
                    ],
                    'quantity' => 1,
                ]],
                'customer' => $stripid,
                'client_reference_id' => $client_id,
                'mode' => 'payment',
                'success_url' => base_url() . '/partner/stripe_success',
                'cancel_url' => base_url() . '/partner/cancel',
                'payment_intent_data' => [
                    'metadata' => $metadata
                ],
            ]);
            $payment_id = $checkout_payment['payment_intent'];
            $this->session->remove('payment_intent');
            $this->session->set('payment_intent', $payment_id);
            $this->createPendingSubscriptionRecord($package_id, $insert_id);
            return $checkout_payment['url'];
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Partner.php - generatePaymentLink()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    public function success()
    {
        $this->data['company'] = getTranslatedSetting('general_settings', 'company_title');
        setPageInfo($this->data, labels('payment_success', 'Payment Success') . ' | ' . labels('provider_panel', 'Provider Panel'), 'payment-success');
        $this->data['keywords'] = 'Payment Success, ';
        $this->data['description'] = 'Payment Success | ';
        $this->data['meta_description'] = '';

        // Get latest successful subscription transaction for event tracking
        $transaction = fetch_details('transactions', [
            'user_id' => $this->userId,
            'status' => 'success',
            'transaction_type' => 'transaction'
        ], '*', 1, 0, 'id', 'DESC');

        if (!empty($transaction) && !empty($transaction[0]['subscription_id'])) {
            $subscriptionData = fetch_details('subscriptions', ['id' => $transaction[0]['subscription_id']]);
            $this->data['clarity_event_data'] = [
                'clarity_event' => 'subscription_purchase',
                'subscription_id' => $transaction[0]['subscription_id'],
                'subscription_name' => !empty($subscriptionData) ? $subscriptionData[0]['name'] ?? '' : '',
                'price' => $transaction[0]['amount'] ?? '',
                'payment_method' => $transaction[0]['type'] ?? ''
            ];
        }

        header('Refresh: 2; URL=' . base_url() . 'partner/subscription');
        return view('backend/partner/template', $this->data);
    }
    public function cancel()
    {
        $this->data['company'] = getTranslatedSetting('general_settings', 'company_title');
        setPageInfo($this->data, labels('payment_cancel', 'Payment Cancel') . ' | ' . labels('provider_panel', 'Provider Panel'), 'payment-cancel');
        $this->data['keywords'] = 'Payment Cancel, ';
        $this->data['description'] = 'Payment Cancel | ';
        $this->data['meta_description'] = '';

        // Get latest pending subscription transaction for event tracking
        // Explicitly pass 0 as offset so BaseBuilder::limit receives valid numeric arguments.
        $transaction = fetch_details('transactions', [
            'user_id' => $this->userId,
            'status' => 'pending',
            'transaction_type' => 'transaction'
        ], '*', 1, 0, 'id', 'DESC');

        if (!empty($transaction) && !empty($transaction[0]['subscription_id'])) {
            $this->data['clarity_event_data'] = [
                'clarity_event' => 'subscription_cancelled',
                'subscription_id' => $transaction[0]['subscription_id']
            ];
        }

        return view('backend/partner/template', $this->data);
    }

    public function xendit_subscription_success()
    {
        try {
            $partner_id = $this->userId;

            // Get URL parameters that might contain transaction information
            $external_id = $this->request->getGet('external_id');
            $status = $this->request->getGet('status');

            // Log the incoming parameters for debugging
            log_message('error', 'Xendit subscription success - Partner: ' . $partner_id . ', External ID: ' . $external_id . ', Status: ' . $status);

            // If status is failed, show cancel page
            if ($status == 'failed') {
                log_message('error', 'Xendit subscription success - Payment failed for partner: ' . $partner_id);
                return $this->cancel();
            }

            // If status is success, process the payment
            if ($status == 'success') {
                log_message('error', 'Xendit subscription success - Payment successful for partner: ' . $partner_id . ', processing...');

                // Find the transaction using external_id
                $transaction = $this->getRowData(
                    'transactions',
                    [
                        'txn_id' => $external_id,
                        'user_id' => $partner_id,
                        'type' => 'xendit'
                    ],
                    '*',
                    1,
                    'id',
                    'DESC'
                );

                if (!empty($transaction)) {
                    $transaction_id = $transaction[0]['id'];
                    $subscription_id = $transaction[0]['subscription_id'];

                    // Update transaction status to success
                    update_details([
                        'status' => 'success',
                        'amount' => $transaction[0]['amount'],
                        'currency_code' => 'IDR',
                    ], ['id' => $transaction_id], 'transactions');

                    // Get subscription details
                    $subscription_details = $this->getRowData(
                        'subscriptions',
                        ['id' => $subscription_id]
                    );
                    if (!empty($subscription_details)) {
                        $purchaseDate = date('Y-m-d');
                        $subscriptionDuration = $subscription_details[0]['duration'];
                        $expiryDate = date('Y-m-d', strtotime($purchaseDate . ' + ' . $subscriptionDuration . ' days'));

                        if ($subscriptionDuration == "unlimited") {
                            $subscriptionDuration = 0;
                        }

                        // Update partner subscription
                        $update_result = update_details([
                            'status' => 'active',
                            'is_payment' => '1',
                            'purchase_date' => $purchaseDate,
                            'expiry_date' => $expiryDate,
                            'updated_at' => date('Y-m-d H:i:s'),
                            'transaction_id' => $transaction_id
                        ], [
                            'subscription_id' => $subscription_id,
                            'partner_id' => $partner_id,
                            'status !=' => 'active'
                        ], 'partner_subscriptions');

                        if ($update_result) {
                            log_message('error', 'Xendit subscription success - Subscription activated successfully for partner: ' . $partner_id);

                            // Prepare event data for subscription purchase tracking
                            $this->data['clarity_event_data'] = [
                                'clarity_event' => 'subscription_purchase',
                                'subscription_id' => $subscription_id,
                                'subscription_name' => $subscription_details[0]['name'] ?? '',
                                'price' => $transaction[0]['amount'] ?? '',
                                'payment_method' => 'xendit'
                            ];

                            // Send notification to admin when subscription is purchased
                            try {
                                // Get provider name with translation support
                                $provider_name = get_translated_partner_field($partner_id, 'company_name');
                                if (empty($provider_name)) {
                                    $partner_data = fetch_details('partner_details', ['partner_id' => $partner_id], ['company_name']);
                                    $provider_name = !empty($partner_data) && !empty($partner_data[0]['company_name']) ? $partner_data[0]['company_name'] : 'Provider';
                                }

                                // Get subscription name
                                $subscription_name = $subscription_details[0]['name'] ?? 'Subscription';

                                // Get transaction amount
                                $transaction_data = fetch_details('transactions', ['id' => $transaction_id], ['amount']);
                                $amount = !empty($transaction_data) && !empty($transaction_data[0]['amount']) ? $transaction_data[0]['amount'] : '0.00';

                                // Get currency from settings
                                $currency = get_settings('general_settings', true)['currency'] ?? 'USD';

                                // Format dates for display
                                $purchase_date_formatted = date('d-m-Y', strtotime($purchaseDate));
                                $expiry_date_formatted = date('d-m-Y', strtotime($expiryDate));

                                // Prepare context data for notification templates
                                $context = [
                                    'provider_id' => $partner_id,
                                    'provider_name' => $provider_name,
                                    'subscription_id' => $subscription_id,
                                    'subscription_name' => $subscription_name,
                                    'purchase_date' => $purchase_date_formatted,
                                    'expiry_date' => $expiry_date_formatted,
                                    'duration' => $subscriptionDuration,
                                    'amount' => number_format($amount, 2),
                                    'currency' => $currency,
                                    'transaction_id' => (string)$transaction_id
                                ];

                                // Queue notification to admin users (group_id = 1)
                                queue_notification_service(
                                    eventType: 'subscription_purchased',
                                    recipients: [],
                                    context: $context,
                                    options: [
                                        'channels' => ['fcm', 'email', 'sms'],
                                        'user_groups' => [1], // Admin user group
                                        'platforms' => ['admin_panel']
                                    ]
                                );
                                // log_message('info', '[SUBSCRIPTION_PURCHASED] Notification queued for admin - Provider: ' . $provider_name . ', Subscription: ' . $subscription_name);
                            } catch (\Throwable $notificationError) {
                                // Log error but don't fail the subscription activation
                                log_message('error', '[SUBSCRIPTION_PURCHASED] Notification error: ' . $notificationError->getMessage());
                            }

                            return $this->success();
                        } else {
                            log_message('error', 'Xendit subscription success - Failed to update subscription for partner: ' . $partner_id);
                        }
                    }
                } else {
                    log_message('error', 'Xendit subscription success - Transaction not found for external_id: ' . $external_id);
                }
            }

            // If no status parameter or other issues, check if subscription is already active
            $subscription = $this->getRowData('partner_subscriptions', [
                'partner_id' => $partner_id,
                'is_payment' => 1,
                'status' => 'active'
            ], '*', 1, 'id', 'DESC');

            if (!empty($subscription)) {
                log_message('error', 'Xendit subscription success - Found active subscription for partner: ' . $partner_id);
                return $this->success();
            }

            // Log the failure for debugging
            log_message('error', 'Xendit subscription success - No active subscription found for partner: ' . $partner_id . ', status: ' . $status);
        } catch (\Throwable $th) {
            log_message('error', 'Xendit subscription success - Error: ' . $th->getMessage());
            // On error, show cancel/failure page
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Partner.php - xendit_subscription_success()');
            return $this->cancel();
        }
    }

    public function subscription_history()
    {
        if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
            return redirect('partner/profile');
        }
        $this->data['company'] = (isset($settings['company_title']) && $settings['company_title'] != "") ? $settings['company_title'] : "eDemand Services";
        setPageInfo($this->data, labels('subscription_history', 'Subscription History') . ' | ' . labels('provider_panel', 'Provider Panel'), 'subscription_history');
        $this->data['keywords'] = 'Subscription History , ';
        $this->data['description'] = 'Subscription History   ';
        $this->data['meta_description'] = '';
        // get currency symbole
        $this->data['currency'] = get_settings('general_settings', true)['currency'];
        return view('backend/partner/template', $this->data);
    }
    public function subscription_history_list()
    {
        $limit = (isset($_GET['limit']) && !empty($_GET['limit'])) ? $_GET['limit'] : 10;
        $offset = (isset($_GET['offset']) && !empty($_GET['offset'])) ? $_GET['offset'] : 0;
        $sort = (isset($_GET['sort']) && !empty($_GET['sort'])) ? $_GET['sort'] : 'id';
        $order = (isset($_GET['order']) && !empty($_GET['order'])) ? $_GET['order'] : 'ASC';
        $search = (isset($_GET['search']) && !empty($_GET['search'])) ? $_GET['search'] : '';
        $where['ps.partner_id'] = $this->userId;
        print_r(json_encode($this->subscription->list(false, $search, $limit, $offset, $sort, $order, $where)));
    }
    public function razorpay_payment()
    {
        try {
            $subscription_details = fetch_details('subscriptions', ['status' => 1, 'publish' => 1]);
            $this->data['subscription_details'] = $subscription_details;
            $user = $this->ionAuth->user()->row();
            $db      = \Config\Database::connect();
            $builder = $db->table('partner_subscriptions ps');

            // First get the active partner subscription record
            $active_partner_subscription = fetch_details('partner_subscriptions', ['partner_id' => $user->id, 'status' => 'active']);

            // Then fetch the subscription details with translations from the main subscriptions table
            $active_subscription_details = [];
            if (!empty($active_partner_subscription)) {
                $subscriptionModel = new \App\Models\Subscription_model();
                $subscription_with_translations = $subscriptionModel->getWithTranslation($active_partner_subscription[0]['subscription_id'], get_current_language());

                if ($subscription_with_translations) {
                    // Merge the partner subscription data with translated subscription data
                    // Wrap in array to maintain the expected [0] index structure
                    $active_subscription_details = [array_merge($active_partner_subscription[0], $subscription_with_translations)];
                } else {
                    $active_subscription_details = $active_partner_subscription;
                }
            }

            $this->data['active_subscription_details'] = $active_subscription_details;
            $razorpay = new Razorpay;
            $credentials = $razorpay->get_credentials();
            $key_id = $credentials['key'];
            $secret = $credentials['secret'];
            $api = new Api($key_id, $secret);
            $order = $api->order->create([
                'receipt' => 'order_receipt_01',
                'amount' => 500,
                'currency' => "INR",
            ]);
            $data = get_settings('general_settings', true);
            $partner = fetch_details('partner_details', ['partner_id' => $this->userId])[0];
            $symbol =   get_currency();
            $this->data['currency'] = $symbol;
            setPageInfo($this->data, labels('subscription', 'Subscription') . ' | ' . labels('provider_panel', 'Provider Panel'), 'subscription');
            $this->data['partner'] = $partner;
            $this->data['order'] = $order;
            $this->data['data'] = $data;
            $this->data['key_id'] = $key_id;
            $this->data['secret'] = $secret;
            return view('backend/partner/template', $this->data);
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Partner.php - razorpay_payment()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    public function settlement_cashcollection_history()
    {
        if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
            return redirect('partner/profile');
        }
        $this->data['company'] = (isset($settings['company_title']) && $settings['company_title'] != "") ? $settings['company_title'] : "eDemand Services";
        setPageInfo($this->data, labels('booking_payment_management', 'Booking payment management') . ' | ' . labels('provider_panel', 'Provider Panel'), 'settlement_cashcollection_history');
        $this->data['keywords'] = 'Booking payment management , ';
        $this->data['description'] = 'Booking payment management   ';
        $this->data['meta_description'] = '';
        $partner_data = $this->db->table('users u')
            ->select('u.id,u.username,pd.company_name')
            ->join('partner_details pd', 'pd.partner_id = u.id')
            ->where('u.id',   $this->userId)
            ->get()->getResultArray();
        $this->data['partner'] = $partner_data;
        // get currency symbole
        $this->data['currency'] = get_settings('general_settings', true)['currency'];
        return view('backend/partner/template', $this->data);
    }
    public function settlement_cashcollection_history_list()
    {
        if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
            return redirect('partner/profile');
        }
        try {
            helper('function');
            $uri = service('uri');
            $partner_id = $this->userId;
            $Settlement_CashCollection_history_model = new Settlement_CashCollection_history_model();
            $limit = (isset($_GET['limit']) && !empty($_GET['limit'])) ? $_GET['limit'] : 10;
            $offset = (isset($_GET['offset']) && !empty($_GET['offset'])) ? $_GET['offset'] : 0;
            $sort = (isset($_GET['sort']) && !empty($_GET['sort'])) ? $_GET['sort'] : 'id';
            $order = (isset($_GET['order']) && !empty($_GET['order'])) ? $_GET['order'] : 'DESC';
            $search = (isset($_GET['search']) && !empty($_GET['search'])) ? $_GET['search'] : '';
            $where = ['sc.provider_id' => $partner_id];
            $data = $Settlement_CashCollection_history_model->list($where, 'no', false, $limit, $offset, $sort, $order, $search);
            return $data;
        } catch (\Exception $th) {
            $response['error'] = true;
            $response['message'] = 'Something went wrong';
            return $this->response->setJSON($response);
        }
    }
    public function save_web_token()
    {
        try {
            $token = $this->request->getPost('token');
            // Get language_code from POST data, or use user's language_code from database, or null
            $languageCode = get_current_language();

            store_users_fcm_id($this->userId, $token, 'provider_panel', null, $languageCode);
            // update_details(['panel_fcm_id' => $token,], ['id' => $user[0]['id']], 'users');
            print_r(json_encode("token saved"));
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Partner.php - save_web_token()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }

    private function getRowData(
        string $table,
        array $conditions = [],
        $columns = '*',
        ?int $limit = null,
        ?string $orderBy = null,
        string $orderDir = 'DESC'
    ): array {
        $db = \Config\Database::connect();
        $builder = $db->table($table);

        // Select columns
        $builder->select($columns);

        // Apply conditions
        foreach ($conditions as $key => $value) {
            if (strpos($key, '!=') !== false) {
                // Handle "!=" conditions
                $field = trim(str_replace('!=', '', $key));
                $builder->where($field . ' !=', $value);
            } else {
                $builder->where($key, $value);
            }
        }

        // Apply ordering
        if (!empty($orderBy)) {
            $builder->orderBy($orderBy, $orderDir);
        }

        // Apply limit
        if (!empty($limit)) {
            $builder->limit($limit);
        }

        return $builder->get()->getResultArray();
    }
}
