<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\EventResource;
use App\Models\ContactMessage;
use App\Models\Event;
use App\Models\Organizer;
use App\Models\Page;
use App\Models\Partner;
use App\Models\Testimonial;
use App\Models\Ticket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class PublicController extends Controller
{
    /** GET /events?q=&category=&city=&date=today|week|month&sort=date|price */
    public function events(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:30'],
            'city' => ['nullable', 'string', 'max:60'],
            'date' => ['nullable', 'in:today,week,month'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:48'],
        ]);

        $events = Event::listed()
            ->with(['ticketCategories', 'organizer'])
            ->when($request->q, fn ($q, $term) => $q->where(fn ($w) => $w
                ->where('title_fr', 'like', "%{$term}%")
                ->orWhere('title_en', 'like', "%{$term}%")
                ->orWhere('venue_name', 'like', "%{$term}%")))
            ->when($request->category, fn ($q, $c) => $q->where('category', $c))
            ->when($request->city, fn ($q, $c) => $q->where('city', $c))
            ->when($request->date, fn ($q, $d) => $q->whereBetween('starts_at', [
                now()->startOfDay(),
                match ($d) { 'today' => now()->endOfDay(), 'week' => now()->endOfWeek(), 'month' => now()->endOfMonth() },
            ]))
            ->orderBy('starts_at')
            ->paginate($request->integer('per_page', 12));

        return EventResource::collection($events);
    }

    public function event(Event $event): EventResource
    {
        abort_unless($event->status === 'published' && $event->visibility !== 'private', 404);

        return new EventResource($event->load(['ticketCategories', 'organizer']));
    }

    /** Everything the home page needs in one call. */
    public function home(): JsonResponse
    {
        return response()->json([
            'featured' => EventResource::collection(
                Event::listed()->where('is_featured', true)->with(['ticketCategories', 'organizer'])->orderBy('starts_at')->limit(6)->get()
            ),
            'upcoming' => EventResource::collection(
                Event::listed()->with(['ticketCategories', 'organizer'])->orderBy('starts_at')->limit(8)->get()
            ),
            'categories' => Event::listed()->selectRaw('category, count(*) as total')->groupBy('category')->pluck('total', 'category'),
            // Cities that have listed events, for the home search bar.
            'cities' => Event::listed()->distinct()->orderBy('city')->pluck('city'),
            // Real platform figures for the home stats band (no invented numbers, section 13). Cached 10 minutes.
            'stats' => Cache::remember('home:stats', 600, fn () => [
                'events' => Event::where('status', 'published')->count(),
                'tickets_sold' => Ticket::whereIn('status', ['valid', 'used'])->count(),
                'organizers' => Organizer::where('status', 'verified')->count(),
            ]),
            // Only real, approved testimonials (section 13).
            'testimonials' => Testimonial::where('is_approved', true)->orderBy('sort_order')->get()->map(fn ($t) => [
                'author_name' => $t->author_name,
                'author_role' => app()->getLocale() === 'en' && $t->author_role_en ? $t->author_role_en : $t->author_role,
                'quote' => app()->getLocale() === 'en' && $t->quote_en ? $t->quote_en : $t->quote_fr,
                'rating' => $t->rating,
                'photo_url' => $t->photo_path ? Storage::disk('public')->url($t->photo_path) : null,
            ]),
            'partners' => Partner::orderBy('sort_order')->get(['name', 'logo_path', 'url']),
        ]);
    }

    public function page(Page $page): JsonResponse
    {
        abort_unless($page->is_published, 404);
        $en = app()->getLocale() === 'en';

        return response()->json([
            'slug' => $page->slug,
            'title' => $en && $page->title_en ? $page->title_en : $page->title_fr,
            'body' => $en && $page->body_en ? $page->body_en : $page->body_fr,
        ]);
    }

    public function contact(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:32'],
            'subject' => ['nullable', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:5000'],
        ]);

        ContactMessage::create($data);

        return response()->json(['message' => __('messages.contact_received')], 201);
    }
}
