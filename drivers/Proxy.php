<?php

namespace humhub\modules\fcmPush\drivers;

use humhub\libs\HttpClient;
use humhub\modules\fcmPush\components\SendReport;
use humhub\modules\fcmPush\helpers\MobileAppHelper;
use humhub\modules\fcmPush\models\ConfigureForm;
use humhub\modules\fcmPush\Module;
use Yii;

/**
 * HumHub Push Proxy driver.
 *
 * Delivers notifications to the official HumHub community mobile app (iOS/Android)
 * by forwarding the message payload to the HumHub-managed relay service at
 * https://push.humhub.com. The relay service holds the Firebase credentials for
 * the community app and dispatches FCM messages on the operator's behalf.
 *
 * The operator only needs to register at push.humhub.com and obtain an API key —
 * no Firebase project setup is required for this driver.
 *
 * getSenderId() returns $module->humhubProxySenderId (hardcoded to the HumHub
 * community app's Firebase Sender ID) so that Proxy tokens are stored separately
 * from any custom Fcm tokens in the fcmpush_user table.
 */
class Proxy extends HttpClient implements DriverInterface, SilentMessageDriverInterface
{
    /**
     * Maximum number of tokens sent to the relay in one request. The relay passes at most
     * 500 tokens to Firebase per multicast message anyway. With all tokens of a user in one
     * request, users with many registered devices exceeded the 128 KB request body limit of
     * the relay's web application firewall, and their messages were rejected.
     *
     * @since 2.3.7
     */
    public const MAX_TOKENS_PER_REQUEST = 500;

    public $baseUrl = 'https://push.humhub.com/api/v1';

    public function __construct(private ConfigureForm $config)
    {
        parent::__construct();
    }

    public function createRequest()
    {
        $request = parent::createRequest();
        $request->addHeaders(['Authorization' => 'Bearer ' . $this->config->humhubApiKey]);

        return $request;
    }

    public function processCloudMessage(array $tokens, string $title, string $body, ?string $url, ?string $imageUrl, ?int $notificationCount): SendReport
    {
        return $this->sendCloudMessage([
            'tokens' => $tokens,
            'title' => $title,
            'body' => $body,
            'iconUrl' => $imageUrl,
            'url' => $url,
            'notificationCount' => $notificationCount,
            'baseUrl' => MobileAppHelper::getBaseUrl(),
        ]);
    }

    public function processSilentCloudMessage(array $tokens, ?int $notificationCount): SendReport
    {
        // A silent message carries no title/body, so the relay dispatches a data-only
        // message that only updates the app badge count without showing a notification.
        return $this->sendCloudMessage([
            'tokens' => $tokens,
            'notificationCount' => $notificationCount,
            'baseUrl' => MobileAppHelper::getBaseUrl(),
            'silent' => true,
        ]);
    }

    /**
     * Sends the message in batches of at most {@see MAX_TOKENS_PER_REQUEST} tokens. The result
     * is a success if at least one batch was delivered; it carries the failed tokens of all
     * delivered batches. A failing batch is logged and does not stop the others.
     */
    private function sendCloudMessage(array $data): SendReport
    {
        $delivered = false;
        $failedTokens = [];

        foreach (array_chunk($data['tokens'], static::MAX_TOKENS_PER_REQUEST) as $tokens) {
            $report = $this->sendRequest(['tokens' => $tokens] + $data);
            if ($report->state === SendReport::STATE_SUCCESS) {
                $delivered = true;
                $failedTokens = array_merge($failedTokens, $report->failedTokens);
            }
        }

        return $delivered
            ? new SendReport(SendReport::STATE_SUCCESS, $failedTokens)
            : new SendReport(SendReport::STATE_ERROR);
    }

    /**
     * Sends one request to the relay.
     *
     * @since 2.3.7
     */
    protected function sendRequest(array $data): SendReport
    {
        $response = $this->post('/push', $data)->send();

        if (!$response->isOk || empty($response->data['success'])) {
            Yii::error('Could not send request: ' . print_r($response->data, 1), 'fcm-push');
            return new SendReport(SendReport::STATE_ERROR);
        }

        // The relay returns the tokens Firebase has permanently invalidated (unregistered or
        // malformed), so they can be deleted. Only tokens of this request are accepted.
        $failedTokens = $response->data['failedTokens'] ?? [];
        $failedTokens = is_array($failedTokens) ? array_values(array_intersect($data['tokens'], array_filter($failedTokens, 'is_string'))) : [];

        return new SendReport(SendReport::STATE_SUCCESS, $failedTokens);
    }

    public function isConfigured(): bool
    {
        return (!empty($this->config->humhubApiKey));
    }

    public function getSenderId(): string
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('fcm-push');

        return $module->humhubProxySenderId;
    }
}
