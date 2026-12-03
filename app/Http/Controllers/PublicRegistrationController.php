<?php

namespace App\Http\Controllers;

use App\Enums\EventType;
use App\Enums\ParticipantGender;
use App\Enums\RegistrationType;
use App\Http\Requests\StorePublicRegistrationRequest;
use App\Mail\IndividualRegistrationReceived;
use App\Mail\TeamRegistrationReceived;
use App\Models\Classification;
use App\Models\Competition;
use App\Models\Event;
use App\Models\EventEligibility;
use App\Models\Participant;
use App\Models\Team;
use App\Services\FindOrCreateTeam;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

class PublicRegistrationController extends Controller
{
    /**
     * The team swimmers without a club are entered under.
     */
    public const UNATTACHED_TEAM = 'Unattached';

    /**
     * Display the public swimmer registration form.
     */
    public function create(Competition $competition): Response
    {
        abort_unless($competition->isAcceptingRegistrations(), 404);

        return Inertia::render('Public/Register', [
            'competition' => [
                'id' => $competition->id,
                'name' => $competition->name,
                'venue' => $competition->venue,
                'competition_date' => $competition->competition_date->toDateString(),
                'registration_deadline' => $competition->registration_deadline->toDateString(),
            ],
            'classifications' => $this->classificationOptions($competition),
            'events' => $this->eventOptions($competition),
            'genders' => array_map(
                fn (ParticipantGender $gender): array => [
                    'value' => $gender->value,
                    'label' => ucfirst($gender->value),
                ],
                ParticipantGender::cases(),
            ),
        ]);
    }

    /**
     * Register one individual swimmer as Unattached, or a team with one or more swimmers,
     * entering each swimmer in the events they chose.
     */
    public function store(
        StorePublicRegistrationRequest $request,
        Competition $competition,
        FindOrCreateTeam $findOrCreateTeam,
    ): RedirectResponse {
        abort_unless($competition->isAcceptingRegistrations(), 404);

        $validated = $request->validated();

        $isTeam = $validated['registration_type'] === RegistrationType::Team->value;
        $participants = new EloquentCollection;

        $team = DB::transaction(function () use ($competition, $findOrCreateTeam, $validated, $isTeam, $participants): Team {
            $team = $findOrCreateTeam->handle(
                $competition,
                $isTeam ? $validated['team_name'] : self::UNATTACHED_TEAM,
            );

            foreach ($validated['swimmers'] as $swimmer) {
                $participant = $competition->participants()->create([
                    'first_name' => $swimmer['first_name'],
                    'last_name' => $swimmer['last_name'],
                    'birthdate' => $swimmer['birthdate'],
                    'gender' => $swimmer['gender'],
                    'classification_id' => $swimmer['classification_id'],
                    'team_id' => $team->id,
                    'paid' => true,
                ]);

                $participant->events()->attach($swimmer['event_ids']);

                $participants->push($participant);
            }

            return $team;
        });

        $this->notifyOrganizers($competition, $team, $participants, $isTeam);

        return redirect()
            ->route('public-registration.create', $competition)
            ->with('status', 'registration-submitted');
    }

    /**
     * Email the configured organizer addresses about the new registration.
     *
     * @param  EloquentCollection<int, Participant>  $participants
     */
    private function notifyOrganizers(
        Competition $competition,
        Team $team,
        EloquentCollection $participants,
        bool $isTeam,
    ): void {
        /** @var list<string> $recipients */
        $recipients = config('mail.registration_notification_recipients', []);

        if ($recipients === []) {
            return;
        }

        Mail::to($recipients)->queue(
            $isTeam
                ? new TeamRegistrationReceived($competition, $team, $participants)
                : new IndividualRegistrationReceived($competition, $participants->first()),
        );
    }

    /**
     * Individual events with the classification and birthday ranges each one is open to.
     *
     * @return list<array{id: string, name: string, gender: string, eligibilities: list<array{classification_id: string, start_birthday: ?string, end_birthday: ?string}>}>
     */
    private function eventOptions(Competition $competition): array
    {
        return $competition->events()
            ->where('type', EventType::Individual)
            ->with('eligibilities.ageBracket')
            ->get(['id', 'name', 'gender'])
            ->map(fn (Event $event): array => [
                'id' => $event->id,
                'name' => $event->name,
                'gender' => $event->gender->value,
                'eligibilities' => $event->eligibilities
                    ->filter(fn (EventEligibility $eligibility): bool => $eligibility->ageBracket !== null)
                    ->map(fn (EventEligibility $eligibility): array => [
                        'classification_id' => $eligibility->classification_id,
                        'start_birthday' => $eligibility->ageBracket->start_birthday?->toDateString(),
                        'end_birthday' => $eligibility->ageBracket->end_birthday?->toDateString(),
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Flatten the classification tree into dropdown options, e.g. "Novice / Girls".
     *
     * @return list<array{id: string, label: string}>
     */
    private function classificationOptions(Competition $competition): array
    {
        $roots = $competition->rootClassifications()
            ->with(['children' => fn (HasMany $children): HasMany => $children->orderBy('sort_order')])
            ->get();

        return $roots
            ->flatMap(fn (Classification $root): array => [
                ['id' => $root->id, 'label' => $root->name],
                ...$root->children->map(fn (Classification $child): array => [
                    'id' => $child->id,
                    'label' => "{$root->name} / {$child->name}",
                ])->all(),
            ])
            ->values()
            ->all();
    }
}
