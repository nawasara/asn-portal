<?php

namespace Nawasara\AsnPortal\Support;

use Nawasara\AsnPortal\Services\KisaraApp\NotificationTopics;

/**
 * Pure: raw aggregate rows to the numbers the "Aplikasi Kisara" usage
 * section shows (FR-21). Input is counts only; there is no per-ASN row
 * anywhere in or out of this class.
 */
final class KisaraAppUsagePresenter
{
    /** Types the inbox can hold that are not user-facing switches. */
    private const EXTRA_LABELS = [
        'security.credential_changed' => 'Kredensial akun diubah',
        'security.login_approval' => 'Persetujuan masuk ditolak atau dijeda',
        'mail.new' => 'Email baru',
        'test' => 'Kabar uji',
    ];

    /**
     * @param  array{total: int|string|null, active: int|string|null}  $devices  device counts (active = not revoked)
     * @param  int|string|null  $activeAsn  distinct sub seen within the window
     * @param  list<array{type: string, total: int|string, unread: int|string|null}>  $types  notifications in the window, per type
     * @param  int|string|null  $attendanceInterest  ASN who asked to hear when attendance is ready (FR-26), a total only
     * @return array{devices: array{active: int, revoked: int, total: int}, active_asn: int, attendance_interest: int, notifications: array{total: int, unread: int, unread_share: ?int, by_type: list<array{type: string, label: string, total: int, unread: int}>}}
     */
    public static function present(array $devices, int|string|null $activeAsn, array $types, int|string|null $attendanceInterest = 0): array
    {
        $total = (int) ($devices['total'] ?? 0);
        $active = min($total, (int) ($devices['active'] ?? 0));

        $byType = [];
        foreach ($types as $row) {
            $count = (int) $row['total'];
            $byType[] = [
                'type' => (string) $row['type'],
                'label' => self::label((string) $row['type']),
                'total' => $count,
                'unread' => min($count, (int) ($row['unread'] ?? 0)),
            ];
        }
        usort($byType, fn (array $a, array $b) => [$b['total'], $a['type']] <=> [$a['total'], $b['type']]);

        $sent = array_sum(array_column($byType, 'total'));
        $unread = array_sum(array_column($byType, 'unread'));

        return [
            'devices' => ['active' => $active, 'revoked' => $total - $active, 'total' => $total],
            'active_asn' => (int) $activeAsn,
            'attendance_interest' => (int) $attendanceInterest,
            'notifications' => [
                'total' => $sent,
                'unread' => $unread,
                'unread_share' => $sent > 0 ? (int) round($unread / $sent * 100) : null,
                'by_type' => $byType,
            ],
        ];
    }

    public static function label(string $type): string
    {
        return NotificationTopics::TOPICS[$type]['label'] ?? self::EXTRA_LABELS[$type] ?? $type;
    }
}
