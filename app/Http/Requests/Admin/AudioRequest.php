<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Voice clip from the workspace microphone or file picker.
 */
class AudioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin') !== null;
    }

    public function rules(): array
    {
        return [
            'audio' => [
                'required',
                'file',
                'max:'.config('gekko.audio_max_kilobytes'),
                'mimetypes:audio/webm,audio/wav,audio/x-wav,audio/mpeg,audio/ogg,audio/mp4,video/webm',
            ],
            'language' => ['nullable', 'string', 'in:en,tl,fil'],
        ];
    }

    public function messages(): array
    {
        return [
            'audio.required' => 'Record or upload a voice instruction first.',
            'audio.max' => 'The recording is larger than the allowed size. Record a shorter instruction.',
            'audio.mimetypes' => 'Use a WebM, WAV, MP3, OGG, or MP4 recording.',
        ];
    }
}
