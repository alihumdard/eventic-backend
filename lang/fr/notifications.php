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
    'sale_new' => [
        'title' => 'Nouvelle vente',
        'body' => '{1} 1 billet vendu en ligne pour « :event » (:amount), commande :ref.|[2,*] :count billets vendus en ligne pour « :event » (:amount), commande :ref.',
    ],
    'sales_milestone' => [
        'title' => ':pct % des billets vendus',
        'body' => '« :event » : :sold billets vendus sur :capacity.',
    ],
    'sold_out' => [
        'title' => 'Complet !',
        'body' => 'Tous les billets de « :event » sont vendus (:sold billets).',
    ],
    'category_sold_out' => [
        'title' => 'Catégorie complète',
        'body' => '« :category » est complète pour « :event » (:quota billets). Les autres catégories restent en vente.',
    ],
    'payout_approved' => [
        'title' => 'Retrait approuvé',
        'body' => 'Votre demande de retrait :ref (:amount) est approuvée. Le virement suit.',
    ],
    'payout_paid' => [
        'title' => 'Retrait payé',
        'body' => 'Le retrait :ref (:amount) a été versé.',
    ],
    'payout_rejected' => [
        'title' => 'Retrait refusé',
        'body' => 'Votre demande de retrait :ref (:amount) est refusée. Le montant reste sur votre solde ; le motif est dans l’e-mail et sur la page Paiements.',
    ],
    'unknown' => ['title' => 'Notification', 'body' => ''],
];
