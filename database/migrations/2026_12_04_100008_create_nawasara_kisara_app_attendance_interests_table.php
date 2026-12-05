<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| ASN who tapped "Kabari saya saat siap" on the attendance teaser of the
| Kisara mobile app (FR-26, D-13). One row per account; cancelling deletes
| the row. Only the total is ever shown (Aplikasi Kisara usage section).
|
| DB change analysis
|   Structure: one new table, nothing else altered. Each row is one fact,
|     "this account wants to hear when attendance is ready, since then".
|     No NIP or name: `sub` is enough to address the account later
|     (announcement audience, T-36).
|   Keys: id bigint; unique(sub) is the business rule (idempotent PUT via
|     insertOrIgnore) and the only lookup path. No foreign key: `sub` is a
|     Keycloak id, not a local user.
|   Access paths:
|     - /me: does this sub have a row       -> unique(sub)
|     - PUT: insertOrIgnore by sub          -> unique(sub)
|     - DELETE: delete where sub            -> unique(sub)
|     - usage: COUNT(*), cached 10 minutes  -> index scan of <= ~12k rows
|   Volume: at most one row per ASN (~12k), never grows past that.
|   Writes: single-row, no transaction needed, no hot row.
|   Migration safety: new table, no lock on any existing table.
|   Retention: rows stay while the teaser is switched off (the interest is
|     kept for when attendance ships); the ASN deletes their own row by
|     cancelling.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nawasara_kisara_app_attendance_interests', function (Blueprint $table) {
            $table->id();
            $table->uuid('sub');
            $table->timestamp('created_at')->nullable();

            $table->unique('sub', 'nawasara_kisara_app_attendance_interests_sub_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nawasara_kisara_app_attendance_interests');
    }
};
