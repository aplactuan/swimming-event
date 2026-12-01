<?php

namespace Tests\Feature;

use App\Enums\EventGender;
use App\Models\Classification;
use App\Models\Competition;
use App\Models\Event;
use App\Models\Participant;
use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PublicRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private Competition $competition;

    private Classification $classification;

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
                ->has('genders', 2));
    }

    public function test_the_form_is_not_available_for_a_closed_competition(): void
    {
        $this->competition->forceFill(['is_close' => true])->save();

        $this->get(route('public-registration.create', $this->competition))->assertNotFound();
        $this->post(route('public-registration.store', $this->competition), $this->payload())->assertNotFound();

        $this->assertDatabaseCount('participants', 0);
    }

    public function test_the_form_is_not_available_after_the_registration_deadline(): void
    {
        Carbon::setTestNow('2026-12-11 08:00:00');

        $this->get(route('public-registration.create', $this->competition))->assertNotFound();
        $this->post(route('public-registration.store', $this->competition), $this->payload())->assertNotFound();
    }

    public function test_the_form_is_still_available_on_the_deadline_day(): void
    {
        Carbon::setTestNow('2026-12-10 22:00:00');

        $this->get(route('public-registration.create', $this->competition))->assertOk();
    }

    public function test_a_guest_registers_a_paid_swimmer_entered_only_in_the_chosen_events(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->payload([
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
        $this->assertSame([$this->freestyle->id], $participant->events()->pluck('events.id')->all());
    }

    public function test_a_new_team_is_created_and_an_existing_team_is_reused(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->payload([
            'team_name' => 'Sharks Swim Club',
        ]))->assertSessionHasNoErrors();

        $this->post(route('public-registration.store', $this->competition), $this->payload([
            'first_name' => 'Ben',
            'team_name' => '  sharks   SWIM club ',
        ]))->assertSessionHasNoErrors();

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

        $this->post(route('public-registration.store', $this->competition), $this->payload([
            'team_name' => 'DOLPHINS',
        ]))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('teams', 1);
        $this->assertSame($team->id, Participant::query()->sole()->team_id);
    }

    public function test_swimmers_without_a_team_are_entered_as_unattached(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->payload([
            'has_team' => false,
            'team_name' => '',
        ]))->assertSessionHasNoErrors();

        $this->post(route('public-registration.store', $this->competition), $this->payload([
            'first_name' => 'Ben',
            'has_team' => false,
        ]))->assertSessionHasNoErrors();

        $team = Team::query()->sole();

        $this->assertSame('Unattached', $team->name);
        $this->assertSame(2, $team->participants()->count());
    }

    public function test_required_fields_are_validated(): void
    {
        $this->post(route('public-registration.store', $this->competition), [])
            ->assertSessionHasErrors([
                'first_name',
                'last_name',
                'birthdate',
                'gender',
                'classification_id',
                'has_team',
                'event_ids',
            ]);

        $this->assertDatabaseCount('participants', 0);
    }

    public function test_a_team_name_is_required_when_the_swimmer_has_a_team(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->payload([
            'has_team' => true,
            'team_name' => '   ',
        ]))->assertSessionHasErrors('team_name');
    }

    public function test_relay_events_and_events_from_other_competitions_are_rejected(): void
    {
        $relay = Event::factory()->relay()->create(['competition_id' => $this->competition->id]);
        $otherEvent = Event::factory()->create();

        $this->post(route('public-registration.store', $this->competition), $this->payload([
            'event_ids' => [$relay->id, $otherEvent->id],
        ]))->assertSessionHasErrors(['event_ids.0', 'event_ids.1']);

        $this->assertDatabaseCount('participants', 0);
    }

    public function test_a_classification_from_another_competition_is_rejected(): void
    {
        $otherClassification = Classification::factory()->create();

        $this->post(route('public-registration.store', $this->competition), $this->payload([
            'classification_id' => $otherClassification->id,
        ]))->assertSessionHasErrors('classification_id');
    }

    public function test_a_swimmer_with_the_same_name_cannot_register_twice_even_with_a_different_birthdate(): void
    {
        $this->post(route('public-registration.store', $this->competition), $this->payload())
            ->assertSessionHasNoErrors();

        $this->post(route('public-registration.store', $this->competition), $this->payload([
            'first_name' => ' ANA ',
            'last_name' => 'cruz',
            'birthdate' => '2012-01-01',
        ]))->assertSessionHasErrors([
            'first_name' => 'This swimmer is already registered for this competition.',
        ]);

        $this->assertDatabaseCount('participants', 1);
    }

    public function test_the_same_name_can_register_in_a_different_competition(): void
    {
        $other = Competition::factory()->create(['registration_deadline' => '2026-12-10']);
        $otherClassification = Classification::factory()->create(['competition_id' => $other->id]);
        $otherEvent = Event::factory()->create(['competition_id' => $other->id]);
        Participant::factory()->create([
            'competition_id' => $this->competition->id,
            'first_name' => 'Ana',
            'last_name' => 'Cruz',
        ]);

        $this->post(route('public-registration.store', $other), $this->payload([
            'classification_id' => $otherClassification->id,
            'event_ids' => [$otherEvent->id],
        ]))->assertSessionHasNoErrors();

        $this->assertSame(1, $other->participants()->count());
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

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Ana',
            'last_name' => 'Cruz',
            'birthdate' => '2016-05-14',
            'gender' => 'female',
            'classification_id' => $this->classification->id,
            'has_team' => true,
            'team_name' => 'Sharks Swim Club',
            'event_ids' => [$this->kickboard->id, $this->freestyle->id],
        ], $overrides);
    }
}
