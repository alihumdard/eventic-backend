<?php

// Payout e-mails (App\Mail\PayoutUpdate). :ref, :amount, :organizer come from the payout.
return [
    'requested' => [
        'subject' => 'New payout request :ref (:amount)',
        'title' => 'New payout request',
        'intro' => ':organizer is asking for a payout of :amount.',
        'next' => 'Check the balance, then approve the request or reject it with a reason.',
        'button' => 'See the requests',
    ],
    'approved' => [
        'subject' => 'Payout request :ref approved',
        'title' => 'Your request is approved',
        'intro' => 'The EvenTIC team approved your payout request of :amount.',
        'next' => 'The transfer will be made to your mobile money account. You will get an e-mail with its reference.',
        'button' => 'See my payouts',
    ],
    'paid' => [
        'subject' => 'Payout :ref sent (:amount)',
        'title' => 'The transfer is done',
        'intro' => 'We sent :amount to your mobile money account.',
        'next' => 'Keep the transfer reference: your operator will ask for it if you have a question.',
        'button' => 'See my payouts',
    ],
    'rejected' => [
        'subject' => 'Payout request :ref rejected',
        'title' => 'Your request was rejected',
        'intro' => 'Your payout request of :amount was not accepted. The amount stays in your balance.',
        'next' => 'You can fix the problem and make a new request.',
        'button' => 'See my payouts',
    ],
    'reference' => 'Reference',
    'organizer' => 'Organizer',
    'amount' => 'Amount',
    'method' => 'Paid to',
    'transfer' => 'Transfer reference',
    'reason' => 'Reason',
    'footer' => 'A question? Write to us at :support. This e-mail is sent automatically by EvenTIC.',
];
