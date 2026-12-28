<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Confirmed words from a recording that could not be sent automatically.
 */
class TranscriptConfirmRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin') !== null;
    }

    public function rules(): array
    {
        return [
            'transcription_id' => ['required', 'uuid'],
            'corrected_transcript' => ['required', 'string', 'min:2', 'max:4000'],
        ];
    }

    public function messages(): array
    {
        return [
            'corrected_transcript.required' => 'Type the words from the recording before sending.',
            'corrected_transcript.min' => 'Type the words from the recording before sending.',
        ];
    }
}
