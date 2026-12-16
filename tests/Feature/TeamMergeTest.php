<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Event;
use App\Models\Heat;
use App\Models\HeatLane;
use App\Models\Participant;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TeamMergeTest extends TestCase
{
    use RefreshDatabase;

    private Competition $competition;

    private Team $swimTeam;

    private Team $swimmingTeam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->competition = Competition::factory()->create();
        $this->swimTeam = $this->makeTeam('Santa barbara swim team');
        $this->swimmingTeam = $this->makeTeam('Santa barbara swimming team');
    }

    public function test_guests_cannot_merge_teams(): void
    {
        $this->post(route('teams.merge', $this->competition), [
            'team_ids' => [$this->swimTeam->id, $this->swimmingTeam->id],
            'target_team_id' => $this->swimTeam->id,
        ])->assertRedirect(route('login'));

        $this->assertDatabaseCount('teams', 2);
    }

    public function test_teams_are_merged_into_one_of_the_selected_teams(): void
    {
        $kept = Participant::factory()->create([
            'competition_id' => $this->competition->id,
            'team_id' => $this->swimTeam->id,
        ]);
        $moved = Participant::factory()->create([
            'competition_id' => $this->competition->id,
            'team_id' => $this->swimmingTeam->id,
        ]);

        $this->merge([
            'team_ids' => [$this->swimTeam->id, $this->swimmingTeam->id],
            'target_team_id' => $this->swimTeam->id,
        ])
            ->assertRedirect(route('competitions.show', $this->competition))
            ->assertSessionHas('status', 'teams-merged');

        $this->assertDatabaseMissing('teams', ['id' => $this->swimmingTeam->id]);
        $this->assertSame('Santa barbara swim team', $this->swimTeam->fresh()->name);
        $this->assertSame($this->swimTeam->id, $kept->fresh()->team_id);
        $this->assertSame($this->swimTeam->id, $moved->fresh()->team_id);
    }

    public function test_teams_are_merged_into_a_new_team(): void
    {
        $third = $this->makeTeam('SB Swim');
        $participants = collect([$this->swimTeam, $this->swimmingTeam, $third])
            ->map(fn (Team $team): Participant => Participant::factory()->create([
                'competition_id' => $this->competition->id,
                'team_id' => $team->id,
            ]));

        $this->merge([
            'team_ids' => [$this->swimTeam->id, $this->swimmingTeam->id, $third->id],
            'name' => '  Santa Barbara   Aquatics ',
        ])->assertSessionHasNoErrors();

        $team = Team::query()->sole();

        $this->assertSame('Santa Barbara Aquatics', $team->name);
        $participants->each(fn (Participant $participant) => $this->assertSame($team->id, $participant->fresh()->team_id));
    }

    public function test_a_new_name_matching_a_selected_team_keeps_and_renames_that_team(): void
    {
        $this->merge([
            'team_ids' => [$this->swimTeam->id, $this->swimmingTeam->id],
            'name' => 'Santa Barbara Swim Team',
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->swimTeam->id, Team::query()->sole()->id);
        $this->assertSame('Santa Barbara Swim Team', $this->swimTeam->fresh()->name);
    }

    public function test_relay_entries_and_heat_lanes_move_to_the_merged_team(): void
    {
        $sharedRelay = Event::factory()->relay()->create(['competition_id' => $this->competition->id]);
        $otherRelay = Event::factory()->relay()->create(['competition_id' => $this->competition->id]);
        $sharedRelay->teams()->attach([$this->swimTeam->id, $this->swimmingTeam->id]);
        $otherRelay->teams()->attach($this->swimmingTeam->id);

        $lane = HeatLane::factory()->create([
            'heat_id' => Heat::factory()->create(['event_id' => $otherRelay->id])->id,
            'team_id' => $this->swimmingTeam->id,
        ]);

        $this->merge([
            'team_ids' => [$this->swimTeam->id, $this->swimmingTeam->id],
            'target_team_id' => $this->swimTeam->id,
        ])->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(
            [$sharedRelay->id, $otherRelay->id],
            $this->swimTeam->events()->pluck('events.id')->all(),
        );
        $this->assertDatabaseCount('event_team', 2);
        $this->assertSame($this->swimTeam->id, $lane->fresh()->team_id);
    }

    public function test_at_least_two_teams_must_be_selected(): void
    {
        $this->merge([
            'team_ids' => [$this->swimTeam->id],
            'target_team_id' => $this->swimTeam->id,
        ])->assertSessionHasErrors(['team_ids' => 'Select at least two teams to merge.']);

        $this->assertDatabaseCount('teams', 2);
    }

    public function test_a_target_team_or_a_new_name_is_required(): void
    {
        $this->merge([
            'team_ids' => [$this->swimTeam->id, $this->swimmingTeam->id],
        ])->assertSessionHasErrors(['target_team_id', 'name']);
    }

    public function test_a_target_team_and_a_new_name_cannot_both_be_given(): void
    {
        $this->merge([
            'team_ids' => [$this->swimTeam->id, $this->swimmingTeam->id],
            'target_team_id' => $this->swimTeam->id,
            'name' => 'Santa Barbara Aquatics',
        ])->assertSessionHasErrors('target_team_id');

        $this->assertDatabaseCount('teams', 2);
    }

    public function test_the_target_team_must_be_one_of_the_selected_teams(): void
    {
        $other = $this->makeTeam('Dolphins');

        $this->merge([
            'team_ids' => [$this->swimTeam->id, $this->swimmingTeam->id],
            'target_team_id' => $other->id,
        ])->assertSessionHasErrors('target_team_id');

        $this->assertDatabaseCount('teams', 3);
    }

    public function test_teams_from_another_competition_cannot_be_merged(): void
    {
        $foreign = Team::factory()->create(['competition_id' => Competition::factory()->create()->id]);

        $this->merge([
            'team_ids' => [$this->swimTeam->id, $foreign->id],
            'target_team_id' => $this->swimTeam->id,
        ])->assertSessionHasErrors('team_ids.1');

        $this->assertDatabaseHas('teams', ['id' => $foreign->id]);
    }

    public function test_a_new_name_cannot_match_a_team_outside_the_merge(): void
    {
        $this->makeTeam('Dolphins');

        $this->merge([
            'team_ids' => [$this->swimTeam->id, $this->swimmingTeam->id],
            'name' => 'DOLPHINS',
        ])->assertSessionHasErrors('name');

        $this->assertDatabaseCount('teams', 3);
    }

    public function test_teams_cannot_be_merged_in_a_closed_competition(): void
    {
        $this->competition->forceFill(['is_close' => true])->save();

        $this->actingAs(User::factory()->create())
            ->post(route('teams.merge', $this->competition), [
                'team_ids' => [$this->swimTeam->id, $this->swimmingTeam->id],
                'target_team_id' => $this->swimTeam->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('teams', 2);
    }

    private function makeTeam(string $name): Team
    {
        return Team::factory()->create([
            'competition_id' => $this->competition->id,
            'name' => $name,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function merge(array $payload): TestResponse
    {
        return $this
            ->actingAs(User::factory()->create())
            ->from(route('competitions.show', $this->competition))
            ->post(route('teams.merge', $this->competition), $payload);
    }
}
