<?php

// N1: super admin.
return [
    'saved' => 'Modifications enregistrées.',
    'organizers' => [
        'verified' => "Organisateur vérifié : il peut maintenant publier ses événements.",
        'suspended' => "Organisateur suspendu : ses événements ne sont plus visibles ni en vente en ligne.",
        'restored' => "Organisateur rétabli.",
        'commission_saved' => 'Taux de commission enregistré.',
    ],
    'payouts' => [
        'approved' => 'Demande approuvée. Effectuez le virement puis enregistrez-le.',
        'paid' => 'Paiement enregistré. Le solde de l’organisateur a été mis à jour.',
        'rejected' => 'Demande refusée. L’organisateur verra le motif.',
        'wrong_status' => 'Cette demande a déjà été traitée.',
        'above_balance' => 'Le montant dépasse le solde actuel de l’organisateur.',
    ],
    'settings' => [
        'saved' => 'Réglages enregistrés.',
        'provider_saved' => 'Clés enregistrées (chiffrées).',
        'bad_password' => 'Mot de passe incorrect.',
        'testimonial_saved' => 'Témoignage enregistré.',
        'testimonial_deleted' => 'Témoignage supprimé.',
    ],
    'events' => [
        'not_refundable' => 'Cette commande ne peut pas être marquée remboursée : elle n\'appartient pas à un événement annulé ou elle est déjà remboursée.',
        'refunded' => 'Remboursement de la commande :ref enregistré.',
    ],
    'content' => [
        'partner_saved' => 'Partenaire enregistré.',
        'partner_deleted' => 'Partenaire supprimé.',
        'page_saved' => 'Page enregistrée.',
        'mail_subject' => 'Message de contact : :name (:subject)',
        'mail_title' => 'Nouveau message depuis le formulaire de contact',
        'mail_from' => 'De',
        'mail_about' => 'Sujet',
        'mail_reply' => 'Répondez directement à cet e-mail : la réponse part chez l\'expéditeur.',
        'mail_button' => 'Voir les messages',
    ],
];
