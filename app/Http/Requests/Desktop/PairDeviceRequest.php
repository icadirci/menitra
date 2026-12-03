<?php

declare(strict_types=1);

namespace App\Http\Requests\Desktop;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/desktop/v1/pair. Anyone may try a code (throttled); the code
 * itself is the authorization.
 */
class PairDeviceRequest extends FormRequest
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
            'code' => ['required', 'string', 'max:16'],
        ];
    }
}
