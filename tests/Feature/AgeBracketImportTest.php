<?php

namespace Tests\Feature;

use App\Models\AgeBracket;
use App\Models\Classification;
use App\Models\Competition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AgeBracketImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_import_age_brackets(): void
    {
        $classification = Classification::factory()->create();

        $this->post(route('age-brackets.import', $classification->competition), [
            'file' => $this->csvFile($this->validCsv()),
            'classification_ids' => [$classification->id],
        ])->assertRedirect(route('login'));

        $this->assertDatabaseCount('age_brackets', 0);
    }

    public function test_authenticated_users_can_import_age_brackets_into_multiple_classifications(): void
    {
        $competition = Competition::factory()->create();
        $boys = Classification::factory()->for($competition)->create(['name' => 'Boys']);
        $girls = Classification::factory()->for($competition)->create(['name' => 'Girls']);

        $this
            ->actingAs(User::factory()->create())
            ->post(route('age-brackets.import', $competition), [
                'file' => $this->csvFile($this->validCsv()),
                'classification_ids' => [$boys->id, $girls->id],
            ])
            ->assertRedirect(route('competitions.show', $competition))
            ->assertSessionHas('status', 'age-brackets-imported')
            ->assertSessionHas('age_bracket_import_summary', [
                'imported' => 6,
                'skipped_duplicates' => 0,
                'skipped_invalid' => 0,
            ]);

        foreach ([$boys, $girls] as $classification) {
            $brackets = $classification->ageBrackets()->orderBy('sort_order')->get();

            $this->assertSame(['5 & under', '6', '18 & over'], $brackets->pluck('name')->all());
            $this->assertSame([1, 2, 3], $brackets->pluck('sort_order')->all());

            $this->assertSame('2020-12-18', $brackets[0]->start_birthday->toDateString());
            $this->assertNull($brackets[0]->end_birthday);

            $this->assertSame('2019-12-18', $brackets[1]->start_birthday->toDateString());
            $this->assertSame('2020-12-17', $brackets[1]->end_birthday->toDateString());

            $this->assertNull($brackets[2]->start_birthday);
            $this->assertSame('2008-12-17', $brackets[2]->end_birthday->toDateString());
        }
    }

    public function test_import_accepts_slash_formatted_dates_and_header_aliases(): void
    {
        $classification = Classification::factory()->create();

        $csv = implode("\n", [
            "\u{FEFF}Age Bracket,Start Date,End Date",
            '7,12/18/2018,12/17/2019',
            '',
        ]);

        $this
            ->actingAs(User::factory()->create())
            ->post(route('age-brackets.import', $classification->competition), [
                'file' => $this->csvFile($csv),
                'classification_ids' => [$classification->id],
            ])
            ->assertSessionHas('age_bracket_import_summary.imported', 1);

        $bracket = $classification->ageBrackets()->firstOrFail();

        $this->assertSame('7', $bracket->name);
        $this->assertSame('2018-12-18', $bracket->start_birthday->toDateString());
        $this->assertSame('2019-12-17', $bracket->end_birthday->toDateString());
    }

    public function test_import_appends_after_existing_brackets_and_skips_existing_names(): void
    {
        $classification = Classification::factory()->create();
        AgeBracket::factory()->for($classification)->create([
            'name' => '6',
            'sort_order' => 1,
        ]);

        $this
            ->actingAs(User::factory()->create())
            ->post(route('age-brackets.import', $classification->competition), [
                'file' => $this->csvFile($this->validCsv()),
                'classification_ids' => [$classification->id],
            ])
            ->assertSessionHas('age_bracket_import_summary', [
                'imported' => 2,
                'skipped_duplicates' => 1,
                'skipped_invalid' => 0,
            ]);

        $this->assertSame(
            ['6', '5 & under', '18 & over'],
            $classification->ageBrackets()->orderBy('sort_order')->pluck('name')->all(),
        );
    }

    public function test_import_skips_duplicate_names_within_the_same_file(): void
    {
        $classification = Classification::factory()->create();

        $csv = implode("\n", [
            'Name,Start Birthday,End Birthday',
            '6,2019-12-18,2020-12-17',
            '6,2019-12-18,2020-12-17',
        ]);

        $this
            ->actingAs(User::factory()->create())
            ->post(route('age-brackets.import', $classification->competition), [
                'file' => $this->csvFile($csv),
                'classification_ids' => [$classification->id],
            ])
            ->assertSessionHas('age_bracket_import_summary.imported', 1)
            ->assertSessionHas('age_bracket_import_summary.skipped_duplicates', 1);
    }

    public function test_import_skips_invalid_rows_and_still_imports_valid_ones(): void
    {
        $classification = Classification::factory()->create();

        $csv = implode("\n", [
            'Name,Start Birthday,End Birthday',
            ',2019-12-18,2020-12-17',
            'No dates,,',
            'Bad date,not-a-date,2020-12-17',
            'Reversed,2020-12-17,2019-12-18',
            '6,2019-12-18,2020-12-17',
            ',,',
        ]);

        $this
            ->actingAs(User::factory()->create())
            ->post(route('age-brackets.import', $classification->competition), [
                'file' => $this->csvFile($csv),
                'classification_ids' => [$classification->id],
            ])
            ->assertSessionHas('age_bracket_import_summary', [
                'imported' => 1,
                'skipped_duplicates' => 0,
                'skipped_invalid' => 4,
            ]);

        $this->assertSame(['6'], $classification->ageBrackets()->pluck('name')->all());
    }

    public function test_import_rejects_a_csv_missing_required_headers(): void
    {
        $classification = Classification::factory()->create();

        $this
            ->actingAs(User::factory()->create())
            ->post(route('age-brackets.import', $classification->competition), [
                'file' => $this->csvFile("Name,Start Birthday\n6,2019-12-18\n"),
                'classification_ids' => [$classification->id],
            ])
            ->assertSessionHasErrors('file');

        $this->assertDatabaseCount('age_brackets', 0);
    }

    public function test_import_requires_a_file_and_classifications(): void
    {
        $classification = Classification::factory()->create();

        $this
            ->actingAs(User::factory()->create())
            ->post(route('age-brackets.import', $classification->competition), [])
            ->assertSessionHasErrors(['file', 'classification_ids']);
    }

    public function test_import_rejects_classifications_from_another_competition(): void
    {
        $competition = Competition::factory()->create();
        $foreignClassification = Classification::factory()->create();

        $this
            ->actingAs(User::factory()->create())
            ->post(route('age-brackets.import', $competition), [
                'file' => $this->csvFile($this->validCsv()),
                'classification_ids' => [$foreignClassification->id],
            ])
            ->assertSessionHasErrors('classification_ids.0');

        $this->assertDatabaseCount('age_brackets', 0);
    }

    public function test_import_is_blocked_for_closed_competitions(): void
    {
        $competition = Competition::factory()->closed()->create();
        $classification = Classification::factory()->for($competition)->create();

        $this
            ->actingAs(User::factory()->create())
            ->post(route('age-brackets.import', $competition), [
                'file' => $this->csvFile($this->validCsv()),
                'classification_ids' => [$classification->id],
            ]);

        $this->assertDatabaseCount('age_brackets', 0);
    }

    private function validCsv(): string
    {
        return implode("\n", [
            'Name,Start Birthday,End Birthday',
            '5 & under,2020-12-18,',
            '6,2019-12-18,2020-12-17',
            '18 & over,,2008-12-17',
            '',
        ]);
    }

    private function csvFile(string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('age-brackets.csv', $contents);
    }
}
