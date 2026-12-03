<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Desktop\Concerns\DesktopContext;
use App\Http\Requests\Desktop\ItemRequest;
use App\Http\Requests\Desktop\SoldOutRequest;
use App\Services\Desktop\DesktopMenuWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Menu items (by public id) from the desktop (manager staff session).
 */
class ItemController extends Controller
{
    use DesktopContext;

    public function __construct(private readonly DesktopMenuWriter $writer) {}

    public function store(ItemRequest $request): JsonResponse
    {
        $item = $this->writer->saveItem($this->location($request), $this->staff($request), $request->validated());

        return response()->json(['id' => $item->public_id], 201);
    }

    public function update(ItemRequest $request, string $item): JsonResponse
    {
        $location = $this->location($request);
        $record = $this->writer->item($location, $item);
        $this->writer->saveItem($location, $this->staff($request), $request->validated(), $record);

        return response()->json(['id' => $record->public_id]);
    }

    public function soldOut(SoldOutRequest $request, string $item): Response
    {
        $location = $this->location($request);
        $this->writer->setSoldOut($this->writer->item($location, $item), $location, $request->boolean('sold_out'));

        return response()->noContent();
    }

    public function destroy(Request $request, string $item): Response
    {
        $location = $this->location($request);
        $this->writer->deleteItem($this->writer->item($location, $item), $location, $this->staff($request));

        return response()->noContent();
    }
}
