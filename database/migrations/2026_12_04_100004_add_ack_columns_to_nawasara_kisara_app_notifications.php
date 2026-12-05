<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| The ASN's answer to a security notice ("Ini saya" / "Bukan saya"),
| POST /kisara-app/notifications/{id}/ack.
|
| DB change analysis
|   Structure: two nullable columns on the inbox table; existing rows get
|     NULL (= not answered). Typed columns rather than a key in `data`:
|     `data` is the deep-link blob the app reads back, and "not answered in
|     7 days" (AttentionBuilder) must be a plain WHERE, not a JSON path.
|   Keys: ack_answer holds 'mine' or 'not_mine' (checked at the endpoint);
|     no CHECK constraint so a later answer value needs no DDL.
|   Access paths: AttentionBuilder counts per sub, type security.new_login,
|     created in the last 7 days, acked_at NULL -> existing index
|     (sub, created_at) narrows to the ASN's ~60 rows; no new index.
|   Volume: ~300k rows (30-day retention); the columns add a few bytes each.
|   Migration safety: ADD COLUMN, nullable, no default, at the end of the
|     table: an instant/online change on MySQL 8 and MariaDB 10.3+, no table
|     copy, no backfill. down() drops both columns.
|   Retention: follows the inbox row (deleted with it after 30 days).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nawasara_kisara_app_notifications', function (Blueprint $table) {
            $table->timestamp('acked_at')->nullable();
            $table->string('ack_answer', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nawasara_kisara_app_notifications', function (Blueprint $table) {
            $table->dropColumn(['acked_at', 'ack_answer']);
        });
    }
};
