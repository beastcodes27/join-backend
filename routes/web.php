<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\MeetingController;
use App\Http\Controllers\NotificationController;
use App\Http\Middleware\ActiveAccount;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json(['service' => 'Join Meeting API', 'company' => 'DevTZ']));
Route::prefix('api/v1')->middleware('throttle:api')->group(function () {
    // Native clients cannot read the XSRF-TOKEN cookie; CORS keeps browsers on other origins from reading this response.
    Route::get('auth/csrf', [AuthController::class, 'csrf']);
    Route::post('auth/firebase', [AuthController::class, 'login'])->middleware('throttle:auth');
    // Sign-in is Google only: the web posts the Google Identity Services credential, and the app runs
    // the authorization-code flow in a browser sheet, then redeems a one-time code with its PKCE verifier.
    Route::post('auth/google', [AuthController::class, 'google'])->middleware('throttle:auth');
    Route::get('auth/google/start', [AuthController::class, 'googleStart'])->middleware('throttle:auth');
    Route::get('auth/google/callback', [AuthController::class, 'googleCallback'])->middleware('throttle:auth');
    Route::post('auth/google/redeem', [AuthController::class, 'googleRedeem'])->middleware('throttle:auth');
    Route::middleware(['auth:sanctum', ActiveAccount::class])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
    });
    Route::prefix('admin')->middleware(['auth:sanctum', ActiveAccount::class, 'admin'])->group(function () {
        Route::get('meetings', [AdminController::class, 'meetings']);
        Route::get('meetings/{meeting}/records', [AdminController::class, 'records']);
        Route::get('users', [AdminController::class, 'users']);
    });
});

Route::prefix('api/v1/meetings')->middleware([ActiveAccount::class, 'throttle:api'])->group(function () {
    Route::get('/', [MeetingController::class, 'index'])->middleware('auth:sanctum');
    Route::post('/', [MeetingController::class, 'store'])->middleware(['auth:sanctum', 'throttle:create']);
    Route::get('{meeting}', [MeetingController::class, 'show']);
    Route::post('{meeting}/admission-request', [MeetingController::class, 'admission'])->middleware('throttle:join');
    Route::post('{meeting}/join', [MeetingController::class, 'join'])->middleware('throttle:join');
    Route::post('{meeting}/leave', [MeetingController::class, 'leave']);
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('{meeting}/participants', [MeetingController::class, 'participants']);
        foreach (['admit', 'reject', 'remove', 'end', 'access'] as $action) {
            Route::post('{meeting}/'.$action, [MeetingController::class, $action]);
        }
        Route::post('{meeting}/reopen', [MeetingController::class, 'reopen'])->middleware('throttle:create');
    });
});

Route::prefix('api/v1')->middleware(['auth:sanctum', ActiveAccount::class, 'throttle:api'])->group(function () {
    Route::get('bookings', [BookingController::class, 'index']);
    Route::post('meetings/{meeting}/book', [BookingController::class, 'store']);
    Route::post('meetings/{meeting}/unbook', [BookingController::class, 'cancel']);
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/{notification}/read', [NotificationController::class, 'read']);
});
