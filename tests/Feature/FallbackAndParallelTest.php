<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Topukhan\Geokit\Enums\Operation;
use Topukhan\Geokit\Enums\Strategy;
use Topukhan\Geokit\Exceptions\AllProvidersFailedException;
use Topukhan\Geokit\Facades\Geokit;
use Topukhan\Geokit\Tests\TestCase;

final class FallbackAndParallelTest extends TestCase
{
    #[Test]
    public function fallback_stops_on_first_healthy_provider_and_respects_default_bd_country(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/search*' => Http::response([
                'results' => [
                    [
                        'formatted' => 'Tongi, Gazipur, Bangladesh',
                        'lat' => 23.8896,
                        'lon' => 90.3961,
                        'city' => 'Tongi',
                        'country_code' => 'bd',
                    ],
                ],
            ]),
        ]);

        $response = Geokit::search('Tongi, Dhaka');

        $this->assertTrue($response->hasResults());
        $this->assertFalse($response->usedFallback);
        $this->assertSame([], $response->failedProviders);
        $this->assertSame(Strategy::Fallback, $response->strategy);
        $this->assertSame('geoapify', $response->first()?->provider);

        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $r): bool => str_contains($r->url(), 'filter=countrycode%3Abd'));
    }

    #[Test]
    public function fallback_recovers_when_primary_fails_with_rate_limit_or_timeout(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/search*' => Http::response(['error' => 'quota exceeded'], 429),
            'https://us1.locationiq.com/v1/search*' => Http::response([
                [
                    'lat' => '23.8896',
                    'lon' => '90.3961',
                    'display_name' => 'Tongi, Dhaka, Bangladesh',
                    'address' => ['city' => 'Tongi', 'country_code' => 'bd'],
                ],
            ]),
        ]);

        $response = Geokit::forward('Tongi, Dhaka')->get();

        $this->assertTrue($response->hasResults());
        $this->assertTrue($response->usedFallback);
        $this->assertSame(['geoapify'], $response->failedProviders);
        $this->assertSame('locationiq', $response->first()?->provider);
        Http::assertSentCount(2);
    }

    #[Test]
    public function global_and_custom_country_overrides_work_unambiguously(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/search*' => Http::response([
                'results' => [
                    [
                        'formatted' => 'London, United Kingdom',
                        'lat' => 51.5074,
                        'lon' => -0.1278,
                        'city' => 'London',
                        'country_code' => 'gb',
                    ],
                ],
            ]),
        ]);

        $globalResponse = Geokit::forward('London')->global()->using('geoapify')->get();
        $this->assertTrue($globalResponse->hasResults());

        Http::assertSent(static fn (Request $r): bool => str_contains($r->url(), 'text=London')
            && ! str_contains($r->url(), 'filter=countrycode'));

        $customResponse = Geokit::forward('London')->country(['gb', 'us'])->using('geoapify')->withoutCache()->get();
        $this->assertTrue($customResponse->hasResults());

        Http::assertSent(static fn (Request $r): bool => str_contains($r->url(), 'filter=countrycode%3Agb%2Cus'));
    }

    #[Test]
    public function parallel_strategy_calls_poolable_providers_skips_public_nominatim_and_ranks_consensus_highest(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/search*' => Http::response([
                'results' => [
                    [
                        'formatted' => 'Tongi, Gazipur, Bangladesh',
                        'lat' => 23.8896,
                        'lon' => 90.3961,
                        'city' => 'Tongi',
                        'county' => 'Gazipur',
                        'country' => 'Bangladesh',
                        'country_code' => 'bd',
                    ],
                ],
            ]),
            'https://us1.locationiq.com/v1/search*' => Http::response([
                [
                    'lat' => '23.8898',
                    'lon' => '90.3962',
                    'display_name' => 'Tongi, Dhaka Division, Bangladesh',
                    'address' => [
                        'city' => 'Tongi',
                        'postcode' => '1710',
                        'state' => 'Dhaka Division',
                        'country' => 'Bangladesh',
                        'country_code' => 'bd',
                    ],
                ],
            ]),
        ]);

        $response = Geokit::forward('Tongi, Bangladesh')
            ->strategy(Strategy::Parallel)
            ->limit(5)
            ->get();

        $this->assertSame(Strategy::Parallel, $response->strategy);
        $this->assertCount(1, $response);

        $winner = $response->first();
        $this->assertNotNull($winner);
        $this->assertEqualsCanonicalizing(['geoapify', 'locationiq'], $winner->sourceProviders);
        $this->assertSame('1710', $winner->components['postcode']);
        $this->assertSame('Gazipur', $winner->components['district']);
        $this->assertNotNull($winner->confidenceBreakdown);
        $this->assertGreaterThan(0.0, $winner->confidenceBreakdown->agreement);

        // Public Nominatim must NOT be called during parallel pooling.
        Http::assertSentCount(2);
    }

    #[Test]
    public function it_throws_all_providers_failed_exception_when_throw_on_failure_is_enabled(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            '*' => static function (): never {
                throw new ConnectionException('Network timeout');
            },
        ]);

        $this->expectException(AllProvidersFailedException::class);

        Geokit::forward('Dhaka')
            ->using(['geoapify', 'locationiq'])
            ->throwOnFailure()
            ->get();
    }

    #[Test]
    public function reverse_and_autocomplete_fluent_queries_work_end_to_end(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/reverse*' => Http::response([
                'results' => [
                    [
                        'formatted' => 'Gulshan, Dhaka, Bangladesh',
                        'lat' => 23.7925,
                        'lon' => 90.4078,
                        'suburb' => 'Gulshan',
                        'city' => 'Dhaka',
                        'country_code' => 'bd',
                    ],
                ],
            ]),
            'https://api.geoapify.com/v1/geocode/autocomplete*' => Http::response([
                'results' => [
                    [
                        'formatted' => 'Gulshan 1, Dhaka, Bangladesh',
                        'lat' => 23.7808,
                        'lon' => 90.4169,
                        'suburb' => 'Gulshan',
                        'country_code' => 'bd',
                    ],
                ],
            ]),
        ]);

        $reverse = Geokit::reverse(23.7925, 90.4078)->using('geoapify')->get();
        $this->assertSame(Operation::Reverse, $reverse->operation);
        $this->assertSame('Gulshan, Dhaka, Bangladesh', $reverse->first()?->formatted);

        $auto = Geokit::autocomplete('Gulsh')->limit(3)->using('geoapify')->get();
        $this->assertSame(Operation::Autocomplete, $auto->operation);
        $this->assertSame('Gulshan 1, Dhaka, Bangladesh', $auto->first()?->formatted);
    }

    #[Test]
    public function empty_and_whitespace_queries_return_empty_response_without_http_calls(): void
    {
        Http::preventStrayRequests();

        $empty = Geokit::search('   ');

        $this->assertSame('', $empty->query);
        $this->assertFalse($empty->hasResults());
        Http::assertNothingSent();
    }
}
