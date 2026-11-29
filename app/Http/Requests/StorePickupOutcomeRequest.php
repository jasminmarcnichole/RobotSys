<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePickupOutcomeRequest extends FormRequest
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
            'robot_id' => ['required', 'string', 'max:50'],
            'outcome' => ['required', 'string', Rule::in(['success', 'failed'])],
            'bin' => ['required', 'string', Rule::in(['plastic', 'general'])],
            'detected_object_label' => ['nullable', 'string', 'max:100'],
            'detection_confidence' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'verification_method' => ['required', 'string', Rule::in(['camera_only', 'camera_and_ultrasonic', 'manual_override'])],
            'remarks' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'robot_id.required' => 'A robot identifier is required to record a pickup outcome.',
            'outcome.required' => 'Specify whether the pickup succeeded or failed.',
            'outcome.in' => 'The pickup outcome must be either success or failed.',
            'bin.required' => 'Specify the target waste bin (plastic or general).',
            'bin.in' => 'The target bin must be either plastic or general.',
            'verification_method.required' => 'Specify the verification method used for this pickup.',
            'verification_method.in' => 'The verification method is not supported.',
        ];
    }
}
