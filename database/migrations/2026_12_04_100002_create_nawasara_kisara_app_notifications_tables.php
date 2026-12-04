<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Kisara Mobile notification inbox and per-topic switches.
|
| DB change analysis
|   Structure: two new tables, no change to existing ones (no lock risk).
|     notifications: one row per event per ASN, written whatever the push
|     switches say (the inbox is where a muted or missed notice is re-read).
|     `data` is a JSON blob of deep-link ids only; the content columns stay
|     typed. prefs: sparse, a row exists only after the ASN changed a switch,
|     so a changed default reaches everyone who never touched it.
|   Keys: notifications.id is a UUID (the app sends it back in
|     PATCH /{id}/read, so it is referenced from outside, AGENTS 10a); every
|     query is still scoped by `sub`. prefs: unique(sub, key). No foreign
|     keys: `sub` is a Keycloak id, not a local user.
|   Access paths:
|     - list newest first per ASN       -> index(sub, created_at)
|     - unread count per ASN            -> index(sub, read_at)
|     - retention delete, batches of 1000 by age -> index(created_at)
|     - prefs of one ASN                -> unique(sub, key) (prefix sub)
|   Volume: ~5k active ASN x ~2 notices/day x 30 days = ~300k rows; prefs
|     are at most ~10 rows per ASN. Both indexes on sub keep the list and
|     count to the ASN's own ~60 rows.
|   Writes: the prune deletes in batches of 1000 so no long transaction.
|   Retention: notifications older than retention_days are deleted daily.
|
| The pref `key` is varchar(270): `mail.new:` plus a mailbox address (max 254).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nawasara_kisara_app_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('sub');
            $table->string('type', 40);
            $table->string('title', 255);
            $table->text('body');
            $table->json('data')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['sub', 'created_at'], 'nawasara_kisara_app_notifications_sub_created_index');
            $table->index(['sub', 'read_at'], 'nawasara_kisara_app_notifications_sub_read_index');
            $table->index('created_at', 'nawasara_kisara_app_notifications_created_index');
        });

        Schema::create('nawasara_kisara_app_notification_prefs', function (Blueprint $table) {
            $table->id();
            $table->uuid('sub');
            $table->string('key', 270);
            $table->boolean('enabled');
            $table->timestamps();

            $table->unique(['sub', 'key'], 'nawasara_kisara_app_notification_prefs_sub_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nawasara_kisara_app_notification_prefs');
        Schema::dropIfExists('nawasara_kisara_app_notifications');
    }
};
