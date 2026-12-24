<?php

return [
    // Platform commission charged on each ticket, in percent (section 4: default 3%).
    // The super admin can override it in settings, and per organizer.
    'commission_rate' => (float) env('EVENTIC_COMMISSION_RATE', 3),

    // How long tickets are held during checkout, in minutes.
    'reservation_minutes' => (int) env('EVENTIC_RESERVATION_MINUTES', 10),

    'currency' => env('EVENTIC_CURRENCY', 'XOF'),

    'locales' => ['fr', 'en'],

    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),

    // Secret for HMAC-signed QR codes. Falls back to the app key.
    'qr_secret' => env('EVENTIC_QR_SECRET'),

    'payment_providers' => ['wave', 'airtel', 'nita', 'amana'],

    // Event categories (labels live in the frontend messages, "categories" namespace).
    'event_categories' => ['concert', 'conference', 'comedy', 'sport', 'theatre', 'festival', 'other'],

    // Highlights an organizer can tick for the event page (labels live in the frontend messages).
    'event_highlights' => ['live_music', 'artists', 'stage_sound', 'food', 'vip', 'speakers', 'networking', 'workshops', 'family', 'parking', 'security', 'seating'],
];
