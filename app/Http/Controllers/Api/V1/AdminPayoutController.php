<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Mail\PayoutUpdate;
use App\Models\AuditLog;
use App\Models\LedgerEntry;
use App\Models\Organizer;
use App\Models\Payout;
use App\Notifications\InAppNotice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * N1: payouts approval. requested → approved → paid, or rejected. The transfer itself is made by the
 * EvenTIC team outside the platform (mobile money or bank); recording it as paid writes the negative
 * "payout" ledger entry that lowers the organizer's balance.
 */
class AdminPayoutController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['requested', 'approved', 'paid', 'rejected', 'cancelled'])],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = Payout::with(['organizer:id,name,payout_account_name', 'approver:id,name'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['q'] ?? null, fn ($q, $t) => $q->where(fn ($q) => $q->where('reference', 'like', "%$t%")->orWhere('account', 'like', "%$t%")
                ->orWhereHas('organizer', fn ($o) => $o->where('name', 'like', "%$t%"))))
            ->orderByRaw("FIELD(status, 'requested', 'approved', 'paid', 'rejected', 'cancelled')")->latest('id')
            ->paginate(15);

        $balances = DB::table('ledger_entries as l')->whereIn('l.organizer_id', collect($page->items())->pluck('organizer_id')->unique())
            ->whereRaw('l.id = (select max(id) from ledger_entries where organizer_id = l.organizer_id)')
            ->pluck('l.balance_after', 'l.organizer_id');

        $stats = Payout::selectRaw('status, COUNT(*) as n, SUM(amount) as amount')->groupBy('status')->get()->keyBy('status');
        $paidMonth = (int) Payout::where('status', 'paid')->where('paid_at', '>=', now()->startOfMonth())->sum('amount');

        return response()->json([
            'data' => collect($page->items())->map(fn (Payout $p) => $this->row($p, (int) ($balances[$p->organizer_id] ?? 0)))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem()],
            'stats' => [
                'requested' => ['count' => (int) ($stats['requested']->n ?? 0), 'amount' => (int) ($stats['requested']->amount ?? 0)],
                'approved' => ['count' => (int) ($stats['approved']->n ?? 0), 'amount' => (int) ($stats['approved']->amount ?? 0)],
                'paid' => ['count' => (int) ($stats['paid']->n ?? 0), 'amount' => (int) ($stats['paid']->amount ?? 0)],
                'paid_month' => $paidMonth,
            ],
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $payout = $this->transition($id, ['requested'], function (Payout $p) use ($request) {
            $this->ensureFunds($p);
            $p->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now()]);
        });
        AuditLog::record('payout.approved', $payout, ['amount' => $payout->amount]);

        $this->mailOrganizer($payout, 'approved');

        return $this->done($payout, 'approved');
    }

    /** POST /admin/payouts/{id}/pay {transaction_ref, note?}: the transfer was made. */
    public function pay(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'transaction_ref' => ['required', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $payout = $this->transition($id, ['requested', 'approved'], function (Payout $p) use ($request, $data) {
            // Organizer row locked: the balance read and the ledger row written cannot interleave with a sale.
            $organizer = Organizer::whereKey($p->organizer_id)->lockForUpdate()->first();
            $balance = $organizer->balance();
            if ($p->amount > $balance) {
                throw ValidationException::withMessages(['amount' => __('admin.payouts.above_balance')]);
            }
            LedgerEntry::create([
                'organizer_id' => $organizer->id,
                'payout_id' => $p->id,
                'type' => 'payout',
                'amount' => -$p->amount,
                'balance_after' => $balance - $p->amount,
                'description' => $p->reference,
            ]);
            $p->update([
                'status' => 'paid',
                'transaction_ref' => trim($data['transaction_ref']),
                'admin_note' => $data['note'] ?? $p->admin_note,
                'paid_at' => now(),
                'approved_by' => $p->approved_by ?? $request->user()->id,
                'approved_at' => $p->approved_at ?? now(),
            ]);
        });
        AuditLog::record('payout.paid', $payout, ['amount' => $payout->amount, 'transaction_ref' => $payout->transaction_ref]);

        $this->mailOrganizer($payout, 'paid');

        return $this->done($payout, 'paid');
    }

    /** POST /admin/payouts/{id}/reject {note}: the reason is shown to the organizer. */
    public function reject(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $payout = $this->transition($id, ['requested', 'approved'], fn (Payout $p) => $p->update(['status' => 'rejected', 'admin_note' => trim($data['note'])]));
        AuditLog::record('payout.rejected', $payout, ['amount' => $payout->amount, 'note' => $payout->admin_note]);

        $this->mailOrganizer($payout, 'rejected');

        return $this->done($payout, 'rejected');
    }

    /** Tells the organizer by e-mail, in their language. A mail failure never undoes the action. */
    private function mailOrganizer(Payout $payout, string $status): void
    {
        $user = $payout->organizer?->user;
        if (! $user?->email) {
            return;
        }
        $user->notify(new InAppNotice('payout', 'payout_'.$status, [
            'ref' => $payout->reference,
            'amount' => number_format((int) $payout->amount, 0, ',', ' ').' FCFA',
        ], '/organizer/payouts'));
        try {
            Mail::to($user->email)->queue(new PayoutUpdate($payout, $status, $user->locale));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function transition(int $id, array $from, callable $apply): Payout
    {
        return DB::transaction(function () use ($id, $from, $apply) {
            $p = Payout::lockForUpdate()->findOrFail($id);
            if (! in_array($p->status, $from, true)) {
                throw ValidationException::withMessages(['status' => __('admin.payouts.wrong_status')]);
            }
            $apply($p);

            return $p->fresh(['organizer', 'approver']);
        });
    }

    private function ensureFunds(Payout $p): void
    {
        if ($p->amount > Organizer::find($p->organizer_id)->balance()) {
            throw ValidationException::withMessages(['amount' => __('admin.payouts.above_balance')]);
        }
    }

    private function done(Payout $p, string $what): JsonResponse
    {
        return response()->json(['data' => $this->row($p, $p->organizer->balance()), 'message' => __("admin.payouts.$what")]);
    }

    private function row(Payout $p, int $balance): array
    {
        return [
            'id' => $p->id,
            'reference' => $p->reference,
            'organizer' => ['id' => $p->organizer_id, 'name' => $p->organizer?->name],
            'amount' => $p->amount,
            'method' => $p->method,
            'account' => $p->account,
            'account_name' => $p->account_name ?? $p->organizer?->payout_account_name,
            'status' => $p->status,
            'note' => $p->note,
            'admin_note' => $p->admin_note,
            'transaction_ref' => $p->transaction_ref,
            'balance' => $balance,
            'approved_by' => $p->approver?->name,
            'requested_at' => $p->created_at->toIso8601String(),
            'approved_at' => $p->approved_at?->toIso8601String(),
            'paid_at' => $p->paid_at?->toIso8601String(),
        ];
    }
}
