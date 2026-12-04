<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Kisara Mobile push devices: one row per FCM token. A phone belongs to one
| account at a time, so the token is unique across all accounts and
| registering it again for another `sub` moves the row.
|
| bigint, not UUID: internal, never referenced from outside (AGENTS §10a).
| The API addresses a device by the token the app already holds.
|
| fcm_token is varchar(255) with a binary collation: FCM tokens are case
| sensitive, and the default case-insensitive collation would treat two
| distinct tokens as one on the unique index. 255 x 4 bytes fits InnoDB's
| index limit. The binary collation is MySQL/MariaDB only (skipped elsewhere).
|
| Access paths and indexes:
|   - upsert by token                  -> unique(fcm_token)
|   - active devices of one account    -> index(sub, revoked_at)
|   - devices of one Keycloak session  -> index(sub, keycloak_session_id)
|     (revoking a session finds its push devices, FR-17)
|   - "active ASN in 30 days" (FR-21)  -> scan of <= ~15k rows, no index
|
| Revoked devices keep their row (revoked_at) until the same token is
| registered again after a new sign-in. No foreign keys: `sub` is a Keycloak
| id, not a local user. New table, so no lock on any existing table.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nawasara_kisara_app_devices', function (Blueprint $table) {
            $table->id();
            $table->uuid('sub');
            $table->string('nip', 18);
            $token = $table->string('fcm_token', 255);
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $token->collation('utf8mb4_bin');
            }
            $table->string('platform', 16)->default('android');
            $table->unsignedInteger('app_version_code')->nullable();
            $table->string('device_label', 60)->nullable();
            $table->string('keycloak_session_id', 64)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique('fcm_token', 'nawasara_kisara_app_devices_token_unique');
            $table->index(['sub', 'revoked_at'], 'nawasara_kisara_app_devices_sub_revoked_index');
            $table->index(['sub', 'keycloak_session_id'], 'nawasara_kisara_app_devices_sub_session_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nawasara_kisara_app_devices');
    }
};
