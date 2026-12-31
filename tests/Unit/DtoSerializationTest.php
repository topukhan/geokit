<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Topukhan\Geokit\Data\ConfidenceBreakdown;
use Topukhan\Geokit\Data\GeocodeResponse;
use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Data\ReverseGeocodeQuery;
use Topukhan\Geokit\Enums\Operation;
use Topukhan\Geokit\Enums\Strategy;
use Topukhan\Geokit\Exceptions\InvalidConfigurationException;

final class DtoSerializationTest extends TestCase
{
    #[Test]
    public function it_serializes_and_deserializes_geocode_response_cleanly(): void
    {
        $result = new GeocodeResult(
            provider: 'geoapify',
            formatted: 'Dhanmondi, Dhaka, Bangladesh',
            lat: 23.7461,
            lng: 90.3742,
            components: ['suburb' => 'Dhanmondi', 'city' => 'Dhaka', 'country_code' => 'BD'],
            placeId: 'place-123',
            resultType: 'suburb',
            confidence: 0.88,
            confidenceBreakdown: new ConfidenceBreakdown(0.88, 0.30, 0.25, 0.20, 0.13),
            sourceProviders: ['geoapify', 'locationiq'],
            attribution: 'Powered by Geoapify',
            retrievedAt: '2026-12-31T12:00:00+00:00',
        );

        $response = new GeocodeResponse(
            query: 'Dhanmondi, Dhaka',
            results: [$result],
            usedFallback: false,
            failedProviders: [],
            operation: Operation::Forward,
            strategy: Strategy::Parallel,
            cached: false,
            metadata: ['providers_succeeded' => ['geoapify', 'locationiq']],
        );

        $decoded = json_decode($response->toJson(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        $restored = GeocodeResponse::fromArray($decoded);

        $this->assertSame($response->query, $restored->query);
        $this->assertSame(Operation::Forward, $restored->operation);
        $this->assertSame(Strategy::Parallel, $restored->strategy);
        $this->assertCount(1, $restored);
        $this->assertSame('place-123', $restored->first()?->placeId);
        $this->assertSame(['geoapify', 'locationiq'], $restored->first()?->sourceProviders);
        $this->assertSame(0.88, $restored->first()?->confidenceBreakdown?->total);
    }

    #[Test]
    public function it_rejects_out_of_range_reverse_latitude(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        new ReverseGeocodeQuery(95.0, 90.0);
    }

    #[Test]
    public function it_rejects_out_of_range_reverse_longitude(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        new ReverseGeocodeQuery(23.8, 181.5);
    }
}
