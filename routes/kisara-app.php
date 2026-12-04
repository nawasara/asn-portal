<?php

use Illuminate\Support\Facades\Route;
use Nawasara\AsnPortal\Http\Api\KisaraApp\MeController;

/*
|--------------------------------------------------------------------------
| Kisara mobile app endpoints — /api/v1/kisara-app/*
|--------------------------------------------------------------------------
| Behind api.staff.identity and api.client (only the app's Keycloak client,
| config nawasara-asn-portal.kisara_app.client_id). Identity is always the
| `sub` on the token.
*/

Route::get('/me', MeController::class)->name('me');
