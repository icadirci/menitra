<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Http\Controllers\Controller;
use App\Models\DesktopDevice;
use App\Services\Pos\PosOperationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * POST /api/desktop/v1/operations (docs/architecture/desktop-api.md § Sales):
 * a device uploads its sales operations in the order they happened. Works on
 * any plan, so a lapsed subscription never loses sales data. Each operation
 * answers applied or rejected (with an error code); a repeated id answers its
 * first result.
 */
class OperationController extends Controller
{
    public function __invoke(Request $request, PosOperationService $operations): JsonResponse
    {
        /** @var DesktopDevice $device */
        $device = $request->attributes->get(DesktopDevice::class);

        $data = $request->validate([
            'operations' => ['required', 'array', 'min:1', 'max:'.PosOperationService::MAX_BATCH],
            'operations.*.id' => ['required', 'string', 'ulid', 'distinct'],
            'operations.*.type' => ['required', 'string', Rule::in(PosOperationService::TYPES)],
            'operations.*.at' => ['required', 'date'],
            'operations.*.staff_id' => ['nullable', 'string', 'max:26'],
            'operations.*.payload' => ['present', 'array'],
        ]);

        $list = array_map(fn (array $op): array => [
            'id' => strtoupper($op['id']),
            'type' => $op['type'],
            'at' => $op['at'],
            'staff_id' => $op['staff_id'] ?? null,
            'payload' => $op['payload'],
        ], array_values($data['operations']));

        return response()->json($operations->upload($device, $list));
    }
}
