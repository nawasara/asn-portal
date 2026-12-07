<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\Event;
use Nawasara\Notification\Channels\FcmChannel;
use Nawasara\Notification\Events\PushTokenRejected;
use Nawasara\Notification\Exceptions\PermanentNotificationFailure;
use Nawasara\Notification\Services\NotificationPayload;

/**
 * PushSender over nawasara/notification's FcmChannel (for Kisara:
 * KisaraFcmChannel, Vault group `fcm-kisara`),
 * called the same way Hub warga does: the channel's own `send()` with
 * `push_data` and `push_channel` in the payload context.
 *
 * FcmChannel announces a dead token with PushTokenRejected. This class
 * listens, so it can tell "UNREGISTERED" from other permanent refusals
 * without parsing messages. Bind as a singleton (one listener).
 */
class FcmPushSender implements PushSender
{
    /** @var array<string, string> token => FCM error code, for the send in flight */
    private array $rejected = [];

    public function __construct(private readonly FcmChannel $channel)
    {
        Event::listen(PushTokenRejected::class, function (PushTokenRejected $event) {
            $this->rejected[$event->token] = $event->reason;
        });
    }

    public function isReady(): bool
    {
        return $this->channel->isReady();
    }

    public function send(string $token, ?string $title, ?string $body, array $data, ?string $channelId): void
    {
        $payload = new NotificationPayload(
            uuid: (string) \Illuminate\Support\Str::uuid(),
            channel: 'fcm',
            recipient: $token,
            subject: $title,
            body: (string) $body,
            context: array_filter([
                'push_data' => $data,
                'push_channel' => $channelId,
            ], fn ($v) => $v !== null && $v !== []),
        );

        unset($this->rejected[$token]);

        try {
            $this->channel->send($payload);
        } catch (PermanentNotificationFailure) {
            $code = $this->rejected[$token] ?? null;
            throw new PushSendFailed($code !== null ? strtolower($code) : 'rejected', $code !== null);
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'belum dikonfigurasi')) {
                throw new PushNotConfigured('FCM is not configured', 0, $e);
            }
            throw new PushSendFailed('error');
        } catch (\Throwable) {
            throw new PushSendFailed('error');
        } finally {
            unset($this->rejected[$token]);
        }
    }
}
