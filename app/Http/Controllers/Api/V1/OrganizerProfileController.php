<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Organizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Screen 32: the organizer's profile (section 6 screen table: organizer, payout account).
 * Personal details, photo, password and notifications reuse the /me endpoints of screen 17.
 */
class OrganizerProfileController extends Controller
{
    /** GET /organizer/profile */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->data($this->organizer($request))]);
    }

    /** PATCH /organizer/profile {name, email, phone, city, description} */
    public function update(Request $request): JsonResponse
    {
        $organizer = $this->organizer($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['nullable', 'email:rfc', 'max:190'],
            'phone' => ['nullable', 'string', 'regex:/^\+?[0-9 ]{8,18}$/'],
            'city' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        $organizer->update(array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $data));
        AuditLog::record('organizer.profile_updated', $organizer);

        return response()->json(['message' => __('organizer_profile.saved'), 'data' => $this->data($organizer)]);
    }

    /** POST /organizer/logo {file}: JPG, PNG or WebP up to 2 MB. */
    public function logo(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:min_width=64,min_height=64']]);
        $organizer = $this->organizer($request);
        $old = $organizer->logo_path;
        $organizer->update(['logo_path' => $request->file('file')->store("organizers/{$organizer->id}", 'public')]);
        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return response()->json(['message' => __('organizer_profile.logo_saved'), 'data' => $this->data($organizer)]);
    }

    /** DELETE /organizer/logo */
    public function removeLogo(Request $request): JsonResponse
    {
        $organizer = $this->organizer($request);
        if ($organizer->logo_path) {
            Storage::disk('public')->delete($organizer->logo_path);
            $organizer->update(['logo_path' => null]);
        }

        return response()->json(['message' => __('organizer_profile.logo_removed'), 'data' => $this->data($organizer)]);
    }

    /** PUT /organizer/payout-account {method, account, account_name}: used by payout requests (screen 30). */
    public function payoutAccount(Request $request): JsonResponse
    {
        $organizer = $this->organizer($request);
        $data = $request->validate([
            'method' => ['required', Rule::in(OrganizerPayoutController::METHODS)],
            'account' => ['required', 'string', 'min:6', 'max:60'],
            'account_name' => ['required', 'string', 'min:2', 'max:120'],
            'current_password' => ['required', 'current_password:sanctum'],
        ]);
        if ($data['method'] !== 'bank' && ! preg_match('/^\+?[0-9 ]{8,18}$/', $data['account'])) {
            throw ValidationException::withMessages(['account' => __('payouts.phone_invalid')]);
        }
        $organizer->update([
            'payout_method' => $data['method'],
            'payout_account' => $data['method'] === 'bank' ? trim($data['account']) : preg_replace('/\s+/', '', $data['account']),
            'payout_account_name' => trim($data['account_name']),
        ]);
        AuditLog::record('organizer.payout_account_updated', $organizer, ['method' => $data['method']]);

        return response()->json(['message' => __('organizer_profile.payout_saved'), 'data' => $this->data($organizer)]);
    }

    // ---------------------------------------------------------------------

    private function data(Organizer $o): array
    {
        $user = $o->user;
        $eventIds = $o->events()->select('id');
        $paid = DB::table('orders')->whereIn('event_id', $eventIds)->where('status', 'paid');

        $checks = [
            'personal' => $user->name && $user->phone,
            'avatar' => (bool) $user->avatar_path,
            'organization' => $o->name && $o->description && $o->city && ($o->phone || $o->email),
            'logo' => (bool) $o->logo_path,
            'email' => (bool) $user->email_verified_at,
            'payout' => $o->payout_method && $o->payout_account && $o->payout_account_name,
        ];

        return [
            'id' => $o->id,
            'name' => $o->name,
            'slug' => $o->slug,
            'email' => $o->email,
            'phone' => $o->phone,
            'city' => $o->city,
            'description' => $o->description,
            'logo_url' => $o->logo_path ? Storage::disk('public')->url($o->logo_path) : null,
            'status' => $o->status,
            'verified_at' => $o->verified_at?->toIso8601String(),
            'commission_rate' => $o->effectiveCommissionRate(),
            'member_since' => $o->created_at->toIso8601String(),
            // The organizer's own account number, shown in full to them only.
            'payout' => ['method' => $o->payout_method, 'account' => $o->payout_account, 'name' => $o->payout_account_name],
            'stats' => [
                'events' => $o->events()->count(),
                'published' => $o->events()->where('status', 'published')->count(),
                'tickets' => (int) DB::table('tickets')->whereIn('event_id', $eventIds)->where('status', '!=', 'void')->count(),
                'revenue' => (int) (clone $paid)->sum('subtotal'),
            ],
            'checks' => $checks,
            'completion' => (int) round(count(array_filter($checks)) / count($checks) * 100),
        ];
    }

    private function organizer(Request $request): Organizer
    {
        $organizer = $request->user()->organizer;
        abort_if(! $organizer, 403, __('messages.no_organizer_profile'));

        return $organizer;
    }
}
