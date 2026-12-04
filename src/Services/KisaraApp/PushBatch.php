<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Psr\Log\LoggerInterface;

/**
 * Sends one message to a bounded list of device tokens and reports what
 * happened. No framework and no database: the sender, the logger and the
 * "forget this token" action are passed in, so it is testable without them.
 *
 * Logs one started and one completed line per batch (count, sent, failed by
 * reason, duration_ms). Tokens and message text are never logged. A provider
 * without credentials skips the batch with a single warning. Never throws.
 */
final class PushBatch
{
    /**
     * @param  list<string>  $tokens
     * @param  array<string, string>  $data
     * @param  callable(string): void  $forgetToken  called for a dead token
     * @return array{count: int, sent: int, failed: array<string, int>, skipped: bool}
     */
    public static function run(
        PushSender $sender,
        LoggerInterface $log,
        string $kind,
        array $tokens,
        ?string $title,
        ?string $body,
        array $data,
        ?string $channelId,
        callable $forgetToken,
    ): array {
        $result = ['count' => count($tokens), 'sent' => 0, 'failed' => [], 'skipped' => false];

        if ($tokens === []) {
            return $result;
        }

        $started = hrtime(true);
        $log->info('kisara_app.push.started', ['kind' => $kind, 'count' => $result['count']]);

        if (! $sender->isReady()) {
            $log->warning('kisara_app.push.skipped', ['kind' => $kind, 'count' => $result['count'], 'reason' => 'not_configured']);
            $result['skipped'] = true;

            return $result;
        }

        foreach ($tokens as $token) {
            try {
                $sender->send($token, $title, $body, $data, $channelId);
                $result['sent']++;
            } catch (PushNotConfigured) {
                $log->warning('kisara_app.push.skipped', ['kind' => $kind, 'count' => $result['count'], 'reason' => 'not_configured']);
                $result['skipped'] = true;
                $result['sent'] = 0;
                $result['failed'] = [];

                return $result;
            } catch (PushSendFailed $e) {
                $result['failed'][$e->reason] = ($result['failed'][$e->reason] ?? 0) + 1;
                if ($e->deadToken) {
                    self::forget($forgetToken, $token, $log);
                }
            } catch (\Throwable) {
                $result['failed']['error'] = ($result['failed']['error'] ?? 0) + 1;
            }
        }

        $log->info('kisara_app.push.completed', [
            'kind' => $kind,
            'count' => $result['count'],
            'sent' => $result['sent'],
            'failed' => $result['failed'],
            'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
        ]);

        return $result;
    }

    private static function forget(callable $forgetToken, string $token, LoggerInterface $log): void
    {
        try {
            $forgetToken($token);
        } catch (\Throwable) {
            $log->warning('kisara_app.push.forget_failed');
        }
    }
}
