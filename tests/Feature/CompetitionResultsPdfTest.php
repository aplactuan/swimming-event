<?php

namespace Tests\Feature;

use App\Enums\EventGender;
use App\Enums\ParticipantGender;
use App\Models\AgeBracket;
use App\Models\Classification;
use App\Models\Competition;
use App\Models\CompetitionPointRule;
use App\Models\Event;
use App\Models\Heat;
use App\Models\Participant;
use App\Models\Team;
use App\Models\User;
use App\Services\CompetitionResultsPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompetitionResultsPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_download_results_pdf(): void
    {
        $competition = Competition::factory()->create();

        $this->get(route('competition-results.pdf', $competition))
            ->assertRedirect(route('login'));
    }

    public function test_it_downloads_a_pdf_for_all_events(): void
    {
        [$competition] = $this->seedTimedMeet();

        $response = $this
            ->actingAs(User::factory()->create())
            ->get(route('competition-results.pdf', $competition));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_it_can_filter_the_pdf_by_classification(): void
    {
        [$competition, $novice, $developmental] = $this->seedTimedMeet();

        $novicePdf = $this
            ->actingAs(User::factory()->create())
            ->get(route('competition-results.pdf', [
                'competition' => $competition,
                'classification_id' => $novice->id,
            ]));

        $novicePdf->assertOk();
        $novicePdf->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('novice', strtolower($novicePdf->headers->get('content-disposition')));

        $developmentalPdf = $this
            ->actingAs(User::factory()->create())
            ->get(route('competition-results.pdf', [
                'competition' => $competition,
                'classification_id' => $developmental->id,
            ]));

        $developmentalPdf->assertOk();
        $this->assertStringContainsString('developmental', strtolower($developmentalPdf->headers->get('content-disposition')));
    }

    public function test_unknown_classification_is_not_found(): void
    {
        $competition = Competition::factory()->create();

        $this
            ->actingAs(User::factory()->create())
            ->get(route('competition-results.pdf', [
                'competition' => $competition,
                'classification_id' => fake()->uuid(),
            ]))
            ->assertNotFound();
    }

    public function test_sections_split_an_event_into_one_section_per_age_bracket(): void
    {
        [$competition, $novice, $fiveAndUnder, $sixYearsOld] = $this->seedBracketMeet();

        $event = $this->createGirlsEvent($competition, '25m Freestyle', 1, [
            [$novice, $fiveAndUnder],
            [$novice, $sixYearsOld],
        ]);
        $heat = Heat::factory()->create(['event_id' => $event->id]);

        $this->seatGirl($competition, $novice, $heat, $event, 'Five', '2021-03-01', 1, 2500);
        $this->seatGirl($competition, $novice, $heat, $event, 'SixFast', '2020-03-01', 2, 2600);
        $this->seatGirl($competition, $novice, $heat, $event, 'SixSlow', '2020-05-01', 3, 2700);

        $sections = app(CompetitionResultsPdf::class)->sections($competition);

        $this->assertSame([
            'Novice 25m Freestyle Girls, 5 & under',
            'Novice 25m Freestyle Girls, 6 years old',
        ], array_column($sections, 'heading'));

        $this->assertSame(['1'], array_column($sections[0]['rows'], 'place'));
        $this->assertSame(['9'], array_column($sections[0]['rows'], 'points'));
        $this->assertSame(['SixFast, Swimmer', 'SixSlow, Swimmer'], array_column($sections[1]['rows'], 'name'));
        $this->assertSame(['1', '2'], array_column($sections[1]['rows'], 'place'));
        $this->assertSame(['9', '7'], array_column($sections[1]['rows'], 'points'));
    }

    public function test_a_swimmer_entered_under_the_wrong_bracket_is_listed_with_her_own_age_bracket(): void
    {
        [$competition, $novice, $fiveAndUnder, $sixYearsOld] = $this->seedBracketMeet();

        $fiveEvent = $this->createGirlsEvent($competition, '25m Backstroke', 1, [[$novice, $fiveAndUnder]]);
        $sixEvent = $this->createGirlsEvent($competition, '25m Backstroke', 2, [[$novice, $sixYearsOld]]);
        $fiveHeat = Heat::factory()->create(['event_id' => $fiveEvent->id]);
        $sixHeat = Heat::factory()->create(['event_id' => $sixEvent->id]);

        $this->seatGirl($competition, $novice, $fiveHeat, $fiveEvent, 'Five', '2021-03-01', 1, 3000);
        $this->seatGirl($competition, $novice, $fiveHeat, $fiveEvent, 'Misplaced', '2020-03-01', 2, 2500);
        $this->seatGirl($competition, $novice, $sixHeat, $sixEvent, 'Six', '2020-04-01', 1, 2800);

        $sections = app(CompetitionResultsPdf::class)->sections($competition);

        $this->assertSame([
            'Novice 25m Backstroke Girls, 5 & under',
            'Novice 25m Backstroke Girls, 6 years old',
        ], array_column($sections, 'heading'));

        $this->assertSame(['Five, Swimmer'], array_column($sections[0]['rows'], 'name'));
        $this->assertSame(['1'], array_column($sections[0]['rows'], 'place'));
        $this->assertSame(['Misplaced, Swimmer', 'Six, Swimmer'], array_column($sections[1]['rows'], 'name'));
        $this->assertSame(['1', '2'], array_column($sections[1]['rows'], 'place'));
    }

    public function test_a_bracket_nobody_swam_still_gets_a_heading(): void
    {
        [$competition, $novice, $fiveAndUnder] = $this->seedBracketMeet();

        $this->createGirlsEvent($competition, '25m Butterfly', 1, [[$novice, $fiveAndUnder]]);

        $sections = app(CompetitionResultsPdf::class)->sections($competition);

        $this->assertSame([[
            'heading' => 'Novice 25m Butterfly Girls, 5 & under',
            'rows' => [],
        ]], $sections);
    }

    public function test_classification_filter_only_keeps_that_classifications_brackets(): void
    {
        [$competition, $novice, $developmental] = $this->seedTimedMeet();

        $sections = app(CompetitionResultsPdf::class)->sections($competition, $developmental);

        $this->assertSame(['Developmental 25m Freestyle Boys, 6 and under'], array_column($sections, 'heading'));
        $this->assertSame(['Developmental, Test'], array_column($sections[0]['rows'], 'name'));
    }

    /**
     * @return array{0: Competition, 1: Classification, 2: AgeBracket, 3: AgeBracket}
     */
    private function seedBracketMeet(): array
    {
        $competition = Competition::factory()->create(['competition_date' => '2026-11-14']);
        $competition->pointRules()->delete();
        CompetitionPointRule::factory()->create(['competition_id' => $competition->id, 'place' => 1, 'points' => 9]);
        CompetitionPointRule::factory()->create(['competition_id' => $competition->id, 'place' => 2, 'points' => 7]);

        $novice = Classification::factory()->create([
            'competition_id' => $competition->id,
            'name' => 'Novice',
            'sort_order' => 1,
        ]);
        $fiveAndUnder = AgeBracket::factory()->create([
            'classification_id' => $novice->id,
            'name' => '5 & under',
            'start_birthday' => '2020-11-15',
            'end_birthday' => '2026-11-14',
            'sort_order' => 1,
        ]);
        $sixYearsOld = AgeBracket::factory()->create([
            'classification_id' => $novice->id,
            'name' => '6 years old',
            'start_birthday' => '2019-11-15',
            'end_birthday' => '2020-11-14',
            'sort_order' => 2,
        ]);

        return [$competition, $novice, $fiveAndUnder, $sixYearsOld];
    }

    /**
     * @param  list<array{0: Classification, 1: AgeBracket}>  $brackets
     */
    private function createGirlsEvent(Competition $competition, string $name, int $sortOrder, array $brackets): Event
    {
        $event = Event::factory()->create([
            'competition_id' => $competition->id,
            'name' => $name,
            'gender' => EventGender::Female,
            'sort_order' => $sortOrder,
        ]);
        $event->syncEligibilities(array_map(
            fn (array $bracket): array => [
                'classification_id' => $bracket[0]->id,
                'age_bracket_id' => $bracket[1]->id,
            ],
            $brackets,
        ));

        return $event;
    }

    private function seatGirl(
        Competition $competition,
        Classification $classification,
        Heat $heat,
        Event $entryEvent,
        string $lastName,
        string $birthdate,
        int $laneNumber,
        int $finishTimeHundredths,
    ): void {
        $participant = Participant::factory()->create([
            'competition_id' => $competition->id,
            'classification_id' => $classification->id,
            'gender' => ParticipantGender::Female,
            'birthdate' => $birthdate,
            'first_name' => 'Swimmer',
            'last_name' => $lastName,
        ]);

        $heat->lanes()->create([
            'lane_number' => $laneNumber,
            'participant_id' => $participant->id,
            'entry_event_id' => $entryEvent->id,
            'finish_time_hundredths' => $finishTimeHundredths,
            'status' => 'swam',
        ]);
    }

    /**
     * @return array{0: Competition, 1: Classification, 2: Classification}
     */
    private function seedTimedMeet(): array
    {
        $competition = Competition::factory()->create([
            'name' => 'Sample Invitational',
            'competition_date' => '2026-11-14',
        ]);
        $team = Team::factory()->create(['competition_id' => $competition->id]);

        $novice = Classification::factory()->create([
            'competition_id' => $competition->id,
            'name' => 'Novice',
            'sort_order' => 1,
        ]);
        $developmental = Classification::factory()->create([
            'competition_id' => $competition->id,
            'name' => 'Developmental',
            'sort_order' => 2,
        ]);

        $noviceBracket = AgeBracket::factory()->create([
            'classification_id' => $novice->id,
            'name' => '6 and under',
            'start_birthday' => '2019-11-15',
            'end_birthday' => '2026-11-14',
            'sort_order' => 1,
        ]);
        $developmentalBracket = AgeBracket::factory()->create([
            'classification_id' => $developmental->id,
            'name' => '6 and under',
            'start_birthday' => '2019-11-15',
            'end_birthday' => '2026-11-14',
            'sort_order' => 1,
        ]);

        $this->createTimedEvent(
            competition: $competition,
            classification: $novice,
            ageBracket: $noviceBracket,
            team: $team,
            sortOrder: 1,
            name: '25m Freestyle',
        );
        $this->createTimedEvent(
            competition: $competition,
            classification: $developmental,
            ageBracket: $developmentalBracket,
            team: $team,
            sortOrder: 2,
            name: '25m Freestyle',
        );

        return [$competition, $novice, $developmental];
    }

    private function createTimedEvent(
        Competition $competition,
        Classification $classification,
        AgeBracket $ageBracket,
        Team $team,
        int $sortOrder,
        string $name,
    ): void {
        $event = Event::factory()->create([
            'competition_id' => $competition->id,
            'name' => $name,
            'gender' => EventGender::Male,
            'sort_order' => $sortOrder,
        ]);
        $event->syncEligibilities([
            [
                'classification_id' => $classification->id,
                'age_bracket_id' => $ageBracket->id,
            ],
        ]);

        $participant = Participant::factory()->create([
            'competition_id' => $competition->id,
            'classification_id' => $classification->id,
            'team_id' => $team->id,
            'gender' => ParticipantGender::Male,
            'birthdate' => '2021-06-01',
            'first_name' => 'Test',
            'last_name' => $classification->name,
        ]);

        $heat = Heat::factory()->create(['event_id' => $event->id]);
        $heat->lanes()->create([
            'lane_number' => 1,
            'participant_id' => $participant->id,
            'finish_time_hundredths' => 2800,
            'status' => 'swam',
        ]);
    }
}
