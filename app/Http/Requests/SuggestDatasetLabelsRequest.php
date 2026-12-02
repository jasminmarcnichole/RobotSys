<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SuggestDatasetLabelsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'category' => ['required', 'string', Rule::in(SaveDatasetLabelsRequest::LABELABLE_CATEGORIES)],
            'filename' => ['required', 'string', 'regex:/^[a-z0-9_]+\.jpg$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'category.required' => 'Specify the dataset category folder.',
            'category.in' => 'Choose a supported waste capture category.',
            'filename.required' => 'Specify the capture image filename.',
            'filename.regex' => 'The capture filename is invalid.',
        ];
    }
}
