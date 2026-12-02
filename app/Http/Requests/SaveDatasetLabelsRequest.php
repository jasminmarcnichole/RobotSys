<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveDatasetLabelsRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    public const LABELABLE_CATEGORIES = [
        'plastic_bottle',
        'other_plastic',
        'plastic_wrapper',
        'paper',
        'metal_can',
        'aluminum_can',
        'trash',
    ];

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
            'category' => ['required', 'string', Rule::in(self::LABELABLE_CATEGORIES)],
            'filename' => ['required', 'string', 'regex:/^[a-z0-9_]+\.jpg$/'],
            'boxes' => ['present', 'array', 'max:30'],
            'boxes.*.class_id' => ['required', 'integer', 'min:0', 'max:5'],
            'boxes.*.cx' => ['required', 'numeric', 'min:0', 'max:1'],
            'boxes.*.cy' => ['required', 'numeric', 'min:0', 'max:1'],
            'boxes.*.w' => ['required', 'numeric', 'gt:0.005', 'max:1'],
            'boxes.*.h' => ['required', 'numeric', 'gt:0.005', 'max:1'],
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
            'boxes.present' => 'Include the list of bounding boxes to save.',
            'boxes.*.class_id.min' => 'Each box must use a valid waste class.',
            'boxes.*.class_id.max' => 'Each box must use a valid waste class.',
            'boxes.*.w.gt' => 'Bounding boxes must be wider than 0.5% of the frame.',
            'boxes.*.h.gt' => 'Bounding boxes must be taller than 0.5% of the frame.',
        ];
    }
}
