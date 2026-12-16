<?php

namespace App\Services;

use App\Models\Settings;
use Google\Client;
use RuntimeException;

/**
 * NotificationService
 * 
 * Unified notification service that handles FCM, SMS, and Email notifications.
 * Provides a simple, DRY interface for sending notifications across all channels.
 * 
 * Features:
 * - Template-based notifications for Email and SMS
 * - Direct messaging for FCM (templates deferred)
 * - Automatic language fallback
 * - Notification preference checking
 * - User unsubscribe support
 * 
 * Usage:
 * $service = new NotificationService();
 * $result = $service->send(
 *     eventType: 'booking_confirmed',
 *     recipients: ['user_id' => 123],
 *     context: ['booking_id' => 456, 'provider_id' => 789],
 *     options: ['channels' => ['fcm', 'email', 'sms']]
 * );
 */
class NotificationService
{
    /**
     * @var NotificationTemplateService Template service instance
     */
    private NotificationTemplateService $templateService;
    private $logger;

    /**
     * Constructor
     * 
     * Initializes the notification service with template service
     */
    public function __construct()
    {
        $this->templateService = new NotificationTemplateService();
        $this->logger = service('logger');
    }

    /**
     * Write log using logger service with fallback to direct file writing
     * 
     * This wrapper ensures logs are written even if logger service fails.
     * It tries the logger service first, then falls back to direct file writing.
     * This is especially important in CLI context where logger service might not be fully initialized.
     * 
     * @param string $level Log level (info, error, warning, etc.)
     * @param string $message Log message
     */
    private function writeLog(string $level, string $message): void
    {
        // Try logger service first
        try {
            // Check if logger is already set
            if (isset($this->logger) && $this->logger !== null) {
                $this->logger->log($level, $message);
                return; // Success, exit early
            }

            // Try to get logger service
            try {
                $this->logger = service('logger');
                if ($this->logger !== null) {
                    $this->logger->log($level, $message);
                    return; // Success, exit early
                }
            } catch (\Throwable $serviceException) {
                // Service might not be available in CLI, fall through to file writing
            }
        } catch (\Throwable $e) {
            // If logger service fails, fall back to direct file writing
            // This ensures logs are always written, especially in CLI context
        }

        // Always use file writing as fallback to ensure logs are written
        // This is critical for CLI queue workers where logger service might not work
        $this->writeLogToFile($level, $message);
    }

    /**
     * Write log directly to file (fallback method)
     * 
     * This is used when logger service is not available or fails.
     * Ensures logs are written to writable/logs directory even in CLI context.
     * 
     * @param string $level Log level (info, error, warning, etc.)
     * @param string $message Log message
     */
    private function writeLogToFile(string $level, string $message): void
    {
        // Determine log path - try multiple methods to ensure we get the correct path
        $logPath = null;

        // First try WRITEPATH constant (should be defined in CodeIgniter)
        if (defined('WRITEPATH') && !empty(WRITEPATH)) {
            $logPath = rtrim(WRITEPATH, '/') . '/logs/';
        }
        // Fallback: try to get from Paths config
        elseif (defined('ROOTPATH')) {
            // Try standard writable directory (without dot)
            $logPath = rtrim(ROOTPATH, '/') . '/writable/logs/';
        }
        // Last resort: use current working directory
        else {
            $logPath = getcwd() . '/writable/logs/';
        }

        // Ensure directory exists with proper permissions
        if (!is_dir($logPath)) {
            @mkdir($logPath, 0755, true);
        }

        // Build log file name with date
        $logFile = $logPath . 'log-' . date('Y-m-d') . '.log';
        $timestamp = date('Y-m-d H:i:s');
        $logEntry = strtoupper($level) . " - {$timestamp} --> {$message}\n";

        // Write to file with error suppression (we don't want to break execution if logging fails)
        // But ensure we try to write even if directory creation failed
        $result = @file_put_contents($logFile, $logEntry, FILE_APPEND | LOCK_EX);

        // If writing failed, try one more time with directory creation
        if ($result === false && !is_dir($logPath)) {
            @mkdir($logPath, 0755, true);
            @file_put_contents($logFile, $logEntry, FILE_APPEND | LOCK_EX);
        }
    }

    /**
     * Send notification via specified channels
     * 
     * Main entry point for sending notifications. Automatically routes to
     * appropriate channels based on settings and preferences.
     * 
     * Supports multiple sending modes:
     * - Single user: recipients['user_id'] = 123
     * - Multiple users: options['user_ids'] = [123, 456, 789]
     * - By platforms: options['platforms'] = ['android', 'ios']
     * - By user groups: options['user_groups'] = [2, 3]
     * - All users: options['send_to_all'] = true
     * 
     * @param string $eventType Event type (e.g., 'booking_confirmed', 'booking_cancelled', 'booking_completed', etc.)
     * @param array $recipients Recipient information ['user_id' => int, 'email' => string, 'phone' => string, 'fcm_tokens' => array]
     * @param array $context Context data for template variable replacement
     * @param array $options Options array:
     *   - 'channels' => ['fcm', 'email', 'sms']
     *   - 'language' => 'en'
     *   - 'user_ids' => [123, 456] (for multiple users)
     *   - 'platforms' => ['android', 'ios', 'admin_panel', 'provider_panel', 'web']
     *   - 'user_groups' => [2, 3] (group IDs)
     *   - 'send_to_all' => true (send to all active users)
     * @return array Result array with success status and details
     */
    public function send(string $eventType, array $recipients, array $context = [], array $options = []): array
    {
        // $this->writeLog('info', '[NOTIFICATION_SERVICE] ===== SEND METHOD CALLED =====');
        // $this->writeLog('info', '[NOTIFICATION_SERVICE] Sending notification: ' . $eventType);
        // $this->writeLog('info', '[NOTIFICATION_SERVICE] Recipients: ' . json_encode($recipients));
        // $this->writeLog('info', '[NOTIFICATION_SERVICE] Context: ' . json_encode($context));
        // $this->writeLog('info', '[NOTIFICATION_SERVICE] Options: ' . json_encode($options));
        $results = [];
        $channels = $options['channels'] ?? ['fcm', 'email', 'sms'];
        $language = $options['language'] ?? null;

        // Determine recipients based on options
        $userIds = $options['user_ids'] ?? [];
        $platforms = $options['platforms'] ?? null;
        $userGroups = $options['user_groups'] ?? null;
        $sendToAll = $options['send_to_all'] ?? false;

        // Backward compatibility: if user_id in recipients, add to user_ids array
        if (isset($recipients['user_id']) && !empty($recipients['user_id'])) {
            if (empty($userIds)) {
                $userIds = [$recipients['user_id']];
            } elseif (!in_array($recipients['user_id'], $userIds)) {
                $userIds[] = $recipients['user_id'];
            }
        }

        // Ensure downstream functions can always see the final resolved user IDs.
        // Why this matters:
        // - We store "system_generated" notifications in DB so they show in the app/panel list.
        // - DB storage should NOT depend on whether the user currently has valid FCM tokens.
        // - Without this, a provider might miss DB notifications when tokens are missing/expired.
        if (!empty($userIds)) {
            $options['user_ids'] = $userIds;
        }

        // For FCM channel, handle multiple users/platforms/groups
        if (in_array('fcm', $channels)) {
            // $this->writeLog('info', '[NOTIFICATION_SERVICE] Preparing FCM recipients for event: ' . $eventType);
            $fcmRecipients = $this->prepareFcmRecipients($userIds, $platforms, $userGroups, $sendToAll, $recipients);
            // $this->writeLog('info', '[NOTIFICATION_SERVICE] FCM recipients prepared: ' . json_encode($fcmRecipients));

            // Check for language-grouped tokens (new method)
            if (!empty($fcmRecipients['fcm_tokens_by_language'])) {
                $recipients['fcm_tokens_by_language'] = $fcmRecipients['fcm_tokens_by_language'];
                $totalTokens = 0;
                foreach ($fcmRecipients['fcm_tokens_by_language'] as $lang => $tokens) {
                    $totalTokens += count($tokens);
                }
                // $this->writeLog('info', '[NOTIFICATION_SERVICE] FCM tokens by language count: ' . $totalTokens . ' tokens in ' . count($fcmRecipients['fcm_tokens_by_language']) . ' languages');
            }
            // Backward compatibility: check for flat array
            elseif (!empty($fcmRecipients['fcm_tokens'])) {
                $recipients['fcm_tokens'] = $fcmRecipients['fcm_tokens'];
                // $this->writeLog('info', '[NOTIFICATION_SERVICE] FCM tokens count (flat): ' . count($fcmRecipients['fcm_tokens']));
            } else {
                $this->writeLog('warning', '[NOTIFICATION_SERVICE] No FCM tokens found for event: ' . $eventType);
            }
        }

        // Send via each requested channel
        foreach ($channels as $channel) {
            // $this->writeLog('info', '[NOTIFICATION_SERVICE] Processing channel: ' . $channel . ' for event: ' . $eventType);

            // For non-FCM channels, handle multiple users by looping
            // Check if we need to send to multiple recipients (userIds, userGroups, or sendToAll)
            if ($channel !== 'fcm' && (!empty($userIds) || !empty($userGroups) || $sendToAll)) {
                // $this->writeLog('info', '[NOTIFICATION_SERVICE] Sending to multiple recipients for channel: ' . $channel);

                // Check if we should bypass preference checks for admin custom notifications
                // This needs to be checked here before calling sendToMultipleRecipients
                // Always bypass for admin_custom_notification event type
                $isAdminCustomEvent = (trim($eventType) === 'admin_custom_notification');
                $isAdminNotification = $context['admin_notification'] ?? false;
                $isAdminEmail = $context['admin_email'] ?? false;
                $shouldBypassForMultiple = $isAdminCustomEvent
                    || $isAdminNotification === true
                    || $isAdminNotification === 'true'
                    || $isAdminNotification === 1
                    || $isAdminEmail === true
                    || $isAdminEmail === 'true'
                    || $isAdminEmail === 1
                    || $eventType === 'send_otp';

                // Pass bypass flag in options so sendToMultipleRecipients can use it
                if ($shouldBypassForMultiple) {
                    $options['bypass_preference_check'] = true;
                    // $this->writeLog('info', '[NOTIFICATION_SERVICE] Setting bypass_preference_check flag for admin custom notification (email/SMS with multiple recipients)');
                }

                // Handle multiple recipients for email/SMS
                $channelResults = $this->sendToMultipleRecipients($channel, $eventType, $userIds, $platforms, $userGroups, $sendToAll, $recipients, $context, $options);
                // $this->writeLog('info', '[NOTIFICATION_SERVICE] Multiple recipients result for ' . $channel . ': ' . json_encode($channelResults));
                $results[$channel] = $channelResults;
                continue;
            }

            // For FCM with user groups, skip preference check per user (check is done at system level)
            // For other channels or single user FCM, check preference
            $userId = !empty($userIds) ? $userIds[0] : ($recipients['user_id'] ?? null);

            // Check if we should bypass preference checks
            // Always bypass for admin_custom_notification event type
            $shouldBypass = ($eventType === 'admin_custom_notification' || $eventType === 'send_otp');

            // if ($shouldBypass) {
            //     $this->writeLog('info', '[NOTIFICATION_SERVICE] Bypassing preference check for admin_custom_notification event');
            // }

            if (!$shouldBypass) {
                // For FCM with user groups/platforms, we check preference once at system level
                // For email/SMS with user groups, preference is checked per user in sendToMultipleRecipients
                if ($channel === 'fcm' && (!empty($userGroups) || !empty($platforms) || $sendToAll)) {
                    // For FCM with groups/platforms, check system-level preference only
                    // $this->writeLog('info', '[NOTIFICATION_SERVICE] FCM with user groups/platforms - checking system-level preference');
                    $preferenceCheck = $this->checkNotificationPreference($eventType, $channel, null);
                    // $this->writeLog('info', '[NOTIFICATION_SERVICE] System preference check result for FCM: ' . ($preferenceCheck ? 'enabled' : 'disabled'));
                    if (!$preferenceCheck) {
                        // $this->writeLog('warning', '[NOTIFICATION_SERVICE] FCM channel is disabled for event ' . $eventType . ' at system level');
                        $results[$channel] = [
                            'success' => false,
                            'message' => "FCM channel is disabled for event {$eventType} at system level"
                        ];
                        continue;
                    }
                } else {
                    // Single recipient or standard FCM - check preference normally
                    // $this->writeLog('info', '[NOTIFICATION_SERVICE] Checking notification preference for channel: ' . $channel . ', event: ' . $eventType . ', userId: ' . ($userId ?? 'null'));

                    // Check if channel is enabled for this event
                    $preferenceCheck = $this->checkNotificationPreference($eventType, $channel, $userId);
                    // $this->writeLog('info', '[NOTIFICATION_SERVICE] Preference check result for ' . $channel . ': ' . ($preferenceCheck ? 'enabled' : 'disabled'));
                    if (!$preferenceCheck) {
                        // $this->writeLog('warning', '[NOTIFICATION_SERVICE] Channel ' . $channel . ' is disabled for event ' . $eventType);
                        $results[$channel] = [
                            'success' => false,
                            'message' => "Channel {$channel} is disabled for event {$eventType} or user preferences"
                        ];
                        continue;
                    }
                }
            }
            // else {
            //     $this->writeLog('info', '[NOTIFICATION_SERVICE] Bypassing preference check for admin notification or explicit bypass request (shouldBypass: true)');
            // }

            // Send notification via appropriate channel
            // $this->writeLog('info', '[NOTIFICATION_SERVICE] About to send via channel: ' . $channel);
            switch ($channel) {
                case 'fcm':
                    // $this->writeLog('info', '[NOTIFICATION_SERVICE] Calling sendFcmNotification');
                    $result = $this->sendFcmNotification($eventType, $recipients, $context, $options);
                    // $this->writeLog('info', '[NOTIFICATION_SERVICE] sendFcmNotification returned: ' . json_encode($result));
                    break;
                case 'sms':
                    $result = $this->sendSmsNotification($eventType, $recipients, $context, $language, $options);
                    break;
                case 'email':
                    $result = $this->sendEmailNotification($eventType, $recipients, $context, $language, $options);
                    break;
                default:
                    $result = [
                        'success' => false,
                        'message' => "Unknown channel: {$channel}"
                    ];
            }

            $results[$channel] = $result;
        }

        return [
            'success' => true,
            'results' => $results
        ];
    }

    /**
     * Send notification to multiple users
     * 
     * Convenience method to send notifications to specific users.
     * 
     * @param array $userIds Array of user IDs
     * @param string $eventType Event type
     * @param array $context Context data
     * @param array $options Additional options
     * @return array Result array
     */
    public function sendToUsers(array $userIds, string $eventType, array $context = [], array $options = []): array
    {
        $options['user_ids'] = $userIds;
        return $this->send($eventType, [], $context, $options);
    }

