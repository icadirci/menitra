<?php

declare(strict_types=1);

namespace App\Http\Requests\Desktop;

use App\Services\Locations\LocationTableService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST / PATCH /api/desktop/v1/tables. On PATCH every field is optional.
 * The area and the ranges are checked again by LocationTableService.
 */
class TableRequest extends FormRequest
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
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:'.LocationTableService::MAX_NAME_LENGTH],
            'area_id' => ['sometimes', 'nullable', 'integer'],
            'capacity' => ['sometimes', 'integer', 'between:1,99'],
            'x' => ['sometimes', 'nullable', 'integer', 'between:0,10000'],
            'y' => ['sometimes', 'nullable', 'integer', 'between:0,10000'],
            'width' => ['sometimes', 'nullable', 'integer', 'between:40,1000'],
        ];
    }

    /**
     * Desktop field names → LocationTableService fields (only those sent).
     *
     * @return array<string, mixed>
     */
    public function tableData(): array
    {
        $map = ['name' => 'name', 'area_id' => 'location_area_id', 'capacity' => 'capacity', 'x' => 'pos_x', 'y' => 'pos_y', 'width' => 'pos_width'];
        $data = [];

        foreach ($this->validated() as $key => $value) {
            $data[$map[$key]] = $value;
        }

        return $data;
    }
}
