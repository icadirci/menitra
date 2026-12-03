<?php

declare(strict_types=1);

namespace App\Http\Requests\Desktop;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/desktop/v1/categories/order: category ids, top first.
 */
class CategoryOrderRequest extends FormRequest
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
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'integer', 'distinct'],
        ];
    }
}
