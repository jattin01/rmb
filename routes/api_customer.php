<?php

use App\Http\Controllers\CustomerApi\AuthController;
use App\Http\Controllers\CustomerApi\DeviceController;
use App\Http\Controllers\CustomerApi\NotificationController;
use App\Http\Controllers\CustomerApi\OrderController;
use App\Http\Controllers\CustomerApi\ProfileController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Customer app API  --  /api/customer/v1
|--------------------------------------------------------------------------
|
| The customer's side of the RMB Optimizer: his orders, the stage each truck is in, the forecast, the truck on the map and
| notifications. The same paths and JSON as the AntFast Cash customer app for what the two have in common.
| Customers come from the ERP: there is no sign-up, no password, no payment and no ordering here (orders go through the ERP).
| A customer signs in with a code sent to the mobile number saved on his customer record.
|
|   public           app config, sign-in, token refresh
|   customer.api     signed in
*/

// ----------------------------------------------------------------- public
Route::get('app/config', [ProfileController::class, 'appConfig'])->name('customer.app.config');

Route::prefix('auth')->name('customer.auth.')->group(function () {
    Route::post('sign-in',            [AuthController::class, 'signIn'])->name('sign-in');
    Route::post('sign-in/resend-otp', [AuthController::class, 'resendOtp'])->name('resend-otp');
    Route::post('sign-in/verify-otp', [AuthController::class, 'verifyOtp'])->name('verify-otp');
    Route::post('refresh',            [AuthController::class, 'refresh'])->name('refresh');
});

// ----------------------------------------------------------------- signed in
Route::middleware(['auth:sanctum', 'customer.api'])->name('customer.')->group(function () {
    Route::post('auth/sign-out', [AuthController::class, 'signOut'])->name('auth.sign-out');

    Route::get('me',   [ProfileController::class, 'me'])->name('me');
    Route::get('home', [ProfileController::class, 'home'])->name('home');

    Route::get('orders', [OrderController::class, 'index'])->name('orders');
    Route::prefix('orders/{orderId}')->whereNumber('orderId')->name('orders.')->group(function () {
        Route::get('/',             [OrderController::class, 'show'])->name('show');
        Route::get('tracking',      [OrderController::class, 'tracking'])->name('tracking');
        Route::get('operations',    [OrderController::class, 'operations'])->name('operations');
        Route::get('quality-check', [OrderController::class, 'qualityCheck'])->name('quality-check');
    });

    Route::get('notifications',                [NotificationController::class, 'index'])->name('notifications');
    Route::post('notifications/mark-all-read', [NotificationController::class, 'markAllRead'])->name('notifications.mark-all-read');
    Route::patch('notifications/{id}',         [NotificationController::class, 'read'])->whereNumber('id')->name('notifications.read');

    Route::post('devices',   [DeviceController::class, 'store'])->name('devices.store');
    Route::delete('devices', [DeviceController::class, 'destroy'])->name('devices.destroy');
});
