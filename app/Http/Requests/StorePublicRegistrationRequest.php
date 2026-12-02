<?php

namespace App\Http\Requests;

use App\Enums\EventType;
use App\Enums\ParticipantGender;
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

        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'birthdate' => ['required', 'date', 'before:today'],
            'gender' => ['required', Rule::enum(ParticipantGender::class)],
            'classification_id' => [
                'required',
                'uuid',
                Rule::exists('classifications', 'id')->where('competition_id', $competition->id),
            ],
            'has_team' => ['required', 'boolean'],
            'team_name' => ['nullable', 'required_if_accepted:has_team', 'string', 'max:255'],
            'event_ids' => ['required', 'array', 'min:1'],
            'event_ids.*' => [
                'uuid',
                'distinct',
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
            'team_name.required_if_accepted' => 'Enter your team name, or choose that you have no team.',
            'event_ids.required' => 'Choose at least one event.',
            'event_ids.min' => 'Choose at least one event.',
            'event_ids.*.exists' => 'One of the selected events is not available.',
        ];
    }

    /**
     * Reject a swimmer whose name is already registered in the competition.
     *
     * The birthdate is ignored on purpose: the same name is treated as the same swimmer.
     *
     * Also reject events the swimmer's classification, age bracket, or gender does not qualify for.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(ParticipantEventSync $eventSync): array
    {
        return [
            function (Validator $validator) use ($eventSync): void {
                if ($validator->errors()->hasAny(['birthdate', 'gender', 'classification_id', 'event_ids', 'event_ids.*'])) {
                    return;
                }

                $swimmer = new Participant([
                    'competition_id' => $this->competition()->id,
                    'classification_id' => $this->input('classification_id'),
                    'birthdate' => $this->input('birthdate'),
                    'gender' => $this->input('gender'),
                ]);

                /** @var list<string> $eventIds */
                $eventIds = $this->input('event_ids');

                $events = Event::query()
                    ->whereKey($eventIds)
                    ->with('eligibilities.ageBracket')
                    ->get()
                    ->keyBy('id');

                foreach ($eventIds as $index => $eventId) {
                    if (! $eventSync->matches($swimmer, $events[$eventId])) {
                        $validator->errors()->add(
                            "event_ids.{$index}",
                            "{$events[$eventId]->name} is not open to this swimmer's classification, age, or gender.",
                        );
                    }
                }
            },
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['first_name', 'last_name'])) {
                    return;
                }

                $isAlreadyRegistered = $this->competition()
                    ->participants()
                    ->whereRaw('LOWER(first_name) = ?', [Str::lower($this->string('first_name')->toString())])
                    ->whereRaw('LOWER(last_name) = ?', [Str::lower($this->string('last_name')->toString())])
                    ->exists();

                if ($isAlreadyRegistered) {
                    $validator->errors()->add(
                        'first_name',
                        'This swimmer is already registered for this competition.',
                    );
                }
            },
        ];
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        $names = [];

        foreach (['first_name', 'last_name', 'team_name'] as $field) {
            if ($this->exists($field)) {
                $names[$field] = Str::squish((string) $this->input($field)) ?: null;
            }
        }

        $this->merge($names);

        if ($this->has('has_team')) {
            $this->merge([
                'has_team' => filter_var($this->input('has_team'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            ]);
        }
    }

    private function competition(): Competition
    {
        /** @var Competition $competition */
        $competition = $this->route('competition');

        return $competition;
    }
}
