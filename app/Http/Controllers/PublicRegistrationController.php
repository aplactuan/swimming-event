<?php

namespace App\Http\Controllers;

use App\Enums\EventType;
use App\Enums\ParticipantGender;
use App\Http\Requests\StorePublicRegistrationRequest;
use App\Models\Classification;
use App\Models\Competition;
use App\Models\Event;
use App\Services\FindOrCreateTeam;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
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
            'events' => $competition->events()
                ->where('type', EventType::Individual)
                ->get(['id', 'name', 'gender'])
                ->map(fn (Event $event): array => [
                    'id' => $event->id,
                    'name' => $event->name,
                    'gender' => $event->gender->value,
                ])
                ->values()
                ->all(),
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
     * Register a swimmer, their team, and the events they chose.
     */
    public function store(
        StorePublicRegistrationRequest $request,
        Competition $competition,
        FindOrCreateTeam $findOrCreateTeam,
    ): RedirectResponse {
        abort_unless($competition->isAcceptingRegistrations(), 404);

        $validated = $request->validated();

        DB::transaction(function () use ($competition, $findOrCreateTeam, $validated): void {
            $team = $findOrCreateTeam->handle(
                $competition,
                $validated['has_team'] ? $validated['team_name'] : self::UNATTACHED_TEAM,
            );

            $participant = $competition->participants()->create([
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'birthdate' => $validated['birthdate'],
                'gender' => $validated['gender'],
                'classification_id' => $validated['classification_id'],
                'team_id' => $team->id,
                'paid' => true,
            ]);

            $participant->events()->attach($validated['event_ids']);
        });

        return redirect()
            ->route('public-registration.create', $competition)
            ->with('status', 'registration-submitted');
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
