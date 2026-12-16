<?php

namespace Config;
// Create a new instance of our RouteCollection class.
$routes = Services::routes();
// Load the system's routing file first, so that the app and ENVIRONMENT
// can override as needed.
if (file_exists(SYSTEMPATH . 'Config/Routes.php')) {
    require SYSTEMPATH . 'Config/Routes.php';
}
/**
 * --------------------------------------------------------------------
 * Router Setup
 * --------------------------------------------------------------------
 */
$routes->setDefaultNamespace('App\Controllers');
$routes->setDefaultController('Home');
$routes->setDefaultMethod('index');
$routes->setTranslateURIDashes(true);
$routes->set404Override(
    function () {
        $data['title'] = "Page not found";
        $data['main_page'] = "error404";
        $data['meta_keywords'] = "On Demand, Services,On Demand Services, Service Provider";
        $data['meta_description'] = "";
        return view('frontend/retro/template', $data);
    }
);
$routes->setAutoRoute(true);
if (file_exists(APPPATH . 'Config/' . ENVIRONMENT . '/Routes.php')) {
    require APPPATH . 'Config/' . ENVIRONMENT . '/Routes.php';
}
// Auth routes - these should be accessible without authentication
$routes->get('/admin/login', 'Auth::login');
$routes->get('/auth/login', 'Auth::login');
$routes->get('/auth/logout', 'Auth::logout');
$routes->add('unauthorised', 'Home::unauthorised');

$routes->get('tech', 'TechMarket::catalog');
$routes->get('tech/product/(:num)', 'TechMarket::product/$1');
$routes->post('tech/product/(:num)/reserve', 'TechMarket::reserve/$1', ['filter' => 'csrf']);
$routes->get('tech/reservation/([0-9a-f]{32})', 'TechMarket::reservation/$1');
$routes->post('tech/reservation/([0-9a-f]{32})/transfer', 'TechMarket::transfer/$1', ['filter' => 'csrf']);

$routes->get('partner/tech-market', 'TechMarket::vendor');
$routes->post('partner/tech-market/store', 'TechMarket::saveStore', ['filter' => 'csrf']);
$routes->post('partner/tech-market/product', 'TechMarket::saveProduct', ['filter' => 'csrf']);
$routes->post('partner/tech-market/reservation/([0-9a-f]{32})', 'TechMarket::updateReservation/$1', ['filter' => 'csrf']);

// Public policy pages required by Google Play (privacy policy + account deletion URL)
$serveStaticPage = static function (string $file) {
    $path = dirname(__DIR__, 2) . '/public/' . $file;
    $html = is_file($path) ? file_get_contents($path) : '';
    return Services::response()
        ->setHeader('Content-Type', 'text/html; charset=UTF-8')
        ->setBody($html);
};
$routes->get('privacy-policy', static fn () => $serveStaticPage('raff-privacy.html'));
$routes->get('delete-account', static fn () => $serveStaticPage('raff-privacy.html'));
$routes->get('terms-conditions', static fn () => $serveStaticPage('raff-terms.html'));

/**
 *      for migrations
 */
$routes->add('migration/index', 'Migrate::index');
$routes->add('migration/createmigrations', 'Migrate::createmigrations');

// Quick migration route - equivalent to Laravel's Artisan::call('migrate')
// Protected: Only admins can access this route
$routes->get('/migrate', static function () {
    // Check if user is logged in and is an admin
    $ionAuth = new \IonAuth\Libraries\IonAuth();

    if (!$ionAuth->loggedIn() || !$ionAuth->isAdmin()) {
        return redirect()->back()->with('error', 'Unauthorized: Only administrators can run migrations.');
    }

    // User is admin, proceed with migration
    $migrate = \Config\Services::migrations();
    try {
        $migrate->latest();
        return redirect()->back()->with('success', 'Migration completed successfully!');
    } catch (\Throwable $e) {
        return redirect()->back()->with('error', 'Migration failed: ' . $e->getMessage());
    }
});

// Quick rollback route - equivalent to Laravel's Artisan::call('migrate:rollback')
// Protected: Only admins can access this route
$routes->get('/rollback', static function () {
    // Check if user is logged in and is an admin
    $ionAuth = new \IonAuth\Libraries\IonAuth();

    if (!$ionAuth->loggedIn() || !$ionAuth->isAdmin()) {
        return redirect()->back()->with('error', 'Unauthorized: Only administrators can rollback migrations.');
    }

    // User is admin, proceed with rollback
    $migrate = \Config\Services::migrations();
    try {
        $lastBatch = $migrate->getLastBatch();
        if ($lastBatch > 0) {
            $migrate->regress($lastBatch - 1);
            return redirect()->back()->with('success', 'Last migration batch (Batch ' . $lastBatch . ') rolled back successfully!');
        }
        return redirect()->back()->with('error', 'No migrations found to rollback.');
    } catch (\Throwable $e) {
        return redirect()->back()->with('error', 'Rollback failed: ' . $e->getMessage());
    }
});
/*
======================================
    Customer Route Files
======================================
*/
include_once('Routes_admin.php'); //panel admin routes
include_once('Routes_partner.php'); //partner panel routes

