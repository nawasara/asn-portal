<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

/**
 * Seam between the notifier and the push provider. The container binds this
 * to FcmPushSender over KisaraFcmChannel: the app's own Firebase project,
 * Vault group `fcm-kisara` (T-42). Hub warga keeps its own `fcm` channel.
 */
interface PushSender
{
    /** True when credentials are in place. False means every send would fail. */
    public function isReady(): bool;

    /**
     * Send one message to one device token. A null title and body make a data
     * message that shows nothing on screen.
     *
     * @param  array<string, string>  $data  string values only
     *
     * @throws PushNotConfigured when the provider has no credentials
     * @throws PushSendFailed for any other refusal or outage
     */
    public function send(string $token, ?string $title, ?string $body, array $data, ?string $channelId): void;
}
