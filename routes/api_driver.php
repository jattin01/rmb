<?php

use App\Http\Controllers\DriverApi\AuthController;
use App\Http\Controllers\DriverApi\LocationController;
use App\Http\Controllers\DriverApi\ProfileController;
use App\Http\Controllers\DriverApi\TripController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Driver app API  --  /api/driver/v1
|--------------------------------------------------------------------------
|
| The same driver app as the AntFast Cash order app, pointed at the RMB Optimizer: same paths, same JSON.
| Drivers are created by admin (Resources -> Drivers); there is no self-registration. Sign-in is a code sent to the
| phone number the admin saved.
|
| The older endpoints under /api/driver/* (API\DriverController) stay as they were for the existing app build.
|
|   public           app config, sign-in, token refresh
|   driver.api       signed in
|   driver.api:vehicle   signed in and a truck / pump selected
*/

// ----------------------------------------------------------------- public
Route::get('app/config', [ProfileController::class, 'appConfig'])->name('driver.app.config');

Route::prefix('auth')->name('driver.auth.')->group(function () {
    Route::post('send-otp',   [AuthController::class, 'sendOtp'])->name('send-otp');
    Route::post('resend-otp', [AuthController::class, 'resendOtp'])->name('resend-otp');
    Route::post('verify-otp', [AuthController::class, 'verifyOtp'])->name('verify-otp');
    Route::post('refresh',    [AuthController::class, 'refresh'])->name('refresh');
});

// ----------------------------------------------------------------- signed in
Route::middleware(['auth:sanctum', 'driver.api'])->name('driver.')->group(function () {
    Route::post('auth/sign-out', [AuthController::class, 'signOut'])->name('auth.sign-out');

    Route::get('me',        [ProfileController::class, 'me'])->name('me');
    Route::post('me/photo', [ProfileController::class, 'photo'])->name('me.photo');

    Route::get('vehicles',         [ProfileController::class, 'vehicles'])->name('vehicles');
    Route::post('vehicles/select', [ProfileController::class, 'selectVehicle'])->name('vehicles.select');

    Route::post('devices',        [ProfileController::class, 'registerDevice'])->name('devices.store');
    Route::post('devices/remove', [ProfileController::class, 'removeDevice'])->name('devices.remove');

    // Works without a vehicle too: the assigned trips are shown, and nextStep says what to do.
    Route::get('home', [TripController::class, 'home'])->name('home');
    // The trip lists are read-only: they work without a vehicle too (the trips are found by the driver).
    Route::get('trips',         [TripController::class, 'index'])->name('trips');
    Route::get('trips/history', [TripController::class, 'history'])->name('trips.history');
    Route::get('trips/{id}',    [TripController::class, 'show'])->whereNumber('id')->name('trips.show');

    // ------------------------------------------------- needs a vehicle
    Route::middleware('driver.api:vehicle')->group(function () {
        Route::prefix('trips/{id}')->whereNumber('id')->name('trips.')->group(function () {
            Route::post('accept',  [TripController::class, 'accept'])->name('accept');
            Route::post('decline', [TripController::class, 'decline'])->name('decline');
            Route::post('start',   [TripController::class, 'start'])->name('start');
            Route::post('stage',   [TripController::class, 'stage'])->name('stage');
        });

        Route::post('location', [LocationController::class, 'store'])->name('location');
    });
});
