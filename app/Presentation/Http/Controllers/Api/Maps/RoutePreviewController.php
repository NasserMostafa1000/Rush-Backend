<?php

namespace App\Presentation\Http\Controllers\Api\Maps;

use App\Business\Services\RoadDistanceService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Street route (Google Routes, server key) for the apps' map lines. */
class RoutePreviewController extends Controller
{
    public function __invoke(Request $request, RoadDistanceService $roads): JsonResponse
    {
        $data = $request->validate([
            'points' => ['required', 'array', 'min:2', 'max:12'],
            'points.*' => ['required', 'array', 'size:2'],
            'points.*.0' => ['required', 'numeric', 'between:-90,90'],
            'points.*.1' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $points = array_map(fn ($p) => [(float) $p[0], (float) $p[1]], $data['points']);
        $route = $roads->route($points);
        if ($route === null) {
            return response()->json(['message' => 'Route unavailable.', 'code' => 'route_unavailable'], 503);
        }

        return response()->json(['data' => [
            'distance_km' => round($route['meters'] / 1000, 2),
            'polyline' => $route['polyline'],
        ]]);
    }
}
