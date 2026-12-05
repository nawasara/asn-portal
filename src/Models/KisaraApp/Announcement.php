<?php

namespace Nawasara\AsnPortal\Models\KisaraApp;

use Illuminate\Database\Eloquent\Model;

/**
 * One admin announcement to Kisara Mobile inboxes (FR-19). The text is
 * copied into each recipient's inbox row; this row keeps the send state,
 * the running recipient count and the resume cursor of the send job. Rules
 * and status values: Support\KisaraAppAnnouncement.
 */
class Announcement extends Model
{
    protected $table = 'nawasara_kisara_app_announcements';

    protected $fillable = [
        'title', 'body', 'target', 'target_opd_id', 'status', 'recipient_count', 'cursor',
        'sent_by', 'started_at', 'completed_at', 'withdrawn_by', 'withdrawn_at', 'withdraw_reason',
    ];

    protected $casts = [
        'target_opd_id' => 'integer',
        'recipient_count' => 'integer',
        'cursor' => 'integer',
        'sent_by' => 'integer',
        'withdrawn_by' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'withdrawn_at' => 'datetime',
    ];
}
