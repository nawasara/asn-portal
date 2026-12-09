<?php

namespace Nawasara\AsnPortal\Models\KisaraApp;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One sign-in approval request (FR-27). See the migration for the access
 * paths. `number` is what the browser shows: it never leaves the API towards
 * the app (the app gets `choices` only). Change `status` only through
 * LoginApprovals, which updates conditionally on `pending`.
 */
class LoginApproval extends Model
{
    use HasUlids;

    protected $table = 'nawasara_kisara_app_login_approvals';

    protected $fillable = ['sub', 'client_id', 'number', 'choices', 'status', 'reason', 'ip_city', 'browser', 'os', 'started_pause', 'expires_at', 'resolved_at', 'consumed_at'];

    protected $hidden = ['number'];

    protected $casts = [
        'number' => 'integer',
        'choices' => 'array',
        'started_pause' => 'boolean',
        'expires_at' => 'datetime',
        'resolved_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];
}
