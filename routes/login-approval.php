<?php

use Illuminate\Support\Facades\Route;
use Nawasara\AsnPortal\Http\Api\LoginApprovalChallengeController;

/*
|--------------------------------------------------------------------------
| Sign-in approval for Keycloak: /api/v1/login-approval/*
|--------------------------------------------------------------------------
| Called only by the Keycloak authenticator (simashebat-authenticator) with
| its own nws_ token, scope asn-portal.login-approval, IP allow-listed on the
| token, and that scope must be its only one (RequireLoginApprovalToken,
| NFR-S12). Never by a browser or with a user token. Keycloak waits at
| most 2 seconds and falls back to OTP on any error.
*/

// api.log only on POST and DELETE: the status poll runs every 2 s per
// waiting sign-in and would flood the access log with identical rows.
Route::post('/challenges', [LoginApprovalChallengeController::class, 'store'])->middleware('api.log')->name('challenges.store');
Route::get('/challenges/{id}', [LoginApprovalChallengeController::class, 'show'])->where('id', '[^/]{1,64}')->name('challenges.show');
Route::delete('/challenges/{id}', [LoginApprovalChallengeController::class, 'destroy'])->where('id', '[^/]{1,64}')->middleware('api.log')->name('challenges.destroy');
