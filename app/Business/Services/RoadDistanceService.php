<?php

namespace App\Business\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Street distance / geometry from Google Routes API using the server key
 * (GOOGLE_ROUTES_SERVER_KEY, restricted to this server's IP).
 */
class RoadDistanceService
{
    private const URL = 'https://routes.googleapis.com/directions/v2:computeRoutes';

    public function enabled(): bool
    {
        return $this->key() !== '';
    }

    /** Road km between two points; null when unavailable. */
    public function km(float $fromLat, float $fromLng, float $toLat, float $toLng, bool $twoWheeler = false): ?float
    {
        $route = $this->route([[$fromLat, $fromLng], [$toLat, $toLng]], $twoWheeler);

        return $route === null ? null : round($route['meters'] / 1000, 2);
    }

    /**
     * Route through points in order.
     *
     * @param  array<int, array{0: float, 1: float}>  $points
     * @return array{meters: float, polyline: string}|null
     */
    public function route(array $points, bool $twoWheeler = false): ?array
    {
        if (! $this->enabled() || count($points) < 2) {
            return null;
        }
        $cacheKey = 'road:'.md5(json_encode([$points, $twoWheeler]));

        return Cache::remember($cacheKey, now()->addHours(6), function () use ($points, $twoWheeler) {
            if ($twoWheeler) {
                $r = $this->request($points, 'TWO_WHEELER');
                if ($r !== null) {
                    return $r;
                }
            }

            return $this->request($points, 'DRIVE');
        }) ?: null;
    }

    /** @param  array<int, array{0: float, 1: float}>  $points */
    private function request(array $points, string $mode): ?array
    {
        $wp = fn (array $p) => ['location' => ['latLng' => ['latitude' => (float) $p[0], 'longitude' => (float) $p[1]]]];
        $body = [
            'origin' => $wp($points[0]),
            'destination' => $wp($points[count($points) - 1]),
            'travelMode' => $mode,
        ];
        if (count($points) > 2) {
            $body['intermediates'] = array_map($wp, array_slice($points, 1, -1));
        }
        try {
            $res = Http::timeout(8)
                ->withHeaders([
                    'X-Goog-Api-Key' => $this->key(),
                    'X-Goog-FieldMask' => 'routes.distanceMeters,routes.polyline.encodedPolyline',
                ])
                ->post(self::URL, $body);
            if (! $res->successful()) {
                Log::warning('Routes API failed', ['mode' => $mode, 'status' => $res->status(), 'body' => mb_substr($res->body(), 0, 300)]);

                return null;
            }
            $route = $res->json('routes.0');
            if (! is_array($route) || ! isset($route['distanceMeters'])) {
                return null;
            }

            return [
                'meters' => (float) $route['distanceMeters'],
                'polyline' => (string) ($route['polyline']['encodedPolyline'] ?? ''),
            ];
        } catch (\Throwable $e) {
            Log::warning('Routes API error', ['mode' => $mode, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private function key(): string
    {
        return trim((string) config('services.google_routes.key', ''));
    }
}
