<?php

use Illuminate\Support\Facades\Route;

// Stateless — a phone's own call-automation app (MacroDroid) hits this
// directly, no browser/session/CSRF token involved. Auth is the per-TSA
// api_token in the request body itself (see CallEventController::store()).
Route::post('/call-events', [App\Http\Controllers\CallEventController::class, 'store']);

// External read-only Telesales API for other departments. Bearer token
// (TELESALES_API_TOKEN), see TelesalesApiToken.
Route::get('/external/v1/telesales/daily', App\Http\Controllers\Api\TelesalesDailyController::class)
    ->middleware([App\Http\Middleware\TelesalesApiToken::class, 'throttle:60,1'])
    ->name('api.telesales.daily');

// Telesales payroll (MC) figures from Cost Breakdown — separate token
// (TELESALES_MC_TOKEN), optional IP allow-list, see TelesalesApiToken.
Route::middleware([App\Http\Middleware\TelesalesApiToken::class . ':mc', 'throttle:30,1'])->group(function () {
    Route::get('/external/v1/tsd/mc/summary', [App\Http\Controllers\Api\TelesalesMcController::class, 'summary'])->name('api.tsd.mc.summary');
    Route::get('/external/v1/tsd/mc/roster', [App\Http\Controllers\Api\TelesalesMcController::class, 'roster'])->name('api.tsd.mc.roster');
    // Same endpoints under /telesales/mc/ (the path CRD's format uses).
    Route::get('/external/v1/telesales/mc/summary', [App\Http\Controllers\Api\TelesalesMcController::class, 'summary'])->name('api.telesales.mc.summary');
    Route::get('/external/v1/telesales/mc/roster', [App\Http\Controllers\Api\TelesalesMcController::class, 'roster'])->name('api.telesales.mc.roster');
});

// Partner apps' Daily Target bubble (2026-11-27): their Individual TSA Daily
// Target from Partners Data Management → Projections. Shared partner secret.
Route::get('/partner/v1/daily-target', App\Http\Controllers\Api\PartnerDailyTargetController::class)
    ->middleware([App\Http\Middleware\PartnerFeedToken::class, 'throttle:120,1'])
    ->name('api.partner.daily-target');

// Partner cheers (2026-12-07): admins cheer partner TSAs from the Partners
// target card; each partner app pulls its own and confirms them stored.
Route::middleware([App\Http\Middleware\PartnerFeedToken::class, 'throttle:120,1'])->group(function () {
    Route::get('/partner/v1/cheers', [App\Http\Controllers\CallTracker\PartnerCheerController::class, 'pending'])->name('api.partner.cheers');
    Route::post('/partner/v1/cheers/ack', [App\Http\Controllers\CallTracker\PartnerCheerController::class, 'ack'])->name('api.partner.cheers.ack');
});
