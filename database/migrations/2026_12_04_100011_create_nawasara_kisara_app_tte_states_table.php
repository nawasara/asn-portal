<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Cek TTE (FR-36, FR-37): what the server remembers about an ASN's OWN TTE
| account, for the "Status akun TTE saya" screen and the home warning.
|
| DB change analysis
|   Structure: one new table, one row per sub. Two independent facts that
|     share the key and the lifetime: the end date of the ASN's certificate
|     (recorded when they verify a document they signed) and the last own
|     status check. No NIK, email or document is stored (D-21).
|   Keys: bigint id; UNIQUE(sub) (the upsert key). No foreign key: `sub` is a
|     Keycloak id, not a local user.
|   Access paths:
|     - GET /home, POST /tte/status, POST /tte/verify: one row by sub -> unique(sub)
|   Volume: at most one row per ASN who used Cek TTE, <= ~12k rows.
|   Writes: single-row upserts by the ASN's own requests (throttled to 10
|     an hour); the certificate write keeps the later date under a row lock.
|   Migration safety: new table, no lock on any existing table.
|   Retention: kept while the account exists; small and holds no identity.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nawasara_kisara_app_tte_states', function (Blueprint $table) {
            $table->id();
            $table->uuid('sub')->unique('nawasara_kisara_app_tte_states_sub_unique');
            $table->timestamp('cert_not_after')->nullable();
            $table->timestamp('cert_recorded_at')->nullable();
            $table->string('status', 40)->nullable();
            $table->string('status_matched_by', 8)->nullable();
            $table->timestamp('status_checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nawasara_kisara_app_tte_states');
    }
};
