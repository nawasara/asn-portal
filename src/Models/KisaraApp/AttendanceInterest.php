<?php

namespace Nawasara\AsnPortal\Models\KisaraApp;

use Illuminate\Database\Eloquent\Model;

/**
 * One ASN who asked to be told when attendance is ready (FR-26). Only
 * `created_at`: a row is never updated, cancelling deletes it. See the
 * migration for the access paths.
 */
class AttendanceInterest extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'nawasara_kisara_app_attendance_interests';

    protected $fillable = ['sub'];
}
