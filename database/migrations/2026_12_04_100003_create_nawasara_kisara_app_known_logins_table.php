<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Sign-ins the new-login detector has already seen (FR-14, D-08 a). A LOGIN
| event whose (sub, client_id, network_key) has no row seen in the last 90
| days is "a new device" and notifies the ASN's phones.
|
| DB change analysis
|   Structure: one new table, nothing else altered (no lock on existing
|     tables). 3NF: each row is one fact, "this account signed in to this
|     client from this network, first and last at these times". No raw IP:
|     network_key = HMAC-SHA256 of the /24 (IPv4) or /48 (IPv6) prefix with
|     an app secret (KisaraAppNewLogin::networkKey), so the table cannot be
|     turned back into addresses without that secret.
|   Keys: id bigint; unique(sub, client_id, network_key) is the business rule
|     and the main access path. No foreign key: `sub` is a Keycloak id, and
|     the realm holds staff who never installed the app (they are learned
|     too, so the first notice after install is not a false alarm).
|     client_id varchar(255) = Keycloak's own limit.
|   Access paths:
|     - per run: known rows of the subs in the batch -> unique index prefix (sub)
|     - insert new combination (insertOrIgnore)      -> unique index
|     - refresh last_seen_at of a combination         -> unique index
|     - daily prune, batches of 1000 by age           -> index(last_seen_at)
|   Volume: ~5k ASN x ~3 combinations = ~15k rows; bounded by the 90-day
|     prune. A run touches only the subs of its events (tens).
|   Writes: one insert or update per LOGIN event, single row, no long
|     transaction; the detector runs withoutOverlapping, and the unique key
|     makes a lost race harmless (insertOrIgnore).
|   Migration safety: create table only; additive; down() drops it.
|   Retention: rows not seen for 90 days are deleted daily (KnownLoginCleanup).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nawasara_kisara_app_known_logins', function (Blueprint $table) {
            $table->id();
            $table->uuid('sub');
            $table->string('client_id', 255);
            $table->char('network_key', 64);
            // Explicit defaults: without them MySQL/MariaDB with
            // explicit_defaults_for_timestamp=OFF would add ON UPDATE
            // CURRENT_TIMESTAMP to the first column and rewrite first_seen_at.
            $table->timestamp('first_seen_at')->useCurrent();
            $table->timestamp('last_seen_at')->useCurrent();

            $table->unique(['sub', 'client_id', 'network_key'], 'nawasara_kisara_app_known_logins_combo_unique');
            $table->index('last_seen_at', 'nawasara_kisara_app_known_logins_last_seen_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nawasara_kisara_app_known_logins');
    }
};
