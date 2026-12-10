<?php

namespace App\Http\Requests\Front\Business;

use App\Models\Business;
use App\Models\BusinessInquiry;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class StoreInquiryRequest extends FormRequest
{
    protected ?Business $businessModel = null;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Retrieve and cache the active Business model for this request.
     */
    public function getBusiness(): Business
    {
        if ($this->businessModel === null) {
            $slug = $this->route('business_slug');
            $this->businessModel = Business::select('id', 'slug', 'owner_id', 'name')
                ->where('slug', $slug)
                ->where('status', 'active')
                ->firstOrFail();
        }

        return $this->businessModel;
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        $business = $this->getBusiness();
        $setting = getBusinessSettings($business->id);

        if (!empty($setting->is_login_required) && !auth()->check()) {
            throw new HttpResponseException(response()->json([
                'status'         => 'error',
                'requires_login' => true,
                'message'        => 'Please login to continue with your inquiry.',
            ], 401));
        }

        $trimOrNull = static function ($value): ?string {
            if ($value === null) {
                return null;
            }
            $trimmed = trim((string) $value);
            return $trimmed === '' ? null : $trimmed;
        };

        $name = $trimOrNull($this->input('name'));
        $contact = $trimOrNull($this->input('contact'));
        $email = $trimOrNull($this->input('email'));
        $subject = $trimOrNull($this->input('subject'));
        $message = $trimOrNull($this->input('message'));

        if (auth()->check()) {
            $user = auth()->user();
            $fullName = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));

            $this->merge([
                'name'    => $name ?? ($fullName ?: 'Customer'),
                'contact' => $contact ?? ($user->contact ?: ''),
                'email'   => $email ?? ($user->email ?: null),
                'subject' => $subject,
                'message' => $message,
            ]);
        } else {
            $this->merge([
                'name'    => $name ?? '',
                'contact' => $contact ?? '',
                'email'   => $email,
                'subject' => $subject,
                'message' => $message,
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name'                  => ['required', 'string', 'min:2', 'max:150'],
            'contact'               => ['required', 'digits:10', 'regex:/^[6-9]\d{9}$/'],
            'email'                 => ['nullable', 'string', 'email:rfc', 'regex:/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/', 'max:150'],
            'subject'               => ['nullable', 'string', 'max:255'],
            'message'               => ['nullable', 'string', 'max:2000'],
            'inquiry_type'          => ['required', 'string', 'in:' . implode(',', [
                BusinessInquiry::TYPE_CONTACT_US,
                BusinessInquiry::TYPE_PRODUCT,
                BusinessInquiry::TYPE_SERVICE,
            ])],
            'source_id'             => ['nullable', 'integer', 'min:1'],
            'sources'               => ['nullable', 'array'],
            'sources.*.source_id'   => ['required_with:sources', 'integer', 'min:1'],
            'sources.*.source_type' => ['required_with:sources', 'string', 'in:product,service'],
            'items'                 => ['nullable', 'array'],
            'items.*.id'            => ['required_with:items', 'integer', 'min:1'],
            'items.*.qty'           => ['nullable', 'integer', 'min:1', 'max:10000'],
            'items.*.price'         => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * Get custom validation messages for inquiry submission.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required'    => 'Full name is required.',
            'name.min'         => 'Full name must be at least 2 characters.',
            'name.max'         => 'Full name must not exceed 150 characters.',
            'contact.required' => 'Contact number is required.',
            'contact.digits'   => 'Please enter a valid 10-digit mobile number.',
            'contact.regex'    => 'Please enter a valid 10-digit mobile number starting with 6, 7, 8, or 9.',
            'email.email'      => 'Please enter a valid email address.',
            'email.regex'      => 'Please enter a valid email address (e.g. name@example.com).',
            'email.max'        => 'Email address must not exceed 150 characters.',
            'subject.max'      => 'Subject must not exceed 255 characters.',
            'message.max'      => 'Message must not exceed 2000 characters.',
        ];
    }

    /**
     * Handle a failed validation attempt.
     */
    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(response()->json([
            'status'  => 'error',
            'message' => $validator->errors()->first(),
            'errors'  => $validator->errors(),
        ], 422));
    }
}

