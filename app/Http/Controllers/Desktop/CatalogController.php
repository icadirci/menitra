<?php

declare(strict_types=1);

namespace App\Http\Controllers\Desktop;

use App\Http\Controllers\Controller;
use App\Models\DesktopDevice;
use App\Services\Desktop\DesktopCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /api/desktop/v1/catalog: the device's branch catalog. The ETag is a
 * hash of the payload; If-None-Match with the same value answers 304.
 */
class CatalogController extends Controller
{
    public function __invoke(Request $request, DesktopCatalog $catalog): JsonResponse|Response
    {
        $payload = $catalog->build($request->attributes->get(DesktopDevice::class));
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $etag = '"'.hash('sha256', $json).'"';

        $sent = array_map(fn (string $tag): string => preg_replace('/^W\//', '', trim($tag)) ?? '', explode(',', (string) $request->header('If-None-Match', '')));

        if (in_array($etag, $sent, true)) {
            return response()->noContent(304)->setEtag(trim($etag, '"'));
        }

        return JsonResponse::fromJsonString($json)->setEtag(trim($etag, '"'));
    }
}