    /**
     * Send notification to all users on specific platforms
     * 
     * Convenience method to send notifications to all users on specified platforms.
     * 
     * @param array $platforms Array of platform types (android, ios, admin_panel, provider_panel, web)
     * @param string $eventType Event type
     * @param array $context Context data
     * @param array $options Additional options (can include user_groups for filtering)
     * @return array Result array
     */
    public function sendToPlatforms(array $platforms, string $eventType, array $context = [], array $options = []): array
    {
        $options['platforms'] = $platforms;
        return $this->send($eventType, [], $context, $options);
    }

    /**
     * Send notification to all active users
     * 
     * Convenience method to send notifications to all active users.
     * Can be filtered by platforms and user groups.
     * 
     * @param string $eventType Event type
     * @param array $context Context data
     * @param array $options Additional options (can include platforms, user_groups for filtering)
     * @return array Result array
     */
    public function sendToAllUsers(string $eventType, array $context = [], array $options = []): array
    {
        $options['send_to_all'] = true;
        return $this->send($eventType, [], $context, $options);
    }

    /**
     * Prepare FCM recipients based on options
     * 
     * Determines which FCM tokens to use based on user_ids, platforms, user_groups, or send_to_all.
     * Returns tokens grouped by language_code for batch sending.
     * 
     * @param array $userIds Array of user IDs
     * @param array|null $platforms Array of platforms
     * @param array|null $userGroups Array of user group IDs
     * @param bool $sendToAll Whether to send to all users
     * @param array $recipients Original recipients array
     * @return array Recipients array with fcm_tokens_by_language populated
     */
    private function prepareFcmRecipients(array $userIds, ?array $platforms, ?array $userGroups, bool $sendToAll, array $recipients): array
    {
        // $this->writeLog('info', '[PREPARE_FCM_RECIPIENTS] Starting with userIds: ' . json_encode($userIds) . ', platforms: ' . json_encode($platforms) . ', userGroups: ' . json_encode($userGroups) . ', sendToAll: ' . ($sendToAll ? 'true' : 'false'));
        $fcmTokensByLanguage = [];

        // If fcm_tokens already provided (backward compatibility), group them by language
        if (!empty($recipients['fcm_tokens'])) {
            // $this->writeLog('info', '[PREPARE_FCM_RECIPIENTS] FCM tokens already provided, grouping by language: ' . count($recipients['fcm_tokens']));
            $fcmTokensByLanguage = $this->groupTokensByLanguage($recipients['fcm_tokens']);
            $recipients['fcm_tokens_by_language'] = $fcmTokensByLanguage;
            return $recipients;
        }

        // If fcm_tokens_by_language already provided, use them
        if (!empty($recipients['fcm_tokens_by_language'])) {
            // $this->writeLog('info', '[PREPARE_FCM_RECIPIENTS] FCM tokens by language already provided');
            return $recipients;
        }

        // Priority order: userIds > userGroups > sendToAll > platforms
        // This ensures that when specific users are requested, we only send to those users

        // Send to specific users (highest priority - when user IDs are specified, only send to those users)
        if (!empty($userIds)) {
            // $this->writeLog('info', '[PREPARE_FCM_RECIPIENTS] Send to specific user IDs: ' . json_encode($userIds));
            // If platforms are also specified, filter tokens by those platforms
            // Otherwise, get all tokens for the specified users
            $fcmTokensByLanguage = $this->getFcmTokensByUserIdsGroupedByLanguage($userIds, $platforms);
            // $this->writeLog('info', '[PREPARE_FCM_RECIPIENTS] Retrieved tokens for specific user IDs with platforms filter: ' . json_encode($platforms));
        }
        // Send to all users (optionally filtered by platforms/groups)
        elseif ($sendToAll) {
            // $this->writeLog('info', '[PREPARE_FCM_RECIPIENTS] Send to all users');
            if (!empty($platforms)) {
                $fcmTokensByLanguage = $this->getFcmTokensByPlatformsGroupedByLanguage($platforms, $userGroups);
            } elseif (!empty($userGroups)) {
                $fcmTokensByLanguage = $this->getFcmTokensByUserGroupsGroupedByLanguage($userGroups);
            } else {
                // Get all active tokens
                $fcmTokensByLanguage = $this->getFcmTokensByPlatformsGroupedByLanguage(['android', 'ios', 'admin_panel', 'provider_panel', 'web']);
            }
        }
        // Send to user groups
        elseif (!empty($userGroups)) {
            // $this->writeLog('info', '[PREPARE_FCM_RECIPIENTS] Send to user groups: ' . json_encode($userGroups));
            // Just user groups (optionally filtered by platforms)
            // $this->writeLog('info', '[PREPARE_FCM_RECIPIENTS] Getting FCM tokens for user groups only');
            $fcmTokensByLanguage = $this->getFcmTokensByUserGroupsGroupedByLanguage($userGroups, $platforms);
        }
        // Send to specific platforms (lowest priority - only when no user IDs, groups, or sendToAll)
        elseif (!empty($platforms)) {
            // $this->writeLog('info', '[PREPARE_FCM_RECIPIENTS] Send to specific platforms only: ' . json_encode($platforms));
            // Just platforms - get all users on these platforms
            $fcmTokensByLanguage = $this->getFcmTokensByPlatformsGroupedByLanguage($platforms);
        }

        $totalTokens = 0;
        foreach ($fcmTokensByLanguage as $lang => $tokens) {
            $totalTokens += count($tokens);
        }
        // $this->writeLog('info', '[PREPARE_FCM_RECIPIENTS] Found ' . $totalTokens . ' FCM tokens grouped by ' . count($fcmTokensByLanguage) . ' languages');

        // Warn if no tokens found for specific users
        if (!empty($userIds) && $totalTokens === 0) {
            // $this->writeLog('warning', '[PREPARE_FCM_RECIPIENTS] No FCM tokens found for user IDs: ' . json_encode($userIds) . ' with platforms: ' . json_encode($platforms) . '. User may not have registered FCM tokens or tokens may be inactive.');
        }

        $recipients['fcm_tokens_by_language'] = $fcmTokensByLanguage;
        return $recipients;
    }

    /**
     * Send to multiple recipients for non-FCM channels
     * 
     * Handles sending email/SMS to multiple users by looping through them.
     * 
     * @param string $channel Channel name (email, sms)
     * @param string $eventType Event type
     * @param array $userIds Array of user IDs
     * @param array|null $platforms Platforms filter (not used for email/SMS)
     * @param array|null $userGroups User groups filter
     * @param bool $sendToAll Whether to send to all
     * @param array $recipients Original recipients
     * @param array $context Context data
     * @param array $options Options
     * @return array Result array
     */
    private function sendToMultipleRecipients(string $channel, string $eventType, array $userIds, ?array $platforms, ?array $userGroups, bool $sendToAll, array $recipients, array $context, array $options): array
    {
        // log_message('info', '[SEND_TO_MULTIPLE] Channel: ' . $channel . ', Event: ' . $eventType . ', UserGroups: ' . json_encode($userGroups) . ', SendToAll: ' . ($sendToAll ? 'true' : 'false'));

        // Get user IDs if send_to_all or user_groups specified
        if ($sendToAll || !empty($userGroups)) {
            $db = \Config\Database::connect();
            $builder = $db->table('users u');

            if (!empty($userGroups)) {
                // log_message('info', '[SEND_TO_MULTIPLE] Filtering by user groups: ' . json_encode($userGroups));
                $builder->join('users_groups ug', 'ug.user_id = u.id')
                    ->whereIn('ug.group_id', $userGroups)
                    ->groupBy('u.id');
            }

            $users = $builder->select('u.id')->get()->getResultArray();
            $db->close();
            $userIds = array_column($users, 'id');
            // log_message('info', '[SEND_TO_MULTIPLE] Found ' . count($userIds) . ' users: ' . json_encode($userIds));
        }

        if (empty($userIds)) {
            // log_message('warning', '[SEND_TO_MULTIPLE] No users found to send notification to');
            return [
                'success' => false,
                'message' => 'No users found to send notification to'
            ];
        }

        $results = [];
        $successCount = 0;
        $failureCount = 0;

        // Check if we should bypass preference checks (for admin notifications, etc.)
        // Always bypass for admin_custom_notification event type (admin custom emails/notifications)
        // This is critical - admin custom emails should always bypass preference checks
        // Use trim and strict comparison to ensure we catch the event type correctly
        $isAdminCustomEvent = (trim($eventType) === 'admin_custom_notification');

        // Also check context flags and explicit bypass option
        $bypassPreferenceCheck = $options['bypass_preference_check'] ?? false;
        $isAdminNotification = $context['admin_notification'] ?? false;
        $isAdminEmail = $context['admin_email'] ?? false;

        // Check for both boolean true and string "true" (in case of JSON serialization issues)
        // Bypass if: admin custom event (highest priority), explicit bypass flag, admin notification context, or admin email context
        // For email channel, always bypass if it's admin_custom_notification event
        $shouldBypass = $isAdminCustomEvent
            || $bypassPreferenceCheck
            || $isAdminNotification === true
            || $isAdminNotification === 'true'
            || $isAdminNotification === 1
            || $isAdminEmail === true
            || $isAdminEmail === 'true'
            || $isAdminEmail === 1
            || $eventType === 'send_otp';

        // Log bypass decision for debugging (only for email channel to avoid FCM logs)
        // if ($channel === 'email') {
        //     log_message('info', '[SEND_TO_MULTIPLE] Email bypass check - eventType: ' . $eventType . ', isAdminCustomEvent: ' . ($isAdminCustomEvent ? 'true' : 'false') . ', shouldBypass: ' . ($shouldBypass ? 'true' : 'false'));
        // }

        foreach ($userIds as $userId) {
            $userRecipients = array_merge($recipients, ['user_id' => $userId]);
            $language = $options['language'] ?? null;

            // Check preference unless bypassed for admin notifications
            if (!$shouldBypass) {
                if (!$this->checkNotificationPreference($eventType, $channel, $userId)) {
                    // log_message('info', '[SEND_TO_MULTIPLE] Preference check failed for user_id: ' . $userId . ', channel: ' . $channel);
                    $failureCount++;
                    continue;
                }
            } else {
                // Log why we're bypassing (for debugging)
                $bypassReason = [];
                if ($isAdminCustomEvent) $bypassReason[] = 'admin_custom_notification event';
                if ($isAdminNotification) $bypassReason[] = 'admin_notification context';
                if ($isAdminEmail) $bypassReason[] = 'admin_email context';
                if ($bypassPreferenceCheck) $bypassReason[] = 'explicit bypass flag';
                // log_message('info', '[SEND_TO_MULTIPLE] Bypassing preference check for user_id: ' . $userId . ' - Reason: ' . implode(', ', $bypassReason));
            }

            // Send notification
            switch ($channel) {
                case 'sms':
                    $result = $this->sendSmsNotification($eventType, $userRecipients, $context, $language, $options);
                    break;
                case 'email':
                    $result = $this->sendEmailNotification($eventType, $userRecipients, $context, $language, $options);
                    break;
                default:
                    $result = ['success' => false, 'message' => "Unknown channel: {$channel}"];
            }

            if ($result['success'] ?? false) {
                $successCount++;
            } else {
                $failureCount++;
            }
            $results[] = ['user_id' => $userId, 'result' => $result];
        }

        return [
            'success' => $failureCount === 0,
            'message' => "Sent to {$successCount} users, {$failureCount} failed",
            'total' => count($userIds),
            'success_count' => $successCount,
            'failure_count' => $failureCount,
            'results' => $results
        ];
    }

    private function sendFcmNotification(string $eventType, array $recipients, array $context, array $options): array
    {
        try {
            $userIdsForStorage = [];

            if (!empty($options['user_ids']) && is_array($options['user_ids'])) {
                $userIdsForStorage = array_values(
                    array_unique(
                        array_filter(array_map('intval', $options['user_ids']))
                    )
                );
            } elseif (!empty($recipients['user_id'])) {
                $userIdsForStorage = [(int) $recipients['user_id']];
            }

            // 1️⃣ Resolve FCM tokens grouped by language
            $fcmTokensByLanguage = $recipients['fcm_tokens_by_language'] ?? [];
            if (empty($fcmTokensByLanguage) && !empty($recipients['fcm_tokens'])) {
                $fcmTokensByLanguage = $this->groupTokensByLanguage($recipients['fcm_tokens']);
            }
            if (empty($fcmTokensByLanguage) && isset($recipients['user_id'])) {
                $platforms = $options['platforms'] ?? null;
                $fcmTokensByLanguage = $this->getUserFcmTokensGroupedByLanguage($recipients['user_id'], $platforms);
            }

            if (empty($fcmTokensByLanguage)) {
                // Important: still store a DB notification even when no FCM tokens exist.
                // This keeps provider/admin panels in sync (notifications list) even if push is unavailable.
                // We skip chat notifications and admin custom notifications by design (existing behavior).
                if ($eventType !== 'new_message' && $eventType !== 'admin_custom_notification' && $eventType !== 'maintenance_mode') {
                    $this->storeNotificationsInDatabase(
                        [],
                        $eventType,
                        $context,
                        ['user_ids' => $userIdsForStorage] + $options
                    );
                }

                return [
                    'success' => false,
                    'message' => 'No FCM tokens found for recipient'
                ];
            }

            $defaultLanguage = get_default_language();
            $resultsByLanguage = [];
            $allResults = [];

            $totalSuccess = 0;
            $totalFailure = 0;
            $totalInvalidTokens = 0;

            // Collector to ensure DB write happens once
            $tokensSuccessfullyDelivered = [];

            // 2️⃣ Loop: Send notifications per language group
            foreach ($fcmTokensByLanguage as $languageCode => $tokens) {

                if (empty($tokens)) {
                    continue;
                }

                $templateLanguage = $languageCode ?: $defaultLanguage;

                // Admin custom bypass
                if ($eventType === 'admin_custom_notification') {
                    $title = $options['title'] ?? $context['title'] ?? 'Notification';
                    $message = $options['message'] ?? $context['message'] ?? '';
                } else {
                    // Let template service cook 🔥
                    $template = $this->templateService->getFcmTemplate($eventType, $templateLanguage);

                    if (!$template && $templateLanguage !== $defaultLanguage) {
                        $template = $this->templateService->getFcmTemplate($eventType, $defaultLanguage);
                        $templateLanguage = $defaultLanguage;
                    }

                    if ($template) {
                        $variables = $this->templateService->extractVariablesFromContext($eventType, $context);

                        $title = $this->templateService->replaceVariables($template['title'], $variables);

                        // For body: include sender_name for new_message notifications so it can be used in template
                        // For other event types, exclude sender_name to prevent username from appearing in notification body
                        $bodyVariables = $variables;
                        if ($eventType !== 'new_message') {
                            unset($bodyVariables['sender_name']);
                        }
                        $message = $this->templateService->replaceVariables($template['body'], $bodyVariables);
                    } else {
                        $title = $options['title'] ?? $context['title'] ?? 'Notification';
                        $message = $options['message'] ?? $context['message'] ?? '';

                        // Remove sender_name from fallback message
                        if (!empty($context['sender_name'])) {
                            $escapedSender = preg_quote($context['sender_name'], '/');
                            $message = preg_replace('/\b' . $escapedSender . '\b\s*[:,\-]?\s*/i', '', $message);
                            $message = preg_replace('/\s+/', ' ', trim($message));
                        }
                    }
                }

                $type = $options['type'] ?? $eventType;
                $customData = $options['data'] ?? [];

                // Add helpful slugs / names for web deep-links (provider-details/category/service/etc).
                $customData = $this->enrichNotificationData($customData, $context);

                if (empty($customData['click_action'])) {
                    $customData['click_action'] = 'FLUTTER_NOTIFICATION_CLICK';
                }

                $result = $this->sendFcm($tokens, $title, $message, $type, $customData);

                // Collect delivered tokens - store once later
                if (!empty($result['success_count'])) {
                    $tokensSuccessfullyDelivered = array_merge($tokensSuccessfullyDelivered, $tokens);
                }

                // Aggregate results
                $resultsByLanguage[$templateLanguage] = $result;
                $allResults[] = $result;

                $totalSuccess += $result['success_count'] ?? 0;
                $totalFailure += $result['failure_count'] ?? 0;
                $totalInvalidTokens += $result['invalid_tokens_count'] ?? 0;
            }

            // 3️⃣ STORE NOTIFICATION **ONCE**
            if ($eventType !== 'new_message' && $eventType !== 'admin_custom_notification' && $eventType !== 'maintenance_mode') {
                $this->storeNotificationsInDatabase(
                    [],
                    $eventType,
                    $context,
                    ['user_ids' => $userIdsForStorage] + $options
                );
            }

            return [
                'success' => $totalFailure === 0,
                'message' => "FCM notifications sent: {$totalSuccess} successful, {$totalFailure} failed across " . count($resultsByLanguage) . " language(s)",
                'success_count' => $totalSuccess,
                'failure_count' => $totalFailure,
                'invalid_tokens_count' => $totalInvalidTokens,
                'results_by_language' => $resultsByLanguage,
                'total_languages' => count($resultsByLanguage),
                'data' => $allResults
            ];
        } catch (\Throwable $th) {
            $this->writeLog('error', '[FCM_NOTIFICATION] Exception: ' . $th->getMessage());
            return [
                'success' => false,
                'message' => 'Failed to send FCM notification: ' . $th->getMessage()
            ];
        }
    }

