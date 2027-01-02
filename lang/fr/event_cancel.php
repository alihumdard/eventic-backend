<?php

// Event cancellation (App\Services\EventCancellation).
return [
    'done' => 'Événement annulé. :tickets billet(s) annulé(s), :orders acheteur(s) prévenu(s) par e-mail.',
    'already' => 'Cet événement est déjà annulé.',
    'over' => 'Cet événement est terminé : il ne peut plus être annulé.',
    'has_sales' => 'Des billets sont déjà vendus : annulez l\'événement au lieu de le repasser en brouillon.',
    'mail' => [
        'subject' => 'Événement annulé : :event',
        'title' => 'Cet événement est annulé',
        'intro' => 'L\'organisateur a annulé « :event ». Nous sommes désolés pour ce changement.',
        'paid' => 'Montant payé',
        'reason' => 'Motif de l\'organisateur',
        'void' => 'Vos billets ne sont plus valables et ne permettent pas l\'entrée.',
        'refund' => 'L\'équipe EvenTIC vous contactera pour le remboursement de :amount. Vous pouvez aussi écrire à :email en indiquant votre référence.',
    ],
];
