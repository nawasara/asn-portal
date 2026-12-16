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
 * The two date rules and the date fields apply only with $withCertificate
 * (config kisara_app.tte.record_own_certificate, D-25, off by default).
 * Off: cert_not_after, cert_recorded_at and days_left are null and only the
 * status warns.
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
     * @param  array{status?: ?string, status_checked_at?: mixed, cert_not_after?: mixed, cert_recorded_at?: mixed}|null  $state  stored row
     * @return array{status: ?string, status_checked_at: ?string, cert_not_after: ?string, cert_recorded_at: ?string, days_left: ?int, warn: ?string, warn_key: ?string, refresh_due: bool}|null
     */
    public static function block(?array $state, \DateTimeImmutable $now, bool $withCertificate): ?array
    {
        if ($state === null) {
            return null;
        }

        $status = is_string($state['status'] ?? null) ? $state['status'] : null;
        $checkedAt = self::instant($state['status_checked_at'] ?? null);
        $notAfter = $withCertificate ? self::instant($state['cert_not_after'] ?? null) : null;
        if ($status === null && $notAfter === null) {
            return null;
        }

        $daysLeft = $notAfter === null ? null : self::calendarDays($now, $notAfter);
        $renewedSince = $status === 'ISSUE' && $checkedAt !== null && $notAfter !== null && $checkedAt > $notAfter;

        $warn = match (true) {
            $status === 'REVOKE' => 'revoked',
            $status === 'SUSPEND' => 'suspended',
            $status === 'EXPIRED' => 'expired',
            $notAfter !== null && $notAfter <= $now && ! $renewedSince => 'expired',
            $notAfter !== null && $notAfter > $now && $daysLeft <= self::EXPIRING_DAYS => 'expiring_soon',
            default => null,
        };

        return [
            'status' => $status,
            'status_checked_at' => TteValues::iso($checkedAt),
            'cert_not_after' => TteValues::iso($notAfter),
            'cert_recorded_at' => $withCertificate ? TteValues::iso(self::instant($state['cert_recorded_at'] ?? null)) : null,
            'days_left' => $daysLeft,
            'warn' => $warn,
            // Changes when the situation changes, so a card the ASN closed
            // comes back for a new reason but not every day.
            'warn_key' => $warn === null ? null : $warn.':'.(TteValues::iso($notAfter) ?? '').':'.($status ?? ''),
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

    private static function calendarDays(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $wib = new \DateTimeZone('Asia/Jakarta');
        $a = new \DateTimeImmutable($from->setTimezone($wib)->format('Y-m-d'), $wib);
        $b = new \DateTimeImmutable($to->setTimezone($wib)->format('Y-m-d'), $wib);

        return (int) $a->diff($b)->format('%r%a');
    }

    private static function shortDate(string $iso): string
    {
        $date = (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('Asia/Jakarta'));

        return $date->format('j').' '.self::MONTHS[(int) $date->format('n') - 1];
    }
}
