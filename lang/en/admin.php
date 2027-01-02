<?php

// N1: super admin.
return [
    'saved' => 'Changes saved.',
    'organizers' => [
        'verified' => 'Organizer verified: they can now publish their events.',
        'suspended' => 'Organizer suspended: their events are no longer listed or sold online.',
        'restored' => 'Organizer restored.',
        'commission_saved' => 'Commission rate saved.',
    ],
    'payouts' => [
        'approved' => 'Request approved. Make the transfer, then record it.',
        'paid' => 'Payment recorded. The organizer’s balance was updated.',
        'rejected' => 'Request rejected. The organizer will see the reason.',
        'wrong_status' => 'This request was already handled.',
        'above_balance' => 'The amount is above the organizer’s current balance.',
    ],
    'settings' => [
        'saved' => 'Settings saved.',
        'provider_saved' => 'Keys saved (encrypted).',
        'bad_password' => 'Wrong password.',
        'testimonial_saved' => 'Testimonial saved.',
        'testimonial_deleted' => 'Testimonial deleted.',
    ],
    'events' => [
        'not_refundable' => 'This order cannot be marked refunded: it is not from a cancelled event, or it is already refunded.',
        'refunded' => 'Refund of order :ref recorded.',
    ],
    'content' => [
        'partner_saved' => 'Partner saved.',
        'partner_deleted' => 'Partner deleted.',
        'page_saved' => 'Page saved.',
        'mail_subject' => 'Contact message: :name (:subject)',
        'mail_title' => 'New message from the contact form',
        'mail_from' => 'From',
        'mail_about' => 'Subject',
        'mail_reply' => 'Reply to this e-mail directly: the answer goes to the sender.',
        'mail_button' => 'See the messages',
    ],
];
