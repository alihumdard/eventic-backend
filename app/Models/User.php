<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name', 'email', 'phone', 'password', 'password_changed_at', 'locale', 'avatar_path', 'notification_prefs', 'role', 'status', 'created_by',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'notification_prefs' => 'array',
            'password' => 'hashed',
            'role' => Role::class,
        ];
    }

    public function hasRole(Role|string ...$roles): bool
    {
        foreach ($roles as $role) {
            $value = $role instanceof Role ? $role->value : $role;
            if ($this->role?->value === $value) {
                return true;
            }
        }

        return false;
    }

    /** Opt-in e-mails (screen 17). Booking confirmations are always sent: they carry the tickets. sales_alerts: organizers' sales milestones. */
    public const NOTIFICATION_DEFAULTS = ['event_updates' => true, 'promotions' => false, 'sales_alerts' => true];

    public function notificationPrefs(): array
    {
        return array_merge(self::NOTIFICATION_DEFAULTS, array_intersect_key($this->notification_prefs ?? [], self::NOTIFICATION_DEFAULTS));
    }

    public function avatarUrl(): ?string
    {
        return $this->avatar_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($this->avatar_path) : null;
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === Role::SuperAdmin;
    }

    public function organizer(): HasOne
    {
        return $this->hasOne(Organizer::class);
    }

    public function staffAssignments(): HasMany
    {
        return $this->hasMany(StaffAssignment::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'buyer_id');
    }

    /** Is this staff member assigned to the event for the given duty (box_office or gate)? */
    public function isAssignedTo(int $eventId, string $type): bool
    {
        return $this->staffAssignments()
            ->where('event_id', $eventId)
            ->where('type', $type)
            ->exists();
    }
}
