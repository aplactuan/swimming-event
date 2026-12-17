<?php

namespace App\Services;

use App\Enums\EventGender;
use App\Enums\HeatLaneStatus;
use App\Models\AgeBracket;
use App\Models\Classification;
use App\Models\Competition;
use App\Models\Event;
use App\Models\HeatLane;
use App\Models\Participant;
use App\Support\Pdf\ResultsBookPdf;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

class CompetitionResultsPdf
{
    public function __construct(
        private CompetitionScoring $scoring,
    ) {}

    /**
     * Stream a Meet Manager-style results PDF for the competition.
     */
    public function download(Competition $competition, ?Classification $classification = null): Response
    {
        if ($classification !== null) {
            abort_unless(
                $classification->competition_id === $competition->id,
                404,
            );
        }

        $sections = $this->sections($competition, $classification);

        $scopeLabel = $classification?->name ?? 'All events';

        return $this->stream(
            competition: $competition,
            sections: $sections,
            scopeLabel: $scopeLabel,
            filenameSuffix: $classification !== null ? '-'.str($classification->name)->slug() : '',
        );
    }

    /**
     * Build one results section per age bracket rather than per event.
     *
     * Individual swimmers are grouped by classification, event name, gender
     * and the age bracket their birthdate falls in, so every swimmer who
     * qualifies for e.g. "Novice 25m Freestyle Girls, 6 years old" is ranked
     * together even when they swam in different events or heats. Relays
     * stay one section per event.
     *
     * @return list<array{heading: string, rows: list<array{place: string, name: string, age: string, team: string, time: string, points: string}>}>
     */
    public function sections(Competition $competition, ?Classification $classification = null): array
    {
        $events = $competition->events()
            ->with([
                'eligibilities.classification',
                'eligibilities.ageBracket',
            ])
            ->when(
                $classification !== null,
                fn ($query) => $query->eligibleFor([
                    'classification_id' => $classification->id,
                ]),
            )
            ->get();

        $classifications = $competition->classifications()
            ->with(['ageBrackets', 'parent.ageBrackets'])
            ->get()
            ->keyBy('id');

        /** @var array<string, array{heading: string, classification_id: string|null, order: array{0: int, 1: int, 2: int}, lanes: list<HeatLane>}> $groups */
        $groups = [];

        $addToGroup = function (array $group, ?HeatLane $lane) use (&$groups): void {
            if (! isset($groups[$group['key']])) {
                $groups[$group['key']] = [
                    'heading' => $group['heading'],
                    'classification_id' => $group['classification_id'],
                    'order' => $group['order'],
                    'lanes' => [],
                ];
            }

            $groups[$group['key']]['order'] = min($groups[$group['key']]['order'], $group['order']);

            if ($lane !== null) {
                $groups[$group['key']]['lanes'][] = $lane;
            }
        };

        foreach ($events as $event) {
            foreach ($this->eventGroups($event) as $group) {
                $addToGroup($group, null);
            }

            foreach ($this->scoring->scoreEvent($event, $competition) as $row) {
                $addToGroup($this->bracketGroup($event, $row['lane'], $classifications), $row['lane']);
            }
        }

        if ($classification !== null) {
            $groups = array_filter(
                $groups,
                fn (array $group): bool => $group['classification_id'] === null
                    || $group['classification_id'] === $classification->id,
            );
        }

        uasort($groups, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        $pointMap = $this->scoring->pointMap($competition);

        return array_values(array_map(
            fn (array $group): array => [
                'heading' => $group['heading'],
                'rows' => $this->scoring
                    ->rankLanes(collect($group['lanes']), $pointMap)
                    ->map(fn (array $row): array => $this->rowPayload($row))
                    ->all(),
            ],
            $groups,
        ));
    }

    /**
     * Stream a results PDF for one event, optionally filtered to selected ages.
     *
     * @param  list<int>  $ages
     */
    public function downloadEvent(Competition $competition, Event $event, array $ages = []): Response
    {
        abort_unless($event->competition_id === $competition->id, 404);

        $event->loadMissing(['eligibilities.classification', 'eligibilities.ageBracket']);

        $ages = array_values(array_unique(array_map(
            static fn (mixed $age): int => (int) $age,
            $ages,
        )));
        sort($ages);

        $scored = $this->scoring->scoreEvent($event, $competition);

        if ($ages !== []) {
            $scored = $scored
                ->filter(function (array $row) use ($ages): bool {
                    $participantAge = $row['lane']->participant?->age;

                    return $participantAge !== null && in_array((int) $participantAge, $ages, true);
                })
                ->values();
        }

        $rows = $this->rowsForExport($scored, reRank: $ages !== []);
        $scopeLabel = $ages === []
            ? 'All ages in this event'
            : 'Ages '.implode(', ', $ages);

        return $this->stream(
            competition: $competition,
            sections: [[
                'heading' => $this->eventHeading($event),
                'rows' => $rows,
            ]],
            scopeLabel: $scopeLabel,
            filenameSuffix: '-'.str($event->name)->slug().($ages !== [] ? '-ages-'.implode('-', $ages) : ''),
        );
    }

    /**
     * @param  list<array{heading: string, rows: list<array{place: string, name: string, age: string, team: string, time: string, points: string}>}>  $sections
     */
    private function stream(
        Competition $competition,
        array $sections,
        string $scopeLabel,
        string $filenameSuffix,
    ): Response {
        $generatedAt = now()->format('g:i A  m/d/Y');

        $pdf = new ResultsBookPdf(
            competitionName: $competition->name,
            competitionDate: $competition->competition_date->format('m/d/Y'),
            scopeLabel: $scopeLabel,
            generatedAt: $generatedAt,
        );

        $pdf->build($sections);

        $filename = sprintf(
            '%s-results%s.pdf',
            str($competition->name)->slug(),
            $filenameSuffix,
        );

        return response($pdf->Output('S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @param  Collection<int, array{lane: HeatLane, place: int|null, points: float|null, status: string}>  $scored
     * @return list<array{place: string, name: string, age: string, team: string, time: string, points: string}>
     */
    private function rowsForExport($scored, bool $reRank): array
    {
        $place = 0;

        return $scored->map(function (array $row) use ($reRank, &$place): array {
            $payload = $this->rowPayload($row);

            if (! $reRank) {
                return $payload;
            }

            $lane = $row['lane'];
            $isNs = $lane->status === HeatLaneStatus::Ns || $row['status'] === HeatLaneStatus::Ns->value;

            if ($isNs || $lane->finish_time_hundredths === null) {
                $payload['place'] = '---';

                return $payload;
            }

            $place++;
            $payload['place'] = (string) $place;

            return $payload;
        })->all();
    }

    /**
     * The sections an event heads even when nobody swam it.
     *
     * @return list<array{key: string, heading: string, classification_id: string|null, order: array{0: int, 1: int, 2: int}}>
     */
    private function eventGroups(Event $event): array
    {
        $eligibilities = $event->eligibilities->filter(
            fn ($eligibility): bool => $eligibility->classification !== null,
        );

        if ($event->isRelay() || $eligibilities->isEmpty()) {
            return [$this->eventGroup($event)];
        }

        return $eligibilities
            ->map(fn ($eligibility): array => $this->bracketGroupFor(
                $event,
                $eligibility->classification,
                $eligibility->ageBracket,
            ))
            ->values()
            ->all();
    }

    /**
     * Resolve the results section a lane belongs to.
     *
     * @param  Collection<string, Classification>  $classifications
     * @return array{key: string, heading: string, classification_id: string|null, order: array{0: int, 1: int, 2: int}}
     */
    private function bracketGroup(Event $event, HeatLane $lane, $classifications): array
    {
        $participant = $lane->participant;
        $participantClassification = $participant !== null
            ? $classifications->get($participant->classification_id)
            : null;

        if ($event->isRelay() || $participant === null || $participantClassification === null) {
            return $this->eventGroup($event);
        }

        return $this->bracketGroupFor(
            $event,
            $participantClassification,
            $this->participantAgeBracket($participant, $participantClassification, $event),
        );
    }

    /**
     * @return array{key: string, heading: string, classification_id: string|null, order: array{0: int, 1: int, 2: int}}
     */
    private function eventGroup(Event $event): array
    {
        return [
            'key' => 'event|'.$event->id,
            'heading' => $this->eventHeading($event),
            'classification_id' => null,
            'order' => [(int) $event->sort_order, 0, 0],
        ];
    }

    /**
     * @return array{key: string, heading: string, classification_id: string|null, order: array{0: int, 1: int, 2: int}}
     */
    private function bracketGroupFor(Event $event, Classification $classification, ?AgeBracket $ageBracket): array
    {
        return [
            'key' => implode('|', [
                'bracket',
                $classification->id,
                mb_strtolower(trim($event->name)),
                $event->gender->value,
                $ageBracket?->id ?? '',
            ]),
            'heading' => $this->bracketHeading($event, $classification, $ageBracket),
            'classification_id' => $classification->id,
            'order' => [
                (int) $event->sort_order,
                (int) $classification->sort_order,
                (int) ($ageBracket?->sort_order ?? PHP_INT_MAX),
            ],
        ];
    }

    /**
     * The age bracket the swimmer's birthdate falls in, falling back to the
     * bracket of the event they were entered under.
     */
    private function participantAgeBracket(
        Participant $participant,
        Classification $classification,
        Event $event,
    ): ?AgeBracket {
        if ($participant->birthdate !== null) {
            $matching = $classification->effectiveAgeBrackets()->first(
                fn (AgeBracket $ageBracket): bool => $ageBracket->matchesBirthdate($participant->birthdate),
            );

            if ($matching !== null) {
                return $matching;
            }
        }

        $eligibility = $event->eligibilities->firstWhere('classification_id', $classification->id)
            ?? $event->eligibilities->first();

        return $eligibility?->ageBracket;
    }

    private function bracketHeading(Event $event, Classification $classification, ?AgeBracket $ageBracket): string
    {
        $heading = implode(' ', array_filter([
            $classification->name,
            $event->name,
            $this->genderLabel($event->gender),
        ]));

        return $ageBracket !== null
            ? $heading.', '.$ageBracket->name
            : $heading;
    }

    private function genderLabel(EventGender $gender): string
    {
        return match ($gender) {
            EventGender::Male => 'Boys',
            EventGender::Female => 'Girls',
            EventGender::Mixed => 'Mixed',
        };
    }

    private function eventHeading(Event $event): string
    {
        $ages = $event->eligibilities
            ->map(fn ($eligibility): ?string => $eligibility->ageBracket?->name)
            ->filter()
            ->unique()
            ->values()
            ->implode(', ');

        $gender = $this->genderLabel($event->gender);

        return trim(implode('  ', array_filter([
            'Event '.$event->sort_order,
            $gender,
            $ages,
            $event->name,
        ])));
    }

    /**
     * @param  array{lane: HeatLane, place: int|null, points: float|null, status: string}  $row
     * @return array{place: string, name: string, age: string, team: string, time: string, points: string}
     */
    private function rowPayload(array $row): array
    {
        /** @var HeatLane $lane */
        $lane = $row['lane'];
        $isNs = $lane->status === HeatLaneStatus::Ns || $row['status'] === HeatLaneStatus::Ns->value;

        if ($lane->participant !== null) {
            $name = $lane->participant->last_name.', '.$lane->participant->first_name;
            $age = (string) $lane->participant->age;
            $team = $lane->participant->team?->name ?? '';
        } else {
            $name = $lane->team?->name ?? 'Unknown';
            $age = '';
            $team = '';

            if ($lane->relationLoaded('relaySwimmers') && $lane->relaySwimmers->isNotEmpty()) {
                $swimmers = $lane->relaySwimmers
                    ->filter(fn ($swimmer): bool => $swimmer->participant !== null)
                    ->map(fn ($swimmer): string => $swimmer->participant->last_name.', '.$swimmer->participant->first_name)
                    ->implode(' / ');

                if ($swimmers !== '') {
                    $name .= ' ('.$swimmers.')';
                }
            }
        }

        if ($isNs) {
            $time = 'NS';
            $place = '---';
            $points = '';
        } elseif ($lane->finish_time_hundredths === null) {
            $time = 'NT';
            $place = $row['place'] !== null ? (string) $row['place'] : '---';
            $points = $this->formatPoints($row['points']);
        } else {
            $time = $this->formatFinalsTime($lane->finish_time_hundredths);
            $place = $row['place'] !== null ? (string) $row['place'] : '---';
            $points = $this->formatPoints($row['points']);
        }

        return [
            'place' => $place,
            'name' => $name,
            'age' => $age,
            'team' => $team,
            'time' => $time,
            'points' => $points,
        ];
    }

    private function formatFinalsTime(int $hundredths): string
    {
        $minutes = intdiv($hundredths, 6000);
        $seconds = intdiv($hundredths % 6000, 100);
        $frac = $hundredths % 100;

        if ($minutes === 0) {
            return sprintf('%d.%02d', $seconds, $frac);
        }

        return sprintf('%d:%02d.%02d', $minutes, $seconds, $frac);
    }

    private function formatPoints(?float $points): string
    {
        if ($points === null) {
            return '';
        }

        if (fmod($points, 1.0) === 0.0) {
            return (string) (int) $points;
        }

        return rtrim(rtrim(number_format($points, 2, '.', ''), '0'), '.');
    }
}
