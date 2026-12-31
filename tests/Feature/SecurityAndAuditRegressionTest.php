<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Topukhan\Geokit\Contracts\CircuitBreakerInterface;
use Topukhan\Geokit\Contracts\ForwardGeocoderInterface;
use Topukhan\Geokit\Data\GeocodeQuery;
use Topukhan\Geokit\Data\GeocodeResponse;
use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Data\ProviderCapabilities;
use Topukhan\Geokit\Data\ReverseGeocodeQuery;
use Topukhan\Geokit\Drivers\LocationIQDriver;
use Topukhan\Geokit\Drivers\NominatimDriver;
use Topukhan\Geokit\Enums\CircuitState;
use Topukhan\Geokit\Events\ProviderFailed;
use Topukhan\Geokit\Exceptions\AllProvidersFailedException;
use Topukhan\Geokit\Exceptions\InvalidConfigurationException;
use Topukhan\Geokit\Exceptions\InvalidCredentialsException;
use Topukhan\Geokit\Exceptions\ProviderTimeoutException;
use Topukhan\Geokit\Exceptions\RateLimitExceededException;
use Topukhan\Geokit\Facades\Geokit;
use Topukhan\Geokit\Services\ResultRanker;
use Topukhan\Geokit\Support\ConfigParser;
use Topukhan\Geokit\Support\SecretRedactor;
use Topukhan\Geokit\Tests\TestCase;

final class SecurityAndAuditRegressionTest extends TestCase
{
    #[Test]
    public function secret_redactor_masks_raw_encoded_header_and_json_credentials(): void
    {
        $raw = 'Error calling https://api.geoapify.com/v1/geocode/search?apiKey=secret123&text=Dhaka '
            .'%26key%3Dencoded456 Authorization: Bearer tok789 "token": "json000"';

        $redacted = SecretRedactor::redact($raw, 500);

        $this->assertStringNotContainsString('secret123', $redacted);
        $this->assertStringNotContainsString('encoded456', $redacted);
        $this->assertStringNotContainsString('tok789', $redacted);
        $this->assertStringNotContainsString('json000', $redacted);
    }

