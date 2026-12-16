<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| TTE expiry reminder (FR-37b, D-27): an ASN volunteers their NIK so the
| server can read the certificate end date from BSrE's profile endpoint and
| remind them at 30/14/7/1 days.
|
| DB change analysis
|   Structure: one new table, one row per sub, removed entirely when the ASN
|     turns the reminder off. Separate from tte_states so that "off" is a
|     plain DELETE of everything NIK-related.
|     - nik_encrypted: the NIK, encrypted with the app key (Crypt, AES-256-CBC
|       + MAC). Needed for the weekly refresh. Never logged or returned.
|     - nik_last4: last four digits for the masked display, so /home and
|       /tte/status never decrypt.
|     - cert_not_after: latest `berlaku_sampai` (WIB calendar date).
|     - notified_until / notified_days: which reminders went out for which
|       end date (idempotency of the daily job).
|   Keys: bigint id; UNIQUE(sub). No foreign key (sub is a Keycloak id).
|   Access paths:
|     - /home, /tte/status, POST/DELETE /tte/reminder: one row by sub -> unique(sub)
|     - daily reminder job: cert_not_after between today and today+30 -> index(cert_not_after)
|     - weekly refresh: all rows in id order, chunked -> primary key
|   Volume: opt-in, at most one row per ASN (<= ~12k).
|   Writes: single-row upsert/delete by the owner; the jobs update one row at
|     a time (notified_* with a compare-and-set update).
|   Migration safety: new table, no lock on any existing table.
|   Retention and privacy: deleted at once on DELETE /tte/reminder. Rotating
|     APP_KEY makes stored NIKs unreadable: the refresh job then deletes those
|     rows (the ASN must turn the reminder on again). The privacy policy must
|     mention this processing (D-27).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nawasara_kisara_app_tte_reminders', function (Blueprint $table) {
            $table->id();
            $table->uuid('sub')->unique('nawasara_kisara_app_tte_reminders_sub_unique');
            $table->text('nik_encrypted');
            $table->char('nik_last4', 4);
            $table->date('cert_not_after')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->date('notified_until')->nullable();
            $table->string('notified_days', 32)->nullable();
            $table->timestamps();

            $table->index('cert_not_after', 'nawasara_kisara_app_tte_reminders_cert_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nawasara_kisara_app_tte_reminders');
    }
};
