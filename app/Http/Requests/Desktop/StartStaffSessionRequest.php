<?php

declare(strict_types=1);

namespace App\Http\Requests\Desktop;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/desktop/v1/staff-sessions: PIN sign-in on an authenticated device.
 */
class StartStaffSessionRequest extends FormRequest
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
            'staff_id' => ['required', 'string', 'max:32'],
            'pin' => ['required', 'string', 'max:8'],
        ];
    }
}
