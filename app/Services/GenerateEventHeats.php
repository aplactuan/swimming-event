<?php

namespace App\Services;

use App\Enums\EventType;
use App\Enums\HeatLaneStatus;
use App\Models\Competition;
use App\Models\Event;
use App\Models\Heat;
use App\Models\Participant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GenerateEventHeats
{
    /**
     * Rebuild the heats for every event in the competition.
     *
     * Compatible individual events (same name, gender, and classification)
     * pack full heats and fill leftover lanes with guests from later events
     * whose age bracket is adjacent. Classifications never mix — a Novice
     * swimmer cannot be seated in a Developmental heat. Guests keep scoring
     * under their home event via entry_event_id. Where the group allows it,
     * no heat is left with a single swimmer.
     *
     * @return array{events: int, heats: int} The number of events seeded and heats created.
     */
    public function generateForCompetition(Competition $competition): array
    {
        $laneCount = $competition->number_of_lane;

        /** @var Collection<int, Event> $events */
        $events = $competition->events()
            ->with([
                'participants.classification',
                'teams',
                'eligibilities.ageBracket',
                'eligibilities.classification',
            ])
            ->orderBy('sort_order')
            ->get();

        return DB::transaction(function () use ($events, $laneCount): array {
            $seededEvents = 0;
            $heats = 0;

            $individuals = $events->filter(
                fn (Event $event): bool => $event->type !== EventType::Relay,
            );
            $relays = $events->filter(
                fn (Event $event): bool => $event->type === EventType::Relay,
            );

            $groups = $individuals->groupBy(
                fn (Event $event): string => $this->compatibilityGroupKey($event),
            );

            foreach ($groups as $group) {
                /** @var Collection<int, Event> $group */
                if ($group->count() === 1) {
                    $generatedCount = $this->generate($group->first(), $laneCount);

                    if ($generatedCount === 0) {
                        continue;
                    }

                    $seededEvents++;
                    $heats += $generatedCount;

                    continue;
                }

                $summary = $this->generateCompatibleGroup($group->values()->all(), $laneCount);
                $seededEvents += $summary['events'];
                $heats += $summary['heats'];
            }

            foreach ($relays as $event) {
                $generatedCount = $this->generate($event, $laneCount);

                if ($generatedCount === 0) {
                    continue;
                }

                $seededEvents++;
                $heats += $generatedCount;
            }

            return ['events' => $seededEvents, 'heats' => $heats];
        });
    }

    /**
     * Rebuild the event's heats from its current entries.
     *
     * Individual events seat participants; relay events seat teams. Existing
     * heats and lanes are discarded. Every heat gets every lane of the
     * competition, entries are spread as evenly as possible across the heats,
     * and each heat is filled from the centre lane outwards so the edge lanes
     * are the ones left empty.
     *
     * Pass the lane count when it is already known to avoid a lookup per event.
     *
     * @return int The number of heats generated.
     */
    public function generate(Event $event, ?int $laneCount = null): int
    {
        $laneCount ??= $event->competition()->value('number_of_lane');

        $isRelay = $event->type === EventType::Relay;

        if ($isRelay) {
            $entryIds = $event->teams()->pluck('teams.id')->all();
            $participantsById = collect();
        } else {
            $participants = $this->sortParticipantsForSeeding(
                $event->participants()->get(['participants.id', 'participants.seed_time_hundredths']),
            );
            $entryIds = $participants->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
            $participantsById = $participants->keyBy(
                fn (Participant $participant): string => (string) $participant->id,
            );
        }

        return DB::transaction(function () use ($event, $laneCount, $entryIds, $isRelay, $participantsById): int {
            $event->heats()->delete();

            if ($entryIds === []) {
                return 0;
            }

            $fillOrder = self::laneFillOrder($laneCount);
            $heatNumber = 0;
            $entries = array_map(
                fn (string $id): array => [
                    'id' => $id,
                    'entry_event_id' => $event->id,
                ],
                $entryIds,
            );

            foreach ($this->spreadAcrossHeats($entries, $laneCount) as $heatEntries) {
                $heat = $event->heats()->create(['heat_number' => ++$heatNumber]);

                $this->createLanes(
                    $heat,
                    $laneCount,
                    $fillOrder,
                    $this->orderEntriesForLaneFill($heatEntries, $participantsById),
                    $isRelay,
                );
            }

            return $heatNumber;
        });
    }

    /**
     * The order lanes are filled in: centre first, edges last, favouring the higher lane on ties.
     *
     * @return list<int>
     */
    public static function laneFillOrder(int $laneCount): array
    {
        $centre = ($laneCount + 1) / 2;
        $lanes = range(1, $laneCount);

        usort($lanes, function (int $a, int $b) use ($centre): int {
            return abs($a - $centre) <=> abs($b - $centre) ?: $b <=> $a;
        });

        return $lanes;
    }

    /**
     * Pack compatible individual events: full heats first, then fill the last
     * heat's empty lanes with guests from later age-adjacent events.
     *
     * No heat is left with a single swimmer when it can be avoided: a lone
     * swimmer in a multi-heat event is joined by one from the previous heat,
     * a lone entrant borrows a swimmer from the nearest later age bracket, and
     * failing that joins the nearest earlier event's last heat as a guest.
     *
     * @param  list<Event>  $events
     * @return array{events: int, heats: int}
     */
    private function generateCompatibleGroup(array $events, int $laneCount): array
    {
        /** @var array<string, list<string>> $queues */
        $queues = [];
        /** @var Collection<string, Participant> $participantsById */
        $participantsById = collect();

        foreach ($events as $event) {
            $sorted = $this->sortParticipantsForSeeding($event->participants);
            $queues[$event->id] = $sorted->pluck('id')->map(
                fn (mixed $id): string => (string) $id,
            )->all();
            $participantsById = $participantsById->union(
                $sorted->keyBy(fn (Participant $participant): string => (string) $participant->id),
            );
        }

        /** @var array<int, list<list<array{id: string, entry_event_id: string}>>> $plans */
        $plans = [];

        foreach ($events as $index => $event) {
            $plans[$index] = $this->planEventHeats($events, $index, $queues, $participantsById, $laneCount);
        }

        $this->seatLoneEntrantsWithEarlierEvents($events, $plans, $participantsById, $laneCount);

        $fillOrder = self::laneFillOrder($laneCount);
        $seededEvents = 0;
        $heats = 0;

        foreach ($events as $index => $event) {
            $event->heats()->delete();

            if ($plans[$index] === []) {
                continue;
            }

            $heatNumber = 0;

            foreach ($plans[$index] as $heatEntries) {
                $heat = $event->heats()->create(['heat_number' => ++$heatNumber]);
                $this->createLanes(
                    $heat,
                    $laneCount,
                    $fillOrder,
                    $this->orderEntriesForLaneFill($heatEntries, $participantsById),
                    false,
                );
            }

            $seededEvents++;
            $heats += $heatNumber;
        }

        return ['events' => $seededEvents, 'heats' => $heats];
    }

    /**
     * Plan one event's heats, taking guests from later events in the group.
     *
     * @param  list<Event>  $events
     * @param  array<string, list<string>>  $queues  Modified in place as entries are seated.
     * @param  Collection<string, Participant>  $participantsById
     * @return list<list<array{id: string, entry_event_id: string}>>
     */
    private function planEventHeats(
        array $events,
        int $index,
        array &$queues,
        Collection $participantsById,
        int $laneCount,
    ): array {
        $event = $events[$index];
        $homeIds = $queues[$event->id];
        $queues[$event->id] = [];

        if ($homeIds === []) {
            return [];
        }

        $heats = array_map(
            fn (array $chunkIds): array => array_map(
                fn (string $id): array => ['id' => $id, 'entry_event_id' => $event->id],
                $chunkIds,
            ),
            $this->packIntoHeats($homeIds, $laneCount),
        );
        $lastIndex = count($heats) - 1;
        $vacancies = $laneCount - count($heats[$lastIndex]);

        for ($donorIndex = $index + 1; $donorIndex < count($events) && $vacancies > 0; $donorIndex++) {
            $donor = $events[$donorIndex];

            if ($queues[$donor->id] === [] || ! $this->canBorrowGuestsFrom($event, $donor)) {
                continue;
            }

            $guests = $this->takeCompatibleGuests($event, $donor, $queues[$donor->id], $vacancies);

            foreach ($guests as $guestId) {
                $heats[$lastIndex][] = ['id' => $guestId, 'entry_event_id' => $donor->id];
            }

            $vacancies -= count($guests);
        }

        if (count($heats[$lastIndex]) !== 1) {
            return $heats;
        }

        if ($lastIndex > 0) {
            $heats[$lastIndex][] = array_pop($heats[$lastIndex - 1]);

            return $heats;
        }

        foreach ($this->laterEventsByAgeDistance($events, $index) as $donor) {
            $guests = $this->takeCompatibleGuests($event, $donor, $queues[$donor->id], 1);

            if ($guests !== []) {
                $heats[$lastIndex][] = ['id' => $guests[0], 'entry_event_id' => $donor->id];

                break;
            }
        }

        return $heats;
    }

    /**
     * Move each remaining lone entrant into the last heat of the nearest earlier
     * compatible event that still has a free lane, as a guest.
     *
     * @param  list<Event>  $events
     * @param  array<int, list<list<array{id: string, entry_event_id: string}>>>  $plans
     * @param  Collection<string, Participant>  $participantsById
     */
    private function seatLoneEntrantsWithEarlierEvents(
        array $events,
        array &$plans,
        Collection $participantsById,
        int $laneCount,
    ): void {
        foreach ($events as $index => $event) {
            if ($index === 0 || count($plans[$index]) !== 1 || count($plans[$index][0]) !== 1) {
                continue;
            }

            $entry = $plans[$index][0][0];
            $participant = $participantsById->get($entry['id']);

            $hosts = collect(range(0, $index - 1))
                ->filter(fn (int $hostIndex): bool => $plans[$hostIndex] !== []
                    && $this->isInClassificationFamily($participant, $events[$hostIndex])
                    && $this->ageBracketDistance($events[$hostIndex], $event) !== null)
                ->sortBy(fn (int $hostIndex): int => (int) $this->ageBracketDistance($events[$hostIndex], $event));

            $openHosts = $hosts->filter(fn (int $hostIndex): bool => $this->hasFreeLane($plans[$hostIndex], $laneCount));
            $hostIndex = $openHosts->first();

            if ($hostIndex === null) {
                continue;
            }

            $swap = $this->findCloserSwap(
                $events,
                $plans,
                $event,
                $hosts->reject(fn (int $candidate): bool => $openHosts->contains($candidate))->values()->all(),
                $openHosts->values()->all(),
                $participantsById,
                (int) $this->ageBracketDistance($events[$hostIndex], $event),
            );

            if ($swap !== null) {
                $fullLast = array_key_last($plans[$swap['full']]);
                $moved = $plans[$swap['full']][$fullLast][$swap['position']];
                $plans[$swap['full']][$fullLast][$swap['position']] = $entry;
                $plans[$swap['open']][array_key_last($plans[$swap['open']])][] = $moved;
            } else {
                $plans[$hostIndex][array_key_last($plans[$hostIndex])][] = $entry;
            }

            $plans[$index] = [];
        }
    }

    /**
     * Find a full heat closer in age to the lone entrant whose swimmer could move
     * to an open heat, so that both ages sit closer than the direct placement.
     *
     * The lone entrant takes the moved swimmer's lane; the moved swimmer joins
     * the open heat as a guest and still scores under their own event.
     *
     * @param  list<Event>  $events
     * @param  array<int, list<list<array{id: string, entry_event_id: string}>>>  $plans
     * @param  list<int>  $fullHosts
     * @param  list<int>  $openHosts
     * @param  Collection<string, Participant>  $participantsById
     * @return array{full: int, open: int, position: int}|null
     */
    private function findCloserSwap(
        array $events,
        array $plans,
        Event $loneEvent,
        array $fullHosts,
        array $openHosts,
        Collection $participantsById,
        int $directDistance,
    ): ?array {
        $eventsById = collect($events)->keyBy(fn (Event $event): string => (string) $event->id);
        $best = null;
        $bestDistance = $directDistance;

        foreach ($fullHosts as $fullIndex) {
            $loneDistance = (int) $this->ageBracketDistance($events[$fullIndex], $loneEvent);

            if ($loneDistance >= $bestDistance) {
                continue;
            }

            $lastHeat = $plans[$fullIndex][array_key_last($plans[$fullIndex])];

            foreach ($openHosts as $openIndex) {
                foreach ($lastHeat as $position => $candidate) {
                    $candidateEvent = $eventsById->get((string) $candidate['entry_event_id']);

                    if ($candidateEvent === null
                        || ! $this->isInClassificationFamily($participantsById->get($candidate['id']), $events[$openIndex])) {
                        continue;
                    }

                    $movedDistance = $this->ageBracketDistance($candidateEvent, $events[$openIndex]);

                    if ($movedDistance === null) {
                        continue;
                    }

                    $distance = max($loneDistance, $movedDistance);

                    if ($distance < $bestDistance) {
                        $bestDistance = $distance;
                        $best = ['full' => $fullIndex, 'open' => $openIndex, 'position' => $position];
                    }
                }
            }
        }

        return $best;
    }

    /**
     * Whether the planned event's last heat still has an empty lane.
     *
     * @param  list<list<array{id: string, entry_event_id: string}>>  $plan
     */
    private function hasFreeLane(array $plan, int $laneCount): bool
    {
        return $plan !== [] && count($plan[array_key_last($plan)]) < $laneCount;
    }

    /**
     * Later events in the group that share a classification, nearest age bracket first.
     *
     * @param  list<Event>  $events
     * @return list<Event>
     */
    private function laterEventsByAgeDistance(array $events, int $index): array
    {
        $host = $events[$index];

        return collect(array_slice($events, $index + 1))
            ->map(fn (Event $donor): array => ['event' => $donor, 'distance' => $this->ageBracketDistance($host, $donor)])
            ->filter(fn (array $candidate): bool => $candidate['distance'] !== null)
            ->sortBy('distance')
            ->pluck('event')
            ->values()
            ->all();
    }

    /**
     * The smallest age-bracket sort-order gap between two events within a shared
     * classification, or null when they share no classification with age brackets.
     */
    private function ageBracketDistance(Event $first, Event $second): ?int
    {
        $sharedClassificationIds = $first->eligibilities
            ->pluck('classification_id')
            ->intersect($second->eligibilities->pluck('classification_id'));

        $distance = null;

        foreach ($sharedClassificationIds as $classificationId) {
            $firstOrders = $first->eligibilities->where('classification_id', $classificationId)
                ->map(fn ($eligibility): ?int => $eligibility->ageBracket?->sort_order)
                ->filter(fn (?int $order): bool => $order !== null);
            $secondOrders = $second->eligibilities->where('classification_id', $classificationId)
                ->map(fn ($eligibility): ?int => $eligibility->ageBracket?->sort_order)
                ->filter(fn (?int $order): bool => $order !== null);

            foreach ($firstOrders as $firstOrder) {
                foreach ($secondOrders as $secondOrder) {
                    $gap = abs($firstOrder - $secondOrder);
                    $distance = $distance === null ? $gap : min($distance, $gap);
                }
            }
        }

        return $distance;
    }

    /**
     * Whether the participant belongs to one of the event's root classifications.
     */
    private function isInClassificationFamily(?Participant $participant, Event $event): bool
    {
        if ($participant?->classification === null) {
            return false;
        }

        $root = (string) ($participant->classification->parent_id ?? $participant->classification->id);

        return in_array($root, $this->rootClassificationIds($event), true);
    }

    /**
     * Slowest (and NT) first so early heats are slower and the final heat is fastest.
     *
     * @param  Collection<int, Participant>  $participants
     * @return Collection<int, Participant>
     */
    private function sortParticipantsForSeeding(Collection $participants): Collection
    {
        return $participants
            ->sort(function (Participant $left, Participant $right): int {
                $leftTime = $left->seed_time_hundredths;
                $rightTime = $right->seed_time_hundredths;

                if ($leftTime === null && $rightTime === null) {
                    return 0;
                }

                if ($leftTime === null) {
                    return -1;
                }

                if ($rightTime === null) {
                    return 1;
                }

                return $rightTime <=> $leftTime;
            })
            ->values();
    }

    /**
     * Fastest first so centre-out lane fill puts the quickest seed in the middle.
     *
     * @param  list<array{id: string, entry_event_id: string}>  $entries
     * @param  Collection<string, Participant>  $participantsById
     * @return list<array{id: string, entry_event_id: string}>
     */
    private function orderEntriesForLaneFill(array $entries, Collection $participantsById): array
    {
        usort($entries, function (array $left, array $right) use ($participantsById): int {
            $leftTime = $participantsById->get($left['id'])?->seed_time_hundredths;
            $rightTime = $participantsById->get($right['id'])?->seed_time_hundredths;

            if ($leftTime === null && $rightTime === null) {
                return 0;
            }

            if ($leftTime === null) {
                return 1;
            }

            if ($rightTime === null) {
                return -1;
            }

            return $leftTime <=> $rightTime;
        });

        return $entries;
    }

    /**
     * Group key so only same stroke, gender, and classification family combine.
     */
    private function compatibilityGroupKey(Event $event): string
    {
        $classificationKeys = $this->rootClassificationIds($event);

        if ($classificationKeys === []) {
            return $event->name.'|'.$event->gender->value.'|event:'.$event->id;
        }

        sort($classificationKeys);

        return $event->name.'|'.$event->gender->value.'|'.implode(',', $classificationKeys);
    }

    /**
     * Whether the donor event may lend swimmers into the host heat.
     *
     * Requires the same classification family and neighbouring age brackets
     * (sort order differs by exactly one).
     */
    private function canBorrowGuestsFrom(Event $host, Event $donor): bool
    {
        $hostRoots = $this->rootClassificationIds($host);
        $donorRoots = $this->rootClassificationIds($donor);

        if ($hostRoots === [] || $donorRoots === []) {
            return false;
        }

        if (array_intersect($hostRoots, $donorRoots) === []) {
            return false;
        }

        return $this->haveAdjacentAgeBrackets($host, $donor);
    }

    /**
     * Pull guest ids from the donor queue that belong to the host's classification family.
     *
     * @param  list<string>  $available  Modified in place; incompatible ids stay queued.
     * @return list<string>
     */
    private function takeCompatibleGuests(
        Event $host,
        Event $donor,
        array &$available,
        int $limit,
    ): array {
        if ($limit <= 0 || $available === []) {
            return [];
        }

        $hostRoots = $this->rootClassificationIds($host);
        $participants = $donor->participants->keyBy(
            fn ($participant): string => (string) $participant->id,
        );
        $guests = [];
        $remaining = [];

        foreach ($available as $participantId) {
            if (count($guests) >= $limit) {
                $remaining[] = $participantId;

                continue;
            }

            $participant = $participants->get($participantId);
            $participantRoot = $participant?->classification !== null
                ? (string) ($participant->classification->parent_id ?? $participant->classification->id)
                : null;

            if ($participantRoot === null || ! in_array($participantRoot, $hostRoots, true)) {
                $remaining[] = $participantId;

                continue;
            }

            $guests[] = $participantId;
        }

        $available = $remaining;

        return $guests;
    }

    /**
     * Root classification ids from the event's eligibilities.
     *
     * @return list<string>
     */
    private function rootClassificationIds(Event $event): array
    {
        return $event->eligibilities
            ->map(function ($eligibility): ?string {
                $classification = $eligibility->classification;

                if ($classification === null) {
                    return $eligibility->classification_id !== null
                        ? (string) $eligibility->classification_id
                        : null;
                }

                return (string) ($classification->parent_id ?? $classification->id);
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Whether two events share a classification with neighbouring age brackets.
     *
     * Neighbouring means the age-bracket sort orders differ by exactly one, so
     * "6 and under" can fill with "7" but not with "8 and over".
     */
    private function haveAdjacentAgeBrackets(Event $host, Event $donor): bool
    {
        $hostEligibilities = $host->eligibilities;
        $donorEligibilities = $donor->eligibilities;

        if ($hostEligibilities->isEmpty() || $donorEligibilities->isEmpty()) {
            return false;
        }

        $sharedClassificationIds = $hostEligibilities
            ->pluck('classification_id')
            ->intersect($donorEligibilities->pluck('classification_id'));

        foreach ($sharedClassificationIds as $classificationId) {
            $hostOrders = $hostEligibilities
                ->where('classification_id', $classificationId)
                ->map(fn ($eligibility): ?int => $eligibility->ageBracket?->sort_order)
                ->filter(fn (?int $order): bool => $order !== null);

            $donorOrders = $donorEligibilities
                ->where('classification_id', $classificationId)
                ->map(fn ($eligibility): ?int => $eligibility->ageBracket?->sort_order)
                ->filter(fn (?int $order): bool => $order !== null);

            foreach ($hostOrders as $hostOrder) {
                foreach ($donorOrders as $donorOrder) {
                    if (abs($hostOrder - $donorOrder) === 1) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Split entries into full heats with any remainder in the last heat.
     *
     * @param  list<string>  $entryIds
     * @return list<list<string>>
     */
    private function packIntoHeats(array $entryIds, int $laneCount): array
    {
        $heats = [];

        foreach (array_chunk($entryIds, $laneCount) as $chunk) {
            $heats[] = $chunk;
        }

        return $heats;
    }

    /**
     * Split entries into the fewest heats that fit, with sizes differing by at most one.
     *
     * @param  list<array{id: string, entry_event_id: string}>  $entries
     * @return list<list<array{id: string, entry_event_id: string}>>
     */
    private function spreadAcrossHeats(array $entries, int $laneCount): array
    {
        $entryCount = count($entries);
        $heatCount = (int) ceil($entryCount / $laneCount);
        $baseSize = intdiv($entryCount, $heatCount);
        $heatsWithExtra = $entryCount % $heatCount;

        $heats = [];
        $offset = 0;

        for ($index = 0; $index < $heatCount; $index++) {
            $size = $baseSize + ($index < $heatsWithExtra ? 1 : 0);
            $heats[] = array_slice($entries, $offset, $size);
            $offset += $size;
        }

        return $heats;
    }

    /**
     * Create every lane for the heat, seating entries centre-out and leaving the rest empty.
     *
     * @param  list<int>  $fillOrder
     * @param  list<array{id: string, entry_event_id: string}>  $entries
     */
    private function createLanes(
        Heat $heat,
        int $laneCount,
        array $fillOrder,
        array $entries,
        bool $isRelay,
    ): void {
        $entryByLane = array_combine(
            array_slice($fillOrder, 0, count($entries)),
            $entries,
        );

        foreach (range(1, $laneCount) as $laneNumber) {
            $entry = $entryByLane[$laneNumber] ?? null;

            $heat->lanes()->create([
                'lane_number' => $laneNumber,
                'participant_id' => $isRelay || $entry === null ? null : $entry['id'],
                'team_id' => $isRelay && $entry !== null ? $entry['id'] : null,
                'entry_event_id' => $entry['entry_event_id'] ?? null,
                'status' => HeatLaneStatus::Swam,
            ]);
        }
    }
}
