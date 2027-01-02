<?php

// In-app notifications (screen 19). :event, :ref, :count, :time, :venue come from the notification.
return [
    'booking_confirmed' => [
        'title' => 'Booking confirmed',
        'body' => '{1} Your booking for “:event” is confirmed: 1 ticket, reference :ref.|[2,*] Your booking for “:event” is confirmed: :count tickets, reference :ref.',
    ],
    'event_reminder' => [
        'title' => 'Event reminder',
        'body' => '“:event” is tomorrow at :time, :venue. Remember your tickets.',
    ],
    'password_changed' => [
        'title' => 'Password changed',
        'body' => 'Your password was changed. If this was not you, contact support.',
    ],
    'event_cancelled' => [
        'title' => 'Event cancelled',
        'body' => '“:event” was cancelled by the organizer. Your tickets (reference :ref) are no longer valid; EvenTIC will contact you about the refund.',
    ],
    'sale_new' => [
        'title' => 'New sale',
        'body' => '{1} 1 ticket sold online for “:event” (:amount), order :ref.|[2,*] :count tickets sold online for “:event” (:amount), order :ref.',
    ],
    'sales_milestone' => [
        'title' => ':pct% of tickets sold',
        'body' => '“:event”: :sold tickets sold out of :capacity.',
    ],
    'sold_out' => [
        'title' => 'Sold out!',
        'body' => 'Every ticket for “:event” is sold (:sold tickets).',
    ],
    'category_sold_out' => [
        'title' => 'Category sold out',
        'body' => '“:category” is sold out for “:event” (:quota tickets). The other categories are still on sale.',
    ],
    'payout_approved' => [
        'title' => 'Payout approved',
        'body' => 'Your payout request :ref (:amount) is approved. The transfer follows.',
    ],
    'payout_paid' => [
        'title' => 'Payout paid',
        'body' => 'Payout :ref (:amount) has been sent.',
    ],
    'payout_rejected' => [
        'title' => 'Payout declined',
        'body' => 'Your payout request :ref (:amount) is declined. The amount stays in your balance; the reason is in the e-mail and on the Payouts page.',
    ],
    'unknown' => ['title' => 'Notification', 'body' => ''],
];
