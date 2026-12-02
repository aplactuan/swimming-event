<?php

namespace App\Http\Requests;

use App\Enums\EventType;
use App\Enums\ParticipantGender;
use App\Enums\RegistrationType;
use App\Models\Competition;
use App\Models\Event;
use App\Models\Participant;
use App\Services\ParticipantEventSync;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePublicRegistrationRequest extends FormRequest
{
    /**
     * The most swimmers a team may register in one submission.
     */
    public const MAX_TEAM_SWIMMERS = 50;

    /**
     * Anyone may register a swimmer; no account is required.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $competition = $this->competition();
        $maxSwimmers = $this->isTeamRegistration() ? self::MAX_TEAM_SWIMMERS : 1;

        return [
            'registration_type' => ['required', Rule::enum(RegistrationType::class)],
            'team_name' => [
                'nullable',
                Rule::requiredIf($this->isTeamRegistration()),
                'string',
                'max:255',
            ],
            'swimmers' => ['required', 'array', 'min:1', "max:{$maxSwimmers}"],
            'swimmers.*.first_name' => ['required', 'string', 'max:255'],
            'swimmers.*.last_name' => ['required', 'string', 'max:255'],
            'swimmers.*.birthdate' => ['required', 'date', 'before:today'],
            'swimmers.*.gender' => ['required', Rule::enum(ParticipantGender::class)],
            'swimmers.*.classification_id' => [
                'required',
                'uuid',
                Rule::exists('classifications', 'id')->where('competition_id', $competition->id),
            ],
            'swimmers.*.event_ids' => ['required', 'array', 'min:1'],
            'swimmers.*.event_ids.*' => [
                'uuid',
                Rule::exists('events', 'id')
                    ->where('competition_id', $competition->id)
                    ->where('type', EventType::Individual->value),
            ],
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'team_name.required' => 'Enter your team name.',
            'swimmers.required' => 'Add at least one swimmer.',
            'swimmers.min' => 'Add at least one swimmer.',
            'swimmers.max' => $this->isTeamRegistration()
                ? 'A team can register up to '.self::MAX_TEAM_SWIMMERS.' swimmers at a time.'
                : 'An individual registration is for one swimmer only.',
            'swimmers.*.first_name.required' => 'Enter the first name.',
            'swimmers.*.last_name.required' => 'Enter the last name.',
            'swimmers.*.birthdate.required' => 'Enter the birthday.',
            'swimmers.*.birthdate.before' => 'The birthday must be a date before today.',
            'swimmers.*.gender.required' => 'Select a gender.',
            'swimmers.*.classification_id.required' => 'Select a classification.',
            'swimmers.*.event_ids.required' => 'Choose at least one event.',
            'swimmers.*.event_ids.min' => 'Choose at least one event.',
            'swimmers.*.event_ids.*.exists' => 'One of the selected events is not available.',
        ];
    }

    /**
     * Check each swimmer's events and name once the basic fields are valid.
     *
     * A swimmer may only enter events their classification, age bracket, and gender qualify for.
     * A name already registered in the competition, or repeated in this submission, is rejected;
     * the birthdate is ignored on purpose because the same name is treated as the same swimmer.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(ParticipantEventSync $eventSync): array
    {
        return [
            function (Validator $validator) use ($eventSync): void {
                foreach ($this->swimmers() as $index => $swimmer) {
                    $this->validateSwimmerEvents($validator, $eventSync, $index, $swimmer);
                }
            },
            function (Validator $validator): void {
                $seenNames = [];

                foreach ($this->swimmers() as $index => $swimmer) {
                    if ($validator->errors()->hasAny(["swimmers.{$index}.first_name", "swimmers.{$index}.last_name"])) {
                        continue;
                    }

                    $firstName = Str::lower((string) $swimmer['first_name']);
                    $lastName = Str::lower((string) $swimmer['last_name']);
                    $nameKey = "{$firstName}|{$lastName}";

                    if (isset($seenNames[$nameKey])) {
                        $validator->errors()->add(
                            "swimmers.{$index}.first_name",
                            'This swimmer is listed more than once.',
                        );

                        continue;
                    }

                    $seenNames[$nameKey] = true;

                    $isAlreadyRegistered = $this->competition()
                        ->participants()
                        ->whereRaw('LOWER(first_name) = ?', [$firstName])
                        ->whereRaw('LOWER(last_name) = ?', [$lastName])
                        ->exists();

                    if ($isAlreadyRegistered) {
                        $validator->errors()->add(
                            "swimmers.{$index}.first_name",
                            'This swimmer is already registered for this competition.',
                        );
                    }
                }
            },
        ];
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        if ($this->exists('team_name')) {
            $this->merge(['team_name' => $this->squishName($this->input('team_name'))]);
        }

        $swimmers = $this->input('swimmers');

        if (! is_array($swimmers)) {
            return;
        }

        $this->merge([
            'swimmers' => array_map(function (mixed $swimmer): mixed {
                if (! is_array($swimmer)) {
                    return $swimmer;
                }

                foreach (['first_name', 'last_name'] as $field) {
                    if (array_key_exists($field, $swimmer)) {
                        $swimmer[$field] = $this->squishName($swimmer[$field]);
                    }
                }

                if (isset($swimmer['event_ids']) && is_array($swimmer['event_ids'])) {
                    $swimmer['event_ids'] = array_values(array_unique($swimmer['event_ids'], SORT_REGULAR));
                }

                return $swimmer;
            }, $swimmers),
        ]);
    }

    /**
     * @param  array<string, mixed>  $swimmer
     */
    private function validateSwimmerEvents(
        Validator $validator,
        ParticipantEventSync $eventSync,
        int|string $index,
        array $swimmer,
    ): void {
        $prefix = "swimmers.{$index}";

        if ($validator->errors()->hasAny([
            "{$prefix}.birthdate",
            "{$prefix}.gender",
            "{$prefix}.classification_id",
            "{$prefix}.event_ids",
            "{$prefix}.event_ids.*",
        ])) {
            return;
        }

        $participant = new Participant([
            'competition_id' => $this->competition()->id,
            'classification_id' => $swimmer['classification_id'],
            'birthdate' => $swimmer['birthdate'],
            'gender' => $swimmer['gender'],
        ]);

        /** @var list<string> $eventIds */
        $eventIds = $swimmer['event_ids'];

        $events = Event::query()
            ->whereKey($eventIds)
            ->with('eligibilities.ageBracket')
            ->get()
            ->keyBy('id');

        foreach ($eventIds as $eventIndex => $eventId) {
            if (! $eventSync->matches($participant, $events[$eventId])) {
                $validator->errors()->add(
                    "{$prefix}.event_ids.{$eventIndex}",
                    "{$events[$eventId]->name} is not open to this swimmer's classification, age, or gender.",
                );
            }
        }
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    private function swimmers(): array
    {
        $swimmers = $this->input('swimmers');

        return is_array($swimmers) ? array_filter($swimmers, 'is_array') : [];
    }

    private function isTeamRegistration(): bool
    {
        return $this->input('registration_type') === RegistrationType::Team->value;
    }

    private function squishName(mixed $value): ?string
    {
        return Str::squish((string) $value) ?: null;
    }

    private function competition(): Competition
    {
        /** @var Competition $competition */
        $competition = $this->route('competition');

        return $competition;
    }
}
