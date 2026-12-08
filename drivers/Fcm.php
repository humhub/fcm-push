<?php

namespace humhub\modules\fcmPush\drivers;

use humhub\modules\fcmPush\components\SendReport;
use humhub\modules\fcmPush\helpers\MobileAppHelper;
use humhub\modules\fcmPush\models\ConfigureForm;
use humhub\modules\fcmPush\Module;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\FirebaseException;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;
use Yii;

/**
 * Direct Firebase Cloud Messaging driver.
 *
 * Used for:
 * - Browser / PWA notifications (web push via the Firebase JS SDK)
 * - Branded mobile apps that ship with the operator's own Firebase project
 *
 * Authentication is handled via a Google Service Account JSON file (stored in
 * ConfigureForm::$json). The kreait/firebase-php SDK is lazily autoloaded from
 * the module's own vendor directory to avoid conflicts with core Composer deps.
 *
 * isConfigured() requires the full set of Firebase credentials: service account JSON,
 * Sender ID, Web API Key, Web App ID, and VAPID key. All five must be non-empty.
 */
class Fcm implements DriverInterface
{
    private ?Messaging $messaging = null;

    public function __construct(private ConfigureForm $config)
    {
    }

    public function processCloudMessage(array $tokens, string $title, string $body, ?string $url, ?string $imageUrl, ?int $notificationCount, ?string $collapseKey = null, ?bool $highPriority = null): SendReport
    {
        Module::registerAutoloader();

        if ($this->messaging === null) {
            $factory = (new Factory())->withServiceAccount($this->config->getJsonAsArray());
            $this->messaging = $factory->createMessaging();
        }

        $message = CloudMessage::new()
            ->withNotification(Notification::create($title, $body)) // $imageUrl is intentionally omitted — including it would show a duplicate logo on branded apps
            ->withAndroidConfig(static::androidConfig($collapseKey, $highPriority, $notificationCount))
            ->withApnsConfig(static::apnsConfig($collapseKey, $highPriority, $notificationCount))
            ->withWebPushConfig(static::webPushConfig($url, $collapseKey, $highPriority))
            ->withData(['url' => $url, 'notification_count' => $notificationCount, 'base_url' => MobileAppHelper::getBaseUrl()]);

        try {
            $report = $this->messaging->sendMulticast($message, $tokens);
        } catch (MessagingException $e) {
            Yii::warning("Messaging Exception: " . print_r($e, 1), 'fcm-push');
            return new SendReport(SendReport::STATE_ERROR);
        } catch (FirebaseException $e) {
            Yii::warning("Firebase Exception: " . print_r($e, 1), 'fcm-push');
            return new SendReport(SendReport::STATE_ERROR);
        }

        $failedTokens = [];
        if ($report->hasFailures()) {
            // Log every failure: sendMulticast() collects per-message errors instead of
            // throwing, so without this, non-token errors (permission denied, FCM API
            // disabled, quota exceeded, …) are dropped and the send looks successful.
            foreach ($report->failures()->getItems() as $failure) {
                $error = $failure->error();
                Yii::warning(
                    'FCM send failure for token "' . $failure->target()->value() . '": '
                    . ($error?->getMessage() ?? 'unknown error'),
                    'fcm-push',
                );
            }

            // Only collect tokens that Firebase has permanently invalidated:
            //   - unknownTokens(): Firebase returned UNREGISTERED (app was uninstalled / token expired)
            //   - invalidTokens(): token is structurally malformed
            //
            // Transient errors (rate limit, server unavailable, device temporarily offline, …)
            // appear in failures() but NOT in these two lists — those tokens must NOT be deleted
            // because the device may be reachable again on the next send.
            $failedTokens = array_merge($report->unknownTokens(), $report->invalidTokens());
        }

        return new SendReport(SendReport::STATE_SUCCESS, $failedTokens);
    }

    /**
     * `collapse_key` (replaces a message still stored for an offline device), the message
     * priority (`high` unless `$highPriority` is false) and the badge count.
     *
     * The OS displays visible messages without running the app's code while it is closed or in the
     * background, so the badge count must also be set OS-side (Android launchers supporting it).
     *
     * @since 2.4.0
     */
    protected static function androidConfig(?string $collapseKey, ?bool $highPriority, ?int $notificationCount = null): array
    {
        $config = ['priority' => $highPriority === false ? 'normal' : 'high'];
        if ($collapseKey !== null && $collapseKey !== '') {
            $config['collapse_key'] = $collapseKey;
        }
        if ($notificationCount !== null) {
            $config['notification'] = ['notification_count' => $notificationCount];
        }

        return $config;
    }

    /**
     * `apns-collapse-id` (a newer notification replaces the displayed one, max. 64 bytes),
     * `apns-priority` (10, immediately, unless `$highPriority` is false, then 5 for power considerations),
     * the sound and the badge count.
     *
     * iOS has no notification channels with a default sound (as Android has), so every visible
     * message must request the sound itself, otherwise it is delivered silently. The badge count is
     * set OS-side for the same reason as on Android, see {@see androidConfig()}.
     *
     * @since 2.4.0
     */
    protected static function apnsConfig(?string $collapseKey, ?bool $highPriority, ?int $notificationCount = null): array
    {
        $headers = ['apns-priority' => $highPriority === false ? '5' : '10'];
        if ($collapseKey !== null && $collapseKey !== '') {
            $headers['apns-collapse-id'] = substr($collapseKey, 0, 64);
        }

        $aps = ['sound' => 'default'];
        if ($notificationCount !== null) {
            $aps['badge'] = $notificationCount;
        }

        return ['headers' => $headers, 'payload' => ['aps' => $aps]];
    }

    /**
     * The click link, the `Urgency` (`high` unless `$highPriority` is false, then `normal`) and the
     * `Topic` (replaces a message still pending in the push service; max. 32 characters of the
     * URL-safe base64 alphabet, so the collapse key is sanitized).
     *
     * @since 2.4.0
     */
    protected static function webPushConfig(?string $url, ?string $collapseKey, ?bool $highPriority): array
    {
        $headers = ['Urgency' => $highPriority === false ? 'normal' : 'high'];
        if ($collapseKey !== null && $collapseKey !== '') {
            $headers['Topic'] = substr(preg_replace('/[^A-Za-z0-9_-]/', '-', $collapseKey), 0, 32);
        }

        return ['fcm_options' => ['link' => $url], 'headers' => $headers];
    }

    public function getSenderId(): string
    {
        return $this->config->senderId;
    }

    public function isConfigured(): bool
    {
        return !empty($this->config->json)
            && !empty($this->config->senderId)
            && !empty($this->config->getJsonParam('project_id'))
            && !empty($this->config->firebaseApiKey)
            && !empty($this->config->firebaseAppId)
            && !empty($this->config->firebaseVapidKey);
    }
}
