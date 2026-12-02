<?php

namespace App\Services;

use App\Models\AgeBracket;
use App\Models\Classification;
use App\Models\Competition;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ImportAgeBrackets
{
    private const MISSING_COLUMNS_MESSAGE = 'The CSV file is missing the required columns: Name, Start Birthday, and End Birthday.';

    /**
     * @var array<string, string>
     */
    private const HEADER_ALIASES = [
        'name' => 'name',
        'age bracket' => 'name',
        'bracket' => 'name',
        'start birthday' => 'start_birthday',
        'start birthdate' => 'start_birthday',
        'start date' => 'start_birthday',
        'start' => 'start_birthday',
        'end birthday' => 'end_birthday',
        'end birthdate' => 'end_birthday',
        'end date' => 'end_birthday',
        'end' => 'end_birthday',
    ];

    /**
     * @var list<string>
     */
    private const REQUIRED_COLUMNS = [
        'name',
        'start_birthday',
        'end_birthday',
    ];

    /**
     * Import age brackets from a CSV into each of the given classifications.
     *
     * @param  list<string>  $classificationIds
     * @return array{imported: int, skipped_duplicates: int, skipped_invalid: int}
     */
    public function import(Competition $competition, UploadedFile $file, array $classificationIds): array
    {
        $rows = $this->readRows($file);

        $classifications = $competition->classifications()
            ->whereKey($classificationIds)
            ->with('ageBrackets:id,classification_id,name')
            ->get();

        return DB::transaction(fn (): array => $this->importRows($classifications, $rows));
    }

    /**
     * @return array{valid: list<array{name: string, start_birthday: ?string, end_birthday: ?string}>, invalid: int}
     */
    private function readRows(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        $handle = $path === false ? false : fopen($path, 'r');

        if ($handle === false) {
            throw ValidationException::withMessages([
                'file' => 'The CSV file could not be read.',
            ]);
        }

        try {
            $header = fgetcsv($handle);

            if ($header === false) {
                throw ValidationException::withMessages([
                    'file' => self::MISSING_COLUMNS_MESSAGE,
                ]);
            }

            $columnIndexes = $this->columnIndexes($header);
            $valid = [];
            $invalid = 0;

            while (($row = fgetcsv($handle)) !== false) {
                if ($this->isEmptyRow($row, $columnIndexes)) {
                    continue;
                }

                $parsed = $this->parseRow($row, $columnIndexes);

                if ($parsed === null) {
                    $invalid++;

                    continue;
                }

                $valid[] = $parsed;
            }

            return ['valid' => $valid, 'invalid' => $invalid];
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  Collection<int, Classification>  $classifications
     * @param  array{valid: list<array{name: string, start_birthday: ?string, end_birthday: ?string}>, invalid: int}  $rows
     * @return array{imported: int, skipped_duplicates: int, skipped_invalid: int}
     */
    private function importRows(Collection $classifications, array $rows): array
    {
        $imported = 0;
        $skippedDuplicates = 0;

        foreach ($classifications as $classification) {
            $existingNames = $classification->ageBrackets
                ->mapWithKeys(fn (AgeBracket $ageBracket): array => [
                    $this->nameKey($ageBracket->name) => true,
                ])
                ->all();

            $sortOrder = AgeBracket::nextSortOrder($classification->id);

            foreach ($rows['valid'] as $row) {
                $nameKey = $this->nameKey($row['name']);

                if (isset($existingNames[$nameKey])) {
                    $skippedDuplicates++;

                    continue;
                }

                $classification->ageBrackets()->create([
                    ...$row,
                    'sort_order' => $sortOrder++,
                ]);

                $existingNames[$nameKey] = true;
                $imported++;
            }
        }

        return [
            'imported' => $imported,
            'skipped_duplicates' => $skippedDuplicates,
            'skipped_invalid' => $rows['invalid'],
        ];
    }

    /**
     * @param  list<string|null>  $header
     * @return array<string, int>
     */
    private function columnIndexes(array $header): array
    {
        $indexes = [];

        foreach ($header as $index => $column) {
            $alias = self::HEADER_ALIASES[$this->normalizeHeader((string) $column)] ?? null;

            if ($alias !== null && ! array_key_exists($alias, $indexes)) {
                $indexes[$alias] = $index;
            }
        }

        if (array_diff(self::REQUIRED_COLUMNS, array_keys($indexes)) !== []) {
            throw ValidationException::withMessages([
                'file' => self::MISSING_COLUMNS_MESSAGE,
            ]);
        }

        return $indexes;
    }

    /**
     * @param  list<string|null>  $row
     * @param  array<string, int>  $columnIndexes
     * @return array{name: string, start_birthday: ?string, end_birthday: ?string}|null
     */
    private function parseRow(array $row, array $columnIndexes): ?array
    {
        $name = Str::squish((string) ($row[$columnIndexes['name']] ?? ''));
        $startRaw = trim((string) ($row[$columnIndexes['start_birthday']] ?? ''));
        $endRaw = trim((string) ($row[$columnIndexes['end_birthday']] ?? ''));
        $start = $this->parseDate($startRaw);
        $end = $this->parseDate($endRaw);

        if (
            $name === ''
            || Str::length($name) > 255
            || ($startRaw !== '' && $start === null)
            || ($endRaw !== '' && $end === null)
            || ($start === null && $end === null)
            || ($start !== null && $end !== null && $end < $start)
        ) {
            return null;
        }

        return [
            'name' => $name,
            'start_birthday' => $start,
            'end_birthday' => $end,
        ];
    }

    /**
     * @param  list<string|null>  $row
     * @param  array<string, int>  $columnIndexes
     */
    private function isEmptyRow(array $row, array $columnIndexes): bool
    {
        foreach ($columnIndexes as $index) {
            if (Str::squish((string) ($row[$index] ?? '')) !== '') {
                return false;
            }
        }

        return true;
    }

    private function normalizeHeader(string $header): string
    {
        return Str::of($header)
            ->replace("\u{FEFF}", '')
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', ' ')
            ->squish()
            ->toString();
    }

    private function nameKey(string $name): string
    {
        return Str::lower(Str::squish($name));
    }

    private function parseDate(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        foreach (['Y-m-d', 'm/d/Y', 'n/j/Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
            } catch (InvalidFormatException) {
                continue;
            }

            if ($date === false || $date->format($format) !== $value) {
                continue;
            }

            return $date->toDateString();
        }

        return null;
    }
}
