<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\OrganizerDashboardController;
use App\Http\Controllers\Api\V1\PublicController;
use Illuminate\Support\Facades\Route;

/*
| EvenTIC API, served under /api/v1 (see bootstrap/app.php).
| Groups follow section 10 of the architecture document. Week 1 delivers
| auth and the public read endpoints; the other groups are placeholders
| filled in during weeks 2-5.
*/

// ---- Public -----------------------------------------------------------
// Each throttle has its own prefix (3rd argument). Without it every throttle:X,Y,
// including the global API limit, shares one counter per IP.
Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1,register');
    Route::post('login', [AuthController::class, 'login']);
    Route::post('forgot', [AuthController::class, 'forgot'])->middleware('throttle:5,1,forgot');
    Route::post('reset', [AuthController::class, 'reset'])->middleware('throttle:5,1,reset');
});

Route::get('events', [PublicController::class, 'events']);
Route::get('events/{event:slug}', [PublicController::class, 'event']);
Route::get('pages/{page:slug}', [PublicController::class, 'page']);
Route::get('home', [PublicController::class, 'home']);
Route::get('how-it-works', [PublicController::class, 'howItWorks']);
Route::post('contact', [PublicController::class, 'contact'])->middleware('throttle:5,1,contact');

// Week 2-3: POST reservations, POST orders, POST orders/{ref}/pay
// Week 3:   POST webhooks/{provider}

// ---- Authenticated ----------------------------------------------------
Route::middleware('auth:sanctum')->group(function () {
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/logout', [AuthController::class, 'logout']);

    Route::middleware('role:buyer,organizer')->prefix('me')->group(function () {
        // Week 2: orders, tickets, notifications, profile
    });

    Route::middleware('role:organizer')->prefix('organizer')->group(function () {
        Route::get('dashboard', [OrganizerDashboardController::class, 'show']);
        // Week 2: events + categories CRUD; Week 4: orders, attendees, reports, payouts, staff
    });

    Route::middleware('role:box_office')->prefix('pos')->group(function () {
        // Week 4: sessions, orders, close
    });

    Route::middleware('role:gate')->prefix('scan')->group(function () {
        // Week 5: {event}/manifest, validate, sync
    });

    Route::middleware('role:super_admin')->prefix('admin')->group(function () {
        // Week 4: organizers, commissions, payouts, settings
    });
});
