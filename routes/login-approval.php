<?php

use Illuminate\Support\Facades\Route;
use Nawasara\AsnPortal\Http\Api\LoginApprovalChallengeController;

/*
|--------------------------------------------------------------------------
| Sign-in approval for Keycloak: /api/v1/login-approval/*
|--------------------------------------------------------------------------
| Called only by the Keycloak authenticator (simashebat-authenticator) with
| its own nws_ token, scope asn-portal.login-approval, IP allow-listed on the
| token (NFR-S12). Never by a browser or with a user token. Keycloak waits at
| most 2 seconds and falls back to OTP on any error.
*/

Route::post('/challenges', [LoginApprovalChallengeController::class, 'store'])->name('challenges.store');
Route::get('/challenges/{id}', [LoginApprovalChallengeController::class, 'show'])->where('id', '[^/]{1,64}')->name('challenges.show');
Route::delete('/challenges/{id}', [LoginApprovalChallengeController::class, 'destroy'])->where('id', '[^/]{1,64}')->name('challenges.destroy');
