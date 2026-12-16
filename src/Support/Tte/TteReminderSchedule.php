<?php

namespace Nawasara\AsnPortal\Support\Tte;

/**
 * When and what the TTE expiry reminder sends (FR-37b, D-27): pushes at 30,
 * 14, 7 and 1 calendar days (WIB) before the certificate end date.
 *
 * Idempotency is stored with the reminder: `notified_until` (the end date
 * the sent list belongs to) and `notified_days` ("30,14"). claim() gives the
 * new pair, or null when that threshold already went out for that date; a
 * renewed certificate (new end date) starts a fresh list.
 */
final class TteReminderSchedule
{
    public const THRESHOLDS = [30, 14, 7, 1];

    public const ROUTE = '/services-launcher/tte';

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    public static function dueThreshold(int $daysLeft): ?int
    {
        return in_array($daysLeft, self::THRESHOLDS, true) ? $daysLeft : null;
    }

    /** Calendar days from today in WIB to a Y-m-d date; negative once past. */
    public static function daysLeft(string $date, \DateTimeInterface $now): int
    {
        $wib = new \DateTimeZone('Asia/Jakarta');
        $today = new \DateTimeImmutable(\DateTimeImmutable::createFromInterface($now)->setTimezone($wib)->format('Y-m-d'), $wib);
        $end = new \DateTimeImmutable($date, $wib);

        return (int) $today->diff($end)->format('%r%a');
    }

    public static function title(int $daysLeft): string
    {
        return $daysLeft === 1 ? 'TTE Anda berakhir besok' : "TTE Anda berakhir {$daysLeft} hari lagi";
    }

    public static function body(string $date): string
    {
        $d = new \DateTimeImmutable($date);

        return 'Perpanjang sertifikat sebelum '.$d->format('j').' '.self::MONTHS[(int) $d->format('n') - 1].' '.$d->format('Y').'.';
    }

    /** @return array{until: string, days: string}|null */
    public static function claim(?string $notifiedUntil, ?string $notifiedDays, string $endDate, int $threshold): ?array
    {
        $sent = $notifiedUntil === $endDate && $notifiedDays !== null && $notifiedDays !== ''
            ? array_map('intval', explode(',', $notifiedDays))
            : [];
        if (in_array($threshold, $sent, true)) {
            return null;
        }
        $sent[] = $threshold;

        return ['until' => $endDate, 'days' => implode(',', $sent)];
    }

    /** What the app shows of a stored NIK: its last four digits. */
    public static function maskedNik(string $lastFour): string
    {
        return str_repeat('•', 12).$lastFour;
    }
}
