<?php

namespace Nawasara\AsnPortal\Support\Tte;

/**
 * The TTE part of GET /kisara-app/home (FR-37): the compact `tte` block and
 * its "Perlu perhatian" item, from what the server knows about the ASN's own
 * account (last status check, certificate end date recorded from a document
 * they signed). Pure; days are counted in WIB calendar days.
 *
 * warn, in priority order:
 *   revoked / suspended / expired  last status check said REVOKE / SUSPEND / EXPIRED
 *   expired                        recorded end date has passed, and no ISSUE
 *                                  check since then (an ISSUE after it means renewed)
 *   expiring_soon                  recorded end date within EXPIRING_DAYS
 *
 * The end date (`cert_not_after`, a WIB calendar date Y-m-d) comes from the
 * ASN's reminder (FR-37b, D-27: BSrE profile, refreshed weekly) or, only
 * with $withOwnCertificate (D-25, off by default), from a document they
 * signed. Without either, the date fields are null and only the status warns.
 */
final class TteHomeState
{
    public const EXPIRING_DAYS = 30;

    /** The app refreshes the stored status in the background at most this often. */
    public const REFRESH_HOURS = 24;

    public const KIND = 'tte_warning';

    public const ROUTE = '/services-launcher/tte';

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    /**
     * @param  array{status?: ?string, status_checked_at?: mixed, cert_not_after?: mixed, cert_recorded_at?: mixed}|null  $state  stored own state
     * @param  array{cert_not_after?: ?string, checked_at?: mixed, nik_last4?: ?string}|null  $reminder  stored reminder (FR-37b), the D-27 date source
     * @return array{status: ?string, status_checked_at: ?string, cert_not_after: ?string, cert_recorded_at: ?string, days_left: ?int, reminder: bool, warn: ?string, warn_key: ?string, refresh_due: bool}|null
     */
    public static function block(?array $state, ?array $reminder, \DateTimeImmutable $now, bool $withOwnCertificate): ?array
    {
        $status = is_string($state['status'] ?? null) ? $state['status'] : null;
        $checkedAt = self::instant($state['status_checked_at'] ?? null);

        // The end date as a WIB calendar date: from the reminder (BSrE
        // profile, D-27) first, else from the ASN's own document (D-25).
        if ($reminder !== null) {
            $endDate = self::wibDate($reminder['cert_not_after'] ?? null);
            $recordedAt = self::instant($reminder['checked_at'] ?? null);
        } elseif ($withOwnCertificate) {
            $endDate = self::wibDate($state['cert_not_after'] ?? null);
            $recordedAt = self::instant($state['cert_recorded_at'] ?? null);
        } else {
            $endDate = null;
            $recordedAt = null;
        }

        if ($status === null && $endDate === null && $reminder === null) {
            return null;
        }

        $daysLeft = $endDate === null ? null : self::calendarDays($now, $endDate);
        $renewedSince = $status === 'ISSUE' && $checkedAt !== null && $endDate !== null
            && $checkedAt->setTimezone(new \DateTimeZone('Asia/Jakarta'))->format('Y-m-d') > $endDate;

        $warn = match (true) {
            $status === 'REVOKE' => 'revoked',
            $status === 'SUSPEND' => 'suspended',
            $status === 'EXPIRED' => 'expired',
            $daysLeft !== null && $daysLeft < 0 && ! $renewedSince => 'expired',
            $daysLeft !== null && $daysLeft >= 0 && $daysLeft <= self::EXPIRING_DAYS => 'expiring_soon',
            default => null,
        };

        return [
            'status' => $status,
            'status_checked_at' => TteValues::iso($checkedAt),
            'cert_not_after' => $endDate,
            'cert_recorded_at' => TteValues::iso($recordedAt),
            'days_left' => $daysLeft,
            'reminder' => $reminder !== null,
            'warn' => $warn,
            // Changes when the situation changes, so a card the ASN closed
            // comes back for a new reason but not every day.
            'warn_key' => $warn === null ? null : $warn.':'.($endDate ?? '').':'.($status ?? ''),
            'refresh_due' => $checkedAt !== null && $checkedAt <= $now->modify('-'.self::REFRESH_HOURS.' hours'),
        ];
    }

    /**
     * Same item shape as the other home items (AttentionBuilder).
     *
     * @param  array<string, mixed>|null  $block  block()
     * @return array{kind: string, title: string, body: string, action: array{route: string, label: string}}|null
     */
    public static function attentionItem(?array $block): ?array
    {
        $warn = $block['warn'] ?? null;
        if ($warn === null) {
            return null;
        }

        [$title, $body] = match ($warn) {
            'revoked' => ['Sertifikat TTE dicabut', 'Hubungi admin TTE OPD atau Diskominfo.'],
            'suspended' => ['Akun TTE ditangguhkan', 'Hubungi admin TTE OPD atau Diskominfo.'],
            'expired' => ['Sertifikat TTE sudah berakhir', 'Ajukan pembaruan ke admin TTE OPD atau Diskominfo.'],
            default => [
                $block['days_left'] === 0 ? 'TTE Anda berakhir hari ini' : 'TTE Anda berakhir '.$block['days_left'].' hari lagi',
                'Perbarui sertifikat sebelum '.self::shortDate((string) $block['cert_not_after']).'.',
            ],
        };

        return ['kind' => self::KIND, 'title' => $title, 'body' => $body, 'action' => ['route' => self::ROUTE, 'label' => 'Cek TTE']];
    }

    private static function instant(mixed $value): ?\DateTimeImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'));
        }
        if (is_string($value) && $value !== '' && ! str_contains($value, 'T')) {
            // A database timestamp without zone is stored in UTC.
            $value = str_replace(' ', 'T', $value).'+00:00';
        }

        return TteValues::date($value);
    }

    /** Calendar days from today (WIB) to a Y-m-d date; negative once past. */
    private static function calendarDays(\DateTimeImmutable $from, string $date): int
    {
        return TteReminderSchedule::daysLeft($date, $from);
    }

    /** A Y-m-d date stays as is; an instant becomes its WIB calendar date. */
    private static function wibDate(mixed $value): ?string
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $value;
        }
        $instant = self::instant($value);

        return $instant?->setTimezone(new \DateTimeZone('Asia/Jakarta'))->format('Y-m-d');
    }

    private static function shortDate(string $ymd): string
    {
        $date = new \DateTimeImmutable($ymd, new \DateTimeZone('Asia/Jakarta'));

        return $date->format('j').' '.self::MONTHS[(int) $date->format('n') - 1];
    }
}
