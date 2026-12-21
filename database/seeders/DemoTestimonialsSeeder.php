<?php

namespace Database\Seeders;

use App\Models\Testimonial;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * SAMPLE testimonials, only for previewing the home design on a local machine.
 * Section 13 forbids invented testimonials on the live site: real ones come from the
 * client and are approved in the admin panel. This seeder refuses to run in production.
 *
 *   php artisan db:seed --class=DemoTestimonialsSeeder
 */
class DemoTestimonialsSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Sample testimonials must never be seeded in production.');
        }

        $rows = [
            ['Exemple : Organisateur', 'Organisateur d’événements', 'Event Organizer',
                '« EvenTIC a simplifié toute la gestion de notre événement, de la vente en ligne au contrôle d’accès. »',
                '"EvenTIC simplified our entire event process, from online sales to on-site access control."'],
            ['Exemple : Coordinatrice', 'Coordinatrice de conférences', 'Conference Coordinator',
                '« Une plateforme professionnelle et simple, avec un bon support et des paiements fiables. »',
                '"A professional and user-friendly platform with great support and reliable payments."'],
            ['Exemple : Participant', 'Participant', 'Event Attendee',
                '« Réserver a été très facile et l’entrée par QR code rapide et sans souci. »',
                '"Booking was so easy and the QR entry was fast and hassle-free!"'],
            ['Exemple : Guichet', 'Agent de billetterie', 'Box Office Agent',
                '« La vente sur place et l’impression des billets se font en quelques secondes. »',
                '"On-site sales and ticket printing take just a few seconds."'],
        ];

        foreach ($rows as $i => [$name, $roleFr, $roleEn, $fr, $en]) {
            Testimonial::updateOrCreate(['author_name' => $name], [
                'author_role' => $roleFr,
                'author_role_en' => $roleEn,
                'quote_fr' => trim($fr, '« »'),
                'quote_en' => trim($en, '"'),
                'rating' => 5,
                'is_approved' => true,
                'sort_order' => $i,
            ]);
        }
    }
}
