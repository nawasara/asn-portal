<?php

use Illuminate\Support\Facades\Route;
use Nawasara\AsnPortal\Livewire\Access\Index as AccessIndex;
use Nawasara\AsnPortal\Livewire\App\Index as AppIndex;
use Nawasara\AsnPortal\Livewire\Help\Index as HelpIndex;
use Nawasara\AsnPortal\Livewire\KisaraApp\Index as KisaraAppIndex;
use Nawasara\AsnPortal\Livewire\Legal\Index as LegalIndex;
use Nawasara\AsnPortal\Livewire\Tte\Index as TteIndex;
use Nawasara\AsnPortal\Livewire\Usage\Index as UsageIndex;
use Spatie\Permission\Middleware\PermissionMiddleware;

Route::middleware(['web', 'auth'])->prefix('nawasara-asn-portal')->group(function () {
    Route::get('apps', AppIndex::class)
        ->middleware(PermissionMiddleware::using('asn-portal.content.view'))
        ->name('nawasara-asn-portal.apps.index');

    Route::get('help', HelpIndex::class)
        ->middleware(PermissionMiddleware::using('asn-portal.content.view'))
        ->name('nawasara-asn-portal.help.index');

    Route::get('legal', LegalIndex::class)
        ->middleware(PermissionMiddleware::using('asn-portal.content.view'))
        ->name('nawasara-asn-portal.legal.index');

    Route::get('access', AccessIndex::class)
        ->middleware(PermissionMiddleware::using('asn-portal.access.view'))
        ->name('nawasara-asn-portal.access.index');

    Route::get('kisara-app', KisaraAppIndex::class)
        ->middleware(PermissionMiddleware::using('kisara-app.manage'))
        ->name('nawasara-asn-portal.app-settings.index');

    Route::get('tte', TteIndex::class)
        ->middleware(PermissionMiddleware::using('asn-portal.tte.check'))
        ->name('nawasara-asn-portal.tte.index');

    Route::get('usage', UsageIndex::class)
        ->middleware(PermissionMiddleware::using('asn-portal.usage.view'))
        ->name('nawasara-asn-portal.usage.index');
});
