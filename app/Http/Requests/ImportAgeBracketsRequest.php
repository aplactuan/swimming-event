<?php

namespace App\Http\Requests;

use App\Models\Competition;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

class ImportAgeBracketsRequest extends FormRequest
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
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Competition $competition */
        $competition = $this->route('competition');

        return [
            'file' => [
                'required',
                File::types(['csv', 'txt'])->max(2048),
            ],
            'classification_ids' => ['required', 'array', 'min:1'],
            'classification_ids.*' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('classifications', 'id')->where('competition_id', $competition->id),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'classification_ids.required' => 'Select at least one classification to import into.',
            'classification_ids.min' => 'Select at least one classification to import into.',
        ];
    }
}
