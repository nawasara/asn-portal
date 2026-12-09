<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Sign-in approval requests (FR-27, D-16): Keycloak creates one when an ASN
| with the Kisara app passes the password step; the ASN approves or denies it
| on the phone; Keycloak reads the outcome.
|
| DB change analysis
|   Structure: one new table. One row = one request and its outcome.
|     `choices` is a JSON list of three numbers shown together (never queried
|     inside). No IP address is stored: `ip_city` is the coarse place label
|     (IpLocator), `browser`/`os` are families parsed from the user agent.
|     `started_pause` marks the denial that started a 1-hour pause, so the
|     admin "paused" count lives in the same table as the other counts.
|   Keys: ULID primary key: the id travels to Keycloak and the app, so it
|     must not be guessable or enumerable (AGENTS §10a). No foreign key:
|     `sub` is a Keycloak id, not a local user.
|   Access paths:
|     - Keycloak GET/DELETE, app answer by id      -> primary key
|     - app pending list, pause and resend checks:
|       rows of one sub in the last 2 hours        -> index(sub, created_at)
|     - daily sweep of stale pending rows          -> index(status, expires_at)
|     - admin 30-day counts, daily prune by age    -> index(created_at)
|   Volume: one row per sign-in that is offered the approval. Rough upper
|     bound at full rollout: ~12k ASN x a few sign-ins a day = 20-40k rows a
|     day, <= ~1.2M rows with the 30-day prune. Per sub a handful per hour.
|   Writes: state changes are single-row conditional updates
|     (WHERE status = 'pending'), so two phones answering at once cannot both
|     win. No hot rows, no long transactions.
|   Migration safety: new table, no lock on any existing table.
|   Retention: rows older than 30 days are deleted daily in batches
|     (LoginApprovalCleanup). The admin counts cover the same 30 days, so no
|     separate aggregate is needed.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nawasara_kisara_app_login_approvals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->uuid('sub');
            $table->string('client_id', 255);
            $table->unsignedTinyInteger('number');
            $table->json('choices');
            $table->string('status', 16)->default('pending');
            $table->string('reason', 32)->nullable();
            $table->string('ip_city', 120)->nullable();
            $table->string('browser', 40)->nullable();
            $table->string('os', 40)->nullable();
            $table->boolean('started_pause')->default(false);
            $table->timestamp('expires_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->index(['sub', 'created_at'], 'nawasara_kisara_app_login_approvals_sub_created_index');
            $table->index(['status', 'expires_at'], 'nawasara_kisara_app_login_approvals_status_expires_index');
            $table->index('created_at', 'nawasara_kisara_app_login_approvals_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nawasara_kisara_app_login_approvals');
    }
};
