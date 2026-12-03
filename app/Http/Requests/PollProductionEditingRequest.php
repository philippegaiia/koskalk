<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PollProductionEditingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'workspace' => ['required', 'string', 'uuid'],
            'token' => ['required', 'string', 'uuid'],
            'production_ids' => ['required', 'list', 'min:1', 'max:100'],
            'production_ids.*' => ['required', 'string', 'uuid', 'distinct'],
        ];
    }
}
