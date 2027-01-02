<?php
use App\Http\Controllers\Ppb\LineWebhookController;
use Illuminate\Support\Facades\Route;

// Stateless: no browser session/CSRF exemption on any other endpoint. Signature is mandatory.
Route::post('/line/webhook', LineWebhookController::class)->name('ppb.line.webhook');

Route::get('/csda/fixtures', \App\Http\Controllers\Ppb\CsdaFixturesController::class);
