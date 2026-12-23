<?php

namespace App\Http\Requests\Invitee;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:255'],
            'birth_date' => ['required', 'date', 'before_or_equal:today'],
            'gender_option_id' => [
                'required',
                'integer',
                Rule::exists('gender_options', 'id')->where('is_active', true),
            ],
            'designers' => ['required', 'array', 'min:1'],
            'designers.*' => [
                'required',
                'integer',
                Rule::exists('designers', 'id')->where('is_active', true),
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('full_name');

        if (is_string($name)) {
            $this->merge(['full_name' => trim($name)]);
        }
    }
}
