<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Enums\PosStaffRole;
use App\Exceptions\DesktopApiException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Desktop\Concerns\DesktopContext;
use App\Http\Requests\Desktop\StaffPinRequest;
use App\Http\Requests\Desktop\StaffRequest;
use App\Models\PosStaff;
use App\Services\Pos\PosStaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * POS staff of the device's branch (manager staff session). Like a web
 * manager under PosStaffPolicy, a desktop manager reaches only staff of this
 * branch: "every branch" staff are managed by the owner on menitra.com.
 * Managers can't remove, deactivate or demote themselves.
 */
class StaffController extends Controller
{
    use DesktopContext;

    public function __construct(private readonly PosStaffService $service) {}

    public function store(StaffRequest $request): JsonResponse
    {
        $data = $request->validated();
        $staff = $this->service->create([
            'name' => $data['name'],
            'role' => $data['role'],
            'location_id' => $this->location($request)->getKey(),
        ], $data['pin']);

        if (array_key_exists('active', $data) && ! $data['active']) {
            $this->service->update($staff, ['is_active' => false]);
        }

        return response()->json(['id' => $staff->public_id], 201);
    }

    public function update(StaffRequest $request, string $staff): JsonResponse
    {
        $record = $this->find($request, $staff);
        $data = $request->validated();

        if ($this->isSelf($request, $record) && ((array_key_exists('active', $data) && ! $data['active']) || (isset($data['role']) && $data['role'] !== PosStaffRole::Manager->value))) {
            throw DesktopApiException::staffSelf();
        }

        $this->service->update($record, array_filter([
            'name' => $data['name'] ?? null,
            'role' => $data['role'] ?? null,
            'is_active' => $data['active'] ?? null,
        ], fn (mixed $value): bool => $value !== null));

        return response()->json(['id' => $record->public_id]);
    }

    public function pin(StaffPinRequest $request, string $staff): Response
    {
        $this->service->changePin($this->find($request, $staff), $request->validated('pin'));

        return response()->noContent();
    }

    public function destroy(Request $request, string $staff): Response
    {
        $record = $this->find($request, $staff);

        if ($this->isSelf($request, $record)) {
            throw DesktopApiException::staffSelf();
        }

        $this->service->delete($record);

        return response()->noContent();
    }

    private function find(Request $request, string $publicId): PosStaff
    {
        return PosStaff::query()
            ->where('location_id', $this->location($request)->getKey())
            ->where('public_id', $publicId)
            ->first() ?? throw DesktopApiException::notFound();
    }

    private function isSelf(Request $request, PosStaff $staff): bool
    {
        return (int) $staff->getKey() === (int) $this->staff($request)->getKey();
    }
}