    /**
     * Send SMS notification
     * 
     * Sends SMS using template system with variable replacement.
     * For admin custom notifications, uses custom message from options.
     * 
     * @param string $eventType Event type
     * @param array $recipients Recipient information
     * @param array $context Context data
     * @param string|null $language Language code
     * @param array $options Additional options (for admin custom notifications)
     * @return array Result array
     */
    private function sendSmsNotification(string $eventType, array $recipients, array $context, ?string $language, array $options = []): array
    {
        try {
            // Get recipient phone number
            $phone = $recipients['phone'] ?? null;

            // $this->writeLog('info', '[SMS_NOTIFICATION] Initial Phone: ' . $phone);

            // If phone not provided but email is, try to get phone from email
            if (!$phone && isset($recipients['email'])) {
                $phone = $this->getPhoneFromEmail($recipients['email']);
            }

            // $this->writeLog('info', '[SMS_NOTIFICATION] Phone from email: ' . $phone);

            // If phone still not found and user_id is provided, try to get from user
            if (!$phone && isset($recipients['user_id'])) {
                $phone = $this->getPhoneFromUserId($recipients['user_id']);
            }

            // $this->writeLog('info', '[SMS_NOTIFICATION] Phone from user_id: ' . $phone);

            if (empty($phone)) {
                return [
                    'success' => false,
                    'message' => 'No phone number found for SMS recipient'
                ];
            }

            // Get user's language_code from users table if user_id is provided and language not explicitly set
            if (empty($language) && isset($recipients['user_id'])) {
                $user = $this->fetchDetails('users', ['id' => $recipients['user_id']], ['preferred_language']);
                if (!empty($user) && !empty($user[0]['preferred_language'])) {
                    $language = $user[0]['preferred_language'];
                    // log_message('info', '[SMS_NOTIFICATION] Using user language_code: ' . $language . ' for user_id: ' . $recipients['user_id']);
                }
            }

            // For admin custom notifications, always use custom message from options
            // Skip template lookup entirely to ensure admin's custom content is used
            if ($eventType === 'admin_custom_notification') {
                // log_message('info', '[SMS_NOTIFICATION] Admin custom notification detected - using custom message from options');
                // Use custom message directly from options
                $message = $options['message'] ?? $context['message'] ?? '';
            } else {
                // For regular notifications, get SMS template with user's language preference
                // log_message('info', '[SMS_NOTIFICATION] Getting SMS template for event: ' . $eventType . ', language: ' . ($language ?? 'default'));
                $templateData = $this->templateService->getSmsTemplate($eventType, $language);
                if (!$templateData) {
                    // log_message('error', '[SMS_NOTIFICATION] SMS template not found for event: ' . $eventType);
                    return [
                        'success' => false,
                        'message' => "SMS template not found for event: {$eventType}"
                    ];
                }
                // log_message('info', '[SMS_NOTIFICATION] SMS template found');

                // Extract and replace template variables
                $variables = $this->templateService->extractVariablesFromContext($eventType, $context);
                $message = $this->templateService->replaceVariables($templateData['template'], $variables);
            }

            // Clean message for SMS (remove HTML, normalize whitespace)
            $message = $this->cleanSmsMessage($message);

            // Send SMS
            return $this->sendSms($phone, $message);
        } catch (\Throwable $th) {
            $this->writeLog('error', '[SMS_NOTIFICATION] Exception trace: ' . $th->getTraceAsString());
            // log_message('error', 'SMS notification error: ' . $th->getMessage());
            return [
                'success' => false,
                'message' => 'Failed to send SMS notification: ' . $th->getMessage()
            ];
        }
    }

    /**
     * Send email notification
     * 
     * Sends email using template system with variable replacement.
     * Supports HTML emails with logo embedding.
     * For admin custom notifications, uses custom title/message from options.
     * 
     * @param string $eventType Event type
     * @param array $recipients Recipient information
     * @param array $context Context data
     * @param string|null $language Language code
     * @param array $options Additional options (for admin custom notifications)
     * @return array Result array
     */
    private function sendEmailNotification(string $eventType, array $recipients, array $context, ?string $language, array $options = []): array
    {
        try {
            // Get recipient email
            $email = $recipients['email'] ?? null;

            // If email not provided but user_id is, try to get email from user
            if (!$email && isset($recipients['user_id'])) {
                $email = $this->getEmailFromUserId($recipients['user_id']);
            }

            if (empty($email)) {
                return [
                    'success' => false,
                    'message' => 'No email address found for email recipient'
                ];
            }

            // Check if this is an admin custom notification
            // Admin custom notifications should bypass unsubscribe checks
            // This allows admins to send important emails regardless of user preferences
            $isAdminCustomNotification = ($eventType === 'admin_custom_notification');

            // Log when bypassing unsubscribe check for admin notifications
            if ($isAdminCustomNotification && isset($recipients['user_id'])) {
                // log_message('info', '[EMAIL_NOTIFICATION] Admin custom notification - bypassing unsubscribe check for user_id: ' . $recipients['user_id']);
            }

            // Check if user has unsubscribed from emails
            // Skip this check for admin custom notifications - admins should be able to send regardless
            if (!$isAdminCustomNotification && isset($recipients['user_id']) && !$this->isUnsubscribeEnabled($recipients['user_id'])) {
                return [
                    'success' => false,
                    'message' => 'User has unsubscribed from email notifications'
                ];
            }

            // Get user's language_code from users table if user_id is provided and language not explicitly set
            if (empty($language) && isset($recipients['user_id'])) {
                $user = $this->fetchDetails('users', ['id' => $recipients['user_id']], ['preferred_language']);
                if (!empty($user) && !empty($user[0]['preferred_language'])) {
                    $language = $user[0]['preferred_language'];
                    // log_message('info', '[EMAIL_NOTIFICATION] Using user language_code: ' . $language . ' for user_id: ' . $recipients['user_id']);
                }
            }

            // For admin custom notifications, always use custom title/message from options
            // Skip template lookup entirely to ensure admin's custom content is used
            // Store logo attachment info for later use
            $adminLogoAttachment = null;

            if ($isAdminCustomNotification) {
                // log_message('info', '[EMAIL_NOTIFICATION] Admin custom notification detected - using custom title/message from options');
                // Use custom title and message directly from options
                $subject = $options['title'] ?? $context['title'] ?? 'Notification';
                $template = $options['message'] ?? $context['message'] ?? '';

                // Get public site URL using templateService method to ensure correct domain
                // This handles various server configurations (proxies, load balancers, etc.)
                $siteUrl = $this->templateService->getPublicSiteUrl();

                // Get company settings for logo and other company information
                $company_settings = get_settings('general_settings', true);
                $company_logo_html = '';

                // Prepare company logo HTML if logo exists
                // This will be used to replace [[company_logo]] placeholder
                // Use fixed CID value: company_logo (constant string, not filename)
                // Also prepare logo attachment info for email attachment
                if (!empty($company_settings['logo'])) {
                    $logoFileName = $company_settings['logo'];
                    $logoPath = "public/uploads/site/" . $logoFileName;

                    // Always set the logo HTML with CID reference
                    // This ensures [[company_logo]] gets replaced even if file not found yet
                    $company_logo_html = '<img src="cid:company_logo" alt="Company Logo">';

                    // Check if file exists (try various path combinations)
                    // FCPATH is /var/www/html/edemand/public/, so the file should be at FCPATH/uploads/site/...
                    $actualLogoPath = null;
                    $pathsToTry = [
                        // Try with the full relative path from FCPATH (same as above, just different construction)
                        FCPATH . 'uploads/site/' . $logoFileName,
                        // Try relative paths (less likely to work but worth trying)
                        $logoPath,
                    ];

                    // Remove duplicates
                    $pathsToTry = array_unique($pathsToTry);

                    foreach ($pathsToTry as $path) {
                        if (file_exists($path)) {
                            $actualLogoPath = $path;
                            break;
                        }
                    }

                    // Store logo attachment info for later use in email sending
                    // CID must be constant: company_logo
                    if ($actualLogoPath) {
                        // Use the actual path that exists
                        $adminLogoAttachment = [
                            'path' => $actualLogoPath,
                            'cid' => 'company_logo'
                        ];
                    }
                }

                // Process template variables for admin custom emails
                // Get user information for variable replacement
                $user_id = $recipients['user_id'] ?? null;
                if ($user_id) {
                    $user = $this->fetchDetails('users', ['id' => $user_id], ['id', 'username', 'email']);
                    if (!empty($user)) {
                        $userData = $user[0];
                        // Process template variables with correct URLs and logo
                        // Use getPublicSiteUrl() instead of base_url() to avoid localhost issues
                        $replacements = [
                            '[[unsubscribe_link]]' => $siteUrl . '/unsubscribe_link/' . unsubscribe_link_user_encrypt($userData['id'], $userData['email']),
                            '[[user_id]]' => $userData['id'],
                            '[[user_name]]' => $userData['username'] ?? '',
                            '[[company_name]]' => getTranslatedSetting('general_settings', 'company_title'),
                            '[[site_url]]' => $siteUrl,
                            '[[company_contact_info]]' => getTranslatedSetting('contact_us', 'contact_us') ?? '',
                            '[[company_logo]]' => $company_logo_html,
                        ];
                        $template = str_replace(array_keys($replacements), array_values($replacements), $template);
                        $subject = str_replace(array_keys($replacements), array_values($replacements), $subject);
                    }
                } else {
                    // If no user_id, still process common variables
                    $replacements = [
                        '[[company_name]]' => getTranslatedSetting('general_settings', 'company_title'),
                        '[[site_url]]' => $siteUrl,
                        '[[company_contact_info]]' => getTranslatedSetting('contact_us', 'contact_us') ?? '',
                        '[[company_logo]]' => $company_logo_html,
                    ];
                    $template = str_replace(array_keys($replacements), array_values($replacements), $template);
                    $subject = str_replace(array_keys($replacements), array_values($replacements), $subject);
                }

                // For email, wrap message in basic HTML if it's plain text
                if (strip_tags($template) === $template) {
                    $template = '<html><body>' . nl2br(htmlspecialchars($template)) . '</body></html>';
                }
            } else {
                // For regular notifications, get email template with user's language preference
                // log_message('info', '[EMAIL_NOTIFICATION] Getting email template for event: ' . $eventType . ', language: ' . ($language ?? 'default'));
                $templateData = $this->templateService->getEmailTemplate($eventType, $language);
                if (!$templateData) {
                    // log_message('error', '[EMAIL_NOTIFICATION] Email template not found for event: ' . $eventType);
                    return [
                        'success' => false,
                        'message' => "Email template not found for event: {$eventType}"
                    ];
                }
                // log_message('info', '[EMAIL_NOTIFICATION] Email template found');

                // Extract and replace template variables
                $context['include_logo'] = true; // Include logo for email
                $variables = $this->templateService->extractVariablesFromContext($eventType, $context);
                $template = $this->templateService->replaceVariables($templateData['template'], $variables);
                $subject = $this->templateService->replaceVariables($templateData['subject'], $variables);
            }

            // Handle logo attachment if present
            // For both template-based emails and admin custom notifications
            $logoAttachment = null;
            $bcc = [];
            $cc = [];
            if ($eventType !== 'admin_custom_notification') {
                // For regular template-based emails, get logo from company settings
                // Use fixed CID: company_logo (constant string, not filename)
                $company_settings = get_settings('general_settings', true);
                if (!empty($company_settings['logo'])) {
                    $logoPath = "public/uploads/site/" . $company_settings['logo'];
                    if (file_exists($logoPath)) {
                        $logoAttachment = [
                            'path' => $logoPath,
                            'cid' => 'company_logo'
                        ];
                    }
                }
                // Get BCC and CC from template
                $templateData = $this->templateService->getEmailTemplate($eventType, $language);
                if ($templateData) {
                    $bcc = $this->parseEmailList($templateData['bcc'] ?? '');
                    $cc = $this->parseEmailList($templateData['cc'] ?? '');
                }
            } else {
                // For admin custom notifications, get BCC and CC from options if provided
                if (isset($options['bcc']) && is_array($options['bcc'])) {
                    $bcc = $options['bcc'];
                } elseif (isset($options['bcc']) && is_string($options['bcc'])) {
                    $bcc = $this->parseEmailList($options['bcc']);
                }
                if (isset($options['cc']) && is_array($options['cc'])) {
                    $cc = $options['cc'];
                } elseif (isset($options['cc']) && is_string($options['cc'])) {
                    $cc = $this->parseEmailList($options['cc']);
                }

                // Handle logo attachment for admin custom notifications
                // Use the logo attachment info we prepared earlier when processing the template
                // CID must be constant: company_logo
                // Always pass logo attachment info if it was set, even if file check fails here
                // (the extractAndProcessImages method will handle the file check)
                // Also check if template contains cid:company_logo - if so, we need to ensure logo is attached
                $templateNeedsLogo = (strpos($template, 'cid:company_logo') !== false);

                if (
                    isset($adminLogoAttachment) &&
                    $adminLogoAttachment !== null &&
                    isset($adminLogoAttachment['path'])
                ) {
                    $logoAttachment = $adminLogoAttachment;
                } elseif ($templateNeedsLogo) {
                    // Template needs logo but adminLogoAttachment wasn't set
                    // Try to get logo from settings and create attachment info
                    $company_settings = get_settings('general_settings', true);
                    if (!empty($company_settings['logo'])) {
                        $logoFileName = $company_settings['logo'];
                        // Try to find the actual path
                        // FCPATH is /var/www/html/edemand/public/, so the file should be at FCPATH/uploads/site/...
                        $pathsToTry = [
                            FCPATH . 'uploads/site/' . $logoFileName,
                            'public/uploads/site/' . $logoFileName,
                        ];

                        foreach ($pathsToTry as $path) {
                            if (file_exists($path)) {
                                $logoAttachment = [
                                    'path' => $path,
                                    'cid' => 'company_logo'
                                ];
                                break;
                            }
                        }
                    }
                }
            }

            // Extract and process all images from the template (TinyMCE images + company logo)
            // This will convert image URLs to file paths, attach them as inline attachments,
            // and replace image src attributes with cid: references
            $imageAttachments = $this->extractAndProcessImages($template, $logoAttachment);

            // Send email with all image attachments
            return $this->sendEmail($email, $subject, $template, $bcc, $cc, $imageAttachments);
        } catch (\Throwable $th) {
            $this->writeLog('error', '[EMAIL_NOTIFICATION] Exception trace: ' . $th->getTraceAsString());
            return [
                'success' => false,
                'message' => 'Failed to send email notification: ' . $th->getMessage()
            ];
        }
    }

