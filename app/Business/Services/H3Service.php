<?php

namespace App\Business\Services;

use H3\H3;
use H3\ValueObject\LatLng;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * H3 indexing for nearby driver matching.
 *
 * ligorikus/h3-php only exposes latLngToCell / cellToLatLng, so neighbours are
 * found by stepping out from each cell centre. All public
 * methods swallow invalid coordinates instead of crashing request cycles.
 */
class H3Service
{
    /** @var array<string, list<string>> */
    private array $neighbourCache = [];

    public function resolution(): int
    {
        return max(0, min(15, (int) config('h3.resolution', 8)));
    }

    public function ringK(?int $radiusMeters = null): int
    {
        // A disk of k rings reaches at least k × 0.866 cell spacings from its centre,
        // plus half a cell; enough rings to hold the whole search radius.
        $radius = $radiusMeters ?? $this->radiusMeters();
        $spacing = $this->approxEdgeLengthMeters($this->resolution()) * 1.73205080757;
        $needed = (int) ceil(($radius / max(1.0, $spacing) + 0.5) / 0.866);

        return max(0, (int) config('h3.ring_k', 2), $needed);
    }

    public function radiusMeters(): int
    {
        return max(0, (int) config('h3.radius_meters', 5000));
    }

    /**
     * Encode lat/lng to H3 hex index string (lowercase hex).
     */
    public function index(float $lat, float $lng): ?string
    {
        if (! $this->isValidLatLng($lat, $lng)) {
            return null;
        }

        try {
            $cell = H3::latLngToCell(new LatLng($lat, $lng), $this->resolution());

            return strtolower(dechex($cell));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * H3 gridDisk around a point: its cell plus k full rings of neighbours.
     * Always the same for two points in one cell, whichever side asks.
     *
     * @return list<string> hex index strings
     */
    public function disk(float $lat, float $lng, ?int $k = null, ?int $radiusMeters = null): array
    {
        $k = $k ?? $this->ringK($radiusMeters);
        $origin = $this->index($lat, $lng);
        if ($origin === null) {
            return [];
        }

        return Cache::remember("h3:disk:{$origin}:{$k}", now()->addDays(7), fn () => $this->diskAround($origin, $k));
    }

    /** @return list<string> */
    private function diskAround(string $origin, int $k): array
    {
        $cells = [$origin => true];
        $frontier = [$origin];
        for ($ring = 0; $ring < $k; $ring++) {
            $next = [];
            foreach ($frontier as $cell) {
                foreach ($this->neighbours($cell) as $neighbour) {
                    if (! isset($cells[$neighbour])) {
                        $cells[$neighbour] = true;
                        $next[] = $neighbour;
                    }
                }
            }
            $frontier = $next;
        }

        return array_map('strval', array_keys($cells));
    }

    /** @return list<string> */
    private function neighbours(string $cell): array
    {
        if (isset($this->neighbourCache[$cell])) {
            return $this->neighbourCache[$cell];
        }

        $center = H3::cellToLatLng((int) hexdec($cell));
        $lat = rad2deg($center->getLatRadians());
        $lng = rad2deg($center->getLngRadians());
        // Just past a hexagon's corner: still inside the first ring on every bearing.
        $distance = $this->approxEdgeLengthMeters($this->resolution()) * 1.5;

        $found = [];
        for ($bearing = 0; $bearing < 360; $bearing += 30) {
            [$plat, $plng] = $this->destinationPoint($lat, $lng, (float) $bearing, $distance);
            $hex = $this->index($plat, $plng);
            if ($hex !== null && $hex !== $cell) {
                $found[$hex] = true;
            }
        }

        return $this->neighbourCache[$cell] = array_map('strval', array_keys($found));
    }

    /**
     * Haversine distance in meters.
     */
    public function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        if (! $this->isValidLatLng($lat1, $lng1) || ! $this->isValidLatLng($lat2, $lng2)) {
            return INF;
        }

        $earth = 6371000.0;
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $dPhi = deg2rad($lat2 - $lat1);
        $dLambda = deg2rad($lng2 - $lng1);
        $a = sin($dPhi / 2) ** 2 + cos($phi1) * cos($phi2) * sin($dLambda / 2) ** 2;

        return 2 * $earth * atan2(sqrt($a), sqrt(1 - $a));
    }

    private function isValidLatLng(float $lat, float $lng): bool
    {
        return is_finite($lat)
            && is_finite($lng)
            && $lat >= -90.0
            && $lat <= 90.0
            && $lng >= -180.0
            && $lng <= 180.0;
    }

    private function approxEdgeLengthMeters(int $resolution): float
    {
        // Official average edge lengths (meters) for hexagon cells.
        return match ($resolution) {
            0 => 1281256.011,
            1 => 483056.839,
            2 => 182512.957,
            3 => 68979.222,
            4 => 26071.760,
            5 => 9854.091,
            6 => 3724.533,
            7 => 1406.476,
            8 => 531.414,
            9 => 200.786,
            10 => 75.864,
            11 => 28.664,
            12 => 10.830,
            13 => 4.092,
            14 => 1.546,
            15 => 0.584,
            default => 531.414,
        };
    }

    /**
     * @return array{0: float, 1: float} lat, lng
     */
    private function destinationPoint(float $lat, float $lng, float $bearingDeg, float $distanceM): array
    {
        $earth = 6371000.0;
        $angDist = $distanceM / $earth;
        $bearing = deg2rad($bearingDeg);
        $lat1 = deg2rad($lat);
        $lng1 = deg2rad($lng);

        $sinLat1 = sin($lat1);
        $cosLat1 = cos($lat1);
        $sinAng = sin($angDist);
        $cosAng = cos($angDist);

        $lat2 = asin($sinLat1 * $cosAng + $cosLat1 * $sinAng * cos($bearing));
        $lng2 = $lng1 + atan2(sin($bearing) * $sinAng * $cosLat1, $cosAng - $sinLat1 * sin($lat2));

        return [rad2deg($lat2), rad2deg($lng2)];
    }
}
