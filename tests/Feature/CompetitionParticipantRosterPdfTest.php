<?php

namespace Tests\Feature;

use App\Enums\ParticipantGender;
use App\Models\Competition;
use App\Models\Participant;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompetitionParticipantRosterPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_download_the_participant_roster(): void
    {
        $competition = Competition::factory()->create();

        $this->get(route('competition-participant-roster.pdf', $competition))
            ->assertRedirect(route('login'));
    }

    public function test_it_lists_every_participant_alphabetically_by_last_then_first_name(): void
    {
        $competition = Competition::factory()->create(['name' => 'Sample Meet']);
        $team = Team::factory()->create(['competition_id' => $competition->id, 'name' => 'Aqua Club']);

        foreach ([
            ['yap', 'Zeke', ParticipantGender::Male, 10],
            ['Aban', 'Elias', ParticipantGender::Male, 6],
            ['Abante', 'Nolan', ParticipantGender::Male, 5],
            ['Abante', 'Nathan', ParticipantGender::Male, 11],
            ['Yabyabin', 'Marko', ParticipantGender::Female, 13],
        ] as [$lastName, $firstName, $gender, $age]) {
            Participant::factory()->create([
                'competition_id' => $competition->id,
                'team_id' => $team->id,
                'last_name' => $lastName,
                'first_name' => $firstName,
                'gender' => $gender,
                'age' => $age,
            ]);
        }

        Participant::factory()->create(['last_name' => 'Outsider', 'first_name' => 'Other']);

        $response = $this
            ->actingAs(User::factory()->create())
            ->get(route('competition-participant-roster.pdf', $competition));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString(
            'sample-meet-participant-roster.pdf',
            (string) $response->headers->get('content-disposition'),
        );

        $text = $this->pdfText($response->getContent());
        $expectedOrder = ['Aban, Elias', 'Abante, Nathan', 'Abante, Nolan', 'Yabyabin, Marko', 'yap, Zeke'];
        $positions = array_map(fn (string $name): int|false => strpos($text, $name), $expectedOrder);

        $this->assertNotContains(false, $positions);
        $this->assertSame($positions, collect($positions)->sort()->values()->all());
        $this->assertStringNotContainsString('Outsider', $text);
        $this->assertStringContainsString('Aqua Club', $text);
        $this->assertStringContainsString('Alphabetical Roster', $text);
    }

    public function test_a_competition_without_participants_says_so(): void
    {
        $competition = Competition::factory()->create();

        $response = $this
            ->actingAs(User::factory()->create())
            ->get(route('competition-participant-roster.pdf', $competition));

        $response->assertOk();
        $this->assertStringContainsString('No participants registered.', $this->pdfText($response->getContent()));
    }

    /**
     * Decompressed text of every content stream in the PDF.
     */
    private function pdfText(string $pdf): string
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $matches);

        return collect($matches[1])
            ->map(fn (string $stream): string => @gzuncompress($stream) ?: $stream)
            ->implode("\n");
    }
}
