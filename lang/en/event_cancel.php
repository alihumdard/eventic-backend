<?php

// Event cancellation (App\Services\EventCancellation).
return [
    'done' => 'Event cancelled. :tickets ticket(s) voided, :orders buyer(s) told by e-mail.',
    'already' => 'This event is already cancelled.',
    'over' => 'This event is over: it can no longer be cancelled.',
    'has_sales' => 'Tickets are already sold: cancel the event instead of moving it back to draft.',
    'mail' => [
        'subject' => 'Event cancelled: :event',
        'title' => 'This event is cancelled',
        'intro' => 'The organizer cancelled “:event”. We are sorry for this change.',
        'paid' => 'Amount paid',
        'reason' => 'Organizer’s reason',
        'void' => 'Your tickets are no longer valid and do not give entry.',
        'refund' => 'The EvenTIC team will contact you about the refund of :amount. You can also write to :email with your reference.',
    ],
];
