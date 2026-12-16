<?php

use Illuminate\Support\Facades\Route;
use Nawasara\AsnPortal\Http\Api\KisaraApp\AttendanceInterestController;
use Nawasara\AsnPortal\Http\Api\KisaraApp\DeviceController;
use Nawasara\AsnPortal\Http\Api\KisaraApp\DirectoryController;
use Nawasara\AsnPortal\Http\Api\KisaraApp\HomeController;
use Nawasara\AsnPortal\Http\Api\KisaraApp\LauncherController;
use Nawasara\AsnPortal\Http\Api\KisaraApp\LoginApprovalController;
use Nawasara\AsnPortal\Http\Api\KisaraApp\MeController;
use Nawasara\AsnPortal\Http\Api\KisaraApp\NotificationController;
use Nawasara\AsnPortal\Http\Api\KisaraApp\NotificationPreferenceController;
use Nawasara\AsnPortal\Http\Api\KisaraApp\TteController;

/*
|--------------------------------------------------------------------------
| Kisara mobile app endpoints: /api/v1/kisara-app/*
|--------------------------------------------------------------------------
| Behind api.staff.identity and api.client (only the app's Keycloak client,
| config nawasara-asn-portal.kisara_app.client_id). Identity is always the
| `sub` on the token.
*/

Route::get('/me', MeController::class)->name('me');
Route::get('/home', HomeController::class)->name('home');
Route::get('/launcher', LauncherController::class)->name('launcher');

Route::post('/devices', [DeviceController::class, 'store'])->name('devices.store');
Route::delete('/devices', [DeviceController::class, 'destroy'])->name('devices.destroy');

Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
Route::post('/notifications/test', [NotificationController::class, 'test'])
    ->middleware('throttle:nawasara-kisara-app-test-notification')
    ->name('notifications.test');
Route::patch('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
Route::patch('/notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
Route::post('/notifications/{id}/ack', [NotificationController::class, 'ack'])->name('notifications.ack');

Route::get('/notification-preferences', [NotificationPreferenceController::class, 'show'])->name('notification-preferences.show');
Route::patch('/notification-preferences', [NotificationPreferenceController::class, 'update'])->name('notification-preferences.update');

// Attendance teaser (FR-26): 404 while the admin switch is off.
Route::put('/teasers/attendance/interest', [AttendanceInterestController::class, 'store'])->name('teasers.attendance.interest.store');
Route::delete('/teasers/attendance/interest', [AttendanceInterestController::class, 'destroy'])->name('teasers.attendance.interest.destroy');

// Sign-in approval (FR-27): only the caller's own requests.
Route::get('/login-approvals/pending', [LoginApprovalController::class, 'pending'])->name('login-approvals.pending');
Route::post('/login-approvals/{id}', [LoginApprovalController::class, 'answer'])->where('id', '[^/]{1,64}')->name('login-approvals.answer');

// ASN directory (FR-28): 30 requests per minute per account on top of the
// group limit, 20 rows a page, no export.
Route::get('/directory', [DirectoryController::class, 'index'])
    ->middleware('throttle:nawasara-kisara-app-directory')
    ->name('directory.index');
Route::get('/directory/{id}', [DirectoryController::class, 'show'])
    ->middleware('throttle:nawasara-kisara-app-directory')
    ->where('id', '[^/]{1,64}')
    ->name('directory.show');
Route::get('/opds', [DirectoryController::class, 'opds'])->name('opds.index');

// Cek TTE (FR-36, FR-37): each call goes to the BSrE Esign Client, so each
// has its own per-account hourly bucket (default 10) on top of the group limit.
Route::post('/tte/verify', [TteController::class, 'verify'])
    ->middleware('throttle:nawasara-kisara-app-tte-verify')
    ->name('tte.verify');
Route::post('/tte/status', [TteController::class, 'status'])
    ->middleware('throttle:nawasara-kisara-app-tte-status')
    ->name('tte.status');
// Expiry reminder with a volunteered NIK (FR-37b, D-27): 5 an hour to turn on.
Route::post('/tte/reminder', [TteController::class, 'storeReminder'])
    ->middleware('throttle:nawasara-kisara-app-tte-reminder')
    ->name('tte.reminder.store');
Route::delete('/tte/reminder', [TteController::class, 'destroyReminder'])->name('tte.reminder.destroy');

// GET /kisara-app/public/config is NOT here: it needs no token and lives in a
// separate group in AsnPortalServiceProvider (routes/kisara-app-public.php).