    #[Test]
    public function transport_exceptions_do_not_attach_unsanitized_previous_chains_or_leak_secrets_in_events(): void
    {
        Event::fake();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/search*' => static function (): never {
                throw new ConnectionException('cURL error 28: https://api.geoapify.com/v1/geocode/search?apiKey=leak-me-999');
            },
        ]);

        try {
            Geokit::driver('geoapify')->forward(new GeocodeQuery('Dhaka'));
            $this->fail('Expected ProviderTimeoutException');
        } catch (ProviderTimeoutException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('leak-me-999', (string) $e);
        }

        // Custom driver throwing an unsanitized exception must be redacted in events and AllProvidersFailedException.
        Geokit::extend('leaky_custom', static fn (): ForwardGeocoderInterface => new class implements ForwardGeocoderInterface
        {
            public function getName(): string
            {
                return 'leaky_custom';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function capabilities(): ProviderCapabilities
            {
                return new ProviderCapabilities;
            }

            public function forward(GeocodeQuery $query): array
            {
                throw new \RuntimeException('Upstream failed: https://example.com?apiKey=secret-custom-42');
            }
        });

        try {
            Geokit::forward('Dhaka')->using('leaky_custom')->throwOnFailure()->get();
            $this->fail('Expected AllProvidersFailedException');
        } catch (AllProvidersFailedException $e) {
            $this->assertStringNotContainsString('secret-custom-42', $e->errors['leaky_custom']);
            $this->assertStringContainsString('[REDACTED]', $e->errors['leaky_custom']);
        }

        Event::assertDispatched(ProviderFailed::class, static fn (ProviderFailed $event): bool => $event->provider === 'leaky_custom'
            && ! str_contains($event->reason, 'secret-custom-42')
            && str_contains($event->reason, '[REDACTED]'));
    }

    #[Test]
    public function unconfigured_providers_are_skipped_without_marking_used_fallback_or_failed_providers(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://nominatim.openstreetmap.org/search*' => Http::response([
                [
                    'place_id' => 1,
                    'lat' => '23.8103',
                    'lon' => '90.4125',
                    'display_name' => 'Dhaka, Bangladesh',
                    'address' => ['city' => 'Dhaka', 'country_code' => 'bd'],
                ],
            ]),
        ]);

        $this->app['config']->set('geokit.providers.geoapify.api_key', null);
        $this->app['config']->set('geokit.providers.locationiq.api_key', null);
        Geokit::forgetDrivers();

        $response = Geokit::search('Dhaka');

        $this->assertTrue($response->hasResults());
        $this->assertFalse($response->usedFallback);
        $this->assertSame([], $response->failedProviders);
        $this->assertSame(['geoapify', 'locationiq'], $response->metadata['skipped_providers']);
        $this->assertSame(['nominatim'], $response->metadata['providers_attempted']);
    }

    #[Test]
    public function query_options_are_included_in_cache_key_preventing_collisions(): void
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

        $first = Geokit::forward('Dhaka')->using('geoapify')->withOptions(['bias' => 'east'])->get();
        $second = Geokit::forward('Dhaka')->using('geoapify')->withOptions(['bias' => 'west'])->get();

        $this->assertFalse($first->cached);
        $this->assertFalse($second->cached);
        Http::assertSentCount(2);
    }

    #[Test]
    public function degraded_fallback_responses_are_not_cached_for_full_ttl(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/search*' => Http::sequence()
                ->push(['message' => 'server error'], 500)
                ->push([
                    'results' => [
                        [
                            'formatted' => 'Dhaka, Bangladesh',
                            'lat' => 23.8103,
                            'lon' => 90.4125,
                            'city' => 'Dhaka',
                            'country_code' => 'bd',
                        ],
                    ],
                ], 200),
            'https://us1.locationiq.com/v1/search*' => Http::response([
                [
                    'lat' => '23.8103',
                    'lon' => '90.4125',
                    'display_name' => 'Dhaka, Bangladesh',
                    'address' => ['city' => 'Dhaka', 'country_code' => 'bd'],
                ],
            ]),
        ]);

        // failure_threshold=3 so 1 transient 500 does not open the circuit; fallback succeeds via locationiq.
        $first = Geokit::forward('Dhaka')->get();
        $this->assertTrue($first->usedFallback);
        $this->assertSame('locationiq', $first->first()?->provider);

        // Next request must NOT serve cached degraded fallback; geoapify recovers and serves directly.
        $second = Geokit::forward('Dhaka')->get();
        $this->assertFalse($second->cached);
        $this->assertFalse($second->usedFallback);
        $this->assertSame('geoapify', $second->first()?->provider);
    }

    #[Test]
    public function trailing_commas_in_country_codes_do_not_disable_filtering(): void
    {
        $this->assertSame(['bd'], ConfigParser::parseCountryCodes('bd,'));
        $this->assertSame(['bd', 'in'], ConfigParser::parseCountryCodes('bd, , in,'));
    }

    #[Test]
    public function same_provider_distinct_nearby_results_are_not_collapsed_and_fallback_confidence_normalizes_above_070(): void
    {
        $ranker = new ResultRanker(deduplicationDistanceMeters: 150.0);

        $shopA = new GeocodeResult(
            provider: 'geoapify',
            formatted: 'House 10, Road 5, Dhanmondi, Dhaka, Bangladesh',
            lat: 23.74610,
            lng: 90.37420,
            components: [
                'house_number' => '10',
                'street' => 'Road 5',
                'suburb' => 'Dhanmondi',
                'city' => 'Dhaka',
                'district' => 'Dhaka',
                'state' => 'Dhaka Division',
                'postcode' => '1205',
                'country' => 'Bangladesh',
                'country_code' => 'BD',
            ],
        );

        $shopB = new GeocodeResult(
            provider: 'geoapify',
            formatted: 'House 12, Road 5, Dhanmondi, Dhaka, Bangladesh',
            lat: 23.74620,
            lng: 90.37430,
            components: ['house_number' => '12', 'street' => 'Road 5', 'city' => 'Dhaka', 'country_code' => 'BD'],
        );

        $ranked = $ranker->rank(
            results: [$shopA, $shopB],
            query: 'Road 5, Dhanmondi, Dhaka',
            providerWeights: ['geoapify' => 1.0],
            contributingProviderCount: 1,
        );

        $this->assertCount(2, $ranked);
        $this->assertGreaterThan(0.9, $ranked[0]->confidence ?? 0.0);
    }

    #[Test]
    public function http_200_json_error_payload_throws_typed_exception_in_locationiq_and_nominatim(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://us1.locationiq.com/v1/search*' => Http::response(['error' => 'Invalid key'], 200),
            'https://nominatim.openstreetmap.org/search*' => Http::response(['error' => 'Rate limited'], 200),
        ]);

        $liq = new LocationIQDriver(apiKey: 'bad-key');
        try {
            $liq->forward(new GeocodeQuery('Dhaka'));
            $this->fail('Expected InvalidCredentialsException');
        } catch (InvalidCredentialsException) {
            $this->addToAssertionCount(1);
        }

        $nom = new NominatimDriver(hostResolver: static fn (): array => ['130.117.76.9']);
        $this->expectException(RateLimitExceededException::class);
        $nom->forward(new GeocodeQuery('Dhaka'));
    }

    #[Test]
    public function health_reports_misconfigured_provider_gracefully_without_crashing(): void
    {
        $this->app['config']->set('geokit.providers.locationiq.region', 'invalid-region');
        Geokit::forgetDrivers();

        $health = Geokit::health();

        $this->assertArrayHasKey('locationiq', $health);
        $this->assertFalse($health['locationiq']->configured);
        $this->assertFalse($health['locationiq']->available);
        $this->assertNotNull($health['locationiq']->lastFailure);
    }

    #[Test]
    public function empty_using_provider_list_throws_invalid_configuration_exception(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        Geokit::forward('Dhaka')->using('')->get();
    }

    #[Test]
    public function reverse_query_rejects_nan_and_normalizes_negative_zero_cache_bucket(): void
    {
        $nearZero = new ReverseGeocodeQuery(-0.000001, -0.000001);
        $this->assertSame('0.00000,0.00000', $nearZero->cacheBucketKey());

        $this->expectException(InvalidConfigurationException::class);
        new ReverseGeocodeQuery(NAN, 90.0);
    }

    #[Test]
    public function corrupted_cache_payload_deserializes_safely_without_type_errors(): void
    {
        $restored = GeocodeResponse::fromArray([
            'query' => ['corrupted'],
            'results' => [
                [
                    'provider' => ['bad'],
                    'formatted' => 12345,
                    'lat' => ['bad'],
                    'lng' => null,
                ],
            ],
        ]);

        $this->assertSame('', $restored->query);
        $this->assertSame(0.0, $restored->first()?->lat);
    }

    #[Test]
    public function circuit_breaker_preserves_longer_rate_limit_cooldown_on_subsequent_non_rate_limit_failure(): void
    {
        /** @var CircuitBreakerInterface $breaker */
        $breaker = $this->app->make(CircuitBreakerInterface::class);

        $breaker->recordFailure('geoapify', 'Rate limited', isRateLimit: true, retryAfterSeconds: 600);
        $breaker->recordFailure('geoapify', 'In-flight 500', isRateLimit: false);

        $this->assertSame(CircuitState::Open, $breaker->state('geoapify'));
        $this->assertFalse($breaker->allowRequest('geoapify'));
    }

    #[Test]
    public function nominatim_public_instance_detection_uses_exact_host_match(): void
    {
        $spoofed = new NominatimDriver(
            baseUrl: 'https://nominatim.openstreetmap.org.example.com',
            hostResolver: static fn (): array => ['93.184.216.34'],
        );

        // Not the real public OSM host, so treated as self-hosted custom instance.
        $this->assertTrue($spoofed->capabilities()->supportsParallel);
    }
}