    /**
     * Send FCM message to tokens
     * 
     * Core FCM sending logic with error detection and invalid token cleanup.
     * 
     * @param array $tokens Array of FCM tokens
     * @param string $title Notification title
     * @param string $message Notification message
     * @param string $type Notification type
     * @param array $customData Custom data fields
     * @return array Result array with success status and cleanup info
     */
    private function sendFcm(array $tokens, string $title, string $message, string $type = "default", array $customData = []): array
    {
        try {
            // Get Firebase project ID from settings
            $projectId = $this->getFirebaseProjectId();
            if (!$projectId) {
                return [
                    'success' => false,
                    'message' => 'FCM configurations are not configured'
                ];
            }

            $url = 'https://fcm.googleapis.com/v1/projects/' . $projectId . '/messages:send';

            // Get access token
            $accessTokenResult = $this->getFcmAccessToken();
            if ($accessTokenResult['error'] ?? false) {
                return $accessTokenResult;
            }
            $accessToken = $accessTokenResult['data'];

            // Get device info for platform-specific handling
            $deviceInfo = $this->getDeviceInfo($tokens);

            $results = [];
            $invalidTokens = [];
            $successCount = 0;
            $failureCount = 0;

            // Convert arrays to JSON strings in customData BEFORE merging
            // This prevents array_merge from potentially spreading array values
            $customData = $this->convertToStringRecursively($customData);

            $dataWithTitle = array_merge($customData, [
                "title" => $title,
                "body" => $message,
                "type" => $type,
            ]);

            // Send to each token
            foreach ($tokens as $token) {
                // $this->writeLog('info', 'Sending FCM notification to token: ' . $token);
                $platform = $this->getPlatformForToken($token, $deviceInfo);

                if (!$platform) {
                    $failureCount++;
                    continue; // Skip if device info not found
                }

                // Build message data
                // Note: dataWithTitle should already have arrays converted to JSON strings
                $messageData = [
                    "message" => [
                        "token" => $token,
                        "data" => $dataWithTitle,
                        "apns" => [
                            "headers" => [
                                "apns-priority" => "10" // High priority for immediate delivery
                            ],
                            "payload" => [
                                "aps" => [
                                    "alert" => [
                                        "title" => $title,
                                        "body" => $message,
                                    ],
                                    "sound" => "default"
                                ]
                            ]
                        ]
                    ]
                ];

                // Add notification section for non-Android platforms
                // $this->writeLog('info', 'Platform type: ' . $platform['platform_type']);
                if ($platform['platform_type'] != 'android') {
                    $messageData["message"]["notification"] = [
                        "title" => $title,
                        "body" => $message
                    ];
                }

                // $this->writeLog('info', 'FCM message data: ' . var_export($messageData, true));

                // Send via cURL
                $encodedData = json_encode($messageData);
                $headers = [
                    'Authorization: Bearer ' . $accessToken,
                    'Content-Type: application/json',
                ];

                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
                curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $encodedData);

                $result = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                unset($ch);

                // $this->writeLog('info', 'FCM result: ' . $result);

                if (!$result) {
                    $this->writeLog('error', 'FCM curl failed for token: ' . substr($token, 0, 20) . '... Error: ' . $curlError);
                    $failureCount++;
                    continue;
                }

                // Parse response to check for errors
                $responseData = json_decode($result, true);

                // Check if there's an error in the response
                if (isset($responseData['error'])) {
                    $errorCode = $responseData['error']['code'] ?? '';
                    $errorMessage = $responseData['error']['message'] ?? '';

                    // Check if token is invalid/expired
                    if ($this->isInvalidTokenError($errorCode, $errorMessage)) {
                        $invalidTokens[] = $token;
                        // $this->writeLog('info', 'Invalid FCM token detected: ' . substr($token, 0, 20) . '... Error: ' . $errorMessage);
                        $failureCount++;
                    } else {
                        // $this->writeLog('error', 'FCM error for token: ' . substr($token, 0, 20) . '... Code: ' . $errorCode . ', Message: ' . $errorMessage);
                        $failureCount++;
                    }
                } else {
                    // Success
                    $successCount++;
                }

                $results[] = $result;
            }

            // Cleanup invalid tokens if any found
            $cleanupResult = null;
            if (!empty($invalidTokens)) {
                $cleanupResult = $this->cleanupInvalidTokens($invalidTokens);
            }

            return [
                'success' => $failureCount === 0,
                'message' => "FCM notifications sent: {$successCount} successful, {$failureCount} failed",
                'success_count' => $successCount,
                'failure_count' => $failureCount,
                'invalid_tokens_count' => count($invalidTokens),
                'cleanup' => $cleanupResult,
                'data' => $results
            ];
        } catch (\Throwable $th) {
            $this->writeLog('error', '[FCM_SEND] Exception trace: ' . $th->getTraceAsString());
            return [
                'success' => false,
                'message' => 'Failed to send FCM: ' . $th->getMessage()
            ];
        }
    }

    /**
     * Check if Firebase error indicates invalid/expired token
     * 
     * Detects common Firebase error codes that indicate token is invalid or expired.
     * 
     * @param string $errorCode Firebase error code
     * @param string $errorMessage Firebase error message
     * @return bool True if error indicates invalid/expired token
     */
    private function isInvalidTokenError(string $errorCode, string $errorMessage): bool
    {
        // Common Firebase error codes for invalid tokens
        $invalidTokenCodes = [
            'NOT_FOUND',           // Token not found
            'INVALID_ARGUMENT',    // Invalid token format
            'UNREGISTERED',       // Token unregistered (app uninstalled)
            'UNREGISTERED_TOKEN', // Token unregistered
        ];

        // Check error code
        if (in_array($errorCode, $invalidTokenCodes)) {
            return true;
        }

        // Check error message for token-related errors
        $invalidTokenMessages = [
            'registration-token-not-registered',
            'invalid-registration-token',
            'registration-token-not-valid',
            'requested entity was not found',
        ];

        $errorMessageLower = strtolower($errorMessage);
        foreach ($invalidTokenMessages as $invalidMsg) {
            if (strpos($errorMessageLower, $invalidMsg) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cleanup invalid FCM tokens from database
     * 
     * Removes or deactivates invalid/expired FCM tokens from users_fcm_ids table.
     * 
     * @param array $invalidTokens Array of invalid FCM token strings
     * @return array Result array with cleanup statistics
     */
    private function cleanupInvalidTokens(array $invalidTokens): array
    {
        if (empty($invalidTokens)) {
            return [
                'success' => true,
                'message' => 'No invalid tokens to cleanup',
                'cleaned_count' => 0
            ];
        }

        try {
            $db = \Config\Database::connect();
            $builder = $db->table('users_fcm_ids');

            // Set status to 0 (inactive) for invalid tokens
            // This preserves the record for audit purposes while marking it as inactive
            $builder->whereIn('fcm_id', $invalidTokens)
                ->update(['status' => 0, 'updated_at' => date('Y-m-d H:i:s')]);

            $affectedRows = $db->affectedRows();
            $db->close();

            // $this->writeLog('info', 'Cleaned up ' . $affectedRows . ' invalid FCM tokens');

            return [
                'success' => true,
                'message' => "Cleaned up {$affectedRows} invalid FCM tokens",
                'cleaned_count' => $affectedRows,
                'tokens_processed' => count($invalidTokens)
            ];
        } catch (\Throwable $th) {
            $this->writeLog('error', '[FCM_TOKEN_CLEANUP] Exception trace: ' . $th->getTraceAsString());
            return [
                'success' => false,
                'message' => 'Failed to cleanup invalid tokens: ' . $th->getMessage(),
                'cleaned_count' => 0
            ];
        }
    }

    /**
     * Send SMS via gateway
     * 
     * Sends SMS using configured gateway (Twilio or Vonage).
     * 
     * @param string $phone Phone number
     * @param string $message SMS message
     * @return array Result array
     */
    private function sendSms(string $phone, string $message): array
    {
        try {
            // $this->writeLog('info', '[SMS_SEND] Sending SMS to ' . $phone . ' with message: ' . $message);
            // Get SMS gateway settings
            $gatewaySettings = $this->getSettings('sms_gateway_setting', true);
            $currentGateway = $gatewaySettings['current_sms_gateway'] ?? 'twilio';
            // $this->writeLog('info', '[SMS_SEND] Current SMS gateway: ' . $currentGateway);
            if ($currentGateway === 'twilio') {
                return $this->sendSmsViaTwilio($phone, $message, $gatewaySettings);
            }

            return [
                'success' => false,
                'message' => "Unknown SMS gateway: {$currentGateway}"
            ];
        } catch (\Throwable $th) {
            $this->writeLog('error', '[SMS_SEND] Exception trace: ' . $th->getTraceAsString());
            return [
                'success' => false,
                'message' => 'Failed to send SMS: ' . $th->getMessage()
            ];
        }
    }

    /**
     * Send SMS via Twilio
     * 
     * @param string $phone Phone number
     * @param string $message SMS message
     * @param array $settings Gateway settings
     * @return array Result array
     */
    private function sendSmsViaTwilio(string $phone, string $message, array $settings): array
    {
        // $this->writeLog('info', '[SMS_SEND] Sending SMS via Twilio to ' . $phone . ' with message: ' . $message);
        $accountSid = $settings['twilio']['twilio_account_sid'] ?? '';
        $authToken = $settings['twilio']['twilio_auth_token'] ?? '';
        $from = $settings['twilio']['twilio_from'] ?? '';

        if (empty($accountSid) || empty($authToken) || empty($from)) {
            // $this->writeLog('error', '[SMS_SEND] Twilio configuration is incomplete');
            return [
                'success' => false,
                'message' => 'Twilio configuration is incomplete'
            ];
        }

        $body = [
            'To' => $phone,
            'From' => $from,
            'Body' => $message
        ];

        $url = "https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Messages.json";
        $headers = [
            "Authorization: Basic " . base64_encode("{$accountSid}:{$authToken}"),
            "Content-Type: application/x-www-form-urlencoded"
        ];

        $result = $this->curlRequest($url, 'POST', http_build_query($body), $headers);
        // $this->writeLog('info', '[SMS_SEND] Result: ' . json_encode($result));
        $httpCode = $result['http_code'] ?? 0;
        $success = $httpCode == 201 || $httpCode == 200;

        // $this->writeLog('info', '[SMS_SEND] Success: ' . ($success ? 'true' : 'false'));

        return [
            'success' => $success,
            'message' => $success ? 'SMS sent successfully' : 'Failed to send SMS',
            'data' => $result
        ];
    }

    /**
     * Send email via CodeIgniter Email service
     * 
     * @param string $email Recipient email
     * @param string $subject Email subject
     * @param string $body Email body (HTML)
     * @param array $bcc BCC recipients
     * @param array $cc CC recipients
     * @param array|null $logoAttachment Logo attachment info
     * @return array Result array
     */
    /**
     * Extract and process all images from HTML template
     * 
     * Extracts all images from the HTML template (both TinyMCE images and company logo),
     * converts URLs to file paths, and prepares them for inline attachment.
     * Also replaces image src attributes with cid: references.
     * 
     * @param string &$template HTML template (passed by reference, will be modified)
     * @param array|null $logoAttachment Optional logo attachment info
     * @return array Array of image attachment info with 'path' and 'cid' keys
     */
    private function extractAndProcessImages(string &$template, ?array $logoAttachment = null): array
    {
        $imageAttachments = [];

        // Extract all image tags from the template
        // This regex matches <img> tags with src attributes (handles both single and double quotes)
        preg_match_all('/<img[^>]+src=["\']([^"\']+)["\'][^>]*>/i', $template, $matches);
        $imageSources = $matches[1] ?? [];

        // Track CID references that need attachments (like company_logo)
        $cidReferencesNeedingAttachments = [];

        // Process each image source
        foreach ($imageSources as $imageSrc) {
            // Check if it's a CID reference
            if (strpos($imageSrc, 'cid:') === 0) {
                $cid = substr($imageSrc, 4); // Remove 'cid:' prefix

                // If this is company_logo, we need to ensure it's attached
                if ($cid === 'company_logo') {
                    $cidReferencesNeedingAttachments['company_logo'] = true;
                }
                continue;
            }

            // Convert image URL/path to file path
            $filePath = $this->convertImageUrlToPath($imageSrc);

            // Only include real, readable, non-empty files (avoids empty attachment parts in email)
            if (empty($filePath) || !is_file($filePath) || !is_readable($filePath) || @filesize($filePath) === 0) {
                continue;
            }

            // Generate CID for this image
            // Use a unique CID based on filename to avoid conflicts
            $filename = basename($filePath);
            $cid = $this->generateImageCID($filename, $filePath);

            // Store attachment info
            $imageAttachments[] = [
                'path' => $filePath,
                'cid' => $cid,
                'original_src' => $imageSrc
            ];

            // Replace image src in template with CID reference
            // Use preg_replace to handle both single and double quotes
            $template = preg_replace(
                '/(<img[^>]+src=["\'])(' . preg_quote($imageSrc, '/') . ')(["\'][^>]*>)/i',
                '$1cid:' . $cid . '$3',
                $template
            );
        }

        // Add company logo only when the template actually references it (e.g. [[company_logo]] or img src="cid:company_logo").
        // Do not attach the logo to every email just because a logo is configured.
        $shouldAddLogo = false;
        $logoPath = null;
        $logoCid = 'company_logo';

        // Only add logo if template contains cid:company_logo reference (placeholder was replaced with this)
        if (isset($cidReferencesNeedingAttachments['company_logo'])) {
            $shouldAddLogo = true;
        }

        // Resolve logo file path only when template needs it
        if ($shouldAddLogo) {
            if ($logoAttachment && isset($logoAttachment['path'])) {
                $logoPath = $logoAttachment['path'];
                $logoCid = $logoAttachment['cid'] ?? 'company_logo';
            } else {
                $company_settings = get_settings('general_settings', true);
                if (!empty($company_settings['logo'])) {
                    $logoPath = "public/uploads/site/" . $company_settings['logo'];
                }
            }
        }

        // Add logo if needed and file exists
        if ($shouldAddLogo && $logoPath) {
            // Check if file exists (try both with and without FCPATH)
            $actualLogoPath = null;
            if (file_exists($logoPath)) {
                $actualLogoPath = $logoPath;
            } elseif (file_exists(FCPATH . $logoPath)) {
                $actualLogoPath = FCPATH . $logoPath;
            } elseif (file_exists(ltrim($logoPath, '/'))) {
                $actualLogoPath = ltrim($logoPath, '/');
            }

            // Only add logo if file is readable and has content (avoids empty attachment in email)
            if ($actualLogoPath && is_readable($actualLogoPath) && @filesize($actualLogoPath) > 0) {
                // Check if logo is already in the attachments list
                $logoAlreadyAdded = false;
                foreach ($imageAttachments as $attachment) {
                    if (
                        isset($attachment['path']) &&
                        ($attachment['path'] === $actualLogoPath ||
                            $attachment['path'] === $logoPath ||
                            realpath($attachment['path'] ?? '') === realpath($actualLogoPath))
                    ) {
                        $logoAlreadyAdded = true;
                        break;
                    }
                }

                if (!$logoAlreadyAdded) {
                    $imageAttachments[] = [
                        'path' => $actualLogoPath,
                        'cid' => $logoCid,
                        'original_src' => 'company_logo'
                    ];
                }
            } else {
                $this->writeLog('warning', '[EMAIL_IMAGES] Logo file not found at: ' . $logoPath . ' (also tried: ' . FCPATH . $logoPath . ')');
            }
        } elseif ($shouldAddLogo && !$logoPath) {
            $this->writeLog('warning', '[EMAIL_IMAGES] Logo needed but no logo path available');
        }

        return $imageAttachments;
    }

    /**
     * Convert image URL to file path
     * 
     * Converts various image URL formats to actual file paths:
     * - Absolute URLs (http://example.com/public/uploads/media/image.jpg)
     * - Relative URLs (/public/uploads/media/image.jpg)
     * - Base URL paths (base_url() + /public/uploads/media/image.jpg)
     * - Direct file paths (public/uploads/media/image.jpg)
     * 
     * @param string $imageUrl Image URL or path
     * @return string|null File path if conversion successful, null otherwise
     */
    private function convertImageUrlToPath(string $imageUrl): ?string
    {
        // Remove query strings and fragments
        $imageUrl = preg_replace('/[?#].*$/', '', $imageUrl);

        // If it's already a relative file path (starts with public/ or /public/)
        if (preg_match('/^(?:\/)?public\//', $imageUrl)) {
            $filePath = ltrim($imageUrl, '/');
            // FCPATH is the public/ folder, so "public/uploads/..." on disk is FCPATH . "uploads/..."
            $pathWithoutPublic = (strpos($filePath, 'public/') === 0) ? substr($filePath, 7) : $filePath;
            $candidates = [
                FCPATH . $pathWithoutPublic, // Correct: public folder + uploads/...
                FCPATH . $filePath,
                $filePath,
            ];
            foreach ($candidates as $c) {
                if ($c !== '' && file_exists($c)) {
                    return $c;
                }
            }
        }

        // If it's an absolute URL, extract the path
        if (preg_match('/^https?:\/\//', $imageUrl)) {
            // Parse URL to get path
            $parsedUrl = parse_url($imageUrl);
            $path = $parsedUrl['path'] ?? '';

            // Remove leading slash and check common upload directories
            $path = ltrim($path, '/');

            // Try common paths (order matters: FCPATH is usually public/, so path "public/uploads/..." needs FCPATH + "uploads/...")
            $possiblePaths = [
                $path, // Relative to CWD
                FCPATH . $path, // FCPATH + full path (e.g. public/public/uploads/... - often wrong)
                FCPATH . ltrim($path, '/'), // Same as above, ensure no leading slash
                'public/' . $path,
                FCPATH . 'public/' . $path,
            ];

            // TinyMCE and base_url() often produce URLs like https://site.com/public/uploads/media/file.jpg.
            // FCPATH points to the public/ folder, so the file on disk is at FCPATH . "uploads/media/file.jpg".
            // We must try path without the leading "public/" when prepending FCPATH.
            if (strpos($path, 'public/') === 0) {
                $pathWithoutPublic = substr($path, 7); // Strip "public/" (7 chars)
                $possiblePaths[] = FCPATH . $pathWithoutPublic;
                $possiblePaths[] = FCPATH . ltrim($pathWithoutPublic, '/');
            }

            foreach ($possiblePaths as $possiblePath) {
                if ($possiblePath !== '' && file_exists($possiblePath)) {
                    return $possiblePath;
                }
            }

            // Try to extract from base_url() pattern
            // If URL contains /public/uploads/, extract that part
            if (preg_match('/(public\/uploads\/[^?#]+)/', $imageUrl, $matches)) {
                $extractedPath = $matches[1];
                $possiblePaths = [
                    FCPATH . $extractedPath,
                    $extractedPath,
                    FCPATH . substr($extractedPath, 7), // FCPATH + "uploads/..." (strip "public/")
                ];

                foreach ($possiblePaths as $possiblePath) {
                    if ($possiblePath !== '' && file_exists($possiblePath)) {
                        return $possiblePath;
                    }
                }
            }
        }

        // If it's a relative path starting with /, try removing the leading slash
        if (strpos($imageUrl, '/') === 0 && strpos($imageUrl, '//') !== 0) {
            $path = ltrim($imageUrl, '/');
            $possiblePaths = [
                FCPATH . $path,
                $path,
                'public/' . $path,
                FCPATH . 'public/' . $path,
            ];
            // FCPATH is public/, so path "public/uploads/..." resolves to FCPATH . "uploads/..."
            if (strpos($path, 'public/') === 0) {
                $possiblePaths[] = FCPATH . substr($path, 7);
            }
            foreach ($possiblePaths as $possiblePath) {
                if ($possiblePath !== '' && file_exists($possiblePath)) {
                    return $possiblePath;
                }
            }
        }

        return null;
    }

    /**
     * Generate Content-ID (CID) for image attachment
     * 
     * Generates a unique CID for inline image attachments.
     * For company logo, uses fixed CID 'company_logo'.
     * For other images, generates a unique CID based on filename.
     * 
     * @param string $filename Image filename
     * @param string $filePath Full file path
     * @return string Content-ID for the image
     */
    private function generateImageCID(string $filename, string $filePath): string
    {
        // Use fixed CID for company logo
        // Check if this is the company logo by checking the path
        if (strpos($filePath, 'uploads/site/') !== false) {
            // This might be the company logo, but we'll use a more specific check
            // If the filename matches common logo patterns, use company_logo CID
            $logoPatterns = ['logo', 'company', 'brand'];
            $filenameLower = strtolower($filename);
            foreach ($logoPatterns as $pattern) {
                if (strpos($filenameLower, $pattern) !== false) {
                    return 'company_logo';
                }
            }
        }

        // For other images, generate a unique CID based on filename
        // Remove file extension and sanitize
        $nameWithoutExt = pathinfo($filename, PATHINFO_FILENAME);
        $sanitized = preg_replace('/[^a-zA-Z0-9_-]/', '_', $nameWithoutExt);
        $cid = strtolower($sanitized);

        // Ensure CID is not empty
        if (empty($cid)) {
            $cid = 'image_' . uniqid();
        }

        return $cid;
    }

    /**
     * Normalize email content to fix escaped line break characters.
     * 
     * This function handles various forms of escaped newline characters that may appear
     * in email content from different sources (database, templates, user input, etc.).
     * 
     * Handles:
     * - Multiple backslash escapes: \\r\\n, \\\\r\\\\n, etc.
     * - Single backslash escapes: \r\n (literal strings, not actual CR/LF)
     * - HTML entities containing escaped characters: &amp;#92;r&amp;#92;n
     * - Mixed patterns with varying backslash counts
     * - Repeated sequences of newline characters
     * - Standalone \r or \n with multiple escapes
     * 
     * All these patterns are converted to proper HTML <br> tags for email display.
     * 
     * @param string $content The email content to normalize
     * @return string Normalized content with proper HTML line breaks
     */
    private function normalizeEmailContent(string $content): string
    {
        // Step 1: Decode HTML entities first to handle encoded characters
        // This converts &amp; to &, &#92; to \, etc.
        // Doing this first simplifies subsequent pattern matching.
        $content = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Step 2: Handle multiple levels of backslash escaping for \r\n patterns
        // These patterns appear when data goes through multiple encode/decode cycles.
        // Match patterns like: \\\\r\\\\n, \\r\\n, \r\n (as literal strings)
        // The regex handles 1 to many backslashes before r and n.
        // Pattern explanation: 
        // - (?:\\\\)+ matches one or more pairs of backslashes (escaped backslash)
        // - r matches literal 'r'
        // - (?:\\\\)+ matches one or more pairs of backslashes again
        // - n matches literal 'n'
        $content = preg_replace('/(?:\\\\)+r(?:\\\\)+n/i','<br>', $content);

        // Step 3: Handle single escaped patterns (literal backslash followed by r/n)
        // These are actual escaped strings where \r\n appears as text, not as CR/LF.
        // Pattern: \r\n or \r or \n with single backslash (literal string form)
        $content = preg_replace('/\\\\r\\\\n|\\\\r|\\\\n/i', '<br>', $content);

        // Step 4: Handle sequences with mixed or varying backslash counts
        // Sometimes we get patterns like \\\r\\\n or odd backslash counts.
        // Match any remaining backslash(es) followed by r or n.
        $content = preg_replace('/\\\\+[rn]/i', '<br>', $content);

        // Step 5: Convert actual CR/LF characters to <br> tags
        // These are real newline characters (ASCII 13, 10) that should become HTML breaks.
        // Order matters: \r\n first, then standalone \r or \n
        $content = str_replace(["\r\n", "\r", "\n"], '<br>', $content);

        // Step 6: Clean up multiple consecutive <br> tags
        // Replace 3 or more consecutive <br> with just two (prevents excessive whitespace)
        // This handles repeated newline sequences that result in many <br> tags.
        $content = preg_replace('/(<br\s*\/?>\s*){3,}/i', '<br>', $content);

        // Step 7: Clean up any remaining escaped sequences that look like \r\n as text
        // This catches edge cases where the patterns appear in different encodings.
        // Look for literal text "\\r\\n" or "\\n" or "\\r" that might have been missed.
        $content = str_replace(['\\r\\n', '\\r', '\\n'], '<br>', $content);

        return $content;
    }

    /**
     * Filter image attachments to only those that exist, are readable, and have size > 0.
     * Prevents empty or broken attachment parts from appearing in emails.
     *
     * @param array|null $imageAttachments Raw attachments (may be null, list, or single assoc)
     * @return array List of attachments with valid 'path' and 'cid', file exists and size > 0
     */
    private function filterValidImageAttachments(?array $imageAttachments): array
    {
        if (empty($imageAttachments)) {
            return [];
        }
        // Normalize: single attachment as assoc → list of one
        if (isset($imageAttachments['path'], $imageAttachments['cid'])) {
            $imageAttachments = [$imageAttachments];
        }
        $valid = [];
        foreach ($imageAttachments as $attachment) {
            if (!isset($attachment['path'], $attachment['cid']) || $attachment['path'] === '') {
                continue;
            }
            $path = $attachment['path'];
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }
            if (@filesize($path) === 0) {
                continue; // Skip zero-byte files to avoid empty attachment in email
            }
            $valid[] = $attachment;
        }
        return $valid;
    }

    private function sendEmail(string $email, string $subject, string $body, array $bcc = [], array $cc = [], ?array $imageAttachments = null): array
    {
        try {
            // Get email settings
            $emailSettings = $this->getSettings('email_settings', true);

            // Get from email from email settings (SMTP username is typically used as from email)
            $fromEmail = $emailSettings['smtpUsername'] ?? '';
            $fromName = getTranslatedSetting('general_settings', 'company_title') ?? 'eDemand';

            // Use email service with default config (from Email.php)
            // This automatically uses the settings loaded in Email.php constructor
            $emailService = \Config\Services::email();

            // Set email parameters
            $emailService->setTo($email);
            $emailService->setFrom($fromEmail, $fromName);
            $emailService->setSubject($subject);

            // Normalize email body to fix escaped line break characters (\r\n, \\r\\n, etc.)
            // This converts various forms of escaped newlines to proper HTML <br> tags.
            // Must be done before htmlspecialchars_decode to ensure proper handling.
            $normalizedBody = $this->normalizeEmailContent(htmlspecialchars_decode($body));
            $emailService->setMessage($normalizedBody);

            // Set mail type to HTML (Email.php config defaults to 'text')
            $emailService->setMailType('html');

            // Set BCC and CC if provided
            if (!empty($bcc)) {
                $emailService->setBCC($bcc);
            }
            if (!empty($cc)) {
                $emailService->setCC($cc);
            }

            // Handle image attachments (including logo)
            // Only attach when we have at least one valid, non-empty file.
            // This avoids empty or broken attachment parts in the email.
            // imageAttachments can be:
            // - null (no images)
            // - array with single logo attachment (backward compatibility)
            // - array of image attachments
            $validAttachments = $this->filterValidImageAttachments($imageAttachments);
            if (!empty($validAttachments)) {
                // Process each valid image attachment only
                foreach ($validAttachments as $attachment) {
                    $filePath = $attachment['path'];
                    $desiredCid = $attachment['cid'];

                    // Attach image as inline attachment (file already validated by filterValidImageAttachments)
                    $attachResult = $emailService->attach($filePath, 'inline');

                    if ($attachResult === false) {
                        $this->writeLog('error', '[EMAIL_SEND] Failed to attach image: ' . $filePath);
                        continue;
                    }

                    // Use reflection to directly set the CID and multipart type
                    // This avoids the auto-generated CID from setAttachmentCID()
                    // CodeIgniter formats CID as Content-ID: <cid> in email headers
                    // The template should use cid:company_logo (without angle brackets)
                    try {
                        $reflection = new \ReflectionClass($emailService);
                        $attachmentsProperty = $reflection->getProperty('attachments');
                        $attachments = $attachmentsProperty->getValue($emailService);

                        // Find the attachment we just added (it will be the last one)
                        // Search backwards to find the most recently added attachment matching our file
                        $found = false;
                        for ($i = count($attachments) - 1; $i >= 0; $i--) {
                            $att = $attachments[$i];

                            // Check if this attachment matches our file path
                            // The attachment name can be in name[0] (file path) or name[1] (newname)
                            $matches = false;
                            if (isset($att['name'][0]) && $att['name'][0] === $filePath) {
                                $matches = true;
                            } elseif (isset($att['name'][1]) && $att['name'][1] === $filePath) {
                                $matches = true;
                            } elseif (isset($att['name'][0]) && realpath($att['name'][0]) === realpath($filePath)) {
                                // Try realpath comparison in case of path variations
                                $matches = true;
                            }

                            if ($matches) {
                                // Set CID and multipart type for inline attachment
                                // CID should be just the identifier (e.g., 'company_logo'), not 'cid:company_logo'
                                // CodeIgniter will format it as Content-ID: <company_logo> in the email
                                // Ensure Content-Disposition is 'inline' (not 'attachment') for inline images
                                $attachments[$i]['cid'] = $desiredCid;
                                $attachments[$i]['multipart'] = 'related';
                                $attachments[$i]['disposition'] = 'inline'; // Ensure it's inline, not attachment
                                $attachmentsProperty->setValue($emailService, $attachments);
                                $found = true;
                                break;
                            }
                        }
                    } catch (\ReflectionException $e) {
                        // Fallback: Try using setAttachmentCID with filename
                        $filename = basename($filePath);
                        $emailService->setAttachmentCID($filename);
                    }
                }
            }

            // Send email
            $result = $emailService->send(false);

            if (!$result) {
                $error = $emailService->printDebugger(['headers']);
                $this->writeLog('error', '[EMAIL_SEND] Email send failed: ' . $error);
                return [
                    'success' => false,
                    'message' => 'Failed to send email',
                    'error' => $error
                ];
            }


            return [
                'success' => true,
                'message' => 'Email sent successfully'
            ];
        } catch (\Throwable $th) {
            $this->writeLog('error', '[EMAIL_SEND] Exception: ' . $th->getMessage());
            $this->writeLog('error', '[EMAIL_SEND] Exception trace: ' . $th->getTraceAsString());
            return [
                'success' => false,
                'message' => 'Failed to send email: ' . $th->getMessage()
            ];
        }
    }

    /**
     * Check notification preference
     * 
     * Checks if a notification channel is enabled for a specific event type
     * and user preferences.
     * 
     * @param string $eventType Event type
     * @param string $channel Channel (fcm, email, sms)
     * @param int|null $userId User ID
     * @return bool True if notification should be sent
     */
    private function checkNotificationPreference(string $eventType, string $channel, ?int $userId): bool
    {
        // Check system-level notification settings
        $notificationSettings = $this->getSettings('notification_settings', true);
        // $this->writeLog('info', '[NOTIFICATION_PREFERENCE] Checking preference for event: ' . $eventType . ', channel: ' . $channel);

        // Map channel names to database setting key suffixes
        // Database stores: eventKey_notification (for FCM), eventKey_email, eventKey_sms
        $channelSuffix = match ($channel) {
            'fcm' => 'notification',
            'email' => 'email',
            'sms' => 'sms',
            default => $channel
        };

        $settingKey = $eventType . '_' . $channelSuffix;
        // $this->writeLog('info', '[NOTIFICATION_PREFERENCE] Setting key: ' . $settingKey);

        // Check if channel is enabled for this event type
        $isEnabled = isset($notificationSettings[$settingKey]) && $notificationSettings[$settingKey];
        // $this->writeLog('info', '[NOTIFICATION_PREFERENCE] Setting value: ' . ($isEnabled ? 'enabled' : 'disabled') . ' (raw: ' . ($notificationSettings[$settingKey] ?? 'not set') . ')');

        if (!$isEnabled) {
            // $this->writeLog('warning', '[NOTIFICATION_PREFERENCE] Channel ' . $channel . ' is disabled for event ' . $eventType . ' (setting key: ' . $settingKey . ')');
            return false;
        }

        // For email, check user unsubscribe status
        if ($channel === 'email' && $userId) {
            if (!$this->isUnsubscribeEnabled($userId)) {
                return false;
            }
        }

        // For FCM, check if user has notifications enabled
        if ($channel === 'fcm' && $userId) {
            // $user = $this->fetchDetails('users', ['id' => $userId], ['notification']);
            // if (!empty($user) && isset($user[0]['notification']) && $user[0]['notification'] != 1) {
            //     return false;
            // }
            return true;
        }

        return true;
    }

    /**
     * Get FCM access token
     * 
     * Retrieves Firebase access token using service account file.
     * 
     * @return array Result array with access token or error
     */
    private function getFcmAccessToken(): array
    {
        try {
            // Get service file name from settings using Settings model
            $settingsModel = new Settings();
            $fileRecord = $settingsModel->where('variable', 'firebase_settings')->first();

            if (!$fileRecord) {
                return [
                    'error' => true,
                    'message' => 'FCM configuration not found'
                ];
            }

            $firebaseSettings = json_decode($fileRecord['value'], true);
            $fileName = $firebaseSettings['json_file'] ?? null;

            // Alternative: Try to get from service_file setting directly
            if (!$fileName) {
                $fileRecord = $settingsModel->where('variable', 'json_file')->first();
                $fileName = $fileRecord['value'] ?? null;
            }

            if (empty($fileName)) {
                return [
                    'error' => true,
                    'message' => 'FCM service file not configured'
                ];
            }

            $filePath = realpath(APPPATH . '../public/' . $fileName);



            if (!file_exists($filePath)) {
                return [
                    'error' => true,
                    'message' => 'FCM service file not found at: ' . $filePath
                ];
            }

            // Get access token using Google Client
            $client = new Client();
            $client->setAuthConfig($filePath);
            $client->setScopes(['https://www.googleapis.com/auth/firebase.messaging']);

            $accessToken = $client->fetchAccessTokenWithAssertion()['access_token'];

            return [
                'error' => false,
                'message' => 'Access token generated successfully',
                'data' => $accessToken
            ];
        } catch (\Throwable $th) {
            $this->writeLog('error', '[FCM_ACCESS_TOKEN] Exception trace: ' . $th->getTraceAsString());
            return [
                'error' => true,
                'message' => 'Failed to get FCM access token: ' . $th->getMessage()
            ];
        }
    }

    /**
     * Get Firebase project ID
     * 
     * @return string|null Project ID or null if not found
     */
    private function getFirebaseProjectId(): ?string
    {
        // Try to get from firebase_settings
        $firebaseSettings = $this->getSettings('firebase_settings', true);
        if (!empty($firebaseSettings['projectId'])) {
            return $firebaseSettings['projectId'];
        }

        // Try alternative: get from firebase_project_id setting using Settings model
        $settingsModel = new Settings();
        $projectRecord = $settingsModel->where('variable', 'firebase_project_id')->first();

        if ($projectRecord) {
            return $projectRecord['value'];
        }

        return null;
    }

    /**
     * Get user FCM tokens grouped by language code
     * 
     * Retrieves FCM tokens for a user from database, grouped by language_code.
     * Returns tokens organized by language for batch sending.
     * 
     * @param int $userId User ID
     * @param array|null $platforms Optional array of platforms to filter by
     * @return array Array of FCM tokens grouped by language_code: ['en' => [token1, token2], 'hi' => [token3], '' => [token4]]
     */
    private function getUserFcmTokensGroupedByLanguage(int $userId, ?array $platforms = null): array
    {
        $db = \Config\Database::connect();

        // Try users_fcm_ids table first (if it exists)
        $builder = $db->table('users_fcm_ids');
        $builder->select(['fcm_id', 'language_code'])
            ->where('user_id', $userId)
            ->where('status', 1);

        // Filter by platforms if provided
        if (!empty($platforms)) {
            $builder->whereIn('platform', $platforms);
        }

        $tokens = $builder->get()->getResultArray();
        $db->close();

        // Group tokens by language_code
        $tokensByLanguage = [];
        if (!empty($tokens)) {
            foreach ($tokens as $token) {
                if (!empty($token['fcm_id'])) {
                    // Use language_code from database, or empty string if null/empty
                    $langCode = !empty($token['language_code']) ? $token['language_code'] : '';
                    if (!isset($tokensByLanguage[$langCode])) {
                        $tokensByLanguage[$langCode] = [];
                    }
                    $tokensByLanguage[$langCode][] = $token['fcm_id'];
                }
            }
        }

        // Fallback: Try users table directly (only if no platform filter and no tokens found)
        // Note: users table doesn't have language_code per token, so we'd use user's language preference
        if (empty($tokensByLanguage) && empty($platforms)) {
            $user = $this->fetchDetails('users', ['id' => $userId], ['fcm_id', 'language_code']);
            if (!empty($user) && !empty($user[0]['fcm_id'])) {
                $userLangCode = !empty($user[0]['language_code']) ? $user[0]['language_code'] : '';
                $tokensByLanguage[$userLangCode] = [$user[0]['fcm_id']];
            }
        }

        return $tokensByLanguage;
    }

    /**
     * Get FCM tokens by user IDs grouped by language code
     * 
     * Retrieves FCM tokens for multiple users from database, grouped by language_code.
     * Returns tokens organized by language for batch sending.
     * 
     * @param array $userIds Array of user IDs
     * @param array|null $platforms Optional array of platforms to filter by
     * @return array Array of FCM tokens grouped by language_code: ['en' => [token1, token2], 'hi' => [token3], '' => [token4]]
     */
    private function getFcmTokensByUserIdsGroupedByLanguage(array $userIds, ?array $platforms = null): array
    {
        if (empty($userIds)) {
            return [];
        }

        $db = \Config\Database::connect();
        $builder = $db->table('users_fcm_ids');
        $builder->select(['fcm_id', 'language_code', 'user_id', 'platform'])
            ->whereIn('user_id', $userIds)
            ->where('status', 1);

        // Filter by platforms if provided
        if (!empty($platforms)) {
            $builder->whereIn('platform', $platforms);
        }

        // Log the SQL query for debugging
        // $sql = $builder->getCompiledSelect(false);
        // $this->writeLog('info', '[GET_FCM_TOKENS_BY_USER_IDS] SQL Query: ' . $sql);
        // log_message('info', '[GET_FCM_TOKENS_BY_USER_IDS] SQL Query: ' . $sql);

        $tokens = $builder->get()->getResultArray();
        $db->close();

        // Log what we found for debugging - use both writeLog and log_message to ensure it appears
        // $logMsg = '[GET_FCM_TOKENS_BY_USER_IDS] Query returned ' . count($tokens) . ' tokens for user IDs: ' . json_encode($userIds) . ', platforms: ' . json_encode($platforms);
        // $this->writeLog('info', $logMsg);
        // log_message('info', $logMsg);

        foreach ($tokens as $token) {
            $tokenMsg = '[GET_FCM_TOKENS_BY_USER_IDS] Token - user_id: ' . $token['user_id'] . ', platform: ' . ($token['platform'] ?? 'null') . ', language_code: ' . ($token['language_code'] ?? 'null') . ', fcm_id: ' . substr($token['fcm_id'], 0, 30) . '...';
            // $this->writeLog('info', $tokenMsg);
            // log_message('info', $tokenMsg);
        }

        // Group tokens by language_code
        $tokensByLanguage = [];
        foreach ($tokens as $token) {
            if (!empty($token['fcm_id'])) {
                // Use language_code from database, or empty string if null/empty
                $langCode = !empty($token['language_code']) ? $token['language_code'] : '';
                if (!isset($tokensByLanguage[$langCode])) {
                    $tokensByLanguage[$langCode] = [];
                }
                $tokensByLanguage[$langCode][] = $token['fcm_id'];
            }
        }

        // $this->writeLog('info', '[GET_FCM_TOKENS_BY_USER_IDS] Grouped into ' . count($tokensByLanguage) . ' language groups with total ' . array_sum(array_map('count', $tokensByLanguage)) . ' tokens');

        return $tokensByLanguage;
    }

    /**
     * Get FCM tokens by platforms grouped by language code
     * 
     * Retrieves FCM tokens filtered by platform and optionally by user groups, grouped by language_code.
     * Returns tokens organized by language for batch sending.
     * 
     * @param array $platforms Array of platform types (admin_panel, provider_panel, android, ios, web)
     * @param array|null $userGroups Optional array of user group IDs to filter by
     * @return array Array of FCM tokens grouped by language_code: ['en' => [token1, token2], 'hi' => [token3], '' => [token4]]
     */
    private function getFcmTokensByPlatformsGroupedByLanguage(array $platforms, ?array $userGroups = null): array
    {
        if (empty($platforms)) {
            return [];
        }

        $db = \Config\Database::connect();
        $builder = $db->table('users_fcm_ids uf');
        $builder->select(['uf.fcm_id', 'uf.language_code'])
            ->whereIn('uf.platform', $platforms)
            ->where('uf.status', 1);

        // Join with users_groups if user groups filter is provided
        if (!empty($userGroups)) {
            $builder->join('users_groups ug', 'ug.user_id = uf.user_id')
                ->whereIn('ug.group_id', $userGroups);
        }

        $tokens = $builder->get()->getResultArray();
        $db->close();

        // Group tokens by language_code
        $tokensByLanguage = [];
        foreach ($tokens as $token) {
            if (!empty($token['fcm_id'])) {
                // Use language_code from database, or empty string if null/empty
                $langCode = !empty($token['language_code']) ? $token['language_code'] : '';
                if (!isset($tokensByLanguage[$langCode])) {
                    $tokensByLanguage[$langCode] = [];
                }
                $tokensByLanguage[$langCode][] = $token['fcm_id'];
            }
        }

        return $tokensByLanguage;
    }

    /**
     * Get FCM tokens by user groups grouped by language code
     * 
     * Retrieves FCM tokens filtered by user groups and optionally by platforms, grouped by language_code.
     * Returns tokens organized by language for batch sending.
     * 
     * @param array $userGroups Array of user group IDs
     * @param array|null $platforms Optional array of platform types to filter by
     * @return array Array of FCM tokens grouped by language_code: ['en' => [token1, token2], 'hi' => [token3], '' => [token4]]
     */
    private function getFcmTokensByUserGroupsGroupedByLanguage(array $userGroups, ?array $platforms = null): array
    {
        if (empty($userGroups)) {
            // log_message('warning', '[GET_FCM_TOKENS_BY_USER_GROUPS_GROUPED] Empty user groups provided');
            return [];
        }

        // log_message('info', '[GET_FCM_TOKENS_BY_USER_GROUPS_GROUPED] Getting tokens grouped by language for user groups: ' . json_encode($userGroups) . ', platforms: ' . json_encode($platforms));

        $db = \Config\Database::connect();
        $builder = $db->table('users_fcm_ids uf');
        $builder->select(['uf.fcm_id', 'uf.language_code'])
            ->join('users_groups ug', 'ug.user_id = uf.user_id')
            ->whereIn('ug.group_id', $userGroups)
            ->where('uf.status', 1);

        // Filter by platforms if provided
        if (!empty($platforms)) {
            $builder->whereIn('uf.platform', $platforms);
        }

        $tokens = $builder->get()->getResultArray();
        $db->close();

        // log_message('info', '[GET_FCM_TOKENS_BY_USER_GROUPS_GROUPED] Found ' . count($tokens) . ' token records from database');

        // Group tokens by language_code
        $tokensByLanguage = [];
        foreach ($tokens as $token) {
            if (!empty($token['fcm_id'])) {
                // Use language_code from database, or empty string if null/empty
                $langCode = !empty($token['language_code']) ? $token['language_code'] : '';
                if (!isset($tokensByLanguage[$langCode])) {
                    $tokensByLanguage[$langCode] = [];
                }
                $tokensByLanguage[$langCode][] = $token['fcm_id'];
            }
        }

        // log_message('info', '[GET_FCM_TOKENS_BY_USER_GROUPS_GROUPED] Returning tokens grouped by ' . count($tokensByLanguage) . ' languages');
        return $tokensByLanguage;
    }

    /**
     * Group FCM tokens by language code
     * 
     * Takes a flat array of FCM tokens and groups them by their language_code from database.
     * Used for backward compatibility when tokens are provided as flat array.
     * 
     * @param array $tokens Flat array of FCM token strings
     * @return array Tokens grouped by language_code: ['en' => [token1, token2], 'hi' => [token3], '' => [token4]]
     */
    private function groupTokensByLanguage(array $tokens): array
    {
        if (empty($tokens)) {
            return [];
        }

        $db = \Config\Database::connect();
        $builder = $db->table('users_fcm_ids');
        $tokensData = $builder->select(['fcm_id', 'language_code'])
            ->whereIn('fcm_id', $tokens)
            ->where('status', 1)
            ->get()
            ->getResultArray();
        $db->close();

        // Create a map of token => language_code
        $tokenLanguageMap = [];
        foreach ($tokensData as $tokenData) {
            if (!empty($tokenData['fcm_id'])) {
                $langCode = !empty($tokenData['language_code']) ? $tokenData['language_code'] : '';
                $tokenLanguageMap[$tokenData['fcm_id']] = $langCode;
            }
        }

        // Group tokens by language
        $tokensByLanguage = [];
        foreach ($tokens as $token) {
            $langCode = $tokenLanguageMap[$token] ?? '';
            if (!isset($tokensByLanguage[$langCode])) {
                $tokensByLanguage[$langCode] = [];
            }
            $tokensByLanguage[$langCode][] = $token;
        }

        return $tokensByLanguage;
    }

    /**
     * Get device info for FCM tokens
     * 
     * Retrieves platform information for FCM tokens.
     * 
     * @param array $tokens FCM tokens
     * @return array Device info array
     */
    private function getDeviceInfo(array $tokens): array
    {
        $db = \Config\Database::connect();

        // Try users_fcm_ids table
        $builder = $db->table('users_fcm_ids');
        $deviceInfo = $builder->select(['fcm_id', 'platform'])
            ->whereIn('fcm_id', $tokens)
            ->where('status', 1)
            ->get()
            ->getResultArray();

        $db->close();

        // Map to expected format
        $result = [];
        foreach ($deviceInfo as $device) {
            $result[] = [
                'fcm_token' => $device['fcm_id'],
                'platform_type' => strtolower($device['platform'] ?? 'android')
            ];
        }

        return $result;
    }

    /**
     * Get platform for token
     * 
     * @param string $token FCM token
     * @param array $deviceInfo Device info array
     * @return array|null Platform info or null
     */
    private function getPlatformForToken(string $token, array $deviceInfo): ?array
    {
        foreach ($deviceInfo as $device) {
            if ($device['fcm_token'] === $token) {
                return $device;
            }
        }
        return null;
    }

    /**
     * Convert data to string recursively
     * 
     * Converts all array values to JSON strings for FCM data payload.
     * Arrays are JSON encoded so they can be properly decoded on the receiving end.
     * 
     * @param array $data Data array
     * @return array Array with string values (arrays as JSON strings)
     */
    private function convertToStringRecursively(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            // Explicitly check if value is an array and JSON encode it
            // This prevents arrays from being flattened into the parent structure
            if (is_array($value)) {
                // JSON encode arrays so they can be decoded back to arrays on the receiving end
                // This preserves array structure instead of flattening it
                // Use JSON_UNESCAPED_UNICODE and JSON_UNESCAPED_SLASHES for cleaner output
                $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                // Ensure the key is preserved and the encoded string is assigned
                $result[$key] = $encoded;
            } elseif (is_null($value)) {
                $result[$key] = '';
            } else {
                $result[$key] = (string)$value;
            }
        }
        return $result;
    }

    /**
     * Get phone number from email
     * 
     * @param string $email Email address
     * @return string|null Phone number or null
     */
    private function getPhoneFromEmail(string $email): ?string
    {
        $user = $this->fetchDetails('users', ['email' => $email], ['phone']);
        return !empty($user) && !empty($user[0]['phone']) ? $user[0]['phone'] : null;
    }

    /**
     * Get phone number from user ID
     * 
     * Fetches user phone number from database using user ID.
     * This is used when sending SMS notifications to users identified by user_id
     * (e.g., when using user_groups or user_ids options).
     * 
     * @param int $userId User ID
     * @return string|null Phone number or null if not found
     */
    private function getPhoneFromUserId(int $userId): ?string
    {
        $user = $this->fetchDetails('users', ['id' => $userId], ['phone', 'country_code']);
        $phone = !empty($user) && !empty($user[0]['phone']) ? $user[0]['country_code'] . $user[0]['phone'] : null;
        return $phone;
    }

    /**
     * Get email from user ID
     * 
     * Fetches user email address from database using user ID.
     * This is used when sending notifications to users identified by user_id
     * (e.g., when using user_groups or user_ids options).
     * 
     * @param int $userId User ID
     * @return string|null Email address or null if not found
     */
    private function getEmailFromUserId(int $userId): ?string
    {
        $user = $this->fetchDetails('users', ['id' => $userId], ['email']);
        $email = !empty($user) && !empty($user[0]['email']) ? $user[0]['email'] : null;
        return $email;
    }

    /**
     * Check if user has email notifications enabled
     * 
     * @param int $userId User ID
     * @return bool True if enabled
     */
    private function isUnsubscribeEnabled(int $userId): bool
    {
        $user = $this->fetchDetails('users', ['id' => $userId], ['unsubscribe_email']);
        return !empty($user) && isset($user[0]['unsubscribe_email']) && $user[0]['unsubscribe_email'] == 1;
    }

    /**
     * Clean SMS message
     * 
     * Removes HTML tags and normalizes whitespace for SMS.
     * 
     * @param string $message Raw message
     * @return string Cleaned message
     */
    private function cleanSmsMessage(string $message): string
    {
        // Remove HTML tags
        $message = strip_tags($message);
        // Decode HTML entities
        $message = htmlspecialchars_decode($message);
        $message = html_entity_decode($message);
        // Normalize whitespace
        $message = preg_replace('/\s+/', ' ', $message);
        $message = trim($message);
        return $message;
    }

    /**
     * Parse email list
     * 
     * Parses comma-separated email list into array.
     * 
     * @param string $emailList Comma-separated email list
     * @return array Array of email addresses
     */
    private function parseEmailList(string $emailList): array
    {
        // $this->writeLog('info', '[PARSE_EMAIL_LIST] Parsing email list: ' . $emailList);
        if (empty($emailList)) {
            return [];
        }

        $emails = explode(',', $emailList);
        $emails = array_map('trim', $emails);
        $emails = array_filter($emails);

        return array_values($emails);
    }

    /**
     * Get logo attachment info
     * 
     * @param string $logoHtml Logo HTML with CID
     * @return array|null Attachment info or null
     */
    private function getLogoAttachment(string $logoHtml): ?array
    {
        if (empty($logoHtml) || strpos($logoHtml, 'cid:') === false) {
            return null;
        }

        // Extract CID from HTML
        preg_match('/cid:([^"\']+)/', $logoHtml, $matches);
        if (empty($matches[1])) {
            return null;
        }

        $cid = $matches[1];
        $logoPath = "public/uploads/site/" . $cid;

        if (file_exists($logoPath)) {
            return [
                'path' => $logoPath,
                'cid' => $cid
            ];
        }

        return null;
    }

    /**
     * Get settings from database
     * 
     * @param string $type Settings type
     * @param bool $isJson Whether to return JSON decoded value
     * @return array|string Settings value
     */
    private function getSettings(string $type = 'system_settings', bool $isJson = false): array|string
    {
        $db = \Config\Database::connect();
        $builder = $db->table('settings');
        $res = $builder->select('*')->where('variable', $type)->get()->getResultArray();
        $db->close();

        if (!empty($res)) {
            if ($isJson) {
                return json_decode($res[0]['value'], true) ?? [];
            } else {
                return $res[0]['value'];
            }
        }

        return $isJson ? [] : '';
    }

    /**
     * Get all parent category slugs recursively
     * 
     * Traverses up the category hierarchy to collect all parent category slugs.
     * Returns slugs in order from immediate parent to root (e.g., [parent-slug, grandparent-slug, root-slug]).
     * 
     * @param object $db Database connection object
     * @param int $parentId Starting parent category ID
     * @return array Array of parent category slugs
     */
    private function getAllParentCategorySlugs($db, int $parentId): array
    {
        $parentSlugs = [];
        $currentParentId = $parentId;

        // Traverse up the category hierarchy until we reach root (parent_id is null/0)
        while (!empty($currentParentId) && $currentParentId != '0') {
            $parentCategory = $db->table('categories')
                ->select('slug, parent_id')
                ->where('id', $currentParentId)
                ->get()
                ->getResultArray();

            if (!empty($parentCategory) && !empty($parentCategory[0]['slug'])) {
                // Add slug to array (immediate parent first, will reverse later)
                $parentSlugs[] = $parentCategory[0]['slug'];
                // Move to next parent
                $currentParentId = $parentCategory[0]['parent_id'] ?? null;
            } else {
                // No more parents found, break the loop
                break;
            }
        }

        // Reverse array so top-most parent is first, then immediate parent
        // Use array_values to ensure proper indexing for JSON encoding as array (not object)
        // Example: ['home-services', 'carpet-cleaning'] for a subsubcategory
        return array_values(array_reverse($parentSlugs));
    }

    /**
     * Enrich notification data with provider slug, category slug, service slug, blog slug, default provider name, and parent category slugs
     * 
     * This method enriches the customData array with additional information based on what's available in context:
     * - Provider slug and default provider name (if provider_id is present)
     * - Category slug and parent category slugs (array ordered from top-most parent to immediate parent, if category_id is present and is a subcategory)
     * - Service slug (if service_id is present)
     * - Blog slug (if blog_id is present)
     * 
     * @param array $customData Existing custom data array
     * @param array $context Context data that may contain provider_id, category_id, service_id, blog_id
     * @return array Enriched custom data array
     */
    private function enrichNotificationData(array $customData, array $context): array
    {
        $db = \Config\Database::connect();

        /**
         * Chat push payload enrichment (shared place).
         *
         * We intentionally do this here (instead of in the caller) so all FCM sends
         * pass through one consistent enrichment pipeline.
         *
         * Problem (what this fixes):
         * - Some `new_message` pushes only contain title/body + a few fields (senderId, etc.).
         * - Provider/admin panels need the rich chat fields in `data` to auto-append messages
         *   in `firebase.messaging().onMessage()`.
         *
         * How we detect chat context:
         * - Chat notifications include several chat-specific keys in `$context` such as
         *   `viewer_type`, `last_message_date`, `sender_details`, etc.
         *
         * Rules:
         * - Merge ONLY missing keys from `$context` into `$customData`.
         * - Never overwrite caller-provided keys.
         * - Keep it minimal to avoid exceeding FCM "data payload" limits.
         */
        $looksLikeChatContext =
            array_key_exists('viewer_type', $context) ||
            array_key_exists('last_message_date', $context) ||
            array_key_exists('sender_details', $context) ||
            array_key_exists('receiver_details', $context) ||
            array_key_exists('sender_id', $context) ||
            array_key_exists('receiver_id', $context);

        if ($looksLikeChatContext) {
            $chatKeys = [
                // Core IDs / routing
                'id',
                'sender_id',
                'receiver_id',
                'booking_id',
                'e_id',
                'viewer_type',
                'sender_type',
                'receiver_type',

                // Message content
                'message',
                'file',
                'file_type',
                'created_at',
                'updated_at',
                'last_message_date',

                // Rich rendering helpers (JSON strings)
                'sender_details',
                'receiver_details',
            ];

            foreach ($chatKeys as $key) {
                if (!array_key_exists($key, $customData) || $customData[$key] === '' || $customData[$key] === null) {
                    if (array_key_exists($key, $context) && $context[$key] !== null && $context[$key] !== '') {
                        $customData[$key] = $context[$key];
                    }
                }
            }

            // Backward compatibility: some clients use camelCase keys.
            // Only set them if missing to avoid overriding app-specific values.
            if ((!isset($customData['senderId']) || $customData['senderId'] === '') && !empty($customData['sender_id'])) {
                $customData['senderId'] = (string) $customData['sender_id'];
            }
            if ((!isset($customData['receiverId']) || $customData['receiverId'] === '') && !empty($customData['receiver_id'])) {
                $customData['receiverId'] = (string) $customData['receiver_id'];
            }
            if ((!isset($customData['bookingId']) || $customData['bookingId'] === '') && isset($customData['booking_id'])) {
                $customData['bookingId'] = (string) $customData['booking_id'];
            }
        }

        // Get provider_id from context or customData
        $providerId = $context['provider_id'] ?? $customData['provider_id'] ?? null;

        // Get category_id from context or customData
        $categoryId = $context['category_id'] ?? $customData['category_id'] ?? null;

        // Get service_id from context or customData
        $serviceId = $context['service_id'] ?? $customData['service_id'] ?? null;

        // Get blog_id from context or customData
        $blogId = $context['blog_id'] ?? $customData['blog_id'] ?? null;

        // Enrich with provider information if provider_id is available
        if (!empty($providerId)) {
            // Get provider slug and company name
            $providerData = $db->table('partner_details')
                ->select('partner_id, company_name, slug')
                ->where('partner_id', $providerId)
                ->get()
                ->getResultArray();

            if (!empty($providerData)) {
                // Add provider slug if not already present
                if (!isset($customData['provider_slug']) || empty($customData['provider_slug'])) {
                    $customData['provider_slug'] = $providerData[0]['slug'] ?? '';
                }
                // Add web_click_type for provider-details when provider_slug is present
                if (!empty($customData['provider_slug'])) {
                    $customData['web_click_type'] = 'provider-details';
                }

                // Get default provider name from translated_partner_details
                $defaultLanguage = get_default_language();
                $translatedProvider = $db->table('translated_partner_details')
                    ->select('company_name')
                    ->where('partner_id', $providerId)
                    ->where('language_code', $defaultLanguage)
                    ->get()
                    ->getResultArray();

                // Use translated name if available, otherwise use company_name
                if (!empty($translatedProvider) && !empty($translatedProvider[0]['company_name'])) {
                    $customData['provider_name_default'] = $translatedProvider[0]['company_name'];
                } else {
                    $customData['provider_name_default'] = $providerData[0]['company_name'] ?? '';
                }

                // Also ensure provider_id and provider_name are set if not already present
                if (!isset($customData['provider_id'])) {
                    $customData['provider_id'] = $providerId;
                }
                if (!isset($customData['provider_name']) && !empty($providerData[0]['company_name'])) {
                    $customData['provider_name'] = $providerData[0]['company_name'];
                }
            }
        }

        // Enrich with category information if category_id is available
        if (!empty($categoryId)) {
            // Get category slug, parent_id, and name
            $categoryData = $db->table('categories')
                ->select('id, name, parent_id, slug')
                ->where('id', $categoryId)
                ->get()
                ->getResultArray();

            if (!empty($categoryData)) {
                // Add category slug if not already present
                if (!isset($customData['category_slug']) || empty($customData['category_slug'])) {
                    $customData['category_slug'] = $categoryData[0]['slug'] ?? '';
                }
                // Add web_click_type for category when category_slug is present
                if (!empty($customData['category_slug'])) {
                    $customData['web_click_type'] = 'category';
                }

                // If category is a subcategory (parent_id is not null/0), get all parent category slugs recursively
                $parentId = $categoryData[0]['parent_id'] ?? null;
                if (!empty($parentId) && $parentId != '0') {
                    $parentSlugs = $this->getAllParentCategorySlugs($db, $parentId);

                    if (!empty($parentSlugs)) {
                        // Store as array ordered from top-most parent to immediate parent
                        // Example: ['home-services', 'carpet-cleaning'] for a subsubcategory
                        $customData['parent_category_slugs'] = json_encode(array_values($parentSlugs), JSON_UNESCAPED_SLASHES);
                    }
                }

                // Also ensure category_id, parent_id, and category_name are set if not already present
                if (!isset($customData['category_id'])) {
                    $customData['category_id'] = $categoryId;
                }
                if (!isset($customData['parent_id']) && isset($categoryData[0]['parent_id'])) {
                    $customData['parent_id'] = $categoryData[0]['parent_id'];
                }
                if (!isset($customData['category_name']) && !empty($categoryData[0]['name'])) {
                    $customData['category_name'] = $categoryData[0]['name'];
                }
            }
        }

        // Enrich with service information if service_id is available
        if (!empty($serviceId)) {
            // Get service slug
            $serviceData = $db->table('services')
                ->select('id, slug, title')
                ->where('id', $serviceId)
                ->get()
                ->getResultArray();

            if (!empty($serviceData)) {
                // Add service slug if not already present
                if (!isset($customData['service_slug']) || empty($customData['service_slug'])) {
                    $customData['service_slug'] = $serviceData[0]['slug'] ?? '';
                }
                // Add web_click_type for service-details when service_slug is present
                if (!empty($customData['service_slug'])) {
                    $customData['web_click_type'] = 'service-details';
                }

                // Also ensure service_id is set if not already present
                if (!isset($customData['service_id'])) {
                    $customData['service_id'] = $serviceId;
                }
            }
        }

        // If we have a service_id, we might also want to get the provider and category from the service
        if (!empty($serviceId) && (empty($providerId) || empty($categoryId))) {
            $serviceDetails = $db->table('services')
                ->select('user_id, category_id')
                ->where('id', $serviceId)
                ->get()
                ->getResultArray();

            if (!empty($serviceDetails)) {
                // Get provider information if not already set
                if (empty($providerId) && !empty($serviceDetails[0]['user_id'])) {
                    $serviceProviderId = $serviceDetails[0]['user_id'];
                    $providerData = $db->table('partner_details')
                        ->select('partner_id, company_name, slug')
                        ->where('partner_id', $serviceProviderId)
                        ->get()
                        ->getResultArray();

                    if (!empty($providerData)) {
                        if (!isset($customData['provider_slug']) || empty($customData['provider_slug'])) {
                            $customData['provider_slug'] = $providerData[0]['slug'] ?? '';
                        }
                        // Add web_click_type for provider-details when provider_slug is present
                        if (!empty($customData['provider_slug'])) {
                            $customData['web_click_type'] = 'provider-details';
                        }

                        // Get default provider name
                        $defaultLanguage = get_default_language();
                        $translatedProvider = $db->table('translated_partner_details')
                            ->select('company_name')
                            ->where('partner_id', $serviceProviderId)
                            ->where('language_code', $defaultLanguage)
                            ->get()
                            ->getResultArray();

                        if (!empty($translatedProvider) && !empty($translatedProvider[0]['company_name'])) {
                            $customData['provider_name_default'] = $translatedProvider[0]['company_name'];
                        } else {
                            $customData['provider_name_default'] = $providerData[0]['company_name'] ?? '';
                        }

                        if (!isset($customData['provider_id'])) {
                            $customData['provider_id'] = $serviceProviderId;
                        }
                    }
                }

                // Get category information if not already set
                if (empty($categoryId) && !empty($serviceDetails[0]['category_id'])) {
                    $serviceCategoryId = $serviceDetails[0]['category_id'];
                    $categoryData = $db->table('categories')
                        ->select('id, name, parent_id, slug')
                        ->where('id', $serviceCategoryId)
                        ->get()
                        ->getResultArray();

                    if (!empty($categoryData)) {
                        if (!isset($customData['category_slug']) || empty($customData['category_slug'])) {
                            $customData['category_slug'] = $categoryData[0]['slug'] ?? '';
                        }
                        // Add web_click_type for category when category_slug is present
                        if (!empty($customData['category_slug'])) {
                            $customData['web_click_type'] = 'category';
                        }

                        // If category is a subcategory, get all parent category slugs recursively
                        $parentId = $categoryData[0]['parent_id'] ?? null;
                        if (!empty($parentId) && $parentId != '0') {
                            $parentSlugs = $this->getAllParentCategorySlugs($db, $parentId);
                            // $this->writeLog('info', '[NOTIFICATION_SERVICE] enrichNotificationData: Parent slugs: ' . var_export($parentSlugs, true));
                            if (!empty($parentSlugs)) {
                                // Store as array ordered from top-most parent to immediate parent
                                // Example: ['home-services', 'carpet-cleaning'] for a subsubcategory
                                $customData['parent_category_slugs'] = json_encode(array_values($parentSlugs), JSON_UNESCAPED_SLASHES);
                            }
                        }

                        if (!isset($customData['category_id'])) {
                            $customData['category_id'] = $serviceCategoryId;
                        }
                    }
                }
            }
        }

        // Enrich with blog information if blog_id is available
        if (!empty($blogId)) {
            // Get blog slug
            $blogData = $db->table('blogs')
                ->select('id, slug, title')
                ->where('id', $blogId)
                ->get()
                ->getResultArray();

            if (!empty($blogData)) {
                // Add blog slug if not already present
                if (!isset($customData['blog_slug']) || empty($customData['blog_slug'])) {
                    $customData['blog_slug'] = $blogData[0]['slug'] ?? '';
                }
                // Add web_click_type for blog-details when blog_slug is present
                if (!empty($customData['blog_slug'])) {
                    $customData['web_click_type'] = 'blog-details';
                }

                // Also ensure blog_id is set if not already present
                if (!isset($customData['blog_id'])) {
                    $customData['blog_id'] = $blogId;
                }
            }
        }

        // Ensure user_id, provider_id, and order_id from context are passed to FCM data
        // These are needed for app-side redirections when users are blocked or reported
        if (isset($context['user_id']) && !isset($customData['user_id'])) {
            $customData['user_id'] = $context['user_id'];
        }
        if (isset($context['provider_id']) && !isset($customData['provider_id'])) {
            $customData['provider_id'] = $context['provider_id'];
        }
        if (isset($context['order_id']) && $context['order_id'] !== null && !isset($customData['order_id'])) {
            $customData['order_id'] = $context['order_id'];
        }

        // Include chat metadata fields from context into FCM payload
        // These fields are added in chat message notifications and need to be passed through to FCM
        $chatMetadataFields = [
            'bookingId',
            'bookingStatus',
            'companyName',
            'translatedName',
            'receiverType',
            'providerId',
            'profile',
            'senderId',
            'booking_id' // Legacy key for backward compatibility
        ];

        foreach ($chatMetadataFields as $field) {
            if (isset($context[$field]) && $context[$field] !== null && !isset($customData[$field])) {
                $customData[$field] = $context[$field];
            }
        }

        $db->close();
        return $customData;
    }

    /**
     * Fetch details from database
     * 
     * @param string $table Table name
     * @param array $where Where conditions
     * @param array $select Select fields
     * @return array Result array
     */
    private function fetchDetails(string $table, array $where = [], array $select = ['*']): array
    {
        $db = \Config\Database::connect();
        $builder = $db->table($table);

        if (!empty($select) && !in_array('*', $select)) {
            $builder->select(implode(', ', $select));
        }

        if (!empty($where)) {
            $builder->where($where);
        }

        $result = $builder->get()->getResultArray();
        $db->close();

        return $result;
    }

    /**
     * Make cURL request
     * 
     * @param string $url URL
     * @param string $method HTTP method
     * @param string $data Request data
     * @param array $headers Request headers
     * @return array Result array with body and http_code
     */
    private function curlRequest(string $url, string $method = 'GET', string $data = '', array $headers = []): array
    {
        $ch = curl_init();
        $curlOptions = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => 1,
            CURLOPT_HEADER => 0,
        ];

        if (!empty($headers)) {
            $curlOptions[CURLOPT_HTTPHEADER] = $headers;
        } else {
            $curlOptions[CURLOPT_HTTPHEADER] = ['Content-Type: application/x-www-form-urlencoded'];
        }

        if (strtolower($method) === 'post') {
            $curlOptions[CURLOPT_POST] = 1;
            $curlOptions[CURLOPT_POSTFIELDS] = $data;
        } else {
            $curlOptions[CURLOPT_CUSTOMREQUEST] = $method;
        }

        curl_setopt_array($ch, $curlOptions);

        $body = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        unset($ch);

        return [
            'body' => json_decode($body, true),
            'http_code' => $httpCode,
            'error' => $error
        ];
    }

    /**
     * Store notifications in database for each user
     * 
     * This method stores one notification per user in the notifications table.
     * It stores event_type in the type column and context data for runtime template fetching.
     * Templates will be fetched and translated at runtime in the API based on user's language preference.
     * 
     * @param array $tokens Array of FCM tokens
     * @param string $eventType Event type that triggered this notification (stored in type column)
     * @param array $context Context data (may contain type_id, order_id, image, order_status, etc.)
     * @param array $options Additional options (may contain url, target, notification_type, etc.)
     * @return void
     */
    private function storeNotificationsInDatabase(
        array $tokens,
        string $eventType,
        array $context,
        array $options
    ): void {
        try {
            $db = \Config\Database::connect();

            // 1️⃣ Resolve users (SOURCE OF TRUTH)
            $userIds = [];

            if (!empty($options['user_ids']) && is_array($options['user_ids'])) {
                $userIds = array_values(
                    array_unique(
                        array_filter(array_map('intval', $options['user_ids']))
                    )
                );
            }

            // Fallback only if user_ids are not explicitly provided
            if (empty($userIds) && !empty($tokens)) {
                $users = $db->table('users_fcm_ids uf')
                    ->select('uf.user_id')
                    ->whereIn('uf.fcm_id', $tokens)
                    ->where('uf.status', 1)
                    ->get()
                    ->getResultArray();

                $userIds = array_values(
                    array_unique(
                        array_filter(array_column($users, 'user_id'))
                    )
                );
            }

            if (empty($userIds)) {
                $this->writeLog(
                    'warning',
                    "[STORE_NOTIFICATIONS] No valid user_ids found for event: {$eventType}"
                );
                return;
            }

            // Optional linking IDs
            $orderId = $context['order_id'] ?? ($context['booking_id'] ?? null);
            $typeId  = $context['type_id'] ?? null;

            // 2️⃣ Common payload
            $baseData = [
                'type'       => $eventType,
                'event_type' => 'system_generated',
                'is_readed'  => 0,
            ];

            if (!empty($orderId)) {
                $baseData['order_id'] = (string) $orderId;
            } elseif (!empty($typeId)) {
                $baseData['type_id'] = (string) $typeId;
            }

            if (!empty($context)) {
                $baseData['context_data'] = json_encode($context);
            }

            // 3️⃣ Insert ONCE per user
            foreach ($userIds as $uid) {
                $db->table('notifications')->insert(
                    array_merge($baseData, [
                        'user_id' => (string) $uid,
                    ])
                );
            }

            $db->close();

            $this->writeLog(
                'info',
                "[STORE_NOTIFICATIONS] Stored " . count($userIds) . " notifications for {$eventType}"
            );
        } catch (\Throwable $th) {
            $this->writeLog(
                'error',
                "[STORE_NOTIFICATIONS] Exception: {$th->getMessage()} | Trace: {$th->getTraceAsString()}"
            );
        }
    }
}
