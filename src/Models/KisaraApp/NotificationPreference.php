<?php

namespace Nawasara\AsnPortal\Models\KisaraApp;

use Illuminate\Database\Eloquent\Model;

/** A switch the ASN changed. Absent row = the topic default. */
class NotificationPreference extends Model
{
    protected $table = 'nawasara_kisara_app_notification_prefs';

    protected $fillable = ['sub', 'key', 'enabled'];

    protected $casts = ['enabled' => 'boolean'];
}
