<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Links an inbox row to the announcement it came from, so withdrawing an
| announcement (FR-19) removes exactly its rows.
|
| DB change analysis
|   Structure: one nullable column on the inbox table; existing rows and
|     every non-announcement row get NULL. A typed column rather than a key
|     in `data`: the withdraw delete must be a plain indexed WHERE, not a
|     JSON path over ~300k rows.
|   Keys: unique(announcement_id, sub). One inbox row per announcement per
|     ASN, enforced by the database: the send job skips subs that already
|     have the row (under the announcement row lock) and a duplicate that
|     slipped past would fail the insert rather than double a row. NULLs are
|     distinct in a unique index, so other notification types are unaffected.
|     No foreign key: rows are deleted in batches by the withdraw job, and a
|     cascade over 12k rows would be one long statement.
|   Access paths:
|     - withdraw: delete where announcement_id = ? limit 1000 -> unique index prefix
|     - send: existing subs of a batch, then insert 1000 -> unique index
|   Volume: ~300k rows (30-day retention); one announcement to everyone
|     adds ~12k rows.
|   Migration safety: ADD COLUMN nullable at the end (instant on MySQL 8 /
|     MariaDB 10.3+), then an online secondary index build on ~300k rows
|     (seconds, no table copy). down() drops both.
|   Retention: follows the inbox row (pruned after 30 days).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nawasara_kisara_app_notifications', function (Blueprint $table) {
            $table->unsignedBigInteger('announcement_id')->nullable();
            $table->unique(['announcement_id', 'sub'], 'nawasara_kisara_app_notifications_announcement_sub_unique');
        });
    }

    public function down(): void
    {
        Schema::table('nawasara_kisara_app_notifications', function (Blueprint $table) {
            $table->dropUnique('nawasara_kisara_app_notifications_announcement_sub_unique');
            $table->dropColumn('announcement_id');
        });
    }
};
