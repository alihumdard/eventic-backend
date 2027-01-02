<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Mail\PayoutUpdate;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Payout;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Screen 30: payouts and earnings (section 6, Finance: organizer balances, payout requests).
 *
 * Money comes from the append-only ledger: each paid order writes +sale and −commission, and a
 * payout writes −payout when the super admin records it as paid (N1). Available to withdraw =
 * ledger balance − payouts already requested or approved but not paid yet.
 */
class OrganizerPayoutController extends Controller
{
    public const METHODS = ['wave', 'airtel', 'nita', 'amana', 'bank'];

    /** GET /organizer/payouts */
    public function index(Request $request): JsonResponse
    {
        $organizer = $this->organizer($request);
        $eventIds = $organizer->events()->select('id');

        $ledger = $organizer->ledgerEntries()->toBase()->selectRaw("
            COALESCE(SUM(CASE WHEN type = 'sale' THEN amount END), 0) as sales,
            COALESCE(SUM(CASE WHEN type = 'commission' THEN amount END), 0) as commission,
            COALESCE(SUM(CASE WHEN type = 'refund' THEN amount END), 0) as refunds
        ")->first();
        $paidOut = (int) $organizer->payouts()->where('status', 'paid')->sum('amount');
        $pending = (int) $organizer->payouts()->whereIn('status', ['requested', 'approved'])->sum('amount');
        $balance = $organizer->balance();

        // Net earnings per month, last 6 months (Niger time).
        $start = CarbonImmutable::now('Africa/Niamey')->startOfMonth()->subMonths(5);
        $rows = Order::whereIn('event_id', $eventIds)->where('status', 'paid')
            ->where('paid_at', '>=', $start->setTimezone(config('app.timezone')))
            ->get(['paid_at', 'subtotal', 'commission_amount']);
        $months = [];
        for ($m = $start; $m->lte(CarbonImmutable::now('Africa/Niamey')); $m = $m->addMonth()) {
            $months[$m->format('Y-m')] = ['month' => $m->format('Y-m'), 'net' => 0, 'gross' => 0];
        }
        foreach ($rows as $o) {
            $key = $o->paid_at->setTimezone('Africa/Niamey')->format('Y-m');
            if (isset($months[$key])) {
                $months[$key]['gross'] += $o->subtotal;
                $months[$key]['net'] += $o->subtotal - $o->commission_amount;
            }
        }

        $channels = Order::whereIn('event_id', $eventIds)->where('status', 'paid')
            ->groupBy('channel')->selectRaw('channel, SUM(subtotal) as gross')->pluck('gross', 'channel');

        // Earnings by event: events that sold something first, then the latest.
        $events = $organizer->events()
            ->withSum('ticketCategories as capacity', 'quota')
            ->withSum('ticketCategories as sold', 'sold')
            ->withSum(['orders as gross' => fn ($q) => $q->where('status', 'paid')], 'subtotal')
            ->withSum(['orders as commission' => fn ($q) => $q->where('status', 'paid')], 'commission_amount')
            ->orderByRaw('COALESCE(gross, 0) = 0')
            ->orderByDesc('starts_at')
            ->limit(8)
            ->get();

        return response()->json([
            'summary' => [
                'sales' => (int) $ledger->sales,
                'commission' => (int) -$ledger->commission,
                'earnings' => (int) ($ledger->sales + $ledger->commission + $ledger->refunds),
                'paid_out' => $paidOut,
                'pending' => $pending,
                'balance' => $balance,
                'available' => max(0, $balance - $pending),
            ],
            'months' => array_values($months),
            'channels' => ['online' => (int) ($channels['online'] ?? 0), 'pos' => (int) ($channels['pos'] ?? 0)],
            'events' => $events->map(fn (Event $e) => [
                'id' => $e->id,
                'title' => $e->title(),
                'category' => $e->category,
                'poster_url' => $e->poster_path ? Storage::disk('public')->url($e->poster_path) : null,
                'starts_at' => $e->starts_at?->toIso8601String(),
                'status' => $e->status,
                'capacity' => (int) $e->capacity,
                'sold' => (int) $e->sold,
                'gross' => (int) $e->gross,
                'commission' => (int) $e->commission,
                'net' => (int) $e->gross - (int) $e->commission,
            ])->values(),
            'payouts' => $organizer->payouts()->latest('id')->limit(20)->get()->map(fn (Payout $p) => $this->payoutData($p))->values(),
            'account' => [
                'method' => $organizer->payout_method,
                'account' => $organizer->payout_account,
                'name' => $organizer->payout_account_name,
            ],
            'min_payout' => $this->minPayout(),
            'commission_rate' => $organizer->effectiveCommissionRate(),
        ]);
    }

    /**
     * POST /organizer/payouts {amount, method, account, account_name, remember}: ask EvenTIC to pay
     * out part of the balance. The super admin approves it and records the transfer (N1).
     */
    public function store(Request $request): JsonResponse
    {
        $organizer = $this->organizer($request);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'method' => ['required', Rule::in(self::METHODS)],
            'account' => ['required', 'string', 'min:6', 'max:60'],
            'account_name' => ['required', 'string', 'min:2', 'max:120'],
            'remember' => ['boolean'],
        ]);
        if ($data['method'] !== 'bank' && ! preg_match('/^\+?[0-9 ]{8,18}$/', $data['account'])) {
            throw ValidationException::withMessages(['account' => __('payouts.phone_invalid')]);
        }
        $min = $this->minPayout();

