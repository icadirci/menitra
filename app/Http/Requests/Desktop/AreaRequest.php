<?php

declare(strict_types=1);

namespace App\Http\Requests\Desktop;

use App\Services\Locations\LocationAreaService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST / PATCH /api/desktop/v1/areas. Authorized by AuthenticatePosStaff.
 */
class AreaRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:'.LocationAreaService::MAX_NAME_LENGTH],
        ];
    }
}
