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
use Illuminate\Database\Query\Builder as QueryBuilder;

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
     * An event blocks the close when one of its heats has no lanes, or when a
     * swimmer or relay team entered in it has no lane. Entries seated as guests
     * in another event's heat count as having a lane, and events without
     * entries never block the close.
     */
    public function countEventsMissingHeats(): int
    {
        return $this->events()
            ->where(fn (Builder $event): Builder => $event
                ->whereHas('heats', fn (Builder $heats): Builder => $heats->doesntHave('lanes'))
                ->orWhereHas('participants', fn (Builder $participants): Builder => $participants->whereNotExists(
                    fn (QueryBuilder $lanes): QueryBuilder => $this->seatedEntryLanes($lanes, 'participant_id', 'participants.id', 'event_participant.event_id'),
                ))
                ->orWhereHas('teams', fn (Builder $teams): Builder => $teams->whereNotExists(
                    fn (QueryBuilder $lanes): QueryBuilder => $this->seatedEntryLanes($lanes, 'team_id', 'teams.id', 'event_team.event_id'),
                )))
            ->count();
    }

    /**
     * Lanes seating the entry for the event, whether in the event's own heats or as a guest elsewhere.
     */
    private function seatedEntryLanes(QueryBuilder $lanes, string $entryColumn, string $entryKey, string $eventKey): QueryBuilder
    {
        return $lanes->selectRaw('1')
            ->from('heat_lanes')
            ->join('heats', 'heats.id', '=', 'heat_lanes.heat_id')
            ->whereColumn('heat_lanes.'.$entryColumn, $entryKey)
            ->where(fn (QueryBuilder $seat): QueryBuilder => $seat
                ->whereColumn('heat_lanes.entry_event_id', $eventKey)
                ->orWhere(fn (QueryBuilder $legacy): QueryBuilder => $legacy
                    ->whereNull('heat_lanes.entry_event_id')
                    ->whereColumn('heats.event_id', $eventKey)));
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