include_once('Routes_customer_apis.php'); //customer api routes
//partner api routes
$routes->post('partner/api/v1', 'partner\api\V1::index');
$routes->group('partner/api/v1', ['filter' => 'language'], function ($routes) {

    /** Auth API Routes - START */
    $routes->post('register', 'partner\api\AuthApiController::register');
    $routes->post('verify_user', 'partner\api\AuthApiController::verify_user');
    $routes->post('resend_otp', 'partner\api\AuthApiController::resend_otp');
    $routes->post('verify_otp', 'partner\api\AuthApiController::verify_otp');
    $routes->post('forgot-password', 'partner\api\AuthApiController::forgot_password');
    $routes->post('change-password', 'partner\api\AuthApiController::change_password');
    $routes->post('login', 'partner\api\AuthApiController::login');
    $routes->post('update_fcm', 'partner\api\AuthApiController::update_fcm');
    $routes->post('delete_provider_account', 'partner\api\AuthApiController::delete_provider_account');
    $routes->post('get_user_info', 'partner\api\AuthApiController::get_user_info');
    $routes->post('logout', 'partner\api\AuthApiController::logout');
    $routes->post('get_statistics', 'partner\api\AuthApiController::get_statistics');
    /** Auth API Routes - END */

    /** NOTIFICATION API ROUTES - START */
    $routes->post('get_notifications', 'partner\api\NotificationApiController::get_notifications');
    /** NOTIFICATION API ROUTES - END */

    /** CATEGORY API ROUTES - START */
    $routes->post('get_categories', 'partner\api\CategoryApiController::get_categories');
    $routes->post('get_sub_categories', 'partner\api\CategoryApiController::get_sub_categories');
    $routes->post('get_all_categories', 'partner\api\CategoryApiController::get_all_categories');
    $routes->post('get_categories_hierarchical', 'partner\api\CategoryApiController::get_categories_hierarchical');
    /** CATEGORY API ROUTES - END */

    /** SETTINGS API ROUTES - START */
    $routes->post('get_settings', 'partner\api\SettingsApiController::get_settings');
    /** SETTINGS API ROUTES - END */


    $routes->post('get_orders', 'partner\api\V1::get_orders');
    $routes->post('delete_orders', 'partner\api\V1::delete_orders');
    $routes->post('update_order_status', 'partner\api\V1::update_order_status');
    $routes->post('profile', 'partner\api\V1::get_partner');
    $routes->post('get_taxes', 'partner\api\V1::get_taxes');
    $routes->post('get_services', 'partner\api\V1::get_services');
    $routes->post('manage_service', 'partner\api\V1::manage_service');
    $routes->post('delete_service', 'partner\api\V1::delete_service');
    $routes->post('update_service_status', 'partner\api\V1::update_service_status');
    $routes->post('get_promocodes', 'partner\api\V1::get_promocodes');
    $routes->post('get_transactions', 'partner\api\V1::get_transactions');
    $routes->post('manage_promocode', 'partner\api\V1::manage_promocode');
    $routes->post('delete_promocode', 'partner\api\V1::delete_promocode');
    $routes->post('get_service_ratings', 'partner\api\V1::get_service_ratings');
    $routes->post('get_available_slots', 'partner\api\V1::get_available_slots');
    $routes->post('send_withdrawal_request', 'partner\api\V1::send_withdrawal_request');
    $routes->post('get_withdrawal_request', 'partner\api\V1::get_withdrawal_request');
    $routes->post('delete_withdrawal_request', 'partner\api\V1::delete_withdrawal_request');
    $routes->post('get_cash_collection', 'partner\api\V1::get_cash_collection');
    $routes->post('get_settlement_history', 'partner\api\V1::get_settlement_history'); 
    $routes->post('get_subscription', 'partner\api\V1::get_subscription');
    $routes->post('buy_subscription', 'partner\api\V1::buy_subscription');
    $routes->post('add_transaction', 'partner\api\V1::add_transaction');
    $routes->post('razorpay_create_order', 'partner\api\V1::razorpay_create_order');
    // Stripe subscription payments (partner app APIs)
    $routes->post('create_stripe_payment_intent', 'partner\api\V1::create_stripe_payment_intent');
    $routes->post('get_stripe_payment_status', 'partner\api\V1::get_stripe_payment_status');
    $routes->post('get_subscription_history', 'partner\api\V1::get_subscription_history');
    $routes->get('paypal_transaction_webview', 'partner\api\V1::paypal_transaction_webview');
    $routes->post('app_payment_status', 'api\V1::verify_transaction');
    $routes->post('get_booking_settle_manegement_history', 'partner\api\V1::get_booking_settle_manegement_history');
    $routes->post('send_chat_message', 'partner\api\V1::send_chat_message');
    $routes->post('contact_us_api', 'partner\api\V1::contact_us_api');
    $routes->post('get_chat_history', 'partner\api\V1::get_chat_history');
    $routes->post('get_chat_customers_list', 'partner\api\V1::get_chat_customers_list');  
    $routes->get('paystack_transaction_webview', 'partner\api\V1::paystack_transaction_webview');
    $routes->get('app_paystack_payment_status', 'partner\api\V1::app_paystack_payment_status');
    $routes->get('flutterwave_webview', 'partner\api\V1::flutterwave_webview');
    $routes->get('flutterwave_payment_status', 'partner\api\V1::flutterwave_payment_status');
    $routes->post('apply_for_custom_job', 'partner\api\V1::apply_for_custom_job');
    $routes->post('get_custom_job_requests', 'partner\api\V1::get_custom_job_requests');
    $routes->post('manage_category_preference', 'partner\api\V1::manage_category_preference');
    $routes->post('manage_custom_job_request_setting', 'partner\api\V1::manage_custom_job_request_setting');
    $routes->get('get_places_for_app', 'partner\api\V1::get_places_for_app');
    $routes->get('get_place_details_for_app', 'partner\api\V1::get_place_details_for_app');
    $routes->get('get_home_data', 'partner\api\V1::get_home_data');
    $routes->get('get_report_reasons', 'partner\api\V1::get_report_reasons');
    $routes->post('submit_report', 'partner\api\V1::submit_report');
    $routes->post('unblock_user', 'partner\api\V1::unblock_user');
    $routes->post('delete_user_chat', 'partner\api\V1::delete_user_chat');  
    $routes->post('block_user', 'partner\api\V1::block_user');
    $routes->post('unblock_user', 'partner\api\V1::unblock_user');
    $routes->post('delete_chat_user', 'partner\api\V1::delete_chat_user');
    $routes->get('get_report_reasons', 'partner\api\V1::get_report_reasons');
    $routes->get('get_blocked_users', 'partner\api\V1::get_blocked_users');
    $routes->get('get_country_codes', 'partner\api\V1::get_country_codes');
    $routes->get('get_language_list', 'partner\api\V1::get_language_list');
    $routes->post('get_language_json_data', 'partner\api\V1::get_language_json_data');
    $routes->post('verify_booking_otp', 'partner\api\V1::verify_booking_otp');
    $routes->post('download-invoice', 'partner\api\V1::invoice_download');
    //partner api routes
});

