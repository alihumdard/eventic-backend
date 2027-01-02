<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Scan;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Ticketing;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Screen 34: QR scanner at the entrance (section 8.3, API section 10: /scan).
 * Each scan checks the QR signature first, then the ticket status; a ticket goes from valid to used
 * exactly once and every attempt is stored in scans. Offline, the device checks codes against the
 * manifest and uploads its queue later; the server keeps the earliest scan of a ticket.
 * Gate staff act on their assigned events; an organizer on their own events; the super admin on all.
 */
class ScanController extends Controller
{
    /** Results that refuse entry. "verified" is a look-up with automatic check-in turned off. */
    private const REFUSED = ['invalid', 'wrong_event', 'void', 'already_used'];

    public function __construct(private Ticketing $ticketing) {}

    /** GET /scan: the events this account can scan for. */
    public function index(Request $request): JsonResponse
    {
        $events = $this->events($request->user())->get();

        return response()->json(['data' => $events->map(fn (Event $e) => $this->eventData($e))->values()]);
    }

    /** GET /scan/{event}: live counters and the last scans of the event (all devices). */
    public function show(Request $request, int $event): JsonResponse
    {
        $event = $this->ownEvent($request, $event);

        return response()->json(['event' => $this->eventData($event), 'stats' => $this->stats($event), 'recent' => $this->recent($event)]);
    }

