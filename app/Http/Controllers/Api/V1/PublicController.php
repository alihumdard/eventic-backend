<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\EventResource;
use App\Mail\ContactReceived;
use App\Models\ContactMessage;
use App\Models\Event;
use App\Models\Organizer;
use App\Models\Page;
use App\Models\Partner;
use App\Models\Setting;
use App\Models\Testimonial;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class PublicController extends Controller
{
    /** GET /events?q=&category=&city=&date=today|week|month&sort=date|price */
    /**
     * Public event list (screen 02): search, categories, city, date range, max price, sort and paging.
     * meta.facets gives the per-category counts and the highest price, for the filter sidebar.
     */
    public function events(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:200'], // one or several, comma separated
            'city' => ['nullable', 'string', 'max:60'],
            'date' => ['nullable', 'in:today,week,weekend,month'],
            'max_price' => ['nullable', 'integer', 'min:0'],
            'sort' => ['nullable', 'in:date,price_asc,price_desc'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:48'],
        ]);

        $minPrice = '(select min(price) from ticket_categories where ticket_categories.event_id = events.id and is_active = 1)';
        $categories = array_filter(explode(',', (string) $request->category));

        // Everything except the category filter, so the sidebar counts stay meaningful while categories are ticked.
        $base = Event::listed()
            ->when($request->q, fn ($q, $term) => $q->where(fn ($w) => $w
                ->where('title_fr', 'like', "%{$term}%")
                ->orWhere('title_en', 'like', "%{$term}%")
                ->orWhere('venue_name', 'like', "%{$term}%")))
            ->when($request->city, fn ($q, $c) => $q->where('city', $c))
            ->when($request->date, fn ($q, $d) => $q->whereBetween('starts_at', match ($d) {
                'today' => [now()->startOfDay(), now()->endOfDay()],
                'week' => [now()->startOfDay(), now()->endOfWeek()],
                'weekend' => [now()->endOfWeek()->subDays(1)->startOfDay(), now()->endOfWeek()],
                'month' => [now()->startOfDay(), now()->endOfMonth()],
            }))
            ->when($request->filled('max_price'), fn ($q) => $q->whereRaw("{$minPrice} <= ?", [$request->integer('max_price')]));

        $facets = [
            'cities' => Event::listed()->distinct()->orderBy('city')->pluck('city'),
            'categories' => (clone $base)->selectRaw('category, count(*) as total')->groupBy('category')->pluck('total', 'category'),
            'max_price' => (int) Event::listed()->join('ticket_categories', 'ticket_categories.event_id', '=', 'events.id')
                ->where('ticket_categories.is_active', true)->max('ticket_categories.price'),
        ];

        $query = (clone $base)->with(['ticketCategories', 'organizer'])
            ->when($categories, fn ($q) => $q->whereIn('category', $categories));

        match ($request->input('sort', 'date')) {
            'price_asc' => $query->orderByRaw("{$minPrice} asc"),
            'price_desc' => $query->orderByRaw("{$minPrice} desc"),
            default => $query->orderBy('starts_at'),
        };

        return EventResource::collection($query->paginate($request->integer('per_page', 9))->withQueryString())
            ->additional(['meta' => ['facets' => $facets]]);
    }

    public function event(Event $event): EventResource
    {
        // A cancelled event keeps its page, so buyers following an old link see that it is cancelled.
        abort_unless(in_array($event->status, ['published', 'cancelled'], true) && $event->visibility !== 'private' && $event->organizer?->status !== 'suspended', 404);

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
            'partners' => Partner::orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (Partner $p) => ['name' => $p->name, 'logo_url' => Storage::disk('public')->url($p->logo_path), 'url' => $p->url])->values(),
        ]);
    }

    public function page(Page $page): JsonResponse
    {
        abort_unless($page->is_published && $page->body_fr, 404);
        $en = app()->getLocale() === 'en';

        return response()->json([
            'slug' => $page->slug,
            'title' => $en && $page->title_en ? $page->title_en : $page->title_fr,
            'body' => $en && $page->body_en ? $page->body_en : $page->body_fr,
        ]);
    }

    /**
     * GET /how-it-works: the "Watch it in action" videos, set by the super admin in settings.
     * how_it_works.video_url: main video (YouTube, Vimeo or an .mp4 URL).
     * how_it_works.clips: JSON list of {title_fr, title_en, text_fr, text_en, duration, url}.
     * With no video set, video is null and the page hides the section.
     */
    public function howItWorks(): JsonResponse
    {
        $en = app()->getLocale() === 'en';
        $pick = fn (array $c, string $field) => ($en && ! empty($c[$field.'_en'])) ? $c[$field.'_en'] : ($c[$field.'_fr'] ?? '');

        $clips = json_decode((string) Setting::get('how_it_works.clips', '[]'), true);
        $clips = collect(is_array($clips) ? $clips : [])
            ->filter(fn ($c) => is_array($c) && ! empty($c['url']) && ! empty($c['title_fr']))
            ->map(fn (array $c) => [
                'title' => $pick($c, 'title'),
                'text' => $pick($c, 'text'),
                'duration' => $c['duration'] ?? null,
                'url' => $c['url'],
            ])
            ->values();

        return response()->json([
            'video_url' => Setting::get('how_it_works.video_url') ?: null,
            'clips' => $clips,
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

        $message = ContactMessage::create($data);
        // The super admins read it in their mailbox too (reply goes to the sender).
        try {
            User::where('role', 'super_admin')->where('status', 'active')->get(['email', 'locale'])
                ->each(fn (User $admin) => Mail::to($admin->email)->queue(new ContactReceived($message, $admin->locale)));
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['message' => __('messages.contact_received')], 201);
    }
}
