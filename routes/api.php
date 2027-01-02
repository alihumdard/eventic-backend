<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\OrganizerAttendeeController;
use App\Http\Controllers\Api\V1\OrganizerDashboardController;
use App\Http\Controllers\Api\V1\OrganizerEventController;
use App\Http\Controllers\Api\V1\OrganizerOrderController;
use App\Http\Controllers\Api\V1\OrganizerPayoutController;
use App\Http\Controllers\Api\V1\OrganizerProfileController;
use App\Http\Controllers\Api\V1\OrganizerReportController;
use App\Http\Controllers\Api\V1\OrganizerStaffController;
use App\Http\Controllers\Api\V1\AdminContentController;
use App\Http\Controllers\Api\V1\AdminDashboardController;
use App\Http\Controllers\Api\V1\AdminEventController;
use App\Http\Controllers\Api\V1\AdminOrganizerController;
use App\Http\Controllers\Api\V1\AdminPayoutController;
use App\Http\Controllers\Api\V1\AdminSettingController;
use App\Http\Controllers\Api\V1\PosController;
use App\Http\Controllers\Api\V1\ScanController;
use App\Http\Controllers\Api\V1\PublicController;
use App\Http\Controllers\Api\V1\WebhookController;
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

// Online checkout (section 8.1). Guests may buy: orders are read back with their access key.
Route::post('reservations', [CheckoutController::class, 'reserve'])->middleware('throttle:30,1,reserve');
Route::get('reservations/{token}', [CheckoutController::class, 'showReservation'])->whereUuid('token');
Route::delete('reservations/{token}', [CheckoutController::class, 'releaseReservation'])->whereUuid('token');
Route::post('orders', [CheckoutController::class, 'createOrder'])->middleware('throttle:20,1,orders');
Route::get('orders/{reference}', [CheckoutController::class, 'showOrder']);
Route::post('orders/{reference}/pay', [CheckoutController::class, 'pay'])->middleware('throttle:10,1,pay');
Route::get('orders/{reference}/tickets.pdf', [CheckoutController::class, 'ticketsPdf'])->middleware('throttle:20,1,pdf');
Route::post('orders/{reference}/resend', [CheckoutController::class, 'resendTickets'])->middleware('throttle:3,10,resend');
// Payment callbacks (section 9). Signed per provider; no session, no CSRF (api routes).
Route::post('webhooks/{provider}', WebhookController::class)->whereAlpha('provider')->middleware('throttle:120,1,webhooks');

