<?php

namespace App\Http\Requests;

use App\Models\Competition;
use App\Models\Team;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MergeTeamsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * Merge into one of the selected teams (target_team_id) or into a new team (name).
     *
     * @return array<string, ValidationRule|Closure|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Competition $competition */
        $competition = $this->route('competition');

        /** @var list<string> $teamIds */
        $teamIds = array_values(array_filter((array) $this->input('team_ids', []), 'is_string'));

        return [
            'team_ids' => ['required', 'array', 'min:2'],
            'team_ids.*' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('teams', 'id')->where('competition_id', $competition->id),
            ],
            'target_team_id' => [
                'nullable',
                'required_without:name',
                'prohibits:name',
                'uuid',
                Rule::in($teamIds),
            ],
            'name' => [
                'nullable',
                'required_without:target_team_id',
                'string',
                'max:255',
                function (string $attribute, mixed $value, Closure $fail) use ($competition, $teamIds): void {
                    $isTakenByAnotherTeam = $competition->teams()
                        ->whereNotIn('id', $teamIds)
                        ->get()
                        ->contains(fn (Team $team): bool => Str::lower(Str::squish($team->name)) === Str::lower((string) $value));

                    if ($isTakenByAnotherTeam) {
                        $fail('Another team already uses this name. Select it in the merge instead.');
                    }
                },
            ],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'team_ids.required' => 'Select at least two teams to merge.',
            'team_ids.min' => 'Select at least two teams to merge.',
            'target_team_id.required_without' => 'Choose the team to keep or enter a new team name.',
            'target_team_id.in' => 'The team to keep must be one of the selected teams.',
            'name.required_without' => 'Choose the team to keep or enter a new team name.',
        ];
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => Str::squish($this->input('name'))]);
        }
    }
}
