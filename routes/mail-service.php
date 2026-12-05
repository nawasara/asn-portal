<?php

use Illuminate\Support\Facades\Route;
use Nawasara\AsnPortal\Http\Api\MailAppWatchListController;
use Nawasara\AsnPortal\Http\Api\MailNotifyController;
use Nawasara\AsnPortal\Http\Api\MailServiceController;

/*
|--------------------------------------------------------------------------
| Kisara Mail server-to-server — /api/v1/asn-portal/mail-service/*
|--------------------------------------------------------------------------
| Called by the Kisara Mail SERVER with its own nws_ token (scope
| asn-portal.mail.holdings or asn-portal.mail.notify, IP allow-listed on the
| token), never by a browser. Used by the push watcher, which runs when
| nobody is signed in. The scope is set per route, so each token reaches
| only its own route (a holdings token cannot notify, and the reverse).
*/

Route::post('/holdings', [MailServiceController::class, 'holdings'])->middleware('scope:asn-portal.mail.holdings')->name('holdings');
Route::post('/pgp-revoked', [MailServiceController::class, 'pgpRevoked'])->middleware('scope:asn-portal.mail.holdings')->name('pgp-revoked');
Route::post('/notify', MailNotifyController::class)->middleware('scope:asn-portal.mail.notify')->name('notify');
Route::get('/app-watch-list', MailAppWatchListController::class)->middleware('scope:asn-portal.mail.notify')->name('app-watch-list');
