<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organizer;
use App\Models\Scan;
use App\Models\Ticket;
use App\Services\Ticketing;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Screen 29: attendees of the organizer's events (section 10: /organizer/attendees, tickets and scans).
 * One attendee = one issued ticket. Check-in status: "checked_in" (used at the gate), "not_checked"
 * (valid, not scanned yet), "void" (cancelled). Check-in itself happens with the gate scanner (week 5).
 */
class OrganizerAttendeeController extends Controller
{
    /** GET /organizer/attendees?event=&category=&status=&from=&to=&q=&page= */
    public function index(Request $request): JsonResponse
    {
        $organizer = $this->organizer($request);
        $base = $this->filtered($request, $organizer);

        $stats = (clone $base)->toBase()->selectRaw("
            COUNT(*) as total,
            SUM(tickets.status = 'used') as checked_in,
            SUM(tickets.status = 'valid') as not_checked,
            SUM(tickets.status = 'void') as void,
            COUNT(DISTINCT tickets.event_id) as events
        ")->first();

        $tickets = $this->applyStatus($base, $request->query('status'))
            ->select('tickets.*')
            ->with(['order:id,reference,buyer_name,buyer_email,buyer_phone,channel', 'event:id,title_fr,title_en,category,poster_path', 'category:id,name'])
            ->orderByRaw('tickets.checked_in_at IS NULL, tickets.checked_in_at DESC')
            ->orderByDesc('tickets.id')
            ->paginate(10);

        return response()->json([
            'data' => $tickets->getCollection()->map(fn (Ticket $t) => $this->row($t))->values(),
            'meta' => [
                'current_page' => $tickets->currentPage(),
                'last_page' => $tickets->lastPage(),
                'total' => $tickets->total(),
                'from' => $tickets->firstItem(),
                'to' => $tickets->lastItem(),
            ],
            'stats' => [
                'total' => (int) $stats->total,
                'checked_in' => (int) $stats->checked_in,
                'not_checked' => (int) $stats->not_checked,
                'void' => (int) $stats->void,
                'events' => (int) $stats->events,
            ],
            'events' => $organizer->events()->with('ticketCategories:id,event_id,name')->orderByDesc('starts_at')->get(['id', 'title_fr', 'title_en'])
                ->map(fn ($e) => ['id' => $e->id, 'title' => $e->title(), 'categories' => $e->ticketCategories->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values()])
                ->values(),
        ]);
    }

    /** GET /organizer/attendees/{code}: one ticket, its QR and its scan history. */
    public function show(Request $request, string $code, Ticketing $ticketing): JsonResponse
    {
        $organizer = $this->organizer($request);
        $ticket = Ticket::where('code', Str::upper($code))
            ->whereIn('event_id', $organizer->events()->select('id'))
            ->with(['order', 'event:id,title_fr,title_en,category,poster_path,starts_at,venue_name', 'category:id,name', 'scans' => fn ($q) => $q->latest('scanned_at')->with('user:id,name')])
            ->firstOrFail();

        return response()->json(['data' => $this->row($ticket) + [
            'qr' => $ticketing->qrPayload($ticket),
            'order_key' => $ticket->order->accessKey(),
            'event_starts_at' => $ticket->event?->starts_at?->toIso8601String(),
            'venue' => $ticket->event?->venue_name,
            'scans' => $ticket->scans->take(20)->map(fn (Scan $s) => [
                'result' => $s->result,
                'at' => $s->scanned_at?->toIso8601String(),
                'by' => $s->user?->name,
                'offline' => (bool) $s->was_offline,
            ])->values(),
        ]]);
    }

    /** GET /organizer/attendees/export: the filtered list as CSV, e.g. a printed list for the entrance. */
    public function export(Request $request): StreamedResponse
    {
        $organizer = $this->organizer($request);
        $query = $this->applyStatus($this->filtered($request, $organizer), $request->query('status'))
            ->with(['order:id,reference,buyer_name,buyer_email,buyer_phone', 'event:id,title_fr,title_en', 'category:id,name'])
            ->orderBy('tickets.event_id')->orderBy('tickets.ticket_category_id')->orderBy('tickets.seat_no');
        $fr = app()->getLocale() === 'fr';
        $headers = $fr
            ? ['Participant', 'E-mail', 'Téléphone', 'Événement', 'Type de billet', 'Place', 'Code billet', 'Commande', 'Entrée', 'Heure d\'entrée']
            : ['Attendee', 'Email', 'Phone', 'Event', 'Ticket type', 'Seat', 'Ticket code', 'Order', 'Check-in', 'Check-in time'];
        $labels = $fr
            ? ['used' => 'Entré', 'valid' => 'Pas encore entré', 'void' => 'Annulé']
            : ['used' => 'Checked in', 'valid' => 'Not checked in', 'void' => 'Void'];

        return response()->streamDownload(function () use ($query, $headers, $labels) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers, ';');
            $query->chunk(500, function ($tickets) use ($out, $labels) {
                foreach ($tickets as $t) {
                    fputcsv($out, [
                        $t->holder_name ?: $t->order?->buyer_name,
                        $t->order?->buyer_email,
                        $t->order?->buyer_phone,
                        $t->event?->title(),
                        $t->category?->name,
                        $t->seat_no,
                        $t->code,
                        $t->order?->reference,
                        $labels[$t->status] ?? $t->status,
                        $t->checked_in_at?->setTimezone('Africa/Niamey')->format('Y-m-d H:i'),
                    ], ';');
                }
            });
            fclose($out);
        }, 'eventic-attendees-'.now('Africa/Niamey')->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    // ---------------------------------------------------------------------

    private function filtered(Request $request, Organizer $organizer): Builder
    {
        $request->validate([
            'event' => ['nullable', 'integer'],
            'category' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:checked_in,not_checked,void'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $tz = config('app.timezone');
        $q = trim((string) $request->query('q'));

        return Ticket::query()
            ->whereIn('tickets.event_id', $organizer->events()->select('id'))
            ->when($request->filled('event'), fn ($w) => $w->where('tickets.event_id', (int) $request->query('event')))
            ->when($request->filled('category'), fn ($w) => $w->where('tickets.ticket_category_id', (int) $request->query('category')))
            // Period = when the ticket was bought.
            ->when($request->filled('from'), fn ($w) => $w->where('tickets.created_at', '>=', CarbonImmutable::parse($request->query('from'), 'Africa/Niamey')->startOfDay()->setTimezone($tz)))
            ->when($request->filled('to'), fn ($w) => $w->where('tickets.created_at', '<=', CarbonImmutable::parse($request->query('to'), 'Africa/Niamey')->endOfDay()->setTimezone($tz)))
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s
                ->where('tickets.code', 'like', '%'.$q.'%')
                ->orWhere('tickets.holder_name', 'like', "%{$q}%")
                ->orWhereHas('order', fn ($o) => $o
                    ->where('reference', 'like', '%'.ltrim($q, '#').'%')
                    ->orWhere('buyer_name', 'like', "%{$q}%")
                    ->orWhere('buyer_email', 'like', "%{$q}%")
                    ->orWhere('buyer_phone', 'like', '%'.preg_replace('/\s+/', '', $q).'%'))));
    }

    private function applyStatus(Builder $query, ?string $status): Builder
    {
        return match ($status) {
            'checked_in' => $query->where('tickets.status', 'used'),
            'not_checked' => $query->where('tickets.status', 'valid'),
            'void' => $query->where('tickets.status', 'void'),
            default => $query,
        };
    }

    private function row(Ticket $t): array
    {
        return [
            'code' => $t->code,
            'status' => match ($t->status) { 'used' => 'checked_in', 'void' => 'void', default => 'not_checked' },
            'name' => $t->holder_name ?: $t->order?->buyer_name,
            'email' => $t->order?->buyer_email,
            'phone' => $t->order?->buyer_phone,
            'category' => $t->category?->name,
            'seat_no' => $t->seat_no,
            'order' => $t->order?->reference,
            'channel' => $t->order?->channel,
            'event' => ['id' => $t->event_id, 'title' => $t->event?->title(), 'category' => $t->event?->category, 'poster_url' => $t->event?->poster_path ? Storage::disk('public')->url($t->event->poster_path) : null],
            'checked_in_at' => $t->checked_in_at?->toIso8601String(),
            'bought_at' => $t->created_at->toIso8601String(),
        ];
    }

    private function organizer(Request $request): Organizer
    {
        $organizer = $request->user()->organizer;
        abort_if(! $organizer, 403, __('messages.no_organizer_profile'));

        return $organizer;
    }
}
