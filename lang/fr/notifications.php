<?php

// In-app notifications (screen 19). :event, :ref, :count, :time, :venue come from the notification.
return [
    'booking_confirmed' => [
        'title' => 'Réservation confirmée',
        'body' => '{1} Votre réservation pour « :event » est confirmée : 1 billet, référence :ref.|[2,*] Votre réservation pour « :event » est confirmée : :count billets, référence :ref.',
    ],
    'event_reminder' => [
        'title' => 'Rappel d’événement',
        'body' => '« :event » a lieu demain à :time, :venue. Pensez à vos billets.',
    ],
    'password_changed' => [
        'title' => 'Mot de passe modifié',
        'body' => 'Votre mot de passe a été modifié. Si ce n’est pas vous, contactez le support.',
    ],
    'event_cancelled' => [
        'title' => 'Événement annulé',
        'body' => '« :event » est annulé par l’organisateur. Vos billets (référence :ref) ne sont plus valables ; EvenTIC vous contactera pour le remboursement.',
    ],
    'unknown' => ['title' => 'Notification', 'body' => ''],
];
