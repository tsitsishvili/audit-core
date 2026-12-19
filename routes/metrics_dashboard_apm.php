<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Tsitsishvili\ElasticAudit\Http\Controllers\MetricsDashboardController;

// Registered only when APM is available: these pages read the metrics store.
Route::get('/', [MetricsDashboardController::class, 'overview'])->name('overview');
Route::get('/transactions', [MetricsDashboardController::class, 'transactions'])->name('transactions');
Route::get('/functions', [MetricsDashboardController::class, 'functions'])->name('functions');
Route::get('/profiles/{profileId}', [MetricsDashboardController::class, 'profile'])->name('profiles.show');