    /** POST /scan/validate {event_id, code, check_in?, device_id?}: one scan, online. */
    public function check(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event_id' => ['required', 'integer'],
            'code' => ['required', 'string', 'max:255'],
            'check_in' => ['sometimes', 'boolean'],
            'device_id' => ['nullable', 'string', 'max:100'],
        ]);
        $event = $this->ownEvent($request, (int) $data['event_id']);
        $checkIn = $data['check_in'] ?? true;

        $out = DB::transaction(fn () => $this->apply($event, $request->user(), $data['code'], now()->toImmutable(), $checkIn, false, $this->device($request)));

        return response()->json([...$out, 'stats' => $this->stats($event)]);
    }

    /**
     * GET /scan/{event}/manifest: the event's tickets for offline checks. Codes are sent as SHA-256
     * hashes, so the list stored on the phone cannot be turned back into tickets.
     */
    public function manifest(Request $request, int $event): JsonResponse
    {
        $event = $this->ownEvent($request, $event);
        $rows = Ticket::where('tickets.event_id', $event->id)
            ->join('ticket_categories', 'ticket_categories.id', '=', 'tickets.ticket_category_id')
            ->get(['tickets.code', 'tickets.status', 'tickets.holder_name', 'tickets.seat_no', 'ticket_categories.name as category']);

        return response()->json([
            'event_id' => $event->id,
            'generated_at' => now()->toIso8601String(),
            'tickets' => $rows->map(fn ($t) => [hash('sha256', $t->code), $t->status, $t->holder_name, $t->category, $t->seat_no])->values(),
        ]);
    }

    /** POST /scan/sync {event_id, device_id?, scans: [{code, scanned_at}]}: uploads the offline queue. */
    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event_id' => ['required', 'integer'],
            'device_id' => ['nullable', 'string', 'max:100'],
            'scans' => ['required', 'array', 'max:500'],
            'scans.*.code' => ['required', 'string', 'max:255'],
            'scans.*.scanned_at' => ['required', 'date'],
        ]);
        $event = $this->ownEvent($request, (int) $data['event_id']);
        $user = $request->user();
        $device = $this->device($request);

        // Oldest first, so that within one upload the first scan of a ticket wins.
        $scans = collect($data['scans'])
            ->map(fn ($s) => ['code' => $s['code'], 'at' => CarbonImmutable::parse($s['scanned_at'])->setTimezone(config('app.timezone'))->min(now())])
            ->sortBy(fn ($s) => $s['at']->getTimestamp())->values();

        $results = $scans->map(fn ($s) => DB::transaction(function () use ($event, $user, $s, $device) {
            $r = $this->apply($event, $user, $s['code'], $s['at'], true, true, $device);

            return ['code' => $s['code'], 'result' => $r['result'], 'holder' => $r['ticket']['holder_name'] ?? null, 'scanned_at' => $s['at']->toIso8601String()];
        }));

        return response()->json(['results' => $results->values(), 'stats' => $this->stats($event), 'recent' => $this->recent($event)]);
    }

    /**
     * The rule of one scan. Returns the result and, when the code names a real ticket, its details.
     * Must run inside a transaction: the ticket row is locked so two gates cannot both let it in.
     */
    private function apply(Event $event, User $user, string $raw, CarbonImmutable $at, bool $checkIn, bool $offline, string $device): array
    {
        [$code, $signature] = $this->parse($raw);
        $ticket = $code ? Ticket::where('code', $code)->lockForUpdate()->first() : null;

        $result = match (true) {
            ! $ticket => 'invalid',
            $signature !== null && ! $this->ticketing->verify($ticket->code, $ticket->event_id, $signature) => 'invalid',
            $ticket->event_id !== $event->id => 'wrong_event',
            $ticket->status === 'void' => 'void',
            $ticket->status === 'used' => 'already_used',
            default => $checkIn ? 'valid' : 'verified',
        };

        // Offline scans can arrive after a later scan of the same ticket: the earliest one is kept.
        if ($result === 'already_used' && $offline && $ticket->checked_in_at && $at->lt($ticket->checked_in_at)) {
            Scan::where('ticket_id', $ticket->id)->where('result', 'valid')->update(['result' => 'already_used']);
            $ticket->update(['checked_in_at' => $at, 'checked_in_by' => $user->id]);
            $result = 'valid';
        } elseif ($result === 'valid') {
            $ticket->update(['status' => 'used', 'checked_in_at' => $at, 'checked_in_by' => $user->id]);
        }

        Scan::create([
            'ticket_id' => $result === 'invalid' ? null : $ticket?->id,
            'event_id' => $event->id,
            'user_id' => $user->id,
            'scanned_code' => Str::limit($raw, 250, ''),
            'result' => $result,
            'device_id' => $device,
            'was_offline' => $offline,
            'scanned_at' => $at,
            'synced_at' => $offline ? now() : null,
        ]);

        return [
            'result' => $result,
            'scanned_at' => $at->toIso8601String(),
            'ticket' => $ticket && $result !== 'invalid' ? $this->ticketData($ticket->fresh(['category', 'order', 'checkedInBy'])) : null,
        ];
    }

    /**
     * Reads a scanned or typed code: the QR payload "EVT1.{code}.{signature}", or the 10-character
     * ticket code printed under the QR (manual entry, checked without a signature).
     */
    private function parse(string $raw): array
    {
        $raw = trim($raw);
        if (preg_match('/^EVT1\.([A-Z0-9]{10})\.([a-f0-9]{64})$/', $raw, $m)) {
            return [$m[1], $m[2]];
        }
        $typed = strtoupper(preg_replace('/[\s-]+/', '', $raw));
        if (preg_match('/^[A-Z0-9]{10}$/', $typed)) {
            return [$typed, null];
        }

        return [null, null];
    }

    private function events(User $user): Builder
    {
        // Cancelled events stay listed, so a gate scanning one sees "ticket void" instead of an error.
        $q = Event::query()->whereIn('status', ['published', 'cancelled'])
            ->where(fn ($q) => $q->where('ends_at', '>', now()->subHours(6))->orWhere(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '>=', now()->subDay())))
            ->orderBy('starts_at');
        if ($user->role === Role::Organizer) {
            return $q->where('organizer_id', $user->organizer?->id ?? 0);
        }
        if ($user->role === Role::SuperAdmin) {
            return $q;
        }

        return $q->whereHas('staffAssignments', fn ($q) => $q->where('user_id', $user->id)->where('type', 'gate'));
    }

    private function ownEvent(Request $request, int $id): Event
    {
        $event = $this->events($request->user())->whereKey($id)->first();
        if (! $event) {
            throw ValidationException::withMessages(['event_id' => __('scan.not_assigned')]);
        }

        return $event;
    }

    private function device(Request $request): string
    {
        return Str::limit((string) ($request->input('device_id') ?: $request->userAgent()), 250, '');
    }

    private function stats(Event $event): array
    {
        $tickets = DB::table('tickets')->where('event_id', $event->id)
            ->selectRaw("SUM(status = 'used') as used, SUM(status = 'valid') as pending, SUM(status = 'void') as void")->first();
        $scans = DB::table('scans')->where('event_id', $event->id)
            ->selectRaw('COUNT(*) as total, SUM(result IN ('.implode(',', array_map(fn ($r) => "'$r'", self::REFUSED)).')) as refused')->first();
        $used = (int) $tickets->used;
        $pending = (int) $tickets->pending;

        return [
            'tickets' => $used + $pending,
            'checked_in' => $used,
            'pending' => $pending,
            'void' => (int) $tickets->void,
            'scans' => (int) $scans->total,
            'refused' => (int) $scans->refused,
        ];
    }

    private function recent(Event $event): array
    {
        return Scan::where('event_id', $event->id)->with(['ticket.category', 'user:id,name'])
            ->latest('scanned_at')->latest('id')->limit(10)->get()
            ->map(fn (Scan $s) => [
                'id' => $s->id,
                'result' => $s->result,
                'holder' => $s->ticket?->holder_name,
                'category' => $s->ticket?->category?->name,
                'code' => $s->ticket?->code,
                'by' => $s->user?->name,
                'offline' => $s->was_offline,
                'scanned_at' => $s->scanned_at->toIso8601String(),
            ])->all();
    }

    private function eventData(Event $e): array
    {
        return [
            'id' => $e->id,
            'title' => $e->title(),
            'category' => $e->category,
            'poster_url' => $e->poster_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($e->poster_path) : null,
            'starts_at' => $e->starts_at?->toIso8601String(),
            'ends_at' => $e->ends_at?->toIso8601String(),
            'venue' => trim(implode(', ', array_filter([$e->venue_name, $e->city]))),
            'cancelled' => $e->status === 'cancelled',
        ];
    }

    private function ticketData(Ticket $t): array
    {
        return [
            'code' => $t->code,
            'holder_name' => $t->holder_name,
            'category' => $t->category?->name,
            'seat_no' => $t->seat_no,
            'order' => $t->order?->reference,
            'channel' => $t->order?->channel,
            'status' => $t->status,
            'checked_in_at' => $t->checked_in_at?->toIso8601String(),
            'checked_in_by' => $t->checkedInBy?->name,
        ];
    }
}
