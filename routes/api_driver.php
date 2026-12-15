<?php

use App\Http\Controllers\DriverApi\AuthController;
use App\Http\Controllers\DriverApi\IssueController;
use App\Http\Controllers\DriverApi\LocationController;
use App\Http\Controllers\DriverApi\NotificationController;
use App\Http\Controllers\DriverApi\ProfileController;
use App\Http\Controllers\DriverApi\QcController;
use App\Http\Controllers\DriverApi\TripController;
use App\Http\Controllers\DriverApi\UnusedController;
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

// The Cash app opens the delivery note of a trip from a link; the Optimizer has none.
Route::get('delivery-notes/{no}', [UnusedController::class, 'deliveryNotePage'])->name('driver.delivery-note.page');

// ----------------------------------------------------------------- signed in
Route::middleware(['auth:sanctum', 'driver.api'])->name('driver.')->group(function () {
    Route::post('auth/sign-out', [AuthController::class, 'signOut'])->name('auth.sign-out');

    Route::get('me',        [ProfileController::class, 'me'])->name('me');
    Route::post('me/photo', [ProfileController::class, 'photo'])->name('me.photo');

    Route::get('vehicles',         [ProfileController::class, 'vehicles'])->name('vehicles');
    Route::post('vehicles/select', [ProfileController::class, 'selectVehicle'])->name('vehicles.select');

    Route::post('devices',        [ProfileController::class, 'registerDevice'])->name('devices.store');
    Route::post('devices/remove', [ProfileController::class, 'removeDevice'])->name('devices.remove');

    Route::get('notifications',            [NotificationController::class, 'index'])->name('notifications');
    Route::post('notifications/read-all',  [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->whereNumber('id')->name('notifications.read');

    Route::get('reasons', [IssueController::class, 'reasons'])->name('reasons');

    // Not used by the Optimizer: an empty answer, so no screen of the app breaks (see UnusedController).
    Route::post('me/availability', [UnusedController::class, 'availability'])->name('me.availability');
    Route::get('messages',  [UnusedController::class, 'messages'])->name('messages.index');
    Route::post('messages', [UnusedController::class, 'sendMessage'])->name('messages.store');
    Route::post('firebase/token', [UnusedController::class, 'firebase'])->name('firebase.token');
    Route::post('chat-files',     [UnusedController::class, 'firebase'])->name('chat-files');
    Route::get('support/categories',             [UnusedController::class, 'supportCategories'])->name('support.categories');
    Route::get('support/tickets',                [UnusedController::class, 'tickets'])->name('support.tickets.index');
    Route::post('support/tickets',               [UnusedController::class, 'ticketAction'])->name('support.tickets.store');
    Route::get('support/tickets/{id}',           [UnusedController::class, 'ticket'])->whereNumber('id')->name('support.tickets.show');
    Route::post('support/tickets/{id}/messages', [UnusedController::class, 'ticketAction'])->whereNumber('id')->name('support.tickets.reply');
    Route::post('support/tickets/{id}/close',    [UnusedController::class, 'ticketAction'])->whereNumber('id')->name('support.tickets.close');
    Route::get('cash', [UnusedController::class, 'cash'])->name('cash');

    // QC technician: a separate login, works on the trips of the company (no truck or pump of his own).
    Route::prefix('qc/trips')->name('qc.')->group(function () {
        Route::get('/',                         [QcController::class, 'index'])->name('trips');
        Route::get('{type}/{id}',               [QcController::class, 'show'])->whereNumber('id')->name('trips.show');
        Route::post('{type}/{id}/start',        [QcController::class, 'start'])->whereNumber('id')->name('trips.start');
        Route::post('{type}/{id}/stage',        [QcController::class, 'stage'])->whereNumber('id')->name('trips.stage');
    });

    // Works without a vehicle too: the assigned trips are shown, and nextStep says what to do.
    Route::get('home', [TripController::class, 'home'])->name('home');
    // The trip lists are read-only: they work without a vehicle too (the trips are found by the driver).
    Route::get('trips',         [TripController::class, 'index'])->name('trips');
    Route::get('trips/history', [TripController::class, 'history'])->name('trips.history');
    Route::get('trips/{id}',    [TripController::class, 'show'])->whereNumber('id')->name('trips.show');
    Route::get('trips/{id}/delivery-note', [UnusedController::class, 'deliveryNote'])->whereNumber('id')->name('trips.delivery-note');
    Route::get('trips/{id}/handover',  [UnusedController::class, 'handoverOptions'])->whereNumber('id')->name('trips.handover-options');
    Route::post('trips/{id}/handover', [UnusedController::class, 'handover'])->whereNumber('id')->name('trips.handover');

    // ------------------------------------------------- needs a vehicle
    Route::middleware('driver.api:vehicle')->group(function () {
        Route::prefix('trips/{id}')->whereNumber('id')->name('trips.')->group(function () {
            Route::post('accept',  [TripController::class, 'accept'])->name('accept');
            Route::post('decline', [TripController::class, 'decline'])->name('decline');
            Route::post('start',   [TripController::class, 'start'])->name('start');
            Route::post('stage',   [TripController::class, 'stage'])->name('stage');
            Route::post('rejection', [IssueController::class, 'rejection'])->name('rejection');
            Route::post('pod',       [UnusedController::class, 'pod'])->name('pod');
            Route::get('payment',    [UnusedController::class, 'payment'])->name('payment');
            Route::post('payment',   [UnusedController::class, 'storePayment'])->name('payment.store');
        });

        Route::get('issues',  [IssueController::class, 'index'])->name('issues');
        Route::post('issues', [IssueController::class, 'store'])->name('issues.store');

        Route::post('location', [LocationController::class, 'store'])->name('location');
    });
});
