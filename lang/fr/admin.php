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
];
