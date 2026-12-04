<?php

namespace Nawasara\AsnPortal\Models\KisaraApp;

use Illuminate\Database\Eloquent\Model;

/**
 * A (sub, client, network) combination the new-login detector has seen.
 * `network_key` is a keyed hash of the network prefix, never an address
 * (KisaraAppNewLogin::networkKey). See the migration for the access paths.
 */
class KnownLogin extends Model
{
    public $timestamps = false;

    protected $table = 'nawasara_kisara_app_known_logins';

    protected $fillable = ['sub', 'client_id', 'network_key', 'first_seen_at', 'last_seen_at'];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];
}
