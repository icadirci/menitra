<?php

declare(strict_types=1);

namespace App\Http\Requests\PublicMenu;

use App\Enums\WaiterCallReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A guest's call from a table QR menu. The table comes only from the signed
 * token; the tenant only from the URL.
 */
class WaiterCallRequest extends FormRequest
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
            'token' => ['required', 'string', 'max:64'],
            'reason' => ['required', 'string', Rule::enum(WaiterCallReason::class)],
        ];
    }

    public function reason(): WaiterCallReason
    {
        return WaiterCallReason::from((string) $this->validated('reason'));
    }
}
