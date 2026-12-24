<?php

namespace App\Http\Resources;

use App\Services\Ticketing;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class EventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $categories = $this->whenLoaded('ticketCategories');

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->title(),
            'title_fr' => $this->title_fr,
            'title_en' => $this->title_en,
            'description' => app()->getLocale() === 'en' && $this->description_en ? $this->description_en : $this->description_fr,
            'category' => $this->category,
            'venue_name' => $this->venue_name,
            'venue_address' => $this->venue_address,
            'city' => $this->city,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'poster_url' => $this->poster_path ? Storage::disk('public')->url($this->poster_path) : null,
            'status' => $this->status,
            'is_featured' => $this->is_featured,
            'is_on_sale' => $this->isOnSale(),
            'max_tickets_per_order' => $this->max_tickets_per_order,
            'price_from' => $this->whenLoaded('ticketCategories', fn () => $this->ticketCategories->where('is_active', true)->min('price')),
            'currency' => config('eventic.currency'),
            'organizer' => $this->whenLoaded('organizer', fn () => [
                'name' => $this->organizer->name,
                'slug' => $this->organizer->slug,
            ]),
            // Optional page sections the organizer fills in (screen 24). Only real data: empty sections are hidden.
            'details' => $this->details(),
            // Remaining = quota − sold − what other buyers hold right now during checkout.
            'ticket_categories' => $this->whenLoaded('ticketCategories', function () {
                $held = app(Ticketing::class)->held($this->id);

                return $this->ticketCategories
                    ->where('is_active', true)
                    ->values()
                    ->map(fn ($c) => [
                        'id' => $c->id,
                        'name' => $c->name,
                        'description' => $c->description,
                        'price' => $c->price,
                        'remaining' => $c->remaining($held[$c->id] ?? 0),
                        'sold_out' => $c->remaining($held[$c->id] ?? 0) === 0,
                    ]);
            }),
        ];
    }

    /** settings.highlights / video_url / speakers / faqs, localized and with public photo URLs. */
    private function details(): array
    {
        $s = $this->settings ?? [];
        $en = app()->getLocale() === 'en';
        $pick = fn (array $row, string $key) => $en && ! empty($row[$key.'_en']) ? $row[$key.'_en'] : ($row[$key] ?? null);

        return [
            'highlights' => array_values(array_intersect($s['highlights'] ?? [], config('eventic.event_highlights'))),
            'video_url' => $s['video_url'] ?? null,
            'gallery' => collect($s['gallery'] ?? [])->filter()->map(fn ($path) => Storage::disk('public')->url($path))->values(),
            'speakers' => collect($s['speakers'] ?? [])->map(fn ($p) => [
                'name' => $p['name'] ?? '',
                'role' => $pick($p, 'role'),
                'photo_url' => ! empty($p['photo_path']) ? Storage::disk('public')->url($p['photo_path']) : null,
            ])->filter(fn ($p) => $p['name'] !== '')->values(),
            'faqs' => collect($s['faqs'] ?? [])->map(fn ($f) => [
                'question' => $pick($f, 'question'),
                'answer' => $pick($f, 'answer'),
            ])->filter(fn ($f) => $f['question'] && $f['answer'])->values(),
        ];
    }
}
