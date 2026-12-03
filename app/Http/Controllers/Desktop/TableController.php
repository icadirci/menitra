<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Exceptions\DesktopApiException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Desktop\Concerns\DesktopContext;
use App\Http\Requests\Desktop\TableLayoutRequest;
use App\Http\Requests\Desktop\TableRequest;
use App\Models\LocationTable;
use App\Services\Locations\LocationTableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Tables of the device's branch (manager staff session). Creation goes
 * through LocationTableService like /app: a QR code per table and the
 * max_tables plan limit.
 */
class TableController extends Controller
{
    use DesktopContext;

    public function __construct(private readonly LocationTableService $tables) {}

    public function store(TableRequest $request): JsonResponse
    {
        $table = $this->tables->create($this->location($request), $request->tableData());

        return response()->json(['id' => $table->getKey()], 201);
    }

    public function update(TableRequest $request, int $table): JsonResponse
    {
        $record = $this->find($request, $table);
        $this->tables->update($record, ['name' => $record->name, ...$request->tableData()]);

        return response()->json(['id' => $record->getKey()]);
    }

    public function layout(TableLayoutRequest $request): Response
    {
        $this->tables->updateLayout($this->location($request), $request->positions());

        return response()->noContent();
    }

    public function destroy(Request $request, int $table): Response
    {
        $this->tables->delete($this->find($request, $table));

        return response()->noContent();
    }

    private function find(Request $request, int $id): LocationTable
    {
        return LocationTable::query()->where('location_id', $this->location($request)->getKey())->find($id)
            ?? throw DesktopApiException::notFound();
    }
}
