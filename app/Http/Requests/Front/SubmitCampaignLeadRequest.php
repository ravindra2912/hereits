<?php

namespace App\Http\Requests\Front;

use Illuminate\Foundation\Http\FormRequest;

class SubmitCampaignLeadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'popup_id' => 'required|exists:business_home_popups,id',
            'contact' => ['nullable', 'digits:10', 'regex:/^[6-9]\d{9}$/'],
            'email' => ['nullable', 'string', 'email:rfc', 'regex:/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/', 'max:255'],
            'fields' => 'nullable|array',
        ];
    }

    public function messages(): array
    {
        return [
            'contact.digits' => 'Please enter a valid 10-digit phone number.',
            'contact.regex' => 'Please enter a valid 10-digit mobile number starting with 6, 7, 8, or 9.',
            'email.email' => 'Please enter a valid email address.',
            'email.regex' => 'Please enter a valid email address (e.g. name@example.com).',
            'email.max' => 'The email address may not be greater than 255 characters.',
        ];
    }
}
