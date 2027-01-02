<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Event extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'organizer_id', 'slug', 'title_fr', 'title_en', 'description_fr', 'description_en',
        'category', 'venue_name', 'venue_address', 'city', 'starts_at', 'ends_at',
        'sales_start', 'sales_end', 'poster_path', 'status', 'visibility', 'is_featured',
        'max_tickets_per_order', 'settings', 'published_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'sales_start' => 'datetime',
            'sales_end' => 'datetime',
            'published_at' => 'datetime',
            'is_featured' => 'boolean',
            'settings' => 'array',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    public function ticketCategories(): HasMany
    {
        return $this->hasMany(TicketCategory::class)->orderBy('sort_order');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function staffAssignments(): HasMany
    {
        return $this->hasMany(StaffAssignment::class);
    }

    /** Published, public and not yet over: what the public website lists. */
    public function scopeListed(Builder $query): Builder
    {
        return $query->where('status', 'published')
            ->where('visibility', 'public')
            ->whereDoesntHave('organizer', fn ($q) => $q->where('status', 'suspended'))
            ->where(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '>=', now()->startOfDay())
                ->orWhere('ends_at', '>=', now()));
    }

    public function title(?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        return $locale === 'en' && $this->title_en ? $this->title_en : $this->title_fr;
    }

    /** Online sales: published, sales window open; without a closing date, sales close when the event starts. */
    /** Box office: a published event until it ends (ends_at, or the end of its start day). */
    public function isOpenForBoxOffice(): bool
    {
        $end = $this->ends_at ?? $this->starts_at?->copy()->setTimezone('Africa/Niamey')->endOfDay();

        return $this->status === 'published' && (! $end || $end->isFuture());
    }

    public function isOnSale(): bool
    {
        return $this->status === 'published'
            && (! $this->sales_start || $this->sales_start->isPast())
            && ($this->sales_end ? $this->sales_end->isFuture() : (! $this->starts_at || $this->starts_at->isFuture()));
    }
}
