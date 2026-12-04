<?php

namespace Nawasara\AsnPortal\Models\KisaraApp;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One entry in an ASN's Kisara Mobile inbox. `type` is a topic code the app
 * maps to an icon (unknown codes fall back to a generic one). `data` carries
 * deep-link ids only, never sensitive content.
 */
class Notification extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'nawasara_kisara_app_notifications';

    protected $fillable = ['sub', 'type', 'title', 'body', 'data', 'read_at', 'acked_at', 'ack_answer'];

    protected $casts = [
        'data' => 'array',
        'read_at' => 'datetime',
        'acked_at' => 'datetime',
    ];

    public static function retentionDays(): int
    {
        return max(1, (int) config('nawasara-asn-portal.kisara_app.notifications.retention_days', 30));
    }

    /**
     * The caller's own entries inside the retention window. Rows older than
     * that may linger until the daily prune and must not show meanwhile.
     */
    public function scopeInboxOf(Builder $query, string $sub): Builder
    {
        return $query->where('sub', $sub)
            ->where('created_at', '>=', now()->subDays(static::retentionDays()));
    }
}
