<?php

use App\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

// The running example from the Implementation Guide, section 5.
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/orders', [OrderController::class, 'store']);
    Route::post('/orders/{order}/pay', [OrderController::class, 'pay']);
    Route::post('/orders/{order}/ship', [OrderController::class, 'ship']);
    Route::post('/orders/{order}/refund', [OrderController::class, 'refund']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);
});
