<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\Device;
use Nawasara\AsnPortal\Models\KisaraApp\Notification;
use Nawasara\AsnPortal\Models\KisaraApp\NotificationPreference;
use Nawasara\AsnPortal\Support\KisaraAppDevice;
use Nawasara\AsnPortal\Support\KisaraAppPushPayload;

/**
 * The one door for staff notifications in Kisara Mobile.
 *
 *   send()     inbox row always, then a push to the sub's active devices when
 *              the switch for that topic is on
 *   sendData() data-only push (nothing on screen, no inbox row), for things
 *              like `session.revoked`
 *
 * Neither throws: the event that triggered a notification must not fail
 * because a push could not go out. Sends are synchronous and bounded by the
 * per-account device cap (KisaraAppDevice::MAX_PER_SUB).
 */
class KisaraAppNotifier
{
    public function __construct(private readonly PushSender $sender)
    {
    }

    /**
     * @param  array<string, mixed>  $data  deep-link ids stored on the inbox row; `id` (when present and free of personal data) is the push `id`, else the inbox row id
     * @param  string|null  $exceptSessionId  skip the device registered with this Keycloak session (the phone that caused the event)
     * @return Notification|null  the inbox row, or null when it could not be written
     */
    public function send(string $sub, string $topic, string $title, string $body, array $data = [], ?string $exceptSessionId = null): ?Notification
    {
        $row = null;

        try {
            $row = Notification::create([
                'sub' => $sub,
                'type' => $topic,
                'title' => $title,
                'body' => $body,
                'data' => $data === [] ? null : $data,
            ]);
        } catch (\Throwable $e) {
            Log::error('kisara_app.notification.inbox_failed', ['topic' => KisaraAppPushPayload::pushType($topic), 'error' => $e::class]);
        }

        try {
            $channel = NotificationTopics::channelFor($topic);
            if ($channel === null) {
                Log::warning('kisara_app.notification.unknown_topic', ['topic' => KisaraAppPushPayload::pushType($topic)]);

                return $row;
            }

            if (! NotificationTopics::pushEnabled($topic, $this->storedSwitch($sub, $topic))) {
                return $row;
            }

            $push = KisaraAppPushPayload::forNotification($topic, $title, $body, $data, (string) ($row?->id ?? ''));
            if ($push['scrubbed']) {
                // The sender of this topic put personal data in its text; it never reaches FCM.
                Log::warning('kisara_app.notification.personal_data_scrubbed', ['topic' => KisaraAppPushPayload::pushType($topic)]);
            }
            $this->push($sub, 'notification', $push['title'], $push['body'], $push['data'], $channel, $exceptSessionId);
        } catch (\Throwable $e) {
            Log::error('kisara_app.notification.push_failed', ['topic' => KisaraAppPushPayload::pushType($topic), 'error' => $e::class]);
        }

        return $row;
    }

    /**
     * Silent push to every active device of the account. No inbox row and no
     * switch: this carries instructions to the app, not news for the person.
     *
     * @param  array<string, mixed>  $data
     */
    public function sendData(string $sub, string $type, array $data = []): void
    {
        try {
            $this->push($sub, 'data', null, null, KisaraAppPushPayload::dataOnly($type, $data), null);
        } catch (\Throwable $e) {
            Log::error('kisara_app.notification.push_failed', ['type' => $type, 'error' => $e::class]);
        }
    }

    /** @param array<string, string> $data */
    private function push(string $sub, string $kind, ?string $title, ?string $body, array $data, ?string $channelId, ?string $exceptSessionId = null): void
    {
        $tokens = Device::query()
            ->where('sub', $sub)
            ->whereNull('revoked_at')
            ->when($exceptSessionId !== null, fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('keycloak_session_id')
                ->orWhere('keycloak_session_id', '!=', $exceptSessionId)))
            ->orderByDesc('last_seen_at')->orderByDesc('id')
            ->limit(KisaraAppDevice::MAX_PER_SUB)
            ->pluck('fcm_token')
            ->all();

        PushBatch::run(
            $this->sender,
            Log::channel(),
            $kind,
            $tokens,
            $title,
            $body,
            $data,
            $channelId,
            fn (string $token) => Device::where('fcm_token', $token)->delete(),
        );
    }

    private function storedSwitch(string $sub, string $topic): ?bool
    {
        $enabled = NotificationPreference::query()->where('sub', $sub)->where('key', $topic)->value('enabled');

        return $enabled === null ? null : (bool) $enabled;
    }
}
