<?php

declare(strict_types=1);

namespace PhDevUtils\Geo;

/**
 * Philippine geo utilities — representative coordinates for every PSGC
 * city/municipality plus haversine distance, nearest-city, and within-radius
 * helpers. Mirrors the JS package `@ph-dev-utils/geo`.
 *
 * Each coordinate is an associative array:
 *   [
 *     'cityMunCode' => string,   // 6-digit PSGC code (joins phdevutils/core)
 *     'name'        => string,
 *     'province'    => ?string,  // 4-digit code, or null for NCR / independent cities
 *     'region'      => string,   // 2-digit code
 *     'lat'         => float,
 *     'lng'         => float,
 *     'points'      => int,       // GeoNames postal points averaged into the centroid
 *   ]
 *
 * A point argument to the distance helpers is either such a coordinate's
 * `['lat' => float, 'lng' => float]`, or a string PSGC code / city name
 * resolvable via findCoord().
 */
final class Geo
{
    private const EARTH_RADIUS_KM = 6371.0088;

    /**
     * @return list<array<string, mixed>>
     */
    private static function all(): array
    {
        /** @var array{coords: list<array<string, mixed>>} $data */
        $data = DataLoader::load('coords');

        return $data['coords'];
    }

    /** Provenance + license note for the bundled coordinate data. */
    public static function meta(): array
    {
        /** @var array{_meta: array<string, mixed>} $data */
        $data = DataLoader::load('coords');

        return $data['_meta'];
    }

    /**
     * All city/municipality coordinates, optionally filtered.
     *
     * Pass `province => null` to match NCR / independent cities specifically;
     * omit the key entirely to not filter on province.
     *
     * @param array{region?: string, province?: ?string} $filter
     * @return list<array<string, mixed>>
     */
    public static function listCoords(array $filter = []): array
    {
        $out = [];
        foreach (self::all() as $c) {
            if (isset($filter['region']) && $c['region'] !== $filter['region']) {
                continue;
            }
            if (array_key_exists('province', $filter) && $c['province'] !== $filter['province']) {
                continue;
            }
            $out[] = $c;
        }

        return $out;
    }

    private static function norm(string $s): string
    {
        $s = mb_strtolower($s);
        $s = str_replace(['.', ','], '', $s);
        $s = (string) preg_replace('/\s+/', ' ', $s);

        return trim($s);
    }

    /**
     * Look up a coordinate by 6-digit PSGC code, or by city/municipality name.
     * Name match tolerates the "City of X" / "X City" ordering (PSA stores the
     * former).
     *
     * @return array<string, mixed>|null
     */
    public static function findCoord(string $query): ?array
    {
        $q = trim($query);
        if ($q === '') {
            return null;
        }

        foreach (self::all() as $c) {
            if ($c['cityMunCode'] === $q) {
                return $c;
            }
        }

        $bare = trim((string) preg_replace('/\bcity\b/i', '', $q));
        $candidates = [
            self::norm($q),
            self::norm("City of {$bare}"),
            self::norm("{$bare} City"),
        ];
        foreach (self::all() as $c) {
            if (in_array(self::norm((string) $c['name']), $candidates, true)) {
                return $c;
            }
        }

        return null;
    }

    /**
     * Resolve a point argument to `['lat' => float, 'lng' => float]` or null.
     *
     * @param array{lat?: mixed, lng?: mixed}|string $point
     * @return array{lat: float, lng: float}|null
     */
    private static function resolve(array|string $point): ?array
    {
        if (is_string($point)) {
            $c = self::findCoord($point);

            return $c === null ? null : ['lat' => (float) $c['lat'], 'lng' => (float) $c['lng']];
        }
        if (isset($point['lat'], $point['lng']) && is_numeric($point['lat']) && is_numeric($point['lng'])) {
            return ['lat' => (float) $point['lat'], 'lng' => (float) $point['lng']];
        }

        return null;
    }

    private static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $s = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return self::EARTH_RADIUS_KM * 2 * asin(min(1.0, sqrt($s)));
    }

    /**
     * Great-circle distance in kilometres (haversine). Each argument is either a
     * `['lat' => float, 'lng' => float]` array or a PSGC code / city name
     * resolvable via findCoord(). Returns null if either point can't be resolved.
     *
     * @param array{lat?: mixed, lng?: mixed}|string $a
     * @param array{lat?: mixed, lng?: mixed}|string $b
     */
    public static function distanceKm(array|string $a, array|string $b): ?float
    {
        $p = self::resolve($a);
        $q = self::resolve($b);
        if ($p === null || $q === null) {
            return null;
        }

        return self::haversine($p['lat'], $p['lng'], $q['lat'], $q['lng']);
    }

    /**
     * The `n` nearest cities/municipalities to a point (default 1), nearest
     * first. Each result is a coordinate array with an added `distanceKm` key.
     *
     * @param array{lat?: mixed, lng?: mixed}|string $point
     * @return list<array<string, mixed>>
     */
    public static function nearestCity(array|string $point, int $n = 1): array
    {
        $p = self::resolve($point);
        if ($p === null) {
            return [];
        }

        $ranked = self::ranked($p['lat'], $p['lng']);

        return array_slice($ranked, 0, max(0, $n));
    }

    /**
     * All cities/municipalities within `km` of a point, nearest first. Each
     * result is a coordinate array with an added `distanceKm` key.
     *
     * @param array{lat?: mixed, lng?: mixed}|string $point
     * @return list<array<string, mixed>>
     */
    public static function withinRadiusKm(array|string $point, float $km): array
    {
        $p = self::resolve($point);
        if ($p === null || ! is_finite($km)) {
            return [];
        }

        return array_values(array_filter(
            self::ranked($p['lat'], $p['lng']),
            static fn (array $c): bool => $c['distanceKm'] <= $km,
        ));
    }

    /**
     * Every coordinate decorated with `distanceKm` from (lat,lng), sorted nearest first.
     *
     * @return list<array<string, mixed>>
     */
    private static function ranked(float $lat, float $lng): array
    {
        $out = [];
        foreach (self::all() as $c) {
            $c['distanceKm'] = self::haversine($lat, $lng, (float) $c['lat'], (float) $c['lng']);
            $out[] = $c;
        }
        usort($out, static fn (array $x, array $y): int => $x['distanceKm'] <=> $y['distanceKm']);

        return $out;
    }
}
