<?php

use App\Http\Controllers\AdminTicketController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\TicketController;
use Illuminate\Support\Facades\Route;

// Development app for Laravel route styles the parser must understand (Step 2).
Route::get('/health', function () {
    return ['ok' => true];
});

Route::middleware('auth:sanctum')->group(function () {
    // apiResource with only(): GET /invoices, GET /invoices/{invoice}, DELETE /invoices/{invoice}
    Route::apiResource('invoices', InvoiceController::class)->only(['index', 'show', 'destroy']);

    // Controller group (Laravel 9+): the handler is just the method name
    Route::controller(TicketController::class)->group(function () {
        Route::post('/tickets/{ticket}/close', 'close');
        Route::post('/tickets/{ticket}/reopen', 'reopen');
    });

    // Old string syntax (Laravel <= 7)
    Route::post('/tickets/{ticket}/assign', 'App\Http\Controllers\TicketController@assign');

    // Invokable controller
    Route::delete('/admin/tickets/{ticket}', AdminTicketController::class);
});
