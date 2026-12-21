<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Event;
use App\Models\Organizer;
use App\Models\Page;
use App\Models\Setting;
use App\Models\StaffAssignment;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Local development data. Every demo account uses the password "password".
 * Never run this seeder on production.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // ---- Platform settings ------------------------------------------
        Setting::put('commission_rate', (string) config('eventic.commission_rate'));
        Setting::put('service_fee', '0');

        // ---- Accounts, one per role --------------------------------------
        $admin = User::create([
            'name' => 'Admin EvenTIC', 'email' => 'admin@eventic.test',
            'password' => 'password', 'role' => Role::SuperAdmin, 'email_verified_at' => now(),
        ]);

        $orgUser = User::create([
            'name' => 'Aïcha Moussa', 'email' => 'organizer@eventic.test', 'phone' => '+22790000001',
            'password' => 'password', 'role' => Role::Organizer, 'email_verified_at' => now(),
        ]);

        $organizer = Organizer::create([
            'user_id' => $orgUser->id, 'name' => 'Niamey Live Productions', 'slug' => 'niamey-live',
            'email' => $orgUser->email, 'phone' => $orgUser->phone, 'city' => 'Niamey',
            'status' => 'verified', 'verified_at' => now(), 'verified_by' => $admin->id,
            'payout_method' => 'wave', 'payout_account' => '+22790000001', 'payout_account_name' => 'Aïcha Moussa',
        ]);

        $boxOffice = User::create([
            'name' => 'Guichet 1', 'email' => 'boxoffice@eventic.test', 'password' => 'password',
            'role' => Role::BoxOffice, 'created_by' => $orgUser->id, 'email_verified_at' => now(),
        ]);

        $gate = User::create([
            'name' => 'Contrôle Entrée A', 'email' => 'gate@eventic.test', 'password' => 'password',
            'role' => Role::Gate, 'created_by' => $orgUser->id, 'email_verified_at' => now(),
        ]);

        User::create([
            'name' => 'Ibrahim Saley', 'email' => 'buyer@eventic.test', 'phone' => '+22790000002',
            'password' => 'password', 'role' => Role::Buyer, 'email_verified_at' => now(),
        ]);

        // ---- Events (Niamey, prices in FCFA) -----------------------------
        // Ordered like the home design: concert, conference, comedy, sport (days from today).
        $events = [
            ['Concert Live : Nuit de l\'Afrobeat', 'Live Concert: Afrobeat Night', 'concert', 'Centre Culturel Franco-Nigérien', 12, true,
                [['Normal', 3000, 500, 'N-'], ['VIP', 10000, 100, 'VIP-']]],
            ['Forum Tech Niger 2027', 'Niger Tech Forum 2027', 'conference', 'Centre International de Conférences Mahatma Gandhi', 16, true,
                [['Standard', 2000, 400, 'S-'], ['Premium', 7500, 80, 'P-']]],
            ['Soirée Stand-up : Rire à Niamey', 'Stand-up Night: Laugh in Niamey', 'comedy', 'Palais du 29 Juillet', 20, true,
                [['Normal', 2500, 600, 'N-'], ['VIP', 7500, 120, 'VIP-']]],
            ['Match de gala : Niamey vs Zinder', 'Gala match: Niamey vs Zinder', 'sport', 'Stade Général Seyni Kountché', 27, true,
                [['Tribune', 1000, 3000, 'T-'], ['Tribune d\'honneur', 5000, 300, 'TH-']]],
            // Later dates, so the home page keeps the four above; they fill the events list (screen 02).
            ['Festival des Arts du Sahel', 'Sahel Arts Festival', 'festival', 'Parc des expositions de Niamey', 33, false,
                [['Pass jour', 2000, 1500, 'J-'], ['Pass 3 jours', 5000, 500, 'P3-']]],
            ['Théâtre : Les Contes du Fleuve', 'Theatre: Tales of the River', 'theatre', 'Centre Culturel Oumarou Ganda', 38, false,
                [['Normal', 1500, 300, 'N-'], ['Premium', 4000, 60, 'P-']]],
            ['Concert acoustique au bord du fleuve', 'Acoustic concert by the river', 'concert', 'Jardin du Musée National Boubou Hama', 41, false,
                [['Normal', 2500, 250, 'N-'], ['VIP', 8000, 40, 'VIP-']]],
            ['Salon de l\'Entrepreneuriat Jeunes', 'Young Entrepreneurs Fair', 'conference', 'Palais des Congrès de Niamey', 45, false,
                [['Visiteur', 1000, 800, 'V-'], ['Atelier', 5000, 120, 'A-']]],
            ['Tournoi de lutte traditionnelle', 'Traditional wrestling tournament', 'sport', 'Arène de lutte de Niamey', 49, false,
                [['Tribune', 500, 4000, 'T-'], ['Tribune VIP', 3000, 200, 'TV-']]],
            ['Festival des Musiques Urbaines', 'Urban Music Festival', 'festival', 'Stade Général Seyni Kountché', 56, false,
                [['Normal', 3000, 5000, 'N-'], ['VIP', 15000, 300, 'VIP-']]],
        ];

        // Event page sections (screen 24). No invented artists or speakers: organizers add their own.
        $highlights = [
            'concert' => ['live_music', 'artists', 'stage_sound', 'food', 'vip'],
            'festival' => ['live_music', 'artists', 'food', 'family', 'security'],
            'conference' => ['speakers', 'networking', 'workshops', 'seating', 'parking'],
            'comedy' => ['artists', 'stage_sound', 'seating', 'food', 'vip'],
            'theatre' => ['artists', 'seating', 'stage_sound', 'family', 'parking'],
            'sport' => ['family', 'food', 'security', 'parking', 'vip'],
        ];
        // How tickets work on EvenTIC: true for every event.
        $faqs = [
            ['question' => 'Comment vais-je recevoir mon billet ?', 'question_en' => 'How will I receive my ticket?',
                'answer' => 'Après le paiement, votre billet avec QR code est envoyé par e-mail et reste disponible dans « Mes billets ».',
                'answer_en' => 'After payment, your ticket with its QR code is sent by email and stays available in "My tickets".'],
            ['question' => 'Quels moyens de paiement sont acceptés ?', 'question_en' => 'Which payment methods are accepted?',
                'answer' => 'Wave, Airtel Money, NITA et AMANA. Tous les prix sont en FCFA.',
                'answer_en' => 'Wave, Airtel Money, NITA and AMANA. All prices are in FCFA.'],
            ['question' => 'Puis-je acheter mon billet sur place ?', 'question_en' => 'Can I buy my ticket on site?',
                'answer' => 'Oui, au guichet le jour de l\'événement, dans la limite des places disponibles.',
                'answer_en' => 'Yes, at the box office on the day of the event, while tickets remain.'],
            ['question' => 'Que faire si je perds mon billet ?', 'question_en' => 'What if I lose my ticket?',
                'answer' => 'Connectez-vous à votre compte et affichez-le à nouveau depuis « Mes billets ». Chaque QR code n\'est valable qu\'une seule fois.',
                'answer_en' => 'Log in to your account and open it again from "My tickets". Each QR code can be used only once.'],
        ];

        foreach ($events as [$fr, $en, $category, $venue, $inDays, $featured, $categories]) {
            $event = Event::create([
                'organizer_id' => $organizer->id,
                'slug' => Str::slug($fr),
                'title_fr' => $fr,
                'title_en' => $en,
                'description_fr' => "Rejoignez-nous pour {$fr}. Billets disponibles en ligne et au guichet.",
                'description_en' => "Join us for {$en}. Tickets available online and at the box office.",
                'category' => $category,
                'venue_name' => $venue,
                'city' => 'Niamey',
                'starts_at' => now()->addDays($inDays)->setTime(19, 0),
                'ends_at' => now()->addDays($inDays)->setTime(23, 30),
                'sales_start' => now()->subDay(),
                'status' => 'published',
                'visibility' => 'public',
                'is_featured' => $featured,
                'published_at' => now(),
                'settings' => [
                    'highlights' => $highlights[$category] ?? [],
                    'faqs' => $faqs,
                ],
            ]);

            foreach ($categories as $i => [$name, $price, $quota, $prefix]) {
                $event->ticketCategories()->create([
                    'name' => $name, 'price' => $price, 'quota' => $quota,
                    'seat_prefix' => $prefix, 'sort_order' => $i,
                ]);
            }

            StaffAssignment::create(['user_id' => $boxOffice->id, 'event_id' => $event->id, 'type' => 'box_office']);
            StaffAssignment::create(['user_id' => $gate->id, 'event_id' => $event->id, 'type' => 'gate']);
        }

        // Sample lineup and photo for the first concert, so the event page shows every section in development.
        // The names are marked as examples: real organizers enter their own artists (screen 24).
        // Pictures: storage/app/public/demo (copies of frontend/public/images/demo).
        $concert = Event::where('slug', 'concert-live-nuit-de-lafrobeat')->first();
        $concert->update(['settings' => array_merge($concert->settings, [
            'gallery' => ['demo/gallery/concert-crowd.jpg'],
            'speakers' => [
                ['name' => 'DJ Kemo', 'role' => 'Hip-Hop / Rap · exemple', 'role_en' => 'Hip-Hop / Rap · sample', 'photo_path' => 'demo/artists/artist-1.jpg'],
                ['name' => 'Aïcha B.', 'role' => 'Afrobeat / Urbain · exemple', 'role_en' => 'Afrobeat / Urban · sample', 'photo_path' => 'demo/artists/artist-2.jpg'],
                ['name' => 'MC Rayan', 'role' => 'Rap / Trap · exemple', 'role_en' => 'Rap / Trap · sample', 'photo_path' => 'demo/artists/artist-3.jpg'],
            ],
        ])]);

        // ---- CMS pages ---------------------------------------------------
        Page::create([
            'slug' => 'about', 'title_fr' => 'À propos d\'EvenTIC', 'title_en' => 'About EvenTIC',
            'body_fr' => 'EvenTIC est la plateforme de billetterie en ligne, de guichet et de contrôle d\'accès pour les événements au Niger.',
            'body_en' => 'EvenTIC is the online ticketing, box office and access control platform for events in Niger.',
        ]);

        Page::create([
            'slug' => 'organizers', 'title_fr' => 'Pour les organisateurs', 'title_en' => 'For organizers',
            'body_fr' => 'Création d\'événement gratuite. Commission de 3 % par billet vendu. Paiement par Wave, Airtel Money, NITA et AMANA.',
            'body_en' => 'Free event creation. 3% commission per ticket sold. Payment by Wave, Airtel Money, NITA and AMANA.',
        ]);
    }
}
