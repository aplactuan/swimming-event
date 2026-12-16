<?php

namespace App\Services;

use App\Enums\EventGender;
use App\Enums\EventType;
use App\Models\Classification;
use App\Models\Competition;
use App\Models\Event;
use App\Models\HeatLane;
use App\Support\Pdf\LaneCardsPdf;
use Symfony\Component\HttpFoundation\Response;

class CompetitionLaneCardsPdf
{
    /**
     * Stream timer lane cards for assigned heats (legal paper, 10 cards per page).
     */
    public function download(Competition $competition, ?Classification $classification = null): Response
    {
        if ($classification !== null) {
            abort_unless(
                $classification->competition_id === $competition->id,
                404,
            );
        }

        $events = $competition->events()
            ->with([
                'eligibilities.classification',
                'eligibilities.ageBracket',
                'heats.lanes.participant.team',
                'heats.lanes.team',
                'heats.lanes.relaySwimmers.participant',
            ])
            ->has('heats')
            ->when(
                $classification !== null,
                fn ($query) => $query->eligibleFor([
                    'classification_id' => $classification->id,
                ]),
            )
            ->get();

        $meetLabel = $competition->name.' - '.$competition->competition_date->format('m/d/Y');
        $cards = [];

        foreach ($events as $event) {
            $eventHeading = $this->eventHeading($event);

            foreach ($event->heats as $heat) {
                $assignedLanes = $heat->lanes
                    ->filter(fn (HeatLane $lane): bool => $lane->isAssigned())
                    ->sortBy('lane_number')
                    ->values();

                foreach ($assignedLanes as $lane) {
                    $payload = $this->lanePayload($lane, $event);

                    $cards[] = [
                        'meet' => $meetLabel,
                        'event' => $eventHeading,
                        'heat' => (string) $heat->heat_number,
                        'lane' => $payload['lane'],
                        'seed' => $payload['seed'],
                        'name' => $payload['name'],
                        'age' => $payload['age'],
                        'team' => $payload['team'],
                    ];
                }
            }
        }

        $filename = sprintf(
            '%s-lane-cards%s.pdf',
            str($competition->name)->slug(),
            $classification !== null ? '-'.str($classification->name)->slug() : '',
        );

        return $this->pdfResponse($cards, $filename);
    }

    /**
     * Stream blank lane cards with only the meet filled in, for writing in by hand.
     */
    public function downloadBlank(Competition $competition, int $count): Response
    {
        $card = [
            'meet' => $competition->name.' - '.$competition->competition_date->format('m/d/Y'),
            'event' => 'Event: ____________________________________________',
            'heat' => '_____',
            'lane' => '_____',
            'seed' => '__________',
            'name' => 'Name: ________________________',
            'age' => '_____',
            'team' => '__________________________',
        ];

        return $this->pdfResponse(
            array_fill(0, $count, $card),
            str($competition->name)->slug().'-blank-lane-cards.pdf',
        );
    }

    /**
     * @param  list<array{meet: string, event: string, heat: string, lane: string, seed: string, name: string, age: string, team: string}>  $cards
     */
    private function pdfResponse(array $cards, string $filename): Response
    {
        $pdf = new LaneCardsPdf;
        $pdf->build($cards);

        return response($pdf->Output('S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    private function eventHeading(Event $event): string
    {
        $ages = $event->eligibilities
            ->map(fn ($eligibility): ?string => $eligibility->ageBracket?->name)
            ->filter()
            ->unique()
            ->values()
            ->implode(', ');

        $gender = match ($event->gender) {
            EventGender::Male => 'Boys',
            EventGender::Female => 'Girls',
            EventGender::Mixed => 'Mixed',
        };

        $genderCode = match ($event->gender) {
            EventGender::Male => 'M',
            EventGender::Female => 'F',
            EventGender::Mixed => 'X',
        };

        $classificationNames = $event->eligibilities
            ->map(fn ($eligibility): ?string => $eligibility->classification?->name)
            ->filter()
            ->unique()
            ->values()
            ->implode(', ');

        $title = trim(implode('  ', array_filter([
            'Event '.$event->sort_order,
            $gender,
            $ages,
            $event->name,
            $classificationNames !== '' ? '('.$classificationNames.')' : null,
        ])));

        return $title.' - '.$genderCode;
    }

    /**
     * @return array{lane: string, name: string, age: string, team: string, seed: string}
     */
    private function lanePayload(HeatLane $lane, Event $event): array
    {
        if ($event->type === EventType::Relay || $lane->team_id !== null) {
            $name = $lane->team?->name ?? 'Unknown';

            if ($lane->relationLoaded('relaySwimmers') && $lane->relaySwimmers->isNotEmpty()) {
                $swimmers = $lane->relaySwimmers
                    ->filter(fn ($swimmer): bool => $swimmer->participant !== null)
                    ->map(fn ($swimmer): string => $swimmer->participant->last_name.', '.$swimmer->participant->first_name)
                    ->implode(' / ');

                if ($swimmers !== '') {
                    $name .= ' ('.$swimmers.')';
                }
            }

            return [
                'lane' => (string) $lane->lane_number,
                'name' => $name,
                'age' => '',
                'team' => '',
                'seed' => 'NT',
            ];
        }

        $participant = $lane->participant;

        return [
            'lane' => (string) $lane->lane_number,
            'name' => $participant !== null
                ? $participant->last_name.', '.$participant->first_name
                : 'Unknown',
            'age' => $participant !== null ? (string) $participant->age : '',
            'team' => $participant?->team?->name ?? '',
            'seed' => $participant?->seed_time ?? 'NT',
        ];
    }
}
