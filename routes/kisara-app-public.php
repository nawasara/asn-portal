<?php

use Illuminate\Support\Facades\Route;
use Nawasara\AsnPortal\Http\Api\KisaraApp\PublicConfigController;

/*
|--------------------------------------------------------------------------
| Kisara mobile app, no token: /api/v1/kisara-app/public/*
|--------------------------------------------------------------------------
| Only throttled per IP. Nothing personal may ever be added here.
*/

Route::get('/config', PublicConfigController::class)->name('config');
