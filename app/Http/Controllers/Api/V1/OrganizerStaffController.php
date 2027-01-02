<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Organizer;
use App\Models\StaffAssignment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Screen N2: the organizer creates box office and gate staff and assigns them to events
 * (section 4: staff act on assigned events only). A staff account belongs to the organizer who
 * created it (users.created_by). Its password is generated here and shown once to the organizer.
 */
class OrganizerStaffController extends Controller
{
    private const ROLES = ['box_office', 'gate'];

    /** GET /organizer/staff */
    public function index(Request $request): JsonResponse
    {
        $organizer = $this->organizer($request);
        $eventIds = $organizer->events()->pluck('id');
        $staff = $this->staffQuery($request)->with(['staffAssignments' => fn ($q) => $q->whereIn('event_id', $eventIds)])->orderBy('name')->get();
        $ids = $staff->pluck('id');

        // Activity on this organizer's events only.
        $sales = DB::table('orders')->join('pos_sessions', 'pos_sessions.id', '=', 'orders.pos_session_id')
            ->whereIn('pos_sessions.user_id', $ids)->whereIn('orders.event_id', $eventIds)->where('orders.status', 'paid')
            ->groupBy('pos_sessions.user_id')
            ->selectRaw('pos_sessions.user_id as uid, COUNT(*) as orders, SUM(orders.total) as amount')
            ->get()->keyBy('uid');
        $scans = DB::table('scans')->whereIn('user_id', $ids)->whereIn('event_id', $eventIds)
            ->groupBy('user_id')
            ->selectRaw("user_id as uid, COUNT(*) as scans, SUM(CASE WHEN result = 'valid' THEN 1 ELSE 0 END) as valid")
            ->get()->keyBy('uid');

        return response()->json([
            'data' => $staff->map(fn (User $u) => $this->staffData($u, $sales->get($u->id), $scans->get($u->id)))->values(),
            'stats' => [
                'total' => $staff->count(),
                'box_office' => $staff->where('role', Role::BoxOffice)->count(),
                'gate' => $staff->where('role', Role::Gate)->count(),
                'active' => $staff->where('status', 'active')->count(),
            ],
            'events' => $organizer->events()->whereIn('status', ['draft', 'published'])
                ->orderByRaw('starts_at < ? asc', [now()])->orderBy('starts_at')
                ->get()->map(fn ($e) => ['id' => $e->id, 'title' => $e->title(), 'starts_at' => $e->starts_at?->toIso8601String(), 'status' => $e->status])->values(),
        ]);
    }

