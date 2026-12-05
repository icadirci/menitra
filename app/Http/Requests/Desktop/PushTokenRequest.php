<?php

declare(strict_types=1);

namespace App\Http\Requests\Desktop;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/desktop/v1/push-token: the phone's Firebase Cloud Messaging token.
 */
class PushTokenRequest extends FormRequest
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
            'token' => ['required', 'string', 'min:32', 'max:4096', 'regex:/^[A-Za-z0-9_:\-.]+$/'],
            'platform' => ['required', 'string', 'in:android,ios'],
        ];
    }
}
