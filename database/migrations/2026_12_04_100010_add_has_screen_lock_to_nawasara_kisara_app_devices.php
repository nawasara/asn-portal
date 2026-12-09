<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Whether the phone has a screen lock (FR-27): sign-in approval is offered
| only to phones that can confirm with fingerprint or screen lock (D-16).
|
| DB change analysis
|   Structure: one nullable column. Null = the app did not say (every build
|     before sign-in approval), which counts as "no lock" (fail closed).
|     Existing rows get null and are refreshed on the next app open.
|   Access paths: read together with the sub's active devices, already
|     served by index(sub, revoked_at); no new index.
|   Migration safety: adding a nullable column without default is an
|     instant/in-place change on MySQL 8 / MariaDB 10.3+ on a <= ~15k row table.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nawasara_kisara_app_devices', function (Blueprint $table) {
            $table->boolean('has_screen_lock')->nullable()->after('app_version_code');
        });
    }

    public function down(): void
    {
        Schema::table('nawasara_kisara_app_devices', function (Blueprint $table) {
            $table->dropColumn('has_screen_lock');
        });
    }
};
