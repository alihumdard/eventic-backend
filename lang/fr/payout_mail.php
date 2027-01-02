<?php

// Payout e-mails (App\Mail\PayoutUpdate). :ref, :amount, :organizer come from the payout.
return [
    'requested' => [
        'subject' => 'Nouvelle demande de paiement :ref (:amount)',
        'title' => 'Nouvelle demande de paiement',
        'intro' => ':organizer demande le versement de :amount.',
        'next' => 'Vérifiez le solde puis validez la demande ou refusez-la avec un motif.',
        'button' => 'Voir les demandes',
    ],
    'approved' => [
        'subject' => 'Demande de paiement :ref validée',
        'title' => 'Votre demande est validée',
        'intro' => 'L\'équipe EvenTIC a validé votre demande de paiement de :amount.',
        'next' => 'Le virement sera effectué sur votre compte mobile money. Vous recevrez un e-mail avec sa référence.',
        'button' => 'Voir mes paiements',
    ],
    'paid' => [
        'subject' => 'Paiement :ref effectué (:amount)',
        'title' => 'Le virement est effectué',
        'intro' => 'Nous avons envoyé :amount sur votre compte mobile money.',
        'next' => 'Gardez la référence du transfert : elle sert en cas de question à votre opérateur.',
        'button' => 'Voir mes paiements',
    ],
    'rejected' => [
        'subject' => 'Demande de paiement :ref refusée',
        'title' => 'Votre demande a été refusée',
        'intro' => 'Votre demande de paiement de :amount n\'a pas été acceptée. Le montant reste sur votre solde.',
        'next' => 'Vous pouvez corriger le problème puis faire une nouvelle demande.',
        'button' => 'Voir mes paiements',
    ],
    'reference' => 'Référence',
    'organizer' => 'Organisateur',
    'amount' => 'Montant',
    'method' => 'Versement sur',
    'transfer' => 'Référence du transfert',
    'reason' => 'Motif',
    'footer' => 'Une question ? Écrivez-nous à :support. Cet e-mail est envoyé automatiquement par EvenTIC.',
];
