<?php

use App\Http\Controllers\PublicBillCheckController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ReceiptController;

Route::get('/', [PublicBillCheckController::class, 'show'])->name('cek-tagihan');
Route::post('/cek-tagihan', [PublicBillCheckController::class, 'check'])->middleware('throttle:10,1')->name('cek-tagihan.check');
Route::get('/cek-tagihan', fn() => redirect()->route('cek-tagihan'));

Route::middleware(['web', 'auth', 'signed'])
    ->get('/struk/{print}', [ReceiptController::class, 'show'])
    ->name('receipt.show');
