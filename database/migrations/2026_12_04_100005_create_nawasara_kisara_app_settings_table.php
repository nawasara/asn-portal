<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Admin-editable settings of the Kisara mobile app (minimum and recommended
| version code, support URL), edited on "Aplikasi Kisara".
|
| Own table instead of nawasara/core's settings store: this package does not
| depend on nawasara/core, and adding that dependency for three keys would
| tie its release to core's. Config/env stays the fallback default: no row
| means "use config".
|
| DB change analysis
|   Structure: new key-value table, at most 3 rows. A key-value shape fits
|     because the keys are few, fixed in code (Support\KisaraAppSettingsRules)
|     and never joined or filtered by value.
|   Keys: unique(key) is the only access path (read all rows, write by key).
|   Volume: 3 rows forever. Reads are cached 60 s and dropped on save.
|   Writes: one short transaction per admin save, rare.
|   Migration safety: new table, no lock on any existing table.
|   Audit: every change is also written to the activity log (old, new,
|     reason, who), so the row itself keeps only the current value.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nawasara_kisara_app_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64);
            $table->text('value')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique('key', 'nawasara_kisara_app_settings_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nawasara_kisara_app_settings');
    }
};
