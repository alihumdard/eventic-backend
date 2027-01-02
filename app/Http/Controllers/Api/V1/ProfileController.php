<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Notifications\InAppNotice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;

/** Screen 17: the signed-in user's own profile, password, notification preferences and account. */
class ProfileController extends Controller
{
    /** GET /me/profile */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->data($request->user())]);
    }

    /** PATCH /me/profile {name, email, phone, locale, current_password when the e-mail changes} */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'regex:/^\+?[0-9 ]{8,18}$/'],
            'locale' => ['required', Rule::in(config('eventic.locales'))],
            'current_password' => [Rule::requiredIf(fn () => strcasecmp((string) $request->input('email'), $user->email) !== 0), 'nullable', 'current_password:sanctum'],
        ]);

        $emailChanged = strcasecmp($data['email'], $user->email) !== 0;
        $user->fill([
            'name' => trim($data['name']),
            'email' => strtolower($data['email']),
            'phone' => $data['phone'] ? trim($data['phone']) : null,
            'locale' => $data['locale'],
        ]);
        if ($emailChanged) {
            // A new address is not verified yet (guest orders are matched on verified e-mails only).
            $user->email_verified_at = null;
        }
        $user->save();

        return response()->json(['message' => __('profile.saved'), 'data' => $this->data($user)]);
    }

    /** POST /me/avatar {file}: JPG, PNG or WebP up to 2 MB. */
    public function avatar(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:min_width=64,min_height=64']]);
        $user = $request->user();
        $old = $user->avatar_path;
        $user->update(['avatar_path' => $request->file('file')->store("users/{$user->id}", 'public')]);
        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return response()->json(['message' => __('profile.avatar_saved'), 'data' => $this->data($user)]);
    }

    /** DELETE /me/avatar */
    public function removeAvatar(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->avatar_path) {
            Storage::disk('public')->delete($user->avatar_path);
            $user->update(['avatar_path' => null]);
        }

        return response()->json(['message' => __('profile.avatar_removed'), 'data' => $this->data($user)]);
    }

    /** PUT /me/password {current_password, password, password_confirmation}: other sessions are signed out. */
    public function password(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password:sanctum'],
            'password' => ['required', 'confirmed', 'different:current_password', PasswordRule::min(8)],
        ]);
        $user = $request->user();
        $user->update(['password' => $request->input('password'), 'password_changed_at' => now()]);
        $user->tokens()->where('id', '!=', $user->currentAccessToken()?->id)->delete();
        $user->notify(new InAppNotice('system', 'password_changed'));

        return response()->json(['message' => __('profile.password_changed'), 'data' => $this->data($user)]);
    }

    /** PATCH /me/notifications {event_updates, promotions, sales_alerts?} */
    public function notifications(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event_updates' => ['required', 'boolean'],
            'promotions' => ['required', 'boolean'],
            'sales_alerts' => ['sometimes', 'boolean'],
        ]);
        $user = $request->user();
        $user->update(['notification_prefs' => array_merge($user->notificationPrefs(), array_map('boolval', $data))]);

        return response()->json(['message' => __('profile.prefs_saved'), 'data' => $this->data($user)]);
    }

    /**
     * DELETE /me {password}: buyers delete their own account. Their orders stay (the organizer's
     * attendee lists and the ledger need them) but are no longer linked to an account.
     * Organizers hold events and payouts, so they go through support.
     */
    public function destroy(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password:sanctum']]);
        $user = $request->user();
        abort_unless($user->role === Role::Buyer, 403, __('profile.delete_organizer'));

        if ($user->avatar_path) {
            Storage::disk('public')->delete($user->avatar_path);
        }
        $user->tokens()->delete();
        $user->delete();

        return response()->json(['message' => __('profile.deleted')]);
    }

    private function data(User $user): array
    {
        return (new UserResource($user->loadMissing('organizer')))->resolve() + [
            'notification_prefs' => $user->notificationPrefs(),
            'password_changed_at' => $user->password_changed_at?->toIso8601String(),
            'can_delete' => $user->role === Role::Buyer,
        ];
    }
}
