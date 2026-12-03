<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Desktop\Concerns\DesktopContext;
use App\Http\Requests\Desktop\CategoryOrderRequest;
use App\Http\Requests\Desktop\CategoryRequest;
use App\Services\Desktop\DesktopMenuWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Menu categories from the desktop (manager staff session). New ones go to
 * the branch's POS menu (location_pos_settings.pos_menu_id).
 */
class CategoryController extends Controller
{
    use DesktopContext;

    public function __construct(private readonly DesktopMenuWriter $writer) {}

    public function store(CategoryRequest $request): JsonResponse
    {
        $category = $this->writer->createCategory($this->location($request), $this->staff($request), $request->validated());

        return response()->json(['id' => $category->getKey()], 201);
    }

    public function update(CategoryRequest $request, int $category): JsonResponse
    {
        $location = $this->location($request);
        $record = $this->writer->category($location, $category);
        $this->writer->updateCategory($record, $location, $this->staff($request), $request->validated());

        return response()->json(['id' => $record->getKey()]);
    }

    public function order(CategoryOrderRequest $request): Response
    {
        $this->writer->orderCategories($this->location($request), $this->staff($request), array_map('intval', $request->validated('ids')));

        return response()->noContent();
    }

    public function destroy(Request $request, int $category): Response
    {
        $location = $this->location($request);
        $this->writer->deleteCategory($this->writer->category($location, $category), $location, $this->staff($request));

        return response()->noContent();
    }
}
