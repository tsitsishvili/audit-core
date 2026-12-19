<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Tsitsishvili\ElasticAudit\Http\Controllers\MetricsDashboardController;
use Tsitsishvili\ElasticAudit\Http\Controllers\TraceSearchController;

// Registered whenever the metrics dashboard is enabled: they need no metrics store.
Route::get('/find', TraceSearchController::class)->name('find');
Route::get('/traces/{traceId}', [MetricsDashboardController::class, 'trace'])->name('traces.show');
