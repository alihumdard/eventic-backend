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
    'unknown' => ['title' => 'Notification', 'body' => ''],
];
