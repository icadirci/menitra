<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Exceptions\DesktopApiException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Desktop\Concerns\DesktopContext;
use App\Http\Requests\Desktop\AreaRequest;
use App\Models\LocationArea;
use App\Services\Locations\LocationAreaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Dining areas of the device's branch (manager staff session).
 */
class AreaController extends Controller
{
    use DesktopContext;

    public function __construct(private readonly LocationAreaService $areas) {}

    public function store(AreaRequest $request): JsonResponse
    {
        $area = $this->areas->create($this->location($request), $request->validated('name'));

        return response()->json(['id' => $area->getKey()], 201);
    }

    public function update(AreaRequest $request, int $area): JsonResponse
    {
        $record = $this->find($request, $area);
        $this->areas->update($record, ['name' => $request->validated('name')]);

        return response()->json(['id' => $record->getKey()]);
    }

    public function destroy(Request $request, int $area): Response
    {
        $this->areas->delete($this->find($request, $area));

        return response()->noContent();
    }

    private function find(Request $request, int $id): LocationArea
    {
        return LocationArea::query()->where('location_id', $this->location($request)->getKey())->find($id)
            ?? throw DesktopApiException::notFound();
    }
}
