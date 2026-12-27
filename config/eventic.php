<?php

return [
    // Platform commission charged on each ticket, in percent (section 4: default 3%).
    // The super admin can override it in settings, and per organizer.
    'commission_rate' => (float) env('EVENTIC_COMMISSION_RATE', 3),

    // How long tickets are held during checkout, in minutes.
    'reservation_minutes' => (int) env('EVENTIC_RESERVATION_MINUTES', 10),

    // Service fee added to each paid order, in FCFA (0 = none; the 3% commission is taken from the organizer).
    'service_fee' => (int) env('EVENTIC_SERVICE_FEE', 0),

    // Local/demo only: mobile money payments are confirmed at once without calling a provider.
    // The real Wave, Airtel Money, NITA and AMANA adapters come in week 3 (section 14).
    'payments_sandbox' => (bool) env('EVENTIC_PAYMENTS_SANDBOX', false),

    'currency' => env('EVENTIC_CURRENCY', 'XOF'),

    'locales' => ['fr', 'en'],

    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),

    // Shown in ticket e-mails (the public header shows the same address).
    'support_email' => env('EVENTIC_SUPPORT_EMAIL', 'support@eventic.com'),

    // Secret for HMAC-signed QR codes. Falls back to the app key.
    'qr_secret' => env('EVENTIC_QR_SECRET'),

    'payment_providers' => ['wave', 'airtel', 'nita', 'amana'],
    'payment_provider_labels' => ['wave' => 'Wave', 'airtel' => 'Airtel Money', 'nita' => 'NITA', 'amana' => 'AMANA'],

    // Event categories (labels live in the frontend messages, "categories" namespace).
    'event_categories' => ['concert', 'conference', 'comedy', 'sport', 'theatre', 'festival', 'other'],

    // Highlights an organizer can tick for the event page (labels live in the frontend messages).
    'event_highlights' => ['live_music', 'artists', 'stage_sound', 'food', 'vip', 'speakers', 'networking', 'workshops', 'family', 'parking', 'security', 'seating'],
];
