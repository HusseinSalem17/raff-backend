<?php

namespace App\Controllers\partner;

use App\Models\Chat_model;
use App\Models\Enquiries_model;
use App\Services\NotificationService;

class Chats extends Partner
{
    protected $validationListTemplate = 'list';
    protected Chat_model $chat;
    protected Enquiries_model $enquiry;

    /**
     * Normalize chat attachment uploads into the same "single multiple input" shape.
     *
     * Why:
     * - The Provider chat UI can now provide separate pickers for images/files.
     * - The frontend sends everything as `attachment[]`, but different clients
     *   (or a crafted request) can still produce nested/odd `$_FILES` structures.
     * - Our upload pipeline (`insert_chat_message_for_chat`) expects a flat structure:
     *   $file['tmp_name'][N], $file['name'][N], $file['type'][N], ...
     *
     * This method flattens any nested arrays and removes empty entries.
     *
     * @param array $files The raw $_FILES['attachment'] array.
     * @return array Normalized array with keys: name,type,tmp_name,error,size
     */
    protected function normalizeChatAttachmentFilesArray(array $files): array
    {
        $normalized = [
            'name' => [],
            'type' => [],
            'tmp_name' => [],
            'error' => [],
            'size' => [],
        ];

        // If structure is missing, return empty.
        if (!isset($files['tmp_name'], $files['name'], $files['type'], $files['error'], $files['size'])) {
            return $normalized;
        }

        $pushOne = function ($name, $type, $tmp, $error, $size) use (&$normalized) {
            // Skip "no file" entries or empty names.
            if ((int) $error === UPLOAD_ERR_NO_FILE || empty($name)) {
                return;
            }
            $normalized['name'][] = $name;
            $normalized['type'][] = $type;
            $normalized['tmp_name'][] = $tmp;
            $normalized['error'][] = $error;
            $normalized['size'][] = $size;
        };

        // Common case: one dimension.
        if (!is_array($files['tmp_name'])) {
            $pushOne($files['name'], $files['type'], $files['tmp_name'], $files['error'], $files['size']);
            return $normalized;
        }

        // If 2D (multiple inputs each multiple), flatten.
        foreach ((array) $files['tmp_name'] as $i => $tmpNameEntry) {
            $nameEntry = $files['name'][$i] ?? null;
            $typeEntry = $files['type'][$i] ?? null;
            $errorEntry = $files['error'][$i] ?? null;
            $sizeEntry = $files['size'][$i] ?? null;

            if (is_array($tmpNameEntry)) {
                foreach ($tmpNameEntry as $j => $tmp) {
                    $pushOne(
                        $nameEntry[$j] ?? '',
                        $typeEntry[$j] ?? '',
                        $tmp,
                        $errorEntry[$j] ?? UPLOAD_ERR_NO_FILE,
                        $sizeEntry[$j] ?? 0
                    );
                }
            } else {
                $pushOne(
                    $nameEntry ?? '',
                    $typeEntry ?? '',
                    $tmpNameEntry,
                    $errorEntry ?? UPLOAD_ERR_NO_FILE,
                    $sizeEntry ?? 0
                );
            }
        }

        return $normalized;
    }

