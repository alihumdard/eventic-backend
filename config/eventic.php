<?php

return [
    // Platform commission charged on each ticket, in percent (section 4: default 3%).
    // The super admin can override it in settings, and per organizer.
    'commission_rate' => (float) env('EVENTIC_COMMISSION_RATE', 3),

    // How long tickets are held during checkout, in minutes.
    'reservation_minutes' => (int) env('EVENTIC_RESERVATION_MINUTES', 10),

    // Service fee added to each paid order, in FCFA (0 = none; the 3% commission is taken from the organizer).
    'service_fee' => (int) env('EVENTIC_SERVICE_FEE', 0),

    // Local/demo only: every provider is replaced by a simulated one (App\Payments\Providers\SandboxProvider).
    // The buyer's approval arrives after a few seconds; a paying number ending in 0000 simulates a refusal.
    // Never turn this on in production.
    'payments_sandbox' => (bool) env('EVENTIC_PAYMENTS_SANDBOX', false),

    /*
     * Payment providers (section 9). Credentials are read from the super admin settings first
     * (Setting "payments.{provider}.{name}", stored encrypted), then from these env values.
     * The merchant accounts and keys are opened by EvenTIC; until they exist a provider shows as
     * "not connected" and checkout does not offer it (outside the sandbox).
     * webhook_ips: optional comma-separated allow-list of the provider's callback addresses.
     */
    'providers' => [
        'wave' => [
            'base_url' => env('WAVE_BASE_URL', 'https://api.wave.com'),
            'api_key' => env('WAVE_API_KEY'),
            'webhook_secret' => env('WAVE_WEBHOOK_SECRET'),
            'webhook_ips' => env('WAVE_WEBHOOK_IPS'),
        ],
        'airtel' => [
            // UAT (sandbox) by default; https://openapi.airtel.africa in production.
            'base_url' => env('AIRTEL_BASE_URL', 'https://openapiuat.airtel.africa'),
            'client_id' => env('AIRTEL_CLIENT_ID'),
            'client_secret' => env('AIRTEL_CLIENT_SECRET'),
            'country' => env('AIRTEL_COUNTRY', 'NE'),
            'webhook_secret' => env('AIRTEL_WEBHOOK_SECRET'),
            'webhook_ips' => env('AIRTEL_WEBHOOK_IPS'),
        ],
        // No public API known yet: connected later directly or through a regional aggregator (section 9).
        'nita' => [],
        'amana' => [],
    ],

    // Status polling when a webhook is late: first check after this many seconds, then backing off.
    'payment_poll_seconds' => (int) env('EVENTIC_PAYMENT_POLL_SECONDS', 5),

    // Smallest payout an organizer can request, in FCFA. The super admin can change it (setting min_payout).
    'min_payout' => (int) env('EVENTIC_MIN_PAYOUT', 5000),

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
