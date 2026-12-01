<?php

namespace App\Models;

use Database\Factories\CompetitionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

#[Fillable([
    'name',
    'venue',
    'number_of_lane',
    'competition_date',
    'warm_up_time',
    'coaches_meeting_time',
    'registration_deadline',
    'entry_fee',
])]
class Competition extends Model
{
    /** @use HasFactory<CompetitionFactory> */
    use HasFactory, HasUuids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'number_of_lane' => 5,
        'is_close' => false,
    ];

    /**
     * Determine whether the competition has been closed.
     */
    public function isClosed(): bool
    {
        return (bool) $this->is_close;
    }

    /**
     * Determine whether swimmers can still register themselves for the competition.
     *
     * Registration is open while the competition is open and the registration
     * deadline has not passed (the deadline day itself is still allowed).
     */
    public function isAcceptingRegistrations(): bool
    {
        return ! $this->isClosed()
            && $this->registration_deadline->endOfDay()->isFuture();
    }

    /**
     * Scope a query to competitions that are accepting public registrations.
     */
    public function scopeAcceptingRegistrations(Builder $query): Builder
    {
        return $query
            ->where('is_close', false)
            ->whereDate('registration_deadline', '>=', now()->toDateString());
    }

    /**
     * Count the events that are not ready for the competition to be closed.
     *
     * An event blocks the close when it has no heats at all, or when one of its
     * heats has no lanes.
     */
    public function countEventsMissingHeats(): int
    {
        return $this->events()
            ->where(fn (Builder $event): Builder => $event
                ->doesntHave('heats')
                ->orWhereHas('heats', fn (Builder $heats): Builder => $heats->doesntHave('lanes')))
            ->count();
    }

    /**
     * Get all classifications for the competition.
     */
    public function classifications(): HasMany
    {
        return $this->hasMany(Classification::class);
    }

    /**
     * Get the root classifications for the competition.
     */
    public function rootClassifications(): HasMany
    {
        return $this->hasMany(Classification::class)
            ->whereNull('parent_id')
            ->orderBy('sort_order');
    }

    /**
     * Get the events for the competition.
     */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class)->orderBy('sort_order');
    }

    /**
     * Get every heat in the competition, in program order.
     */
    public function heats(): HasManyThrough
    {
        return $this->hasManyThrough(Heat::class, Event::class)
            ->orderBy('events.sort_order')
            ->orderBy('heats.heat_number');
    }

    /**
     * Get the participants for the competition.
     */
    public function participants(): HasMany
    {
        return $this->hasMany(Participant::class)
            ->orderBy('last_name')
            ->orderBy('first_name');
    }

    /**
     * Get the teams for the competition.
     */
    public function teams(): HasMany
    {
        return $this->hasMany(Team::class)->orderBy('name');
    }

    /**
     * Get the place → points rules for the competition.
     */
    public function pointRules(): HasMany
    {
        return $this->hasMany(CompetitionPointRule::class)->orderBy('place');
    }

    /**
     * Scope a query to upcoming competitions, soonest first.
     */
    public function scopeUpcoming(Builder $query): Builder
    {
        return $query
            ->whereDate('competition_date', '>=', now()->toDateString())
            ->orderBy('competition_date')
            ->orderBy('name');
    }

    /**
     * Scope a query to competitions that have been closed for results.
     */
    public function scopeClosed(Builder $query): Builder
    {
        return $query->where('is_close', true);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'competition_date' => 'date',
            'registration_deadline' => 'date',
            'entry_fee' => 'integer',
            'number_of_lane' => 'integer',
            'is_close' => 'boolean',
        ];
    }
}
