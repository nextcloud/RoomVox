<?php

declare(strict_types=1);

namespace OCA\RoomVox\Controller;

use OCA\RoomVox\AppInfo\Application;
use OCA\RoomVox\AuditLog\AuditLogger;
use OCA\RoomVox\Service\RoomCatalogService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Security\ICrypto;

class SettingsController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private IAppConfig $appConfig,
        private ICrypto $crypto,
        private IUserSession $userSession,
        private IGroupManager $groupManager,
        private RoomCatalogService $catalog,
        private IL10N $l10n,
        private AuditLogger $auditLogger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Get global settings
     */
    public function get(): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null || !$this->groupManager->isAdmin($userId)) {
            return new JSONResponse(['error' => $this->l10n->t('Administrator privileges required')], 403);
        }

        $settings = [
            'defaultAutoAccept' => $this->appConfig->getValueString(Application::APP_ID, 'default_auto_accept', 'false') === 'true',
            'emailEnabled' => $this->appConfig->getValueString(Application::APP_ID, 'email_enabled', 'true') === 'true',
            'showWeekends' => $this->appConfig->getValueString(Application::APP_ID, 'show_weekends', 'true') === 'true',
            'roomTypes' => $this->catalog->getRoomTypes(),
            'facilities' => $this->catalog->getFacilities(),
            'exchangeEnabled' => $this->appConfig->getValueString(Application::APP_ID, 'exchange_enabled', 'false') === 'true',
            'exchangeTenantId' => $this->appConfig->getValueString(Application::APP_ID, 'exchange_tenant_id', ''),
            'exchangeClientId' => $this->appConfig->getValueString(Application::APP_ID, 'exchange_client_id', ''),
            'exchangeClientSecret' => $this->appConfig->getValueString(Application::APP_ID, 'exchange_client_secret', '') !== '' ? '***' : '',
            'exchangeWebhookMaxInlineSync' => (int) $this->appConfig->getValueString(Application::APP_ID, 'exchange_webhook_max_inline_sync', '1'),
            'exchangeWebhookRateLimit' => (int) $this->appConfig->getValueString(Application::APP_ID, 'exchange_webhook_rate_limit', '5'),
        ];

        return new JSONResponse($settings);
    }

    /**
     * Save global settings
     */
    public function save(): JSONResponse {
        $userId = $this->getCurrentUserId();
        if ($userId === null || !$this->groupManager->isAdmin($userId)) {
            return new JSONResponse(['error' => $this->l10n->t('Administrator privileges required')], 403);
        }

        $defaultAutoAccept = $this->request->getParam('defaultAutoAccept');
        if ($defaultAutoAccept !== null) {
            $this->appConfig->setValueString(
                Application::APP_ID,
                'default_auto_accept',
                $defaultAutoAccept ? 'true' : 'false'
            );
        }

        $emailEnabled = $this->request->getParam('emailEnabled');
        if ($emailEnabled !== null) {
            $this->appConfig->setValueString(
                Application::APP_ID,
                'email_enabled',
                $emailEnabled ? 'true' : 'false'
            );
        }

        $showWeekends = $this->request->getParam('showWeekends');
        if ($showWeekends !== null) {
            $this->appConfig->setValueString(
                Application::APP_ID,
                'show_weekends',
                $showWeekends ? 'true' : 'false'
            );
        }

        $changedKeys = [];

        // Exchange settings
        $exchangeEnabled = $this->request->getParam('exchangeEnabled');
        if ($exchangeEnabled !== null) {
            $value = $exchangeEnabled ? 'true' : 'false';
            if ($value !== $this->appConfig->getValueString(Application::APP_ID, 'exchange_enabled', 'false')) {
                $changedKeys[] = 'exchange_enabled';
            }
            $this->appConfig->setValueString(
                Application::APP_ID,
                'exchange_enabled',
                $value
            );
        }

        $exchangeTenantId = $this->request->getParam('exchangeTenantId');
        if ($exchangeTenantId !== null) {
            if ((string)$exchangeTenantId !== $this->appConfig->getValueString(Application::APP_ID, 'exchange_tenant_id', '')) {
                $changedKeys[] = 'exchange_tenant_id';
            }
            $this->appConfig->setValueString(Application::APP_ID, 'exchange_tenant_id', (string)$exchangeTenantId);
        }

        $exchangeClientId = $this->request->getParam('exchangeClientId');
        if ($exchangeClientId !== null) {
            if ((string)$exchangeClientId !== $this->appConfig->getValueString(Application::APP_ID, 'exchange_client_id', '')) {
                $changedKeys[] = 'exchange_client_id';
            }
            $this->appConfig->setValueString(Application::APP_ID, 'exchange_client_id', (string)$exchangeClientId);
        }

        $maxInlineSync = $this->request->getParam('exchangeWebhookMaxInlineSync');
        if ($maxInlineSync !== null) {
            $value = max(0, (int) $maxInlineSync);
            $this->appConfig->setValueString(Application::APP_ID, 'exchange_webhook_max_inline_sync', (string) $value);
        }

        $rateLimit = $this->request->getParam('exchangeWebhookRateLimit');
        if ($rateLimit !== null) {
            $value = max(0, (int) $rateLimit);
            $this->appConfig->setValueString(Application::APP_ID, 'exchange_webhook_rate_limit', (string) $value);
        }

        $exchangeClientSecret = $this->request->getParam('exchangeClientSecret');
        if ($exchangeClientSecret !== null && $exchangeClientSecret !== '' && $exchangeClientSecret !== '***') {
            $this->appConfig->setValueString(
                Application::APP_ID,
                'exchange_client_secret',
                $this->crypto->encrypt($exchangeClientSecret)
            );
            $changedKeys[] = 'exchange_client_secret';
        }

        $roomTypes = $this->request->getParam('roomTypes');
        if ($roomTypes !== null && is_array($roomTypes)) {
            $cleaned = [];
            foreach ($roomTypes as $type) {
                if (!empty($type['id']) && !empty($type['label'])) {
                    $cleaned[] = [
                        'id' => (string)$type['id'],
                        'label' => (string)$type['label'],
                    ];
                }
            }
            $this->appConfig->setValueString(
                Application::APP_ID,
                'room_types',
                json_encode($cleaned)
            );
        }

        $facilities = $this->request->getParam('facilities');
        if ($facilities !== null && is_array($facilities)) {
            $cleaned = [];
            foreach ($facilities as $facility) {
                if (!empty($facility['id']) && !empty($facility['label'])) {
                    $cleaned[] = [
                        'id' => (string)$facility['id'],
                        'label' => (string)$facility['label'],
                    ];
                }
            }
            $this->appConfig->setValueString(
                Application::APP_ID,
                'facilities',
                json_encode($cleaned)
            );
        }

        if ($changedKeys !== []) {
            $this->auditLogger->log('roomvox.settings.updated', 'Settings %s were updated', ['changedKeys' => implode(',', $changedKeys)]);
        }

        return new JSONResponse(['status' => 'ok']);
    }

    private function getCurrentUserId(): ?string {
        $user = $this->userSession->getUser();
        return $user?->getUID();
    }
}
