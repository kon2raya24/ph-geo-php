<?php

declare(strict_types=1);

namespace PhDevUtils\Geo\Tests;

use PHPUnit\Framework\TestCase;
use PhDevUtils\Geo\Geo;

final class GeoTest extends TestCase
{
    public function testListCoordsCoversAllCities(): void
    {
        $this->assertGreaterThan(1500, count(Geo::listCoords()));
    }

    public function testEveryCoordinateIsWithinThePhBoundingBox(): void
    {
        foreach (Geo::listCoords() as $c) {
            $this->assertGreaterThan(4, $c['lat']);
            $this->assertLessThan(21.5, $c['lat']);
            $this->assertGreaterThan(116, $c['lng']);
            $this->assertLessThan(127, $c['lng']);
            $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $c['cityMunCode']);
        }
    }

    public function testFiltersByRegionAndProvince(): void
    {
        foreach (Geo::listCoords(['region' => '07']) as $c) {
            $this->assertSame('07', $c['region']);
        }
        // NCR cities have a null province.
        $ncr = Geo::listCoords(['region' => '13', 'province' => null]);
        $this->assertGreaterThan(0, count($ncr));
        foreach ($ncr as $c) {
            $this->assertNull($c['province']);
        }
    }

    public function testReturnsAFreshArrayMutationSafe(): void
    {
        $a = Geo::listCoords();
        $n = count($a);
        array_pop($a);
        $this->assertCount($n, Geo::listCoords());
    }

    public function testFindByPsgcCode(): void
    {
        $cebu = Geo::findCoord('072217'); // City of Cebu
        $this->assertNotNull($cebu);
        $this->assertSame('City of Cebu', $cebu['name']);
    }

    public function testFindByNameWithCityOrderingTolerance(): void
    {
        $this->assertSame('072217', Geo::findCoord('City of Cebu')['cityMunCode']);
        $this->assertSame('072217', Geo::findCoord('Cebu City')['cityMunCode']);
    }

    public function testFindReturnsNullForNoMatch(): void
    {
        $this->assertNull(Geo::findCoord('Atlantis'));
        $this->assertNull(Geo::findCoord(''));
    }

    public function testComputesASaneManilaToCebuDistance(): void
    {
        $d = Geo::distanceKm('133900', '072217'); // Manila → Cebu
        $this->assertNotNull($d);
        $this->assertGreaterThan(500, $d);
        $this->assertLessThan(650, $d);
    }

    public function testAcceptsRawLatLngAndIsZeroForAPointToItself(): void
    {
        $manila = Geo::findCoord('133900');
        $d = Geo::distanceKm(['lat' => $manila['lat'], 'lng' => $manila['lng']], '133900');
        $this->assertNotNull($d);
        $this->assertEqualsWithDelta(0.0, $d, 1e-5);
    }

    public function testReturnsNullWhenAPointCannotBeResolved(): void
    {
        $this->assertNull(Geo::distanceKm('133900', 'Nowhere'));
    }

    public function testNearestToACityIsItself(): void
    {
        $near = Geo::nearestCity('072217', 1);
        $this->assertSame('072217', $near[0]['cityMunCode']);
        $this->assertEqualsWithDelta(0.0, $near[0]['distanceKm'], 1e-5);
    }

    public function testNearestReturnsNResultsSortedByDistance(): void
    {
        $near = Geo::nearestCity('133900', 5);
        $this->assertCount(5, $near);
        for ($i = 1; $i < count($near); $i++) {
            $this->assertGreaterThanOrEqual($near[$i - 1]['distanceKm'], $near[$i]['distanceKm']);
        }
    }

    public function testWithinRadiusReturnsOnlyCitiesInsideTheRadius(): void
    {
        $within = Geo::withinRadiusKm('133900', 30); // ~Metro Manila + nearby
        $this->assertGreaterThan(5, count($within));
        foreach ($within as $c) {
            $this->assertLessThanOrEqual(30, $c['distanceKm']);
        }
    }

    public function testMetaCarriesProvenance(): void
    {
        $meta = Geo::meta();
        $this->assertArrayHasKey('source', $meta);
        $this->assertSame(1573, $meta['count']);
    }
}