/** WEBHOOK ROUTES - START */
$routes->add('/api/webhooks/stripe', 'api\Webhooks::stripe');
$routes->add('/api/webhooks/paystack', 'api\Webhooks::paystack');
$routes->add('/api/webhooks/razorpay', 'api\Webhooks::razorpay');
$routes->add('/api/webhooks/paypal', 'api\Webhooks::paypal');
$routes->add('/api/webhooks/flutterwave', 'api\Webhooks::flutterwave');
$routes->add('/api/webhooks/xendit', 'api\Webhooks::xendit');
/** Webhook routes - END */

// Firebase service worker route - serves service worker dynamically from database
// This allows Firebase configuration to be managed through admin panel
$routes->get('firebase-messaging-sw.js', 'Frontend::firebaseServiceWorker');


//other panel routes 

$routes->add('admin/reason_for_report_and_block_chat', 'admin\ReasonsForReportAndBlockChat::index');
$routes->add('admin/reason_for_report_and_block_chat/list', 'admin\ReasonsForReportAndBlockChat::list');
$routes->add('admin/reason_for_report_and_block_chat/add', 'admin\ReasonsForReportAndBlockChat::add');
$routes->add('admin/reason_for_report_and_block_chat/edit', 'admin\ReasonsForReportAndBlockChat::edit');
$routes->add('admin/reason_for_report_and_block_chat/get_reason_data', 'admin\ReasonsForReportAndBlockChat::get_reason_data');
$routes->add('admin/remove-rejection-reasons', 'admin\ReasonsForReportAndBlockChat::remove');

// User Reports Routes
$routes->add('admin/user_reports', 'admin\UserReports::index');
$routes->add('admin/user_reports/list', 'admin\UserReports::list');
$routes->add('admin/user_reports/view/(:num)', 'admin\UserReports::view/$1');

$routes->get('partner/reported_users', 'partner\ReportedUsers::index');
$routes->get('partner/reported_users/list', 'partner\ReportedUsers::list');
$routes->get('partner/reported_users/view/(:num)', 'partner\ReportedUsers::view/$1');
// Report Routes 
