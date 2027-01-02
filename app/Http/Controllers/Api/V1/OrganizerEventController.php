<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Services\EventCancellation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Organizer events (section 10: CRUD /organizer/events and /organizer/events/{id}/categories).
 * Screens 22, 24–26 (create-event wizard) and 27 (my events). Every action is limited to the
 * organizer's own events; the super admin may act on any event.
 */
class OrganizerEventController extends Controller
{
    private const MAX_GALLERY = 10;

    private const MAX_CATEGORIES = 10;

    /** Option flags stored in events.settings (section 13: refunds/transfers stored, automated later). */
    private const OPTIONS = ['show_remaining', 'refunds_enabled', 'transfers_enabled', 'reminders_enabled'];

    /**
     * Screen 27: the organizer's events. Filters: all, published (not over yet), draft, cancelled,
     * past (published or ended, and over). Sort: date, tickets or revenue, "-" for descending.
     * Revenue is the subtotal of paid orders (FCFA), the same figure as the dashboard.
     */
    public function index(Request $request): JsonResponse
    {
        $organizer = $this->organizer($request);
        $filter = $request->query('status');
        $over = 'COALESCE(ends_at, starts_at) < ?';

        $scoped = fn () => $organizer->events();
        $apply = fn ($q, ?string $f) => match ($f) {
            'published' => $q->where('status', 'published')->whereRaw("NOT ($over)", [now()]),
            'past' => $q->where(fn ($w) => $w->where('status', 'ended')
                ->orWhere(fn ($p) => $p->where('status', 'published')->whereRaw($over, [now()]))),
            'draft', 'cancelled' => $q->where('status', $f),
            default => $q,
        };

        $query = $apply($scoped(), $filter)
            ->with('ticketCategories')
            ->withSum(['orders as revenue' => fn ($q) => $q->where('status', 'paid')], 'subtotal')
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->where('title_fr', 'like', '%'.$request->query('q').'%')
                ->orWhere('title_en', 'like', '%'.$request->query('q').'%')
                ->orWhere('venue_name', 'like', '%'.$request->query('q').'%')));

        $sort = (string) $request->query('sort', '');
        $dir = str_starts_with($sort, '-') ? 'desc' : 'asc';
        match (ltrim($sort, '-')) {
            'date' => $query->orderBy('starts_at', $dir),
            'tickets' => $query->withSum('ticketCategories as sold_total', 'sold')->orderBy('sold_total', $dir),
            'revenue' => $query->orderBy('revenue', $dir),
            // Default: upcoming first (soonest on top), then past ones (latest on top).
            default => $query->orderByRaw("$over asc", [now()])
                ->orderByRaw("CASE WHEN $over THEN NULL ELSE starts_at END asc", [now()])
                ->orderByDesc('starts_at'),
        };
        $events = $query->orderByDesc('id')->paginate(10);

        $counts = [];
        foreach (['all', 'published', 'draft', 'cancelled', 'past'] as $f) {
            $counts[$f] = $apply($scoped(), $f)->count();
        }
        $revenue = (int) Order::whereIn('event_id', $organizer->events()->select('id'))->where('status', 'paid')->sum('subtotal');

        return response()->json([
            'data' => $events->getCollection()->map(fn (Event $e) => $this->summary($e) + [
                'revenue' => (int) $e->revenue,
                'ends_at' => $e->ends_at?->toIso8601String(),
                'over' => (bool) ($e->ends_at ?? $e->starts_at)?->isPast(),
                'deletable' => $e->status === 'draft' && ! $e->orders()->exists(),
            ]),
            'meta' => [
                'current_page' => $events->currentPage(),
                'last_page' => $events->lastPage(),
                'per_page' => $events->perPage(),
                'total' => $events->total(),
                'from' => $events->firstItem(),
                'to' => $events->lastItem(),
            ],
            'counts' => $counts,
            'revenue' => $revenue,
        ]);
    }

    /**
     * Screen 27: copy an event into a new draft (details, tickets with nothing sold, sections,
     * options and pictures). Dates are kept; the sales window is cleared.
     */
    public function duplicate(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);
        $event->load('ticketCategories');
        $suffix = ' ('.__('messages.copy', [], 'fr').')';
        $suffixEn = ' ('.__('messages.copy', [], 'en').')';

        $copy = $event->replicate(['slug', 'status', 'published_at', 'is_featured', 'poster_path', 'sales_start', 'sales_end']);
        $copy->title_fr = Str::limit($event->title_fr, 150 - mb_strlen($suffix), '').$suffix;
        $copy->title_en = $event->title_en ? Str::limit($event->title_en, 150 - mb_strlen($suffixEn), '').$suffixEn : null;
        $copy->slug = $this->uniqueSlug($copy->title_fr);
        $copy->status = 'draft';
        $copy->is_featured = false;
        $copy->save();

        $disk = Storage::disk('public');
        $copyFile = function (?string $path, string $folder) use ($disk, $copy): ?string {
            if (! $path || ! $disk->exists($path)) {
                return null;
            }
            $to = "events/{$copy->id}".($folder ? "/$folder" : '').'/'.Str::random(24).'.'.pathinfo($path, PATHINFO_EXTENSION);
            $disk->copy($path, $to);

            return $to;
        };

        $settings = $copy->settings ?? [];
        $settings['gallery'] = array_values(array_filter(array_map(fn ($p) => $copyFile($p, 'gallery'), $settings['gallery'] ?? [])));
        $settings['speakers'] = array_map(function ($s) use ($copyFile) {
            $photo = $copyFile($s['photo_path'] ?? null, 'speakers');
            unset($s['photo_path']);

            return $photo ? $s + ['photo_path' => $photo] : $s;
        }, $settings['speakers'] ?? []);
        $copy->update(['settings' => $settings, 'poster_path' => $copyFile($event->poster_path, '')]);

        foreach ($event->ticketCategories->where('is_active', true)->values() as $i => $c) {
            $copy->ticketCategories()->create([
                ...$c->only(['name', 'description', 'price', 'quota', 'seat_prefix']),
                'sold' => 0,
                'next_seat_no' => 1,
                'sort_order' => $i,
                'is_active' => true,
            ]);
        }

        return response()->json(['data' => $this->full($copy->fresh('ticketCategories'))], 201);
    }

    /** Step 1 (event details) creates the draft. */
    public function store(Request $request): JsonResponse
    {
        $organizer = $this->organizer($request);
        $data = $request->validate($this->detailRules(true));

        $this->checkDates(new Event, $data);

        $event = $organizer->events()->create([
            ...$data,
            'city' => $data['city'] ?? 'Niamey',
            'slug' => $this->uniqueSlug($data['title_fr']),
            'status' => 'draft',
            'visibility' => 'public',
            'settings' => ['show_remaining' => true],
        ]);

        return response()->json(['data' => $this->full($event->fresh('ticketCategories'))], 201);
    }

    public function show(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);

        return response()->json(['data' => $this->full($event->load('ticketCategories'))]);
    }

    /** Any step: details (1), media links and sections (3), settings (4). Only the fields sent are changed. */
    public function update(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);

        $data = $request->validate([
            ...$this->detailRules(false),
            'visibility' => ['sometimes', Rule::in(['public', 'unlisted', 'private'])],
            'max_tickets_per_order' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'sales_start' => ['sometimes', 'nullable', 'date'],
            'sales_end' => ['sometimes', 'nullable', 'date'],
            'video_url' => ['sometimes', 'nullable', 'url', 'max:255', 'regex:#^https://(www\.)?(youtube\.com|youtu\.be|vimeo\.com)/#i'],
            'highlights' => ['sometimes', 'array', 'max:8'],
            'highlights.*' => [Rule::in(config('eventic.event_highlights'))],
            'faqs' => ['sometimes', 'array', 'max:15'],
            'faqs.*.question' => ['required', 'string', 'max:200'],
            'faqs.*.answer' => ['required', 'string', 'max:1000'],
            'faqs.*.question_en' => ['nullable', 'string', 'max:200'],
            'faqs.*.answer_en' => ['nullable', 'string', 'max:1000'],
            'speakers' => ['sometimes', 'array', 'max:20'],
            'speakers.*.name' => ['required', 'string', 'max:120'],
            'speakers.*.role' => ['nullable', 'string', 'max:120'],
            'speakers.*.role_en' => ['nullable', 'string', 'max:120'],
            // A photo uploaded beforehand with POST /speaker-photo (only files of this event are accepted).
            'speakers.*.photo_path' => ['nullable', 'string', 'max:255', 'regex:#^events/'.$event->id.'/speakers/[A-Za-z0-9._-]+$#'],
            'refund_policy' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'options' => ['sometimes', 'array'],
            ...collect(self::OPTIONS)->mapWithKeys(fn ($o) => ["options.$o" => ['boolean']])->all(),
        ]);

        $this->checkDates($event, $data);

        $settings = $event->settings ?? [];
        foreach (['video_url', 'highlights', 'faqs', 'speakers', 'refund_policy'] as $key) {
            if (array_key_exists($key, $data)) {
                $settings[$key] = $data[$key];
            }
        }
        foreach ($data['options'] ?? [] as $key => $value) {
            $settings[$key] = (bool) $value;
        }

        if (array_key_exists('speakers', $data)) {
            $settings['speakers'] = collect($data['speakers'])->map(function ($p) {
                $row = Arr::only($p, ['name', 'role', 'role_en']);
                if (! empty($p['photo_path']) && Storage::disk('public')->exists($p['photo_path'])) {
                    $row['photo_path'] = $p['photo_path'];
                }

                return $row;
            })->values()->all();
            // Photos no longer used by any speaker are deleted.
            $used = collect($settings['speakers'])->pluck('photo_path')->filter()->all();
            foreach (Storage::disk('public')->files("events/{$event->id}/speakers") as $file) {
                if (! in_array($file, $used, true)) {
                    Storage::disk('public')->delete($file);
                }
            }
        }

        $event->fill(Arr::except($data, ['video_url', 'highlights', 'faqs', 'speakers', 'refund_policy', 'options']));
        $event->settings = $settings;
        $event->save();

        return response()->json(['data' => $this->full($event->fresh('ticketCategories'))]);
    }

    /**
     * Step 2: the full list of ticket categories. Categories left out are deleted, or only
     * deactivated when tickets were already sold; a quota can never go below what is sold.
     */
    public function syncCategories(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);

        $data = $request->validate([
            'categories' => ['required', 'array', 'min:1', 'max:'.self::MAX_CATEGORIES],
            'categories.*.id' => ['nullable', 'integer'],
            'categories.*.name' => ['required', 'string', 'max:60'],
            'categories.*.description' => ['nullable', 'string', 'max:160'],
            'categories.*.price' => ['required', 'integer', 'min:0', 'max:10000000'],
            'categories.*.quota' => ['required', 'integer', 'min:1', 'max:100000'],
            'categories.*.seat_prefix' => ['nullable', 'string', 'max:10', 'regex:/^[A-Za-z0-9-]*$/'],
            'categories.*.is_active' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($event, $data) {
            $existing = $event->ticketCategories()->lockForUpdate()->get()->keyBy('id');
            $kept = [];

            foreach (array_values($data['categories']) as $i => $row) {
                $category = isset($row['id']) ? $existing->get($row['id']) : null;
                if ($category && $row['quota'] < $category->sold) {
                    throw ValidationException::withMessages([
                        "categories.$i.quota" => __('messages.quota_below_sold', ['sold' => $category->sold]),
                    ]);
                }
                $values = [
                    'name' => $row['name'],
                    'description' => $row['description'] ?? null,
                    'price' => $row['price'],
                    'quota' => $row['quota'],
                    'seat_prefix' => $row['seat_prefix'] ?? null,
                    'is_active' => $row['is_active'] ?? true,
                    'sort_order' => $i,
                ];
                $category ? $category->update($values) : $category = $event->ticketCategories()->create($values);
                $kept[] = $category->id;
            }

            foreach ($existing->except($kept) as $old) {
                $old->sold > 0 ? $old->update(['is_active' => false]) : $old->delete();
            }
        });

        return response()->json(['data' => $this->full($event->fresh('ticketCategories'))]);
    }

    /** Step 3: the poster (JPG, PNG or WebP, 5 MB max). */
    public function uploadPoster(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);
        $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:min_width=600,min_height=300']]);

        $old = $event->poster_path;
        $event->update(['poster_path' => $request->file('file')->store("events/{$event->id}", 'public')]);
        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return response()->json(['data' => $this->full($event->fresh('ticketCategories'))]);
    }

    public function deletePoster(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);
        if ($event->poster_path) {
            Storage::disk('public')->delete($event->poster_path);
            $event->update(['poster_path' => null]);
        }

        return response()->json(['data' => $this->full($event->fresh('ticketCategories'))]);
    }

    /**
     * Step 3: a speaker or artist photo. The file is stored and its path returned; it is linked to
     * a speaker when the speakers list is saved (PATCH with speakers.*.photo_path).
     */
    public function uploadSpeakerPhoto(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);
        $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:3072']]);
        $path = $request->file('file')->store("events/{$event->id}/speakers", 'public');

        return response()->json(['data' => ['path' => $path, 'url' => $this->url($path)]], 201);
    }

    /** Step 3: gallery photos, 10 max. */
    public function addGallery(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);
        $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120']]);

        $settings = $event->settings ?? [];
        $gallery = $settings['gallery'] ?? [];
        if (count($gallery) >= self::MAX_GALLERY) {
            throw ValidationException::withMessages(['file' => __('messages.gallery_full', ['max' => self::MAX_GALLERY])]);
        }
        $gallery[] = $request->file('file')->store("events/{$event->id}/gallery", 'public');
        $settings['gallery'] = $gallery;
        $event->update(['settings' => $settings]);

        return response()->json(['data' => $this->full($event->fresh('ticketCategories'))]);
    }

    public function removeGallery(Request $request, Event $event, int $index): JsonResponse
    {
        $this->authorizeEvent($request, $event);

        $settings = $event->settings ?? [];
        $gallery = $settings['gallery'] ?? [];
        abort_unless(isset($gallery[$index]), 404);
        Storage::disk('public')->delete($gallery[$index]);
        array_splice($gallery, $index, 1);
        $settings['gallery'] = $gallery;
        $event->update(['settings' => $settings]);

        return response()->json(['data' => $this->full($event->fresh('ticketCategories'))]);
    }

    /** Step 5: publish. The organizer must be verified and the checklist complete. */
    public function publish(Request $request, Event $event): JsonResponse
    {
        $organizer = $this->authorizeEvent($request, $event);
        $event->load('ticketCategories');

        if (! $request->user()->isSuperAdmin() && ! $organizer->isVerified()) {
            return response()->json(['message' => __('messages.organizer_not_verified')], 403);
        }
        $missing = array_keys(array_filter($this->checklist($event), fn ($ok) => ! $ok));
        if ($missing) {
            return response()->json(['message' => __('messages.event_incomplete'), 'missing' => $missing], 422);
        }

        $event->update(['status' => 'published', 'published_at' => $event->published_at ?? now()]);

        return response()->json(['data' => $this->full($event->fresh('ticketCategories')), 'message' => __('messages.event_published')]);
    }

    /** Back to draft (hidden from the website). Sold tickets stay valid. */
    public function unpublish(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);
        abort_unless($event->status === 'published', 422);
        if ($event->orders()->where('status', 'paid')->exists()) {
            return response()->json(['message' => __('event_cancel.has_sales')], 422);
        }
        $event->update(['status' => 'draft']);

        return response()->json(['data' => $this->full($event->fresh('ticketCategories'))]);
    }

    /** POST /organizer/events/{id}/cancel {reason}: stops sales, voids the tickets, tells the buyers. */
    public function cancel(Request $request, Event $event, EventCancellation $cancellation): JsonResponse
    {
        $this->authorizeEvent($request, $event);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $stats = $cancellation->cancel($event, $request->user(), trim($data['reason']));

        return response()->json([
            'data' => $this->full($event->fresh('ticketCategories')),
            'stats' => $stats,
            'message' => __('event_cancel.done', ['tickets' => $stats['tickets_voided'], 'orders' => $stats['orders_paid']]),
        ]);
    }

    /** Only a draft without any order can be deleted. */
    public function destroy(Request $request, Event $event): JsonResponse
    {
        $this->authorizeEvent($request, $event);
        if ($event->status !== 'draft' || $event->orders()->exists()) {
            return response()->json(['message' => __('messages.event_not_deletable')], 422);
        }
        Storage::disk('public')->deleteDirectory("events/{$event->id}");
        $event->delete();

        return response()->json(null, 204);
    }

    // ---------------------------------------------------------------------

    private function organizer(Request $request): Organizer
    {
        $organizer = $request->user()->organizer;
        abort_if(! $organizer, 403, __('messages.no_organizer_profile'));

        return $organizer;
    }

    private function authorizeEvent(Request $request, Event $event): Organizer
    {
        if ($request->user()->isSuperAdmin()) {
            return $event->organizer;
        }
        $organizer = $this->organizer($request);
        abort_unless($event->organizer_id === $organizer->id, 404);

        return $organizer;
    }

    private function detailRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'title_fr' => [$req, 'string', 'max:150'],
            'title_en' => ['sometimes', 'nullable', 'string', 'max:150'],
            'category' => [$req, Rule::in(config('eventic.event_categories'))],
            'starts_at' => [$req, 'date', 'after:now'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'venue_name' => [$req, 'string', 'max:150'],
            'venue_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'string', 'max:80'],
            'description_fr' => [$req, 'string', 'max:5000'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }

    /** End after start, sales end after sales start, comparing with the stored values for fields not sent. */
    private function checkDates(Event $event, array $data): void
    {
        $at = fn (string $key) => array_key_exists($key, $data)
            ? ($data[$key] ? \Illuminate\Support\Carbon::parse($data[$key]) : null)
            : $event->{$key};
        $errors = [];
        if (($end = $at('ends_at')) && ($start = $at('starts_at')) && $end->lte($start)) {
            $errors['ends_at'] = __('messages.end_after_start');
        }
        if (($salesEnd = $at('sales_end')) && ($salesStart = $at('sales_start')) && $salesEnd->lte($salesStart)) {
            $errors['sales_end'] = __('messages.sales_end_after_start');
        }
        if (($salesStart = $at('sales_start')) && ($start = $at('starts_at')) && $salesStart->gte($at('ends_at') ?? $start)) {
            $errors['sales_start'] = __('messages.sales_before_event');
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title) ?: 'evenement';
        $slug = $base;
        while (Event::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.Str::lower(Str::random(4));
        }

        return $slug;
    }

    /** What must be true before publishing (screen 26 checklist). */
    private function checklist(Event $event): array
    {
        $active = $event->ticketCategories->where('is_active', true);

        return [
            'details' => $event->title_fr && $event->category && $event->starts_at && $event->venue_name && $event->description_fr,
            'future' => $event->starts_at && $event->starts_at->isFuture(),
            'tickets' => $active->isNotEmpty(),
            'poster' => (bool) $event->poster_path,
            'sales_window' => ! $event->sales_end || $event->sales_end->isFuture(),
        ];
    }

    private function url(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }

    private function summary(Event $e): array
    {
        $active = $e->ticketCategories->where('is_active', true);

        return [
            'id' => $e->id,
            'slug' => $e->slug,
            'title' => $e->title(),
            'category' => $e->category,
            'status' => $e->status,
            'visibility' => $e->visibility,
            'starts_at' => $e->starts_at?->toIso8601String(),
            'venue_name' => $e->venue_name,
            'city' => $e->city,
            'poster_url' => $this->url($e->poster_path),
            'capacity' => (int) $active->sum('quota'),
            'sold' => (int) $e->ticketCategories->sum('sold'),
            'price_from' => $active->min('price'),
        ];
    }

    private function full(Event $e): array
    {
        $s = $e->settings ?? [];

        return [
            ...$this->summary($e),
            'title_fr' => $e->title_fr,
            'title_en' => $e->title_en,
            'description_fr' => $e->description_fr,
            'description_en' => $e->description_en,
            'venue_address' => $e->venue_address,
            'ends_at' => $e->ends_at?->toIso8601String(),
            'sales_start' => $e->sales_start?->toIso8601String(),
            'sales_end' => $e->sales_end?->toIso8601String(),
            'max_tickets_per_order' => $e->max_tickets_per_order,
            'published_at' => $e->published_at?->toIso8601String(),
            'categories' => $e->ticketCategories->values()->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'description' => $c->description,
                'price' => $c->price,
                'quota' => $c->quota,
                'sold' => $c->sold,
                'seat_prefix' => $c->seat_prefix,
                'is_active' => $c->is_active,
            ]),
            'gallery' => collect($s['gallery'] ?? [])->map(fn ($p, $i) => ['index' => $i, 'url' => $this->url($p)])->values(),
            'video_url' => $s['video_url'] ?? null,
            'highlights' => $s['highlights'] ?? [],
            'faqs' => $s['faqs'] ?? [],
            'speakers' => collect($s['speakers'] ?? [])->map(fn ($p) => [
                ...Arr::only($p, ['name', 'role', 'role_en']),
                'photo_path' => $p['photo_path'] ?? null,
                'photo_url' => $this->url($p['photo_path'] ?? null),
            ])->values(),
            'refund_policy' => $s['refund_policy'] ?? null,
            'options' => collect(self::OPTIONS)->mapWithKeys(fn ($o) => [$o => (bool) ($s[$o] ?? false)]),
            'checklist' => $this->checklist($e),
            'organizer_verified' => $e->organizer?->isVerified() ?? false,
            'commission_rate' => $e->organizer?->effectiveCommissionRate() ?? (float) config('eventic.commission_rate'),
        ];
    }
}
