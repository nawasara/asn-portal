<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Announcements an admin sends to Kisara Mobile inboxes (FR-19), from the
| "Aplikasi Kisara" page.
|
| DB change analysis
|   Structure: one new table, one row per announcement. The text lives here
|     once and is copied into each recipient's inbox row (the inbox is read
|     per ASN and pruned after 30 days, so it cannot point back here for the
|     text). recipient_count is a running total kept by the send job in the
|     same transaction as each batch insert; `cursor` is the last recipient
|     key stored: each send step claims the batch after it under this row's
|     lock and advances it in the same transaction, so a duplicate or
|     re-picked step is a no-op. started_at gives the completed log its
|     duration across steps (millisecond precision).
|   Keys: bigint id (only ever addressed by an admin with kisara-app.manage,
|     AGENTS 10a). target_opd_id is the registry OPD id with no foreign key:
|     nawasara/registry is optional for this package. sent_by and
|     withdrawn_by are users ids, also without a foreign key (an admin
|     removed later must not erase the history).
|   Access paths: the admin list, newest first, 20 per page -> primary key
|     order; the job reads and locks one row by id. No other index.
|   Volume: tens per month, a few hundred per year. No retention: the rows
|     are the record of what was sent (the audit log holds who and why).
|   Migration safety: new table, no lock on any existing table.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nawasara_kisara_app_announcements', function (Blueprint $table) {
            $table->id();
            $table->string('title', 60);
            $table->string('body', 500);
            $table->string('target', 8);
            $table->unsignedBigInteger('target_opd_id')->nullable();
            $table->string('status', 16);
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedBigInteger('cursor')->default(0);
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->timestamp('started_at', 3)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->string('withdraw_reason', 200)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nawasara_kisara_app_announcements');
    }
};
