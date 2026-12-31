<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Topukhan\Geokit\Contracts\CircuitBreakerInterface;
use Topukhan\Geokit\Enums\CircuitState;
use Topukhan\Geokit\Facades\Geokit;
use Topukhan\Geokit\Tests\TestCase;

final class CacheAndCircuitBreakerTest extends TestCase
{
    #[Test]
    public function it_caches_responses_separates_keys_by_parameters_and_clears_only_geokit_namespace(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/search*' => Http::response([
                'results' => [
                    [
                        'formatted' => 'Dhaka, Bangladesh',
                        'lat' => 23.8103,
                        'lon' => 90.4125,
                        'city' => 'Dhaka',
                        'country_code' => 'bd',
                    ],
                ],
            ]),
        ]);

        Cache::store('array')->put('unrelated_app_key', 'must-survive', 3600);

        $first = Geokit::forward('Dhaka')->using('geoapify')->get();
        $second = Geokit::forward('  dhaka  ')->using('geoapify')->get();

        $this->assertFalse($first->cached);
        $this->assertTrue($second->cached);
        Http::assertSentCount(1);

        // Changing language must produce a distinct cache entry.
        $bn = Geokit::forward('Dhaka')->language('bn')->using('geoapify')->get();
        $this->assertFalse($bn->cached);
        Http::assertSentCount(2);

        // Clearing Geokit cache must invalidate Geokit entries without touching unrelated app cache.
        Geokit::clearCache();

        $this->assertSame('must-survive', Cache::store('array')->get('unrelated_app_key'));

        $afterClear = Geokit::forward('Dhaka')->using('geoapify')->get();
        $this->assertFalse($afterClear->cached);
        Http::assertSentCount(3);
    }

    #[Test]
    public function without_cache_bypasses_stored_entries(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/search*' => Http::response([
                'results' => [
                    [
                        'formatted' => 'Sylhet, Bangladesh',
                        'lat' => 24.8949,
                        'lon' => 91.8687,
                        'city' => 'Sylhet',
                        'country_code' => 'bd',
                    ],
                ],
            ]),
        ]);

        Geokit::forward('Sylhet')->using('geoapify')->get();
        $fresh = Geokit::forward('Sylhet')->using('geoapify')->withoutCache()->get();

        $this->assertFalse($fresh->cached);
        Http::assertSentCount(2);
    }

    #[Test]
    public function circuit_breaker_opens_on_rate_limit_skips_provider_and_recovers_after_reset(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/search*' => Http::sequence()
                ->push(['message' => 'Too many requests'], 429)
                ->push([
                    'results' => [
                        [
                            'formatted' => 'Chattogram, Bangladesh',
                            'lat' => 22.3569,
                            'lon' => 91.7832,
                            'city' => 'Chattogram',
                            'country_code' => 'bd',
                        ],
                    ],
                ], 200),
            'https://us1.locationiq.com/v1/search*' => Http::response([
                [
                    'lat' => '22.3569',
                    'lon' => '91.7832',
                    'display_name' => 'Chattogram, Bangladesh',
                    'address' => ['city' => 'Chattogram', 'country_code' => 'bd'],
                ],
            ]),
        ]);

        // First call triggers 429 on geoapify -> immediately opens circuit -> falls back to locationiq.
        $first = Geokit::forward('Chattogram')->withoutCache()->get();
        $this->assertTrue($first->usedFallback);
        $this->assertSame('locationiq', $first->first()?->provider);

        /** @var CircuitBreakerInterface $breaker */
        $breaker = $this->app->make(CircuitBreakerInterface::class);
        $this->assertSame(CircuitState::Open, $breaker->state('geoapify'));

        // Second call must skip geoapify entirely (only 1 new HTTP call to locationiq).
        $second = Geokit::forward('Chattogram')->withoutCache()->get();
        $this->assertSame('locationiq', $second->first()?->provider);
        Http::assertSentCount(3);

        // Reset circuit and verify geoapify serves again.
        Geokit::resetCircuit('geoapify');
        $this->assertSame(CircuitState::Closed, $breaker->state('geoapify'));

        $third = Geokit::forward('Chattogram')->withoutCache()->get();
        $this->assertSame('geoapify', $third->first()?->provider);
    }

    #[Test]
    public function validation_400_errors_do_not_trip_the_circuit_breaker(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/search*' => Http::response(['message' => 'Bad query'], 400),
        ]);

        $this->app['config']->set('geokit.circuit_breaker.failure_threshold', 1);

        Geokit::forward('???')->using('geoapify')->withoutCache()->get();

        /** @var CircuitBreakerInterface $breaker */
        $breaker = $this->app->make(CircuitBreakerInterface::class);
        $this->assertSame(CircuitState::Closed, $breaker->state('geoapify'));
    }

    #[Test]
    public function circuit_breaker_redacts_secrets_from_failure_reasons(): void
    {
        /** @var CircuitBreakerInterface $breaker */
        $breaker = $this->app->make(CircuitBreakerInterface::class);

        $breaker->recordFailure(
            'geoapify',
            'Failed calling https://api.geoapify.com/v1/geocode/search?text=Dhaka&apiKey=super-secret-123&limit=5',
            true,
        );

        $snapshot = $breaker->snapshot('geoapify');

        $this->assertNotNull($snapshot['last_failure']);
        $this->assertStringNotContainsString('super-secret-123', $snapshot['last_failure']);
        $this->assertStringContainsString('[REDACTED]', $snapshot['last_failure']);
    }
}
