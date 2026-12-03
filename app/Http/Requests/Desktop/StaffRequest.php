<?php

declare(strict_types=1);

namespace App\Http\Requests\Desktop;

use App\Enums\PosStaffRole;
use App\Services\Pos\PosStaffService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST / PATCH /api/desktop/v1/staff. The PIN is required on POST and
 * changed separately afterwards (PUT /staff/{id}/pin).
 */
class StaffRequest extends FormRequest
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
        $creating = $this->isMethod('POST');

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:'.PosStaffService::MAX_NAME_LENGTH],
            'role' => [$creating ? 'required' : 'sometimes', Rule::enum(PosStaffRole::class)],
            'active' => ['sometimes', 'boolean'],
            'pin' => $creating ? ['required', 'string', 'regex:/^\d{4}$/'] : ['prohibited'],
        ];
    }
}
