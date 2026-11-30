<?php

use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\CreditsController;
use App\Http\Controllers\GenerationController;
use App\Http\Controllers\PixelforgeWebhookController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome');
})->name('home');

Route::get('dashboard', fn () => to_route('generations.index'))->middleware(['auth'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('generations', [GenerationController::class, 'index'])->name('generations.index');
    Route::post('generations', [GenerationController::class, 'store'])->middleware('throttle:20,1')->name('generations.store');
    Route::post('generations/{uuid}/refresh', [GenerationController::class, 'refresh'])->middleware('throttle:30,1')->name('generations.refresh');
    Route::post('credits', [CreditsController::class, 'store'])->name('credits.store');
    Route::get('admin/report', AdminReportController::class)->name('admin.report');
});

// Signed by Pixelforge (HMAC); excluded from CSRF in bootstrap/app.php.
Route::post('webhooks/pixelforge', PixelforgeWebhookController::class)->name('webhooks.pixelforge');

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
