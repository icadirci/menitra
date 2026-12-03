<?php

declare(strict_types=1);

namespace App\Http\Requests\Desktop;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/desktop/v1/staff/{id}/pin.
 */
class StaffPinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'pin' => ['required', 'string', 'regex:/^\d{4}$/'],
        ];
    }
}
