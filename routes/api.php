<?php

use App\Http\Controllers\simrs\Pelayanan\anjungan\AnjunganEpasienQrController;
use Illuminate\Support\Facades\Route;

// Server-to-server callback; the controller authenticates the dedicated bearer token.
Route::post('/anjungan/epasien/check-in/claim', [AnjunganEpasienQrController::class, 'claim'])
    ->middleware('throttle:60,1,anjungan-epasien-claim:')->name('anjungan.epasien.claim');
Route::post('/anjungan/epasien/check-in', [AnjunganEpasienQrController::class, 'complete'])
    ->middleware('throttle:60,1,anjungan-epasien-callback:')->name('anjungan.epasien.complete');
