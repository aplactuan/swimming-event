<?php

namespace Tests\Feature;

use App\Enums\EventGender;
use App\Mail\IndividualRegistrationReceived;
use App\Mail\TeamRegistrationReceived;
use App\Models\AgeBracket;
use App\Models\Classification;
use App\Models\Competition;
use App\Models\Event;
use App\Models\Participant;
use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PublicRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private Competition $competition;

    private Classification $classification;

    private AgeBracket $ageBracket;

    private Event $freestyle;

    private Event $kickboard;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 10:00:00');

        $this->competition = Competition::factory()->create([
            'competition_date' => '2026-12-20',
            'registration_deadline' => '2026-12-10',
        ]);
        $this->classification = Classification::factory()->create([
            'competition_id' => $this->competition->id,
            'name' => 'Novice',
        ]);
        $this->kickboard = Event::factory()->create([
            'competition_id' => $this->competition->id,
            'name' => '25m Kickboard',
            'gender' => EventGender::Mixed,
            'sort_order' => 1,
        ]);
        $this->freestyle = Event::factory()->create([
            'competition_id' => $this->competition->id,
            'name' => '25m Freestyle',
            'gender' => EventGender::Female,
            'sort_order' => 2,
        ]);
        $this->ageBracket = AgeBracket::factory()->for($this->classification)->create([
            'name' => '10',
            'start_birthday' => '2015-12-21',
            'end_birthday' => '2016-12-20',
        ]);

        foreach ([$this->kickboard, $this->freestyle] as $event) {
            $this->makeEligible($event, $this->classification, $this->ageBracket);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_guests_can_view_the_registration_form_with_individual_events_only(): void
    {
        $child = Classification::factory()->childOf($this->classification)->create(['name' => 'Girls']);
        Event::factory()->relay()->create([
            'competition_id' => $this->competition->id,
            'sort_order' => 3,
        ]);

        $this->get(route('public-registration.create', $this->competition))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/Register')
                ->where('competition.id', $this->competition->id)
                ->has('classifications', 2)
                ->where('classifications.0.label', 'Novice')
                ->where('classifications.1.id', $child->id)
                ->where('classifications.1.label', 'Novice / Girls')
                ->has('events', 2)
                ->where('events.0.name', '25m Kickboard')
                ->where('events.1.name', '25m Freestyle')
                ->where('events.0.eligibilities', [[
                    'classification_id' => $this->classification->id,
                    'start_birthday' => '2015-12-21',
                    'end_birthday' => '2016-12-20',
                ]])
                ->has('genders', 2));
    }

    public function test_the_form_is_not_available_for_a_closed_competition(): void
    {
        $this->competition->forceFill(['is_close' => true])->save();

        $this->get(route('public-registration.create', $this->competition))->assertNotFound();
        $this->post(route('public-registration.store', $this->competition), $this->individualPayload())->assertNotFound();

        $this->assertDatabaseCount('participants', 0);
    }

    public function test_the_form_is_not_available_after_the_registration_deadline(): void
    {
        Carbon::setTestNow('2026-12-11 08:00:00');

        $this->get(route('public-registration.create', $this->competition))->assertNotFound();
        $this->post(route('public-registration.store', $this->competition), $this->individualPayload())->assertNotFound();
    }

    public function test_the_form_is_still_available_on_the_deadline_day(): void
    {
        Carbon::setTestNow('2026-12-10 22:00:00');

        $this->get(route('public-registration.create', $this->competition))->assertOk();
    }

    public function test_an_individual_is_registered_as_a_paid_unattached_swimmer_in_the_chosen_events(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->individualPayload([
            'event_ids' => [$this->freestyle->id],
        ]))
            ->assertRedirect(route('public-registration.create', $this->competition))
            ->assertSessionHas('status', 'registration-submitted');

        $participant = Participant::query()->sole();

        $this->assertSame('Ana', $participant->first_name);
        $this->assertSame('Cruz', $participant->last_name);
        $this->assertTrue($participant->paid);
        $this->assertSame(10, $participant->age);
        $this->assertSame($this->classification->id, $participant->classification_id);
        $this->assertSame('Unattached', $participant->team->name);
        $this->assertSame([$this->freestyle->id], $participant->events()->pluck('events.id')->all());
    }

    public function test_individuals_ignore_any_team_name_and_share_the_unattached_team(): void
    {
        $this->post(route('public-registration.store', $this->competition), [
            ...$this->individualPayload(),
            'team_name' => 'Sharks Swim Club',
        ])->assertSessionHasNoErrors();

        $this->post(route('public-registration.store', $this->competition), $this->individualPayload([
            'first_name' => 'Ben',
        ]))->assertSessionHasNoErrors();

        $team = Team::query()->sole();

        $this->assertSame('Unattached', $team->name);
        $this->assertSame(2, $team->participants()->count());
    }

    public function test_an_individual_registration_is_limited_to_one_swimmer(): void
    {
        $this->post(route('public-registration.store', $this->competition), [
            'registration_type' => 'individual',
            'swimmers' => [$this->swimmer(), $this->swimmer(['first_name' => 'Ben'])],
        ])->assertSessionHasErrors([
            'swimmers' => 'An individual registration is for one swimmer only.',
        ]);

        $this->assertDatabaseCount('participants', 0);
    }

    public function test_a_team_registers_several_swimmers_in_one_submission(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->teamPayload([
            $this->swimmer(['event_ids' => [$this->freestyle->id]]),
            $this->swimmer([
                'first_name' => 'Ben',
                'last_name' => 'Reyes',
                'gender' => 'male',
                'event_ids' => [$this->kickboard->id],
            ]),
        ]))
            ->assertRedirect(route('public-registration.create', $this->competition))
            ->assertSessionHas('status', 'registration-submitted');

        $team = Team::query()->sole();
        $this->assertSame('Sharks Swim Club', $team->name);

        $ana = Participant::query()->where('first_name', 'Ana')->sole();
        $ben = Participant::query()->where('first_name', 'Ben')->sole();

        $this->assertSame($team->id, $ana->team_id);
        $this->assertSame($team->id, $ben->team_id);
        $this->assertTrue($ben->paid);
        $this->assertSame([$this->freestyle->id], $ana->events()->pluck('events.id')->all());
        $this->assertSame([$this->kickboard->id], $ben->events()->pluck('events.id')->all());
    }

    public function test_a_team_registration_saves_nothing_when_any_swimmer_is_invalid(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->teamPayload([
            $this->swimmer(),
            $this->swimmer(['first_name' => 'Ben', 'gender' => 'male']),
        ]))->assertSessionHasErrors('swimmers.1.event_ids.1')
            ->assertSessionDoesntHaveErrors(['swimmers.0.event_ids.0', 'swimmers.0.event_ids.1']);

        $this->assertDatabaseCount('participants', 0);
        $this->assertDatabaseCount('teams', 0);
    }

    public function test_teammates_can_choose_the_same_event_and_repeated_ticks_are_ignored(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->teamPayload([
            $this->swimmer(['event_ids' => [$this->kickboard->id, $this->kickboard->id]]),
            $this->swimmer(['first_name' => 'Ben', 'event_ids' => [$this->kickboard->id]]),
        ]))->assertSessionHasNoErrors();

        $this->assertSame(2, $this->kickboard->participants()->count());
    }

    public function test_a_team_cannot_list_the_same_swimmer_twice(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->teamPayload([
            $this->swimmer(),
            $this->swimmer(['first_name' => ' ana ', 'last_name' => 'CRUZ']),
        ]))->assertSessionHasErrors([
            'swimmers.1.first_name' => 'This swimmer is listed more than once.',
        ])->assertSessionDoesntHaveErrors('swimmers.0.first_name');

        $this->assertDatabaseCount('participants', 0);
    }

    public function test_a_new_team_is_created_and_an_existing_team_is_reused(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->teamPayload(
            [$this->swimmer()],
            'Sharks Swim Club',
        ))->assertSessionHasNoErrors();

        $this->post(route('public-registration.store', $this->competition), $this->teamPayload(
            [$this->swimmer(['first_name' => 'Ben'])],
            '  sharks   SWIM club ',
        ))->assertSessionHasNoErrors();

        $team = Team::query()->sole();

        $this->assertSame('Sharks Swim Club', $team->name);
        $this->assertSame(2, $team->participants()->count());
    }

    public function test_an_existing_admin_created_team_is_reused(): void
    {
        $team = Team::factory()->create([
            'competition_id' => $this->competition->id,
            'name' => 'Dolphins',
        ]);

        $this->post(route('public-registration.store', $this->competition), $this->teamPayload(
            [$this->swimmer()],
            'DOLPHINS',
        ))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('teams', 1);
        $this->assertSame($team->id, Participant::query()->sole()->team_id);
    }

    public function test_an_existing_team_is_reused_regardless_of_letter_case(): void
    {
        $team = Team::factory()->create([
            'competition_id' => $this->competition->id,
            'name' => 'Santa barbara swim team',
        ]);

        $this->post(route('public-registration.store', $this->competition), $this->teamPayload(
            [$this->swimmer()],
            'Santa Barbara Swim Team',
        ))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('teams', 1);
        $this->assertSame('Santa barbara swim team', $team->fresh()->name);
        $this->assertSame($team->id, Participant::query()->sole()->team_id);
    }

    public function test_an_existing_team_with_irregular_spacing_is_reused(): void
    {
        $team = Team::factory()->create([
            'competition_id' => $this->competition->id,
            'name' => 'Santa  barbara swim   team',
        ]);

        $this->post(route('public-registration.store', $this->competition), $this->teamPayload(
            [$this->swimmer()],
            'Santa Barbara Swim Team',
        ))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('teams', 1);
        $this->assertSame($team->id, Participant::query()->sole()->team_id);
    }

    public function test_required_fields_are_validated(): void
    {
        $this->post(route('public-registration.store', $this->competition), [])
            ->assertSessionHasErrors(['registration_type', 'swimmers']);

        $this->post(route('public-registration.store', $this->competition), [
            'registration_type' => 'team',
            'swimmers' => [[]],
        ])->assertSessionHasErrors([
            'team_name',
            'swimmers.0.first_name',
            'swimmers.0.last_name',
            'swimmers.0.birthdate',
            'swimmers.0.gender',
            'swimmers.0.classification_id',
            'swimmers.0.event_ids',
        ]);

        $this->assertDatabaseCount('participants', 0);
    }

    public function test_the_registration_type_must_be_individual_or_team(): void
    {
        $this->post(route('public-registration.store', $this->competition), [
            ...$this->individualPayload(),
            'registration_type' => 'club',
        ])->assertSessionHasErrors('registration_type');
    }

    public function test_a_team_name_is_required_for_a_team_registration(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->teamPayload(
            [$this->swimmer()],
            '   ',
        ))->assertSessionHasErrors(['team_name' => 'Enter your team name.']);
    }

    public function test_relay_events_and_events_from_other_competitions_are_rejected(): void
    {
        $relay = Event::factory()->relay()->create(['competition_id' => $this->competition->id]);
        $otherEvent = Event::factory()->create();

        $this->post(route('public-registration.store', $this->competition), $this->individualPayload([
            'event_ids' => [$relay->id, $otherEvent->id],
        ]))->assertSessionHasErrors(['swimmers.0.event_ids.0', 'swimmers.0.event_ids.1']);

        $this->assertDatabaseCount('participants', 0);
    }

    public function test_a_classification_from_another_competition_is_rejected(): void
    {
        $otherClassification = Classification::factory()->create();

        $this->post(route('public-registration.store', $this->competition), $this->individualPayload([
            'classification_id' => $otherClassification->id,
        ]))->assertSessionHasErrors('swimmers.0.classification_id');
    }

    public function test_a_swimmer_with_the_same_name_cannot_register_twice_even_with_a_different_birthdate(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->individualPayload())
            ->assertSessionHasNoErrors();

        $this->post(route('public-registration.store', $this->competition), $this->teamPayload([
            $this->swimmer(['first_name' => 'Ben']),
            $this->swimmer([
                'first_name' => ' ANA ',
                'last_name' => 'cruz',
                'birthdate' => '2016-01-01',
            ]),
        ]))->assertSessionHasErrors([
            'swimmers.1.first_name' => 'This swimmer is already registered for this competition.',
        ]);

        $this->assertDatabaseCount('participants', 1);
    }

    public function test_the_same_name_can_register_in_a_different_competition(): void
    {
        $other = Competition::factory()->create(['registration_deadline' => '2026-12-10']);
        $otherClassification = Classification::factory()->create(['competition_id' => $other->id]);
        $otherEvent = Event::factory()->create([
            'competition_id' => $other->id,
            'gender' => EventGender::Mixed,
        ]);
        $this->makeEligible(
            $otherEvent,
            $otherClassification,
            AgeBracket::factory()->for($otherClassification)->create([
                'start_birthday' => null,
                'end_birthday' => '2020-12-31',
            ]),
        );
        Participant::factory()->create([
            'competition_id' => $this->competition->id,
            'first_name' => 'Ana',
            'last_name' => 'Cruz',
        ]);

        $this->post(route('public-registration.store', $other), $this->individualPayload([
            'classification_id' => $otherClassification->id,
            'event_ids' => [$otherEvent->id],
        ]))->assertSessionHasNoErrors();

        $this->assertSame(1, $other->participants()->count());
    }

    public function test_events_for_another_gender_are_rejected(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->individualPayload([
            'gender' => 'male',
        ]))->assertSessionHasErrors([
            'swimmers.0.event_ids.1' => "25m Freestyle is not open to this swimmer's classification, age, or gender.",
        ])->assertSessionDoesntHaveErrors('swimmers.0.event_ids.0');

        $this->assertDatabaseCount('participants', 0);
    }

    public function test_events_outside_the_swimmers_age_bracket_are_rejected(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->individualPayload([
            'birthdate' => '2015-12-20',
        ]))->assertSessionHasErrors(['swimmers.0.event_ids.0', 'swimmers.0.event_ids.1']);

        $this->assertDatabaseCount('participants', 0);
    }

    public function test_events_for_another_classification_are_rejected(): void
    {
        $advanced = Classification::factory()->create([
            'competition_id' => $this->competition->id,
            'name' => 'Advanced',
        ]);
        $advancedEvent = Event::factory()->create([
            'competition_id' => $this->competition->id,
            'gender' => EventGender::Mixed,
        ]);
        $this->makeEligible(
            $advancedEvent,
            $advanced,
            AgeBracket::factory()->for($advanced)->create([
                'start_birthday' => '2015-12-21',
                'end_birthday' => '2016-12-20',
            ]),
        );

        $this->post(route('public-registration.store', $this->competition), $this->individualPayload([
            'event_ids' => [$this->kickboard->id, $advancedEvent->id],
        ]))->assertSessionHasErrors('swimmers.0.event_ids.1')
            ->assertSessionDoesntHaveErrors('swimmers.0.event_ids.0');

        $this->assertDatabaseCount('participants', 0);
    }

    public function test_events_without_eligibility_rules_are_rejected(): void
    {
        $openEvent = Event::factory()->create([
            'competition_id' => $this->competition->id,
            'gender' => EventGender::Mixed,
        ]);

        $this->post(route('public-registration.store', $this->competition), $this->individualPayload([
            'event_ids' => [$openEvent->id],
        ]))->assertSessionHasErrors('swimmers.0.event_ids.0');

        $this->assertDatabaseCount('participants', 0);
    }

    public function test_an_individual_registration_emails_the_configured_recipients(): void
    {
        Mail::fake();
        config(['mail.registration_notification_recipients' => ['organizer@example.com', 'secretary@example.com']]);

        $this->post(route('public-registration.store', $this->competition), $this->individualPayload())
            ->assertSessionHasNoErrors();

        $participant = Participant::query()->sole();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(
            IndividualRegistrationReceived::class,
            fn (IndividualRegistrationReceived $mail): bool => $mail->hasTo('organizer@example.com')
                && $mail->hasTo('secretary@example.com')
                && $mail->competition->is($this->competition)
                && $mail->participant->is($participant),
        );
    }

    public function test_the_individual_registration_email_lists_the_competition_swimmer_birthday_and_date_added(): void
    {
        $this->competition->update(['name' => 'Summer Splash 2026']);
        $this->post(route('public-registration.store', $this->competition), $this->individualPayload());

        $mail = new IndividualRegistrationReceived($this->competition, Participant::query()->sole());

        $mail->assertHasSubject('New swimmer registered: Ana Cruz – Summer Splash 2026');
        $mail->assertSeeInOrderInText([
            'Summer Splash 2026',
            'Ana Cruz',
            'May 14, 2016',
            'December 1, 2026 10:00 AM',
            'December 10, 2026',
        ]);
    }

    public function test_a_team_registration_sends_one_email_listing_every_swimmer(): void
    {
        Mail::fake();
        config(['mail.registration_notification_recipients' => ['organizer@example.com']]);

        $this->post(route('public-registration.store', $this->competition), $this->teamPayload([
            $this->swimmer(),
            $this->swimmer(['first_name' => 'Bea', 'last_name' => 'Santos', 'birthdate' => '2016-02-03']),
        ]))->assertSessionHasNoErrors();

        Mail::assertNotQueued(IndividualRegistrationReceived::class);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(
            TeamRegistrationReceived::class,
            fn (TeamRegistrationReceived $mail): bool => $mail->hasTo('organizer@example.com')
                && $mail->team->name === 'Sharks Swim Club'
                && $mail->participants->count() === 2,
        );
    }

    public function test_the_team_registration_email_lists_the_competition_team_and_each_swimmers_birthday(): void
    {
        $this->competition->update(['name' => 'Summer Splash 2026']);
        $this->post(route('public-registration.store', $this->competition), $this->teamPayload([
            $this->swimmer(),
            $this->swimmer(['first_name' => 'Bea', 'last_name' => 'Santos', 'birthdate' => '2016-02-03']),
        ]));

        $team = Team::query()->where('name', 'Sharks Swim Club')->sole();
        $participants = Participant::query()->orderBy('first_name')->get();

        $mail = new TeamRegistrationReceived($this->competition, $team, $participants);

        $mail->assertHasSubject('Team registration: Sharks Swim Club added 2 swimmers – Summer Splash 2026');
        $mail->assertSeeInOrderInText([
            'Sharks Swim Club',
            'Summer Splash 2026',
            'Cruz, Ana',
            'May 14, 2016',
            'Santos, Bea',
            'February 3, 2016',
        ]);
    }

    public function test_no_email_is_sent_when_no_recipients_are_configured(): void
    {
        Mail::fake();
        config(['mail.registration_notification_recipients' => []]);

        $this->post(route('public-registration.store', $this->competition), $this->individualPayload())
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('participants', 1);
        Mail::assertNothingOutgoing();
    }

    public function test_no_email_is_sent_when_the_registration_is_invalid(): void
    {
        Mail::fake();
        config(['mail.registration_notification_recipients' => ['organizer@example.com']]);

        $this->post(route('public-registration.store', $this->competition), $this->individualPayload(['first_name' => '']))
            ->assertSessionHasErrors('swimmers.0.first_name');

        Mail::assertNothingOutgoing();
    }

    public function test_the_home_page_lists_competitions_accepting_registrations(): void
    {
        Competition::factory()->closed()->create(['registration_deadline' => '2026-12-10']);
        Competition::factory()->create([
            'competition_date' => '2026-12-05',
            'registration_deadline' => '2026-11-30',
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/Home')
                ->has('registrations', 1)
                ->where('registrations.0.id', $this->competition->id)
                ->where('registrations.0.registration_deadline', '2026-12-10'));
    }

    private function makeEligible(Event $event, Classification $classification, AgeBracket $ageBracket): void
    {
        $event->eligibilities()->create([
            'classification_id' => $classification->id,
            'age_bracket_id' => $ageBracket->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function swimmer(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Ana',
            'last_name' => 'Cruz',
            'birthdate' => '2016-05-14',
            'gender' => 'female',
            'classification_id' => $this->classification->id,
            'event_ids' => [$this->kickboard->id, $this->freestyle->id],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $swimmerOverrides
     * @return array<string, mixed>
     */
    private function individualPayload(array $swimmerOverrides = []): array
    {
        return [
            'registration_type' => 'individual',
            'swimmers' => [$this->swimmer($swimmerOverrides)],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $swimmers
     * @return array<string, mixed>
     */
    private function teamPayload(array $swimmers, string $teamName = 'Sharks Swim Club'): array
    {
        return [
            'registration_type' => 'team',
            'team_name' => $teamName,
            'swimmers' => $swimmers,
        ];
    }
}
