<?php

use App\Http\Controllers\MetricsController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/shopify', [WebhookController::class, 'shopify']);
Route::post('/webhooks/tiktok', [WebhookController::class, 'tiktok']);

// Scraped by Prometheus on the internal network; not exposed through the public load balancer (see deploy/).
Route::get('/metrics', MetricsController::class);