        $payout = DB::transaction(function () use ($organizer, $data, $min) {
            // Locked so two requests at the same moment cannot both spend the same balance.
            $locked = Organizer::whereKey($organizer->id)->lockForUpdate()->first();
            $available = $locked->balance() - (int) $locked->payouts()->whereIn('status', ['requested', 'approved'])->sum('amount');
            if ($data['amount'] < $min) {
                throw ValidationException::withMessages(['amount' => __('payouts.below_min', ['min' => $this->money($min)])]);
            }
            if ($data['amount'] > $available) {
                throw ValidationException::withMessages(['amount' => __('payouts.above_available', ['available' => $this->money(max(0, $available))])]);
            }
            $account = $data['method'] === 'bank' ? trim($data['account']) : preg_replace('/\s+/', '', $data['account']);
            if ($data['remember'] ?? false) {
                $locked->update(['payout_method' => $data['method'], 'payout_account' => $account, 'payout_account_name' => trim($data['account_name'])]);
            }

            return Payout::create([
                'organizer_id' => $locked->id,
                'reference' => $this->newReference(),
                'amount' => $data['amount'],
                'method' => $data['method'],
                'account' => $account,
                'account_name' => trim($data['account_name']),
                'status' => 'requested',
            ]);
        });
        AuditLog::record('payout.requested', $payout, ['amount' => $payout->amount, 'method' => $payout->method]);

        // The super admins approve payouts (N1): tell them a request is waiting.
        try {
            User::where('role', 'super_admin')->where('status', 'active')->get(['email', 'locale'])
                ->each(fn (User $admin) => Mail::to($admin->email)->queue(new PayoutUpdate($payout, 'requested', $admin->locale)));
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['data' => $this->payoutData($payout), 'message' => __('payouts.requested')], 201);
    }

    /** POST /organizer/payouts/{reference}/cancel: only while it waits for approval. */
    public function cancel(Request $request, string $reference): JsonResponse
    {
        $organizer = $this->organizer($request);
        $payout = $organizer->payouts()->where('reference', Str::upper($reference))->firstOrFail();
        if ($payout->status !== 'requested') {
            throw ValidationException::withMessages(['payout' => __('payouts.not_cancellable')]);
        }
        $payout->update(['status' => 'cancelled']);
        AuditLog::record('payout.cancelled', $payout);

        return response()->json(['data' => $this->payoutData($payout), 'message' => __('payouts.cancelled')]);
    }

    // ---------------------------------------------------------------------

    private function payoutData(Payout $p): array
    {
        return [
            'reference' => $p->reference,
            'amount' => $p->amount,
            'method' => $p->method,
            // Only the end of the number is shown back.
            'account' => Str::mask($p->account, '•', 0, max(0, strlen($p->account) - 4)),
            'status' => $p->status,
            'requested_at' => $p->created_at->toIso8601String(),
            'paid_at' => $p->paid_at?->toIso8601String(),
            'transaction_ref' => $p->status === 'paid' ? $p->transaction_ref : null,
            'reason' => $p->status === 'rejected' ? $p->admin_note : null,
        ];
    }

    /** 5 000 in French, 5,000 in English. */
    private function money(int $n): string
    {
        return app()->getLocale() === 'en' ? number_format($n) : number_format($n, 0, ',', ' ');
    }

    private function minPayout(): int
    {
        return (int) Setting::get('min_payout', config('eventic.min_payout'));
    }

    private function newReference(): string
    {
        do {
            $ref = 'PO-'.Str::upper(Str::random(8));
        } while (Payout::where('reference', $ref)->exists());

        return $ref;
    }

    private function organizer(Request $request): Organizer
    {
        $organizer = $request->user()->organizer;
        abort_if(! $organizer, 403, __('messages.no_organizer_profile'));

        return $organizer;
    }
}
