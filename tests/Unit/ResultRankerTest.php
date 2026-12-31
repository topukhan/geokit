<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Services\ResultRanker;

final class ResultRankerTest extends TestCase
{
    #[Test]
    public function it_clusters_nearby_duplicates_merges_components_and_preserves_provenance(): void
    {
        $ranker = new ResultRanker(deduplicationDistanceMeters: 150.0);

        $geoapify = new GeocodeResult(
            provider: 'geoapify',
            formatted: 'Tongi, Gazipur, Dhaka, Bangladesh',
            lat: 23.8896,
            lng: 90.3961,
            components: [
                'city' => 'Tongi',
                'district' => 'Gazipur',
                'country' => 'Bangladesh',
                'country_code' => 'BD',
            ],
        );

        // ~45m away from geoapify result, with postcode missing in geoapify
        $locationiq = new GeocodeResult(
            provider: 'locationiq',
            formatted: 'Tongi, Dhaka Division, Bangladesh',
            lat: 23.8899,
            lng: 90.3964,
            components: [
                'city' => 'Tongi',
                'state' => 'Dhaka Division',
                'postcode' => '1710',
                'country' => 'Bangladesh',
                'country_code' => 'BD',
            ],
        );

        // Farther away distinct location (~15km)
        $distant = new GeocodeResult(
            provider: 'geoapify',
            formatted: 'Motijheel, Dhaka, Bangladesh',
            lat: 23.7330,
            lng: 90.4172,
            components: [
                'suburb' => 'Motijheel',
                'city' => 'Dhaka',
                'country' => 'Bangladesh',
                'country_code' => 'BD',
            ],
        );

        $ranked = $ranker->rank(
            results: [$distant, $locationiq, $geoapify],
            query: 'Tongi, Dhaka',
            providerWeights: ['geoapify' => 1.0, 'locationiq' => 0.9],
            contributingProviderCount: 2,
        );

        $this->assertCount(2, $ranked);

        $winner = $ranked[0];
        $this->assertSame('locationiq', $winner->provider);
        $this->assertEqualsCanonicalizing(['geoapify', 'locationiq'], $winner->sourceProviders);
        $this->assertSame('1710', $winner->components['postcode']);
        $this->assertSame('Gazipur', $winner->components['district']);
        $this->assertNotNull($winner->confidence);
        $this->assertNotNull($winner->confidenceBreakdown);
        $this->assertGreaterThan(0.0, $winner->confidenceBreakdown->agreement);
        $this->assertGreaterThan($ranked[1]->confidence ?? 0.0, $winner->confidence);
    }

    #[Test]
    public function it_can_disable_deduplication_when_distance_is_zero(): void
    {
        $ranker = new ResultRanker(deduplicationDistanceMeters: 0.0);

        $a = new GeocodeResult(provider: 'geoapify', formatted: 'Dhaka', lat: 23.8103, lng: 90.4125);
        $b = new GeocodeResult(provider: 'locationiq', formatted: 'Dhaka', lat: 23.8103, lng: 90.4125);

        $ranked = $ranker->rank([$a, $b], 'Dhaka', ['geoapify' => 1.0, 'locationiq' => 0.9], 2);

        $this->assertCount(2, $ranked);
    }

    #[Test]
    public function it_computes_accurate_haversine_distance(): void
    {
        $ranker = new ResultRanker;

        // ~111km per degree of latitude
        $distance = $ranker->distanceMeters(23.0, 90.0, 24.0, 90.0);

        $this->assertEqualsWithDelta(111195.0, $distance, 500.0);
    }
}