// ---- Authenticated ----------------------------------------------------
Route::middleware('auth:sanctum')->group(function () {
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/logout', [AuthController::class, 'logout']);

    Route::middleware('role:buyer,organizer')->prefix('me')->group(function () {
        Route::get('orders', [MeController::class, 'orders']);
        Route::get('profile', [ProfileController::class, 'show']);
        Route::patch('profile', [ProfileController::class, 'update']);
        Route::post('avatar', [ProfileController::class, 'avatar']);
        Route::delete('avatar', [ProfileController::class, 'removeAvatar']);
        Route::put('password', [ProfileController::class, 'password'])->middleware('throttle:6,1,password');
        Route::patch('notifications', [ProfileController::class, 'notifications']);
        Route::delete('/', [ProfileController::class, 'destroy'])->middleware('throttle:5,1,delete-account');
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::post('notifications/read-all', [NotificationController::class, 'readAll']);
        Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->whereUuid('id');
        Route::delete('notifications/{id}', [NotificationController::class, 'destroy'])->whereUuid('id');
    });

    Route::middleware('role:organizer')->prefix('organizer')->group(function () {
        Route::get('dashboard', [OrganizerDashboardController::class, 'show']);

        // Week 2: events (create-event wizard, screens 22–27). {event:id}: organizers address events by id.
        Route::get('events', [OrganizerEventController::class, 'index']);
        Route::post('events', [OrganizerEventController::class, 'store']);
        Route::get('events/{event:id}', [OrganizerEventController::class, 'show']);
        Route::patch('events/{event:id}', [OrganizerEventController::class, 'update']);
        Route::delete('events/{event:id}', [OrganizerEventController::class, 'destroy']);
        Route::put('events/{event:id}/categories', [OrganizerEventController::class, 'syncCategories']);
        Route::post('events/{event:id}/poster', [OrganizerEventController::class, 'uploadPoster'])->middleware('throttle:30,1,upload');
        Route::delete('events/{event:id}/poster', [OrganizerEventController::class, 'deletePoster']);
        Route::post('events/{event:id}/gallery', [OrganizerEventController::class, 'addGallery'])->middleware('throttle:30,1,upload');
        Route::delete('events/{event:id}/gallery/{index}', [OrganizerEventController::class, 'removeGallery'])->whereNumber('index');
        Route::post('events/{event:id}/speaker-photo', [OrganizerEventController::class, 'uploadSpeakerPhoto'])->middleware('throttle:30,1,upload');
        Route::post('events/{event:id}/duplicate', [OrganizerEventController::class, 'duplicate']);
        Route::post('events/{event:id}/publish', [OrganizerEventController::class, 'publish']);
        Route::post('events/{event:id}/unpublish', [OrganizerEventController::class, 'unpublish']);
        Route::post('events/{event:id}/cancel', [OrganizerEventController::class, 'cancel'])->middleware('throttle:5,1,event-cancel');
        // Screen 28: bookings and orders (filter, detail, CSV export).
        Route::get('orders', [OrganizerOrderController::class, 'index']);
        Route::get('orders/export', [OrganizerOrderController::class, 'export'])->middleware('throttle:10,1,orders-export');
        Route::get('orders/{reference}', [OrganizerOrderController::class, 'show']);
        // Screen 29: attendees (one per ticket), detail with scans, CSV export.
        Route::get('attendees', [OrganizerAttendeeController::class, 'index']);
        Route::get('attendees/export', [OrganizerAttendeeController::class, 'export'])->middleware('throttle:10,1,attendees-export');
        Route::get('attendees/{code}', [OrganizerAttendeeController::class, 'show'])->where('code', '[A-Za-z0-9]{6,20}');
        // Screen 30: earnings, balance and payout requests.
        Route::get('payouts', [OrganizerPayoutController::class, 'index']);
        Route::post('payouts', [OrganizerPayoutController::class, 'store'])->middleware('throttle:10,1,payout-request');
        Route::post('payouts/{reference}/cancel', [OrganizerPayoutController::class, 'cancel']);
        // Screen 31: reports and analytics, CSV and PDF exports.
        Route::get('reports', [OrganizerReportController::class, 'index']);
        Route::get('reports/export', [OrganizerReportController::class, 'export'])->middleware('throttle:10,1,reports-export');
        // Screen 32: organization details, logo and payout account.
        Route::get('profile', [OrganizerProfileController::class, 'show']);
        Route::patch('profile', [OrganizerProfileController::class, 'update']);
        Route::post('logo', [OrganizerProfileController::class, 'logo']);
        Route::delete('logo', [OrganizerProfileController::class, 'removeLogo']);
        Route::put('payout-account', [OrganizerProfileController::class, 'payoutAccount'])->middleware('throttle:6,1,payout-account');
        // Screen N2: box office and gate staff, assigned to events.
        Route::get('staff', [OrganizerStaffController::class, 'index']);
        Route::post('staff', [OrganizerStaffController::class, 'store'])->middleware('throttle:20,1,staff-create');
        Route::patch('staff/{id}', [OrganizerStaffController::class, 'update'])->whereNumber('id');
        Route::post('staff/{id}/password', [OrganizerStaffController::class, 'resetPassword'])->whereNumber('id')->middleware('throttle:10,1,staff-password');
        Route::delete('staff/{id}', [OrganizerStaffController::class, 'destroy'])->whereNumber('id');
    });

    // Screens 33 and N3: box office. Staff sell on assigned events; an organizer on their own (section 4).
    Route::middleware('role:box_office,organizer')->prefix('pos')->group(function () {
        Route::get('/', [PosController::class, 'show']);
        Route::post('session', [PosController::class, 'open']);
        Route::post('session/close', [PosController::class, 'close']);
        Route::get('sessions', [PosController::class, 'sessions']);
        Route::get('sessions/{id}/report', [PosController::class, 'report'])->whereNumber('id');
        Route::get('sessions/{id}/report.pdf', [PosController::class, 'reportPdf'])->whereNumber('id');
        Route::post('orders', [PosController::class, 'sell'])->middleware('throttle:60,1,pos-sell');
        Route::get('orders/{reference}', [PosController::class, 'order']);
        Route::post('orders/{reference}/pay', [PosController::class, 'pay'])->middleware('throttle:30,1,pos-pay');
        Route::post('orders/{reference}/cancel', [PosController::class, 'cancel']);
        Route::get('orders/{reference}/tickets.pdf', [PosController::class, 'tickets']);
    });

    // Screen 34: QR scanner (gate staff on assigned events, organizers on their own events).
    Route::middleware('role:gate,organizer')->prefix('scan')->group(function () {
        Route::get('/', [ScanController::class, 'index']);
        Route::post('validate', [ScanController::class, 'check'])->middleware('throttle:240,1,scan-validate');
        Route::post('sync', [ScanController::class, 'sync'])->middleware('throttle:30,1,scan-sync');
        Route::get('{event}', [ScanController::class, 'show'])->whereNumber('event');
        Route::get('{event}/manifest', [ScanController::class, 'manifest'])->whereNumber('event');
    });

    // N1: super admin.
    Route::middleware('role:super_admin')->prefix('admin')->group(function () {
        Route::get('dashboard', [AdminDashboardController::class, 'index']);
        Route::get('organizers', [AdminOrganizerController::class, 'index']);
        Route::get('organizers/{id}', [AdminOrganizerController::class, 'show'])->whereNumber('id');
        Route::patch('organizers/{id}', [AdminOrganizerController::class, 'update'])->whereNumber('id');
        Route::get('events', [AdminEventController::class, 'index']);
        Route::get('events/{id}', [AdminEventController::class, 'show'])->whereNumber('id');
        Route::post('events/{id}/cancel', [AdminEventController::class, 'cancel'])->whereNumber('id')->middleware('throttle:5,1,admin-event-cancel');
        Route::post('orders/{reference}/refunded', [AdminEventController::class, 'refunded'])->middleware('throttle:60,1,admin-refund');
        Route::get('payouts', [AdminPayoutController::class, 'index']);
        Route::post('payouts/{id}/approve', [AdminPayoutController::class, 'approve'])->whereNumber('id');
        Route::post('payouts/{id}/pay', [AdminPayoutController::class, 'pay'])->whereNumber('id');
        Route::post('payouts/{id}/reject', [AdminPayoutController::class, 'reject'])->whereNumber('id');
        Route::get('messages', [AdminContentController::class, 'messages']);
        Route::patch('messages/{id}', [AdminContentController::class, 'markMessage'])->whereNumber('id');
        Route::delete('messages/{id}', [AdminContentController::class, 'destroyMessage'])->whereNumber('id');
        Route::get('partners', [AdminContentController::class, 'partners']);
        Route::post('partners', [AdminContentController::class, 'storePartner'])->middleware('throttle:30,1,upload');
        Route::post('partners/{id}', [AdminContentController::class, 'updatePartner'])->whereNumber('id')->middleware('throttle:30,1,upload');
        Route::delete('partners/{id}', [AdminContentController::class, 'destroyPartner'])->whereNumber('id');
        Route::post('partners/{id}/move', [AdminContentController::class, 'movePartner'])->whereNumber('id');
        Route::get('pages', [AdminContentController::class, 'pages']);
        Route::put('pages/{slug}', [AdminContentController::class, 'updatePage'])->whereAlpha('slug');
        Route::get('settings', [AdminSettingController::class, 'show']);
        Route::put('settings/fees', [AdminSettingController::class, 'fees'])->middleware('throttle:10,1,admin-settings');
        Route::put('settings/providers/{key}', [AdminSettingController::class, 'provider'])->whereAlpha('key')->middleware('throttle:10,1,admin-settings');
        Route::put('settings/content', [AdminSettingController::class, 'content']);
        Route::post('testimonials', [AdminSettingController::class, 'storeTestimonial']);
        Route::put('testimonials/{id}', [AdminSettingController::class, 'updateTestimonial'])->whereNumber('id');
        Route::delete('testimonials/{id}', [AdminSettingController::class, 'destroyTestimonial'])->whereNumber('id');
        Route::post('testimonials/{id}/move', [AdminSettingController::class, 'moveTestimonial'])->whereNumber('id');
    });
});