    /**
     * Server-side validation for chat attachments.
     *
     * Why:
     * - UI hides image/file pickers based on Admin settings, but backend must enforce too.
     * - Prevents uploading disallowed attachment types via crafted requests.
     *
     * @param array $normalizedFiles Normalized array from normalizeChatAttachmentFilesArray()
     * @return array ['ok' => bool, 'message' => string]
     */
    protected function validateChatAttachments(array $normalizedFiles): array
    {
        $settings = get_settings('general_settings', true);

        $enableChatImageUpload = !empty($settings['enable_chat_image_upload']) ? (int) $settings['enable_chat_image_upload'] : 0;
        $enableChatFileUpload = !empty($settings['enable_chat_file_upload']) ? (int) $settings['enable_chat_file_upload'] : 0;

        $maxFiles = (int) ($settings['maxFilesOrImagesInOneMessage'] ?? 10);
        $maxBytes = (int) ($settings['maxFileSizeInBytesCanBeSent'] ?? 20000000);

        $count = isset($normalizedFiles['name']) && is_array($normalizedFiles['name']) ? count($normalizedFiles['name']) : 0;

        // Nothing uploaded => valid.
        if ($count === 0) {
            return ['ok' => true, 'message' => ''];
        }

        // If both are disabled, no attachments are allowed.
        if ($enableChatImageUpload !== 1 && $enableChatFileUpload !== 1) {
            return ['ok' => false, 'message' => labels('attachments_are_disabled', 'Attachments are disabled')];
        }

        if ($count > $maxFiles) {
            return [
                'ok' => false,
                'message' => labels('note_max_file_or_image_allowed_in_one_message', 'Note: Maximum File or image allowed in one message') . ' ' . $maxFiles
            ];
        }

        for ($i = 0; $i < $count; $i++) {
            $error = (int) ($normalizedFiles['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            $size = (int) ($normalizedFiles['size'][$i] ?? 0);
            $tmp = $normalizedFiles['tmp_name'][$i] ?? '';
            $clientMime = $normalizedFiles['type'][$i] ?? '';

            if ($error !== UPLOAD_ERR_OK) {
                return ['ok' => false, 'message' => labels('something_went_wrong', 'Something went wrong')];
            }

            if ($size > $maxBytes) {
                return ['ok' => false, 'message' => labels('file_size_exceeds_the_maximum_limit_of', 'File size exceeds the maximum limit of')];
            }

            // Detect "is image" based on real mime where possible.
            $realMime = (!empty($tmp) && is_file($tmp)) ? @mime_content_type($tmp) : '';
            $mime = !empty($realMime) ? $realMime : $clientMime;
            $isImage = (is_string($mime) && strpos($mime, 'image/') === 0);

            // Enforce admin toggles.
            if ($isImage && $enableChatImageUpload !== 1) {
                return ['ok' => false, 'message' => labels('enable_chat_image_upload', 'Enable Chat Image Upload') . ' ' . labels('disable', 'Disable')];
            }
            if (!$isImage && $enableChatFileUpload !== 1) {
                return ['ok' => false, 'message' => labels('enable_chat_file_upload', 'Enable Chat File Upload') . ' ' . labels('disable', 'Disable')];
            }

            // Extension validation
            $fileName = $normalizedFiles['name'][$i] ?? '';
            $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

            if ($isImage) {
                $allowedImageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp'];
                if (!in_array($extension, $allowedImageExtensions)) {
                    return ['ok' => false, 'message' => labels('only_image_files_are_allowed', 'Only image files are allowed') . " ($extension)"];
                }
            } else {
                $allowedFileExtensions = [
                    'pdf',
                    'doc',
                    'docx',
                    'xls',
                    'xlsx',
                    'ppt',
                    'pptx',
                    'odt',
                    'ods',
                    'odp',
                    'rtf',
                    'txt',
                    'zip',
                    'rar',
                    '7z',
                    'tar',
                    'gz',
                    'csv',
                    'json',
                    'xml',
                    'mp4',
                    'mov',
                    'avi',
                    'mkv',
                    'wmv',
                    'flv',
                    'webm',
                    'm4v',
                    '3gp',
                ];
                if (!in_array($extension, $allowedFileExtensions)) {
                    return ['ok' => false, 'message' => labels('this_file_type_is_not_allowed', 'This file type is not allowed') . " ($extension)"];
                }
            }
        }

        return ['ok' => true, 'message' => ''];
    }

    public function __construct()
    {
        parent::__construct();
        $this->chat = new Chat_model();
        $this->enquiry = new Enquiries_model();
        helper('ResponceServices');
        helper('api');
    }
    public function admin_support_index()
    {
        try {
            if ($this->isLoggedIn) {
                if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
                    return redirect('partner/profile');
                }
                setPageInfo($this->data, labels('admin_support', 'Admin Support') . ' | ' . labels('provider_panel', 'Provider Panel'), 'admin_chat');
                $this->data['current_user_id'] = $this->userId;
                $chat_settings = get_settings('general_settings', true);
                $this->data['maxFilesOrImagesInOneMessage'] = $chat_settings['maxFilesOrImagesInOneMessage'] ?? 10;
                $this->data['maxFileSizeInBytesCanBeSent'] = $chat_settings['maxFileSizeInBytesCanBeSent'] ?? 20000000;
                $this->data['maxCharactersInATextMessage'] = $chat_settings['maxCharactersInATextMessage'] ?? 500;
                return view('backend/partner/template', $this->data);
            } else {
                return redirect('partner/login');
            }
        } catch (\Throwable $th) {
            throw $th;
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Chats.php - admin_support_index()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    public function provider_chats_index()
    {
        try {
            if ($this->isLoggedIn) {
                $disk = fetch_current_file_manager();

                if (!exists(['partner_id' => $this->userId, 'is_approved' => 1], 'partner_details')) {
                    return redirect('partner/profile');
                }
                setPageInfo($this->data, labels('chat', 'Chat') . ' | ' . labels('provider_panel', 'Provider Panel'), 'provider_chats');
                $this->data['current_user_id'] = $this->userId;
                $db = \Config\Database::connect();
                $builder = $db->table('users u');
                $builder->select('u.id, u.username, u.image as profile_image, o.id as order_id, MAX(c.created_at) AS last_chat_date, c.booking_id, o.status as booking_status, o.status as order_status')
                    ->join('orders o', "o.user_id = u.id")
                    ->join('chats c', "c.booking_id = o.id", "left")
                    ->where('o.partner_id', $this->userId)
                    ->groupBy('o.id')
                    ->orderBy('o.created_at', 'DESC');
                $customers_with_chats = $builder->get()->getResultArray();
                foreach ($customers_with_chats as $key => $row) {
                    if ($disk == "local_server") {

                        $customers_with_chats[$key]['profile_image'] = isset($row['profile_image']) ? base_url($row['profile_image']) : base_url('public/backend/assets/profiles/default.png');
                    } else if ($disk == "aws_s3") {
                        $customers_with_chats[$key]['profile_image'] = fetch_cloud_front_url('profile', $row['profile_image']) ?? base_url('public/backend/assets/profiles/default.png');
                    } else {
                        $customers_with_chats[$key]['profile_image'] = isset($row['profile_image']) ? base_url($row['profile_image']) : base_url('public/backend/assets/profiles/default.png');
                    }
                }
                $builder1 = $db->table('users u');
                $builder1->select('u.id, u.username, c.id as order_id, c.e_id as en_id, u.image as profile_image,MAX(c.created_at) AS last_chat_date, c.booking_id')
                    ->join('chats c', "(c.sender_id = u.id AND c.sender_type = 2) OR (c.receiver_id = u.id AND c.receiver_type = 2)")
                    ->where('c.booking_id', NULL)
                    ->groupStart()
                    ->where('c.receiver_type', '1')
                    ->orWhere('c.sender_type', '1')
                    ->groupEnd()
                    ->groupStart()
                    ->where('c.sender_id', $this->userId)
                    ->orWhere('c.receiver_id', $this->userId)
                    ->groupEnd()
                    ->orderBy('c.created_at', 'ASC')
                    ->groupBy('u.id');

                $customer_pre_booking_queries = $builder1->get()->getResultArray();
                foreach ($customer_pre_booking_queries as $key => $row) {
                    if ($disk == "local_server") {
                        $customer_pre_booking_queries[$key]['profile_image'] = isset($row['profile_image']) ? base_url($row['profile_image']) : base_url('public/backend/assets/profiles/default.png');
                    } else if ($disk == "aws_s3") {
                        $customer_pre_booking_queries[$key]['profile_image'] = fetch_cloud_front_url('profile', $row['profile_image']) ?? base_url('public/backend/assets/profiles/default.png');
                    } else {
                        $customer_pre_booking_queries[$key]['profile_image'] = isset($row['profile_image']) ? base_url($row['profile_image']) : base_url('public/backend/assets/profiles/default.png');
                    }
                    $customer_pre_booking_queries[$key]['order_status'] = "awaiting";
                    $customer_pre_booking_queries[$key]['order_id'] = "enquire_" . $row['en_id'] . '_' . $row['order_id'];
                }


                $merged_array = array_merge($customers_with_chats, $customer_pre_booking_queries);

                usort($merged_array, function ($a, $b) {
                    return ($b['last_chat_date'] <=> $a['last_chat_date']);
                });

                $this->data['customers'] = $merged_array;


                $chat_settings = get_settings('general_settings', true);
                $this->data['maxFilesOrImagesInOneMessage'] = $chat_settings['maxFilesOrImagesInOneMessage'] ?? 10;
                $this->data['maxFileSizeInBytesCanBeSent'] = $chat_settings['maxFileSizeInBytesCanBeSent'] ?? 20000000;
                $this->data['maxCharactersInATextMessage'] = $chat_settings['maxCharactersInATextMessage'] ?? 500;
                return view('backend/partner/template', $this->data);
            } else {
                return redirect('partner/login');
            }
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Chats.php - provider_chats_index()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    public function store_admin_chat()
    {
        // if (defined('ALLOW_MODIFICATION') && ALLOW_MODIFICATION == 0) {
        //     return ErrorResponse(DEMO_MODE_ERROR, true, [], [], 200, csrf_token(), csrf_hash());
        // }
        try {
            $message = $this->request->getPost('message');
            $user_group = fetch_details('users_groups', ['group_id' => '1']);
            $receiver_id = end($user_group)['group_id'];
            $sender_id =  $this->userId;
            $enquiry = fetch_details('enquiries', ['customer_id' => null, 'userType' => 1, 'booking_id' => NULL, 'provider_id' => $sender_id]);
            if (empty($enquiry[0])) {
                $user = fetch_details('users', ['id' => $sender_id], ['username'])[0];
                $data['title'] =  $user['username'] . '_query';
                $data['status'] =  1;
                $data['userType'] =  1;
                $data['customer_id'] = null;
                $data['provider_id'] = $sender_id;
                $data['date'] =  now();
                $store = insert_details($data, 'enquiries');
                $e_id = $store['id'];
            } else {
                $e_id = $enquiry[0]['id'];
            }
            $last_date = getLastMessageDateFromChat($e_id);
            $attachment_image = null;
            $is_file = false;
            if (!empty($_FILES['attachment']['name'])) {
                // Normalize/validate attachments before saving (backend enforcement for Admin toggles).
                $normalized = $this->normalizeChatAttachmentFilesArray($_FILES['attachment']);
                $validation = $this->validateChatAttachments($normalized);
                if (!empty($validation) && ($validation['ok'] ?? false) !== true) {
                    return ErrorResponse($validation['message'] ?? labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
                }

                $attachment_image = $normalized;
                $is_file = !empty($normalized['name']);
            }

            // Block empty messages that also have no attachments (safety net).
            if (trim((string) $message) === '' && $is_file === false) {
                return ErrorResponse(labels('message_is_required', 'Message is required'), true, [], [], 200, csrf_token(), csrf_hash());
            }

            $data = insert_chat_message_for_chat($sender_id, $receiver_id, $message, $e_id, 1, 0, date('Y-m-d H:i:s'), $is_file, $attachment_image);
            $new_data = getSenderReceiverDataForChatNotification($sender_id, $receiver_id, $data['id'], $last_date, 'admin');

            /**
             * Send FCM notification to the admin using NotificationService (NO QUEUE).
             *
             * Why:
             * - Keeps chat notifications consistent with app notification pipeline.
             * - Avoids legacy direct-FCM helper functions.
             * - Chat should feel real-time, so we do not queue it.
             */
            try {
                $language = get_current_language_from_request();

                // Fallback preview when message is empty but attachments exist (matches legacy behavior).
                $messagePreview = (string) $message;
                if (trim($messagePreview) === '' && $is_file === true && !empty($attachment_image['name']) && is_array($attachment_image['name'])) {
                    $messagePreview = 'Received ' . count($attachment_image['name']) . ' files';
                }

                $senderName = $new_data['sender_details'][0]['username'] ?? 'Provider';
                $receiverName = '';
                if (isset($new_data['receiver_details']) && !empty($new_data['receiver_details'])) {
                    $receiverName = $new_data['receiver_details']['username'] ?? '';
                }

                $notificationContext = [
                    'sender_name' => $senderName,
                    'sender_type' => 'provider',
                    'receiver_name' => $receiverName,
                    'receiver_type' => 'admin',
                    'message_content' => $messagePreview,
                ];

                // Send immediately (no queue) to admin panel platforms.
                $notificationService = new NotificationService();
                $notificationService->send(
                    'new_message',
                    ['user_id' => (int) $receiver_id],
                    $notificationContext,
                    [
                        'channels' => ['fcm'],
                        'language' => $language,
                        // Keep both to mirror legacy helper behavior (it allowed admin_panel/provider_panel tokens).
                        'platforms' => ['admin_panel'],
                        'priority' => 'high',
                        'data' => $new_data ?? [],
                    ]
                );
            } catch (\Throwable $notificationError) {
                // Never block chat message sending due to notification failures.
                log_message('error', '[NEW_MESSAGE] Direct FCM notification error trace (admin chat, partner panel): ' . $notificationError->getTraceAsString());
            }

            // Add event tracking data for chat message sent
            $eventData = [
                'clarity_event' => 'chat_message_sent',
                'message_id' => $data['id'],
                'receiver_id' => $receiver_id,
                'booking_id' => '',
                'message_type' => $is_file ? 'file' : 'text'
            ];

            return response_helper(labels(SENT_MESSAGE_SUCCESSFULLY, 'Sent message successfully '), false, $data, 200, ['custom_data' => $new_data, 'clarity_event_data' => $eventData]);
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Chats.php - store_admin_chat()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    public function store_booking_chat()
    {

        // if (defined('ALLOW_MODIFICATION') && ALLOW_MODIFICATION == 0) {
        //     return ErrorResponse(DEMO_MODE_ERROR, true, [], [], 200, csrf_token(), csrf_hash());
        // }

        try {
            $message = $this->request->getPost('message');
            $receiver_id = $this->request->getPost('receiver_id');
            $booking_id = $this->request->getPost('order_id');
            if (strpos($booking_id, "enquire") !== false) {;
                $enquiry_id = (explode('_', $booking_id));
                $e_id = $enquiry_id[1];
                $booking_id = null;
            } else {
                $e_id = add_enquiry_for_chat("customer", $_POST['receiver_id'], true, $_POST['order_id']);
            }
            $sender_id =  $this->userId;
            $last_date = getLastMessageDateFromChat($e_id);
            $attachment_image = null;
            $is_file = false;
            if (!empty($_FILES['attachment']['name'])) {
                // Normalize/validate attachments before saving (backend enforcement for Admin toggles).
                $normalized = $this->normalizeChatAttachmentFilesArray($_FILES['attachment']);
                $validation = $this->validateChatAttachments($normalized);
                if (!empty($validation) && ($validation['ok'] ?? false) !== true) {
                    return ErrorResponse($validation['message'] ?? labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
                }

                $attachment_image = $normalized;
                $is_file = !empty($normalized['name']);
            }

            // Block empty messages that also have no attachments (safety net).
            if (trim((string) $message) === '' && $is_file === false) {
                return ErrorResponse(labels('message_is_required', 'Message is required'), true, [], [], 200, csrf_token(), csrf_hash());
            }


            $data = insert_chat_message_for_chat($sender_id, $receiver_id, $message, $e_id, 1, 2, date('Y-m-d H:i:s'), $is_file, $attachment_image, $booking_id);
            $new_data = getSenderReceiverDataForChatNotification($sender_id, $receiver_id, $data['id'], $last_date, 'admin');

            // Enrich chat response with booking/provider info so apps can render context instantly
            $chatExtras = build_chat_message_details(
                (int) $sender_id, // provider_id (sender is provider)
                $booking_id ? (int) $booking_id : null,
                2, // receiver_type (customer)
                (int) $sender_id
            );
            $new_data = array_merge($new_data ?? [], $chatExtras);

            $booking_status = fetch_details('orders', ['id' => $new_data['booking_id']], ['status']);
            $new_data['booking_status'] = isset($booking_status[0]) ? $booking_status[0]['status'] : "";
            $new_data['provider_id'] = $sender_id;
            $new_data['type'] = "chat";

            /**
             * Send FCM notification to the customer using NotificationService (NO QUEUE).
             *
             * Why:
             * - We want one unified notification pipeline (templates, language, settings checks).
             * - We intentionally do NOT use queue_notification_service() here, because chat UX
             *   should be real-time for both provider panel and customer apps.
             * - This mirrors the context-building approach used in:
             *   app/Controllers/partner/api/V1.php::send_chat_message()
             */
            try {
                $language = get_current_language_from_request();

                // Fallback preview when message is empty but attachments exist (matches legacy behavior).
                $messagePreview = (string) $message;
                if (trim($messagePreview) === '' && $is_file === true && !empty($attachment_image['name']) && is_array($attachment_image['name'])) {
                    $messagePreview = 'Received ' . count($attachment_image['name']) . ' files';
                }

                $senderName = $new_data['sender_details'][0]['username'] ?? 'Provider';
                $receiverName = '';
                if (isset($new_data['receiver_details']) && !empty($new_data['receiver_details'])) {
                    $receiverName = $new_data['receiver_details']['username'] ?? '';
                }

                // Context used by NotificationService templates and FCM payload enrichment.
                $notificationContext = [
                    'sender_name' => $senderName,
                    'sender_type' => 'provider',
                    'receiver_name' => $receiverName,
                    'receiver_type' => 'customer',
                    'message_content' => $messagePreview,
                ];

                // Legacy key used by some clients/templates.
                if (!empty($booking_id)) {
                    $notificationContext['booking_id'] = $booking_id;
                }

                // Include enriched chat metadata so customer apps can route immediately.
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
                    ]);
                }

                // Send immediately (no queue) to customer platforms.
                $notificationService = new NotificationService();
                $notificationService->send(
                    'new_message',
                    ['user_id' => (int) $receiver_id],
                    $notificationContext,
                    [
                        'channels' => ['fcm'],
                        'language' => $language,
                        'platforms' => ['android', 'ios', 'web'],
                    ]
                );
            } catch (\Throwable $notificationError) {
                // Never block chat message sending due to notification failures.
                log_message('error', '[NEW_MESSAGE] Direct FCM notification error trace (partner panel): ' . $notificationError->getTraceAsString());
            }

            // Check if this is the first message in this chat (chat started)
            $existingMessages = fetch_details(table: 'chats', where: [
                'e_id' => $e_id,
                'booking_id' => $booking_id
            ], limit: 1, sort: 'id', order: 'ASC');
            $isFirstMessage = !empty($existingMessages) && count($existingMessages) == 1;

            // Add event tracking data
            $eventData = [
                'clarity_event' => 'chat_message_sent',
                'message_id' => $data['id'],
                'receiver_id' => $receiver_id,
                'booking_id' => $booking_id ?? '',
                'message_type' => $is_file ? 'file' : 'text'
            ];

            // If this is the first message, also track chat_started
            if ($isFirstMessage) {
                $eventData['chat_started'] = true;
            }

            return response_helper(labels(SENT_MESSAGE_SUCCESSFULLY, 'Sent message successfully '), false, $data, 200, ['custom_data' => $new_data, 'clarity_event_data' => $eventData]);
        } catch (\Throwable $th) {
            throw $th;
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Chats.php - store_booking_chat()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    public function getAllMessage()
    {

        // if (defined('ALLOW_MODIFICATION') && ALLOW_MODIFICATION == 0) {
        //     return ErrorResponse(DEMO_MODE_ERROR, true, [], [], 200, csrf_token(), csrf_hash());
        // }
        try {
            if ($this->isLoggedIn) {
                if (isset($_POST['order_id'])) {
                    $is_already_exist_query = fetch_details('enquiries', ['customer_id' =>  $_POST['receiver_id'], 'userType' => '2', 'booking_id' => $_POST['order_id']]);
                } else {
                    $is_already_exist_query = fetch_details('enquiries', ['provider_id' =>  $this->userId, 'userType' => '1']);
                }

                $e_id = !empty($is_already_exist_query) ? $is_already_exist_query[0]['id'] : 0;
                $limit = (isset($_GET['limit']) && !empty($_GET['limit'])) ? $_GET['limit'] : 10;
                $offset = (isset($_GET['offset']) && !empty($_GET['offset'])) ? $_GET['offset'] : 0;
                $sort = (isset($_GET['sort']) && !empty($_GET['sort'])) ? $_GET['sort'] : 'id';
                $order = (isset($_GET['order']) && !empty($_GET['order'])) ? $_GET['order'] : 'ASC';
                $search = (isset($_GET['search']) && !empty($_GET['search'])) ? $_GET['search'] : '';
                $receiver_id = $_POST['receiver_id'];
                $where['booking_id'] = $_POST['order_id'] ?? null;
                $data = $this->chat->chat_list($limit, $offset, $sort, $order, $e_id = $e_id, ['e_id' => $e_id], $where, $search, false, $receiver_id, 'customer');
                return $data;
            }
        } catch (\Throwable $th) {
            throw $th;
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Chats.php - getAllMessage()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    public function provider_booking_chat_list()
    {
        try {
            if ($this->isLoggedIn) {
                if (strpos($_POST['order_id'], "enquire") !== false) {;
                    $enquiry_id = (explode('_', $_POST['order_id']));
                    $e_id = $enquiry_id[1];
                } else {
                    $e_id = add_enquiry_for_chat("customer", $_POST['receiver_id'], true, $_POST['order_id']);
                }
                $limit = (isset($_GET['limit']) && !empty($_GET['limit'])) ? $_GET['limit'] : 10;
                $offset = (isset($_GET['offset']) && !empty($_GET['offset'])) ? $_GET['offset'] : 0;
                $sort = (isset($_GET['sort']) && !empty($_GET['sort'])) ? $_GET['sort'] : 'id';
                $order = (isset($_GET['order']) && !empty($_GET['order'])) ? $_GET['order'] : 'ASC';
                $search = (isset($_GET['search']) && !empty($_GET['search'])) ? $_GET['search'] : '';
                $receiver_id = $_POST['receiver_id'];
                $sender_id =  $this->userId;
                $where['booking_id'] = $_POST['order_id'] ?? null;
                $data = $this->chat->chat_list($limit, $offset, $sort, $order, $e_id = $e_id, ['e_id' => $e_id], $where, $search, false, $receiver_id, 'customer');
                return $data;
            }
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Chats.php - provider_booking_chat_list()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    public function check_booking_status()
    {
        try {
            $order_id = $this->request->getPost('order_id');
            if (strpos($order_id, "enquire") !== false) {
                $order_status = "awaiting";
            } else {
                $order_status = fetch_details('orders', ['id' => $order_id], ['status']);
                if (!empty($order_status)) {
                    $order_status = $order_status[0]['status'];
                } else {
                    $order_status = "completed";
                }
            }
            return $this->response->setJSON(['status' => $order_status]);
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Chats.php - check_booking_status()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }
    public function get_customer()
    {
        try {
            if ($this->isLoggedIn) {
                $disk = fetch_current_file_manager();

                $db = \Config\Database::connect();
                $searchKeyword = $this->request->getPost('search');
                $builder = $db->table('users u');

                $builder->select('u.id, u.username, u.image as profile_image, o.id as order_id, o.status as order_status,u.phone,u.country_code')
                    ->join('orders o', "o.user_id = u.id")
                    ->where('o.partner_id', $this->userId)
                    ->groupBy('o.id')
                    ->orderBy('o.created_at', 'DESC');
                if (!empty($searchKeyword)) {
                    $builder->like('u.username', $searchKeyword);
                }
                $customers_with_chats = $builder->get()->getResultArray();
                foreach ($customers_with_chats as $key => $row) {
                    if ($disk == "local_server") {
                        $customers_with_chats[$key]['profile_image'] = isset($row['profile_image']) ? base_url('public/backend/assets/profiles/' . $row['profile_image']) : base_url('public/backend/assets/profiles/default.png');
                    } else if ($disk == "aws_s3") {
                        $customers_with_chats[$key]['profile_image'] = fetch_cloud_front_url('profile', $row['profile_image']) ?? base_url('public/backend/assets/profiles/default.png');
                    } else {

                        $customers_with_chats[$key]['profile_image'] = isset($row['profile_image']) ? base_url('public/backend/assets/profiles/' . $row['profile_image']) : base_url('public/backend/assets/profiles/default.png');
                    }
                }
                $builder1 = $db->table('users u');
                $builder1->select('u.id,u.username,c.id as order_id,c.e_id as en_id,u.image as profile_image,u.phone,u.country_code')
                    ->join('chats c', "(c.sender_id = u.id AND c.sender_type = 2) OR (c.receiver_id = u.id AND c.receiver_type = 2)")
                    ->where('c.booking_id', NULL)
                    ->groupStart()
                    ->where('c.receiver_type', '1')
                    ->orWhere('c.sender_type', '1')
                    ->groupEnd()
                    ->groupStart()
                    ->where('c.sender_id', $this->userId)
                    ->orWhere('c.receiver_id', $this->userId)
                    ->groupEnd()
                    ->groupBy('u.id')
                    ->orderBy('id', 'DESC');
                if (!empty($searchKeyword)) {
                    $builder1->like('u.username', $searchKeyword);
                }
                $customer_pre_booking_queries = $builder1->get()->getResultArray();
                foreach ($customer_pre_booking_queries as $key => $row) {
                    if ($disk == "local_server") {
                        $customer_pre_booking_queries[$key]['profile_image'] = isset($row['profile_image']) ? base_url($row['profile_image']) : base_url('public/backend/assets/profiles/default.png');
                    } else if ($disk == "aws_s3") {
                        $customer_pre_booking_queries[$key]['profile_image'] = fetch_cloud_front_url('profile', $row['profile_image']) ?? base_url('public/backend/assets/profiles/default.png');
                    } else {

                        $customer_pre_booking_queries[$key]['profile_image'] = isset($row['profile_image']) ? base_url($row['profile_image']) : base_url('public/backend/assets/profiles/default.png');
                    }
                    $customer_pre_booking_queries[$key]['order_status'] = "awaiting";
                    $customer_pre_booking_queries[$key]['order_id'] = "enquire_" . $row['en_id'] . '_' . $row['order_id'];
                }
                $merged_array = array_merge($customers_with_chats, $customer_pre_booking_queries);
                return json_encode($merged_array);
            } else {
                return redirect('partner/login');
            }
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Chats.php - get_customer()');
            return ErrorResponse(labels(SOMETHING_WENT_WRONG, "Something Went Wrong"), true, [], [], 200, csrf_token(), csrf_hash());
        }
    }

    public function unblock_user()
    {
        try {
            if (!$this->isLoggedIn && !$this->userIsPartner) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels(PLEASE_LOGIN_FIRST, 'Please login first'),
                    'data' => []
                ]);
            }

            $validation = \Config\Services::validation();
            $validation->setRules([
                'user_id' => 'required|numeric',
            ]);

            if (!$validation->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => $validation->getErrors(),
                    'data' => []
                ]);
            }

            $partner_id = $this->userId;
            $user_id = $this->request->getPost('user_id');

            // Update chat block status
            $db = \Config\Database::connect();
            $builder = $db->table('chats');

            $db->table('user_reports')->where([
                'reporter_id' => $partner_id,
                'reported_user_id' => $user_id
            ])->delete();

            // Add event tracking data
            $eventData = [
                'clarity_event' => 'user_unblocked',
                'user_id' => $user_id
            ];

            return $this->response->setJSON([
                'error' => false,
                'message' => labels(USER_UNBLOCKED_SUCCESSFULLY, 'User Unblocked Successfully'),
                'data' => $eventData
            ]);
        } catch (\Throwable $th) {
            throw $th;
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Withdrawal_requests.php - unblockUser()');
            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
            ]);
        }
    }

    public function check_block_status()
    {
        try {
            if (!$this->isLoggedIn && !$this->userIsPartner) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels(PLEASE_LOGIN_FIRST, 'Please login first'),
                    'data' => []
                ]);
            }

            $validation = \Config\Services::validation();
            $validation->setRules([
                'user_id' => 'required|numeric'
            ]);

            if (!$validation->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => $validation->getErrors(),
                    'data' => []
                ]);
            }

            $partner_id = $this->userId;
            $user_id = $this->request->getPost('user_id');

            // Check block status in user_reports table
            $db = \Config\Database::connect();
            $builder = $db->table('user_reports');
            $blocked_in_reports = $builder->where([
                'reporter_id' => $partner_id,
                'reported_user_id' => $user_id,
            ])->countAllResults();

            $is_blocked = isset($blocked_in_reports) && $blocked_in_reports > 0 ? 1 : 0;
            return $this->response->setJSON([
                'error' => false,
                'message' => labels(BLOCK_STATUS_RETRIEVED_SUCCESSFULLY, 'Block status retrieved successfully'),
                'data' => $is_blocked,
            ]);
        } catch (\Throwable $th) {
            throw $th;
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/partner/Chats.php - checkBlockStatus()');
            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
                'data' => []
            ]);
        }
    }

    public function delete_chat()
    {
        try {
            if (!$this->isLoggedIn) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => labels(PLEASE_LOGIN_FIRST, 'Please login first'),
                    'data' => []
                ]);
            }

            $validation = \Config\Services::validation();
            $validation->setRules([
                'sender_id' => 'required|numeric',
                'receiver_id' => 'required|numeric',
            ]);

            if (!$validation->withRequest($this->request)->run()) {
                return $this->response->setJSON([
                    'error' => true,
                    'message' => $validation->getErrors(),
                    'data' => []
                ]);
            }

            $sender_id = $this->request->getPost('sender_id');
            $receiver_id = $this->request->getPost('receiver_id');
            $order_id = $this->request->getPost('order_id');

            if (!empty($order_id)) {
                if (strpos($order_id, 'enquire_') === 0) {
                    $parts = explode('_', $order_id);
                    $enquiry_id = $parts[1] ?? null;

                    if ($enquiry_id) {
                        $delete_chat = delete_details([
                            'sender_id' => $sender_id,
                            'receiver_id' => $receiver_id,
                            'e_id' => $enquiry_id
                        ], 'chats');
                        $delete_vice_versa_chat = delete_details([
                            'sender_id' => $receiver_id,
                            'receiver_id' => $sender_id,
                            'e_id' => $enquiry_id
                        ], 'chats');
                    }
                } else {
                    $delete_chat = delete_details([
                        'sender_id' => $sender_id,
                        'receiver_id' => $receiver_id,
                        'booking_id' => $order_id
                    ], 'chats');
                    $delete_vice_versa_chat = delete_details([
                        'sender_id' => $receiver_id,
                        'receiver_id' => $sender_id,
                        'booking_id' => $order_id
                    ], 'chats');
                }
            }

            return $this->response->setJSON([
                'error' => false,
                'message' => labels(CHAT_DELETED_SUCCESSFULLY, 'Chat deleted successfully'),
                'data' => []
            ]);
        } catch (\Throwable $th) {
            log_the_responce($th, date("Y-m-d H:i:s") . '--> app/Controllers/api/V1.php - deleteChat()');
            return $this->response->setJSON([
                'error' => true,
                'message' => labels(SOMETHING_WENT_WRONG, 'Something went wrong'),
                'data' => []
            ]);
        }
    }
}
