<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Support\KisaraAppSettingsRules as Rules;

/**
 * Effective Kisara app settings: database row first, config/env second.
 *
 * Reads are cached for CACHE_TTL seconds and dropped on save, so /me and
 * /public/config do not hit the table on every call. Writes go through
 * save(), which audits every change in the activity log in the same
 * transaction: no audit row, no change.
 */
class AppSettings
{
    public const TABLE = 'nawasara_kisara_app_settings';

    public const CACHE_KEY = 'nawasara-asn-portal:kisara-app-settings';

    public const CACHE_TTL = 60;

    public const LOG_NAME = 'kisara-app-settings';

    /** @return array<string, array{value: int|string|bool, source: string}> */
    public function all(): array
    {
        return Rules::resolve($this->stored(), (array) config('nawasara-asn-portal.kisara_app', []));
    }

    public function minVersionCode(): int
    {
        return (int) $this->all()[Rules::MIN_VERSION]['value'];
    }

    public function recommendedVersionCode(): int
    {
        return (int) $this->all()[Rules::RECOMMENDED_VERSION]['value'];
    }

    public function supportUrl(): string
    {
        return (string) $this->all()[Rules::SUPPORT_URL]['value'];
    }

    /**
     * Save the three values. Only values that differ from the current
     * effective value are written (an unchanged one keeps its source).
     *
     * @param  array<string, mixed>  $input  keyed by Rules::KEYS, already validated
     * @return array<string, array{old: int|string, new: int|string}> what changed
     *
     * @throws \InvalidArgumentException when the input does not pass the rules
     */
    public function save(array $input, string $reason, ?int $userId): array
    {
        if (Rules::validate($input, $reason) !== []) {
            throw new \InvalidArgumentException('Kisara app settings failed validation.');
        }

        $current = $this->all();
        $new = [
            Rules::MIN_VERSION => Rules::parseVersion($input[Rules::MIN_VERSION]),
            Rules::RECOMMENDED_VERSION => Rules::parseVersion($input[Rules::RECOMMENDED_VERSION]),
            Rules::SUPPORT_URL => (string) $input[Rules::SUPPORT_URL],
        ];

        $changes = [];
        foreach ($new as $key => $value) {
            if ($current[$key]['value'] !== $value) {
                $changes[$key] = ['old' => $current[$key]['value'], 'new' => $value];
            }
        }

        if ($changes === []) {
            return [];
        }

        $this->persist($changes, array_map('strval', array_intersect_key($new, $changes)), $reason, $userId);

        return $changes;
    }

    public function attendanceTeaser(): bool
    {
        return $this->all()[Rules::ATTENDANCE_TEASER]['value'] === true;
    }

    /**
     * Turn the attendance teaser (FR-26) on or off. Same audit and reason
     * rule as save(); saved on its own so a switch flip never re-saves the
     * version gate.
     *
     * @return bool false when the switch already had that value (nothing written)
     *
     * @throws \InvalidArgumentException when the reason does not pass the rules
     */
    public function saveAttendanceTeaser(bool $on, string $reason, ?int $userId): bool
    {
        if (Rules::validateReason($reason) !== null) {
            throw new \InvalidArgumentException('Kisara app settings failed validation.');
        }

        $old = $this->attendanceTeaser();
        if ($old === $on) {
            return false;
        }

        $this->persist(
            [Rules::ATTENDANCE_TEASER => ['old' => $old, 'new' => $on]],
            [Rules::ATTENDANCE_TEASER => $on ? '1' : '0'],
            $reason,
            $userId,
        );

        return true;
    }

    /** Sign-in approval mode (FR-27): off, pilot or all. */
    public function loginApprovalMode(): string
    {
        return (string) $this->all()[Rules::LOGIN_APPROVAL]['value'];
    }

    /**
     * Set the sign-in approval mode (FR-27). Same audit and reason rule as
     * the other switches; saved on its own.
     *
     * @return bool false when the mode already had that value (nothing written)
     *
     * @throws \InvalidArgumentException when the mode or the reason does not pass the rules
     */
    public function saveLoginApproval(string $mode, string $reason, ?int $userId): bool
    {
        if (Rules::parseLoginApprovalMode($mode) === null || Rules::validateReason($reason) !== null) {
            throw new \InvalidArgumentException('Kisara app settings failed validation.');
        }

        $old = $this->loginApprovalMode();
        if ($old === $mode) {
            return false;
        }

        $this->persist([Rules::LOGIN_APPROVAL => ['old' => $old, 'new' => $mode]], [Rules::LOGIN_APPROVAL => $mode], $reason, $userId);

        return true;
    }

    /**
     * Write the changed rows and their audit entry in one transaction.
     *
     * @param  array<string, array{old: mixed, new: mixed}>  $changes  for the audit
     * @param  array<string, string>  $values  stored value per changed key
     */
    private function persist(array $changes, array $values, string $reason, ?int $userId): void
    {
        $started = hrtime(true);
        Log::info('kisara_app.settings update started', ['keys' => array_keys($changes), 'user_id' => $userId]);

        try {
            // Forgotten on both sides of the write, like KisaraAccess::setFlag.
            Cache::forget(self::CACHE_KEY);
            DB::transaction(function () use ($changes, $values, $reason, $userId) {
                foreach ($values as $key => $value) {
                    $now = now();
                    DB::table(self::TABLE)->upsert(
                        [['key' => $key, 'value' => $value, 'updated_by' => $userId, 'created_at' => $now, 'updated_at' => $now]],
                        ['key'],
                        ['value', 'updated_by', 'updated_at'],
                    );
                }

                // Not swallowed: a change without its audit row is not allowed.
                activity(self::LOG_NAME)
                    ->causedBy($userId ? \Illuminate\Support\Facades\Auth::user() : null)
                    ->event('updated')
                    ->withProperties(['changes' => $changes, 'reason' => trim($reason)])
                    ->log('Pengaturan aplikasi Kisara diubah');
            });
        } catch (\Throwable $e) {
            Log::error('kisara_app.settings update failed', ['error' => $e::class, 'user_id' => $userId]);
            throw $e;
        } finally {
            Cache::forget(self::CACHE_KEY);
        }

        Log::info('kisara_app.settings update completed', [
            'keys' => array_keys($changes),
            'user_id' => $userId,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1e6),
        ]);
    }

    /** @return array<string, string|null> */
    private function stored(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, fn () => DB::table(self::TABLE)->pluck('value', 'key')->all());
        } catch (\Throwable $e) {
            // Table missing (migration not run yet) or DB down: the app must
            // still get its config default rather than a 500 on /me.
            Log::warning('kisara_app.settings read failed, using config', ['error' => $e::class]);

            return [];
        }
    }
}
