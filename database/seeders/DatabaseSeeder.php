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