    /** POST /organizer/staff {name, email, phone, role, event_ids[]} */
    public function store(Request $request): JsonResponse
    {
        $organizer = $this->organizer($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'regex:/^\+?[0-9 ]{8,18}$/'],
            'role' => ['required', Rule::in(self::ROLES)],
            'event_ids' => ['array'],
            'event_ids.*' => ['integer'],
        ]);
        $password = $this->newPassword();

        $user = DB::transaction(function () use ($request, $organizer, $data, $password) {
            $user = User::create([
                'name' => trim($data['name']),
                'email' => strtolower(trim($data['email'])),
                'phone' => ($data['phone'] ?? null) ? trim($data['phone']) : null,
                'password' => $password,
                'role' => $data['role'],
                'status' => 'active',
                'locale' => $request->user()->locale ?? 'fr',
                'created_by' => $request->user()->id,
            ]);
            // Staff log in with the credentials their organizer hands over: the address is trusted.
            $user->forceFill(['email_verified_at' => now()])->save();
            $this->syncEvents($user, $organizer, $data['event_ids'] ?? []);

            return $user;
        });
        AuditLog::record('staff.created', $user, ['role' => $data['role']]);

        return response()->json([
            'message' => __('staff.created'),
            'data' => $this->staffData($user->load('staffAssignments')),
            'password' => $password,
        ], 201);
    }

    /** PATCH /organizer/staff/{id} {name, phone, role, status, event_ids[]} */
    public function update(Request $request, int $id): JsonResponse
    {
        $organizer = $this->organizer($request);
        $user = $this->staffQuery($request)->findOrFail($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['nullable', 'string', 'regex:/^\+?[0-9 ]{8,18}$/'],
            'role' => ['required', Rule::in(self::ROLES)],
            'status' => ['required', Rule::in(['active', 'suspended'])],
            'event_ids' => ['array'],
            'event_ids.*' => ['integer'],
        ]);

        DB::transaction(function () use ($user, $organizer, $data) {
            $user->update([
                'name' => trim($data['name']),
                'phone' => ($data['phone'] ?? null) ? trim($data['phone']) : null,
                'role' => $data['role'],
                'status' => $data['status'],
            ]);
            $this->syncEvents($user, $organizer, $data['event_ids'] ?? []);
            if ($data['status'] !== 'active') {
                // A suspended account is signed out everywhere at once.
                $user->tokens()->delete();
            }
        });
        AuditLog::record('staff.updated', $user, ['role' => $data['role'], 'status' => $data['status']]);

        return response()->json(['message' => __('staff.updated'), 'data' => $this->staffData($user->load('staffAssignments'))]);
    }

    /** POST /organizer/staff/{id}/password: a new password, shown once; other sessions end. */
    public function resetPassword(Request $request, int $id): JsonResponse
    {
        $user = $this->staffQuery($request)->findOrFail($id);
        $password = $this->newPassword();
        $user->update(['password' => $password, 'password_changed_at' => now()]);
        $user->tokens()->delete();
        AuditLog::record('staff.password_reset', $user);

        return response()->json(['message' => __('staff.password_reset'), 'password' => $password]);
    }

    /**
     * DELETE /organizer/staff/{id}: removes an account with no history. One that already sold or
     * scanned tickets is kept for the records (reports, end-of-day totals) and suspended instead.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $this->staffQuery($request)->findOrFail($id);
        $hasHistory = DB::table('pos_sessions')->where('user_id', $user->id)->exists()
            || DB::table('scans')->where('user_id', $user->id)->exists()
            || DB::table('tickets')->where('checked_in_by', $user->id)->exists();

        $user->tokens()->delete();
        if ($hasHistory) {
            $user->update(['status' => 'suspended']);
            $user->staffAssignments()->delete();
            AuditLog::record('staff.suspended', $user);

            return response()->json(['message' => __('staff.kept_suspended'), 'deleted' => false]);
        }
        AuditLog::record('staff.deleted', $user, ['email' => $user->email]);
        $user->staffAssignments()->delete();
        $user->delete();

        return response()->json(['message' => __('staff.deleted'), 'deleted' => true]);
    }

    // ---------------------------------------------------------------------

    private function staffQuery(Request $request)
    {
        return User::query()->where('created_by', $request->user()->id)->whereIn('role', self::ROLES);
    }

    /** Keeps only events of this organizer; the duty follows the account's role. */
    private function syncEvents(User $user, Organizer $organizer, array $eventIds): void
    {
        $own = $organizer->events()->whereIn('id', array_map('intval', $eventIds))->pluck('id');
        if (count(array_unique($eventIds)) !== $own->count()) {
            throw ValidationException::withMessages(['event_ids' => __('staff.bad_event')]);
        }
        $all = $organizer->events()->pluck('id');
        $user->staffAssignments()->whereIn('event_id', $all)->where(fn ($q) => $q->whereNotIn('event_id', $own)->orWhere('type', '!=', $user->role->value))->delete();
        foreach ($own as $eventId) {
            StaffAssignment::firstOrCreate(['user_id' => $user->id, 'event_id' => $eventId, 'type' => $user->role->value]);
        }
    }

    /** 10 characters that are easy to read out and type (no 0/O, 1/l/I). */
    private function newPassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < 10; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    private function staffData(User $u, ?object $sales = null, ?object $scans = null): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'role' => $u->role->value,
            'status' => $u->status,
            'last_login_at' => $u->last_login_at?->toIso8601String(),
            'created_at' => $u->created_at->toIso8601String(),
            'event_ids' => $u->staffAssignments->pluck('event_id')->unique()->values(),
            'activity' => [
                'orders' => (int) ($sales->orders ?? 0),
                'amount' => (int) ($sales->amount ?? 0),
                'scans' => (int) ($scans->scans ?? 0),
                'valid_scans' => (int) ($scans->valid ?? 0),
            ],
        ];
    }

    private function organizer(Request $request): Organizer
    {
        $organizer = $request->user()->organizer;
        abort_if(! $organizer, 403, __('messages.no_organizer_profile'));

        return $organizer;
    }
}
