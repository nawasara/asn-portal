<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Cek TTE usage statistics (FR-38): one row per document verification or
| account status check, from the app or the admin page.
|
| DB change analysis
|   Structure: one new append-only table: kind (verify|status), source
|     (app|admin), outcome (conclusion, status or error code), duration.
|     Deliberately no sub, NIK, email or document: the admin page shows
|     totals only.
|   Keys: bigint id. No foreign keys.
|   Access paths:
|     - admin summary: rows of the last 14 days       -> index(created_at)
|     - daily prune of rows older than 90 days       -> index(created_at)
|   Volume: bounded by the throttles (20 an hour per ASN); realistically a
|     few hundred rows a day, <= ~50k rows with the 90-day prune.
|   Writes: single inserts, no updates, no hot rows.
|   Migration safety: new table, no lock on any existing table.
|   Retention: 90 days (TteUsage::RETENTION_DAYS), deleted daily in batches.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nawasara_kisara_app_tte_checks', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 8);
            $table->string('source', 8);
            $table->string('outcome', 40);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamp('created_at')->nullable();

            $table->index('created_at', 'nawasara_kisara_app_tte_checks_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nawasara_kisara_app_tte_checks');
    }
};
