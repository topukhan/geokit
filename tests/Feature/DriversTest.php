<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Topukhan\Geokit\Data\AutocompleteQuery;
use Topukhan\Geokit\Data\GeocodeQuery;
use Topukhan\Geokit\Data\ReverseGeocodeQuery;
use Topukhan\Geokit\Drivers\GeoapifyDriver;
use Topukhan\Geokit\Drivers\LocationIQDriver;
use Topukhan\Geokit\Drivers\NominatimDriver;
use Topukhan\Geokit\Exceptions\InvalidConfigurationException;
use Topukhan\Geokit\Exceptions\InvalidCredentialsException;
use Topukhan\Geokit\Exceptions\InvalidResponseException;
use Topukhan\Geokit\Exceptions\RateLimitExceededException;
use Topukhan\Geokit\Tests\TestCase;

final class DriversTest extends TestCase
{
    #[Test]
    public function geoapify_handles_forward_reverse_and_autocomplete_and_skips_incomplete_items(): void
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
                        'place_id' => 'geo-1',
                        'result_type' => 'city',
                        'rank' => ['confidence' => 0.92],
                    ],
                    [
                        // Missing 'lon' must be safely skipped without throwing.
                        'formatted' => 'Broken item',
                        'lat' => 23.5,
                    ],
                ],
            ]),
            'https://api.geoapify.com/v1/geocode/reverse*' => Http::response([
                'results' => [
                    [
                        'formatted' => 'Uttara, Dhaka, Bangladesh',
                        'lat' => 23.8759,
                        'lon' => 90.3795,
                        'suburb' => 'Uttara',
                        'city' => 'Dhaka',
                        'country_code' => 'bd',
                    ],
                ],
            ]),
            'https://api.geoapify.com/v1/geocode/autocomplete*' => Http::response([
                'results' => [
                    [
                        'formatted' => 'Dhanmondi, Dhaka, Bangladesh',
                        'lat' => 23.7461,
                        'lon' => 90.3742,
                        'suburb' => 'Dhanmondi',
                        'country_code' => 'bd',
                    ],
                ],
            ]),
        ]);

        $driver = new GeoapifyDriver(apiKey: 'secret-geoapify-key');

        $forward = $driver->forward(new GeocodeQuery(query: 'Tongi', maxResults: 5, countryCodes: ['bd'], language: 'en'));
        $this->assertCount(1, $forward);
        $this->assertSame('BD', $forward[0]->components['country_code']);
        $this->assertSame('geo-1', $forward[0]->placeId);
        $this->assertSame(0.92, $forward[0]->confidence);

        $reverse = $driver->reverse(new ReverseGeocodeQuery(23.8759, 90.3795, 1, 'en'));
        $this->assertCount(1, $reverse);
        $this->assertSame('Uttara', $reverse[0]->components['suburb']);

        $auto = $driver->autocomplete(new AutocompleteQuery('Dhan', 5, ['bd'], 'en'));
        $this->assertCount(1, $auto);
        $this->assertSame('Dhanmondi, Dhaka, Bangladesh', $auto[0]->formatted);

        Http::assertSent(static fn (Request $r): bool => str_contains($r->url(), 'filter=countrycode%3Abd')
            && str_contains($r->url(), 'lang=en'));
    }

    #[Test]
    public function geoapify_maps_auth_rate_limit_and_malformed_errors_without_leaking_api_key(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/search*' => Http::sequence()
                ->push(['message' => 'Invalid apiKey secret-key-xyz'], 401)
                ->push(['message' => 'Rate limit'], 429, ['Retry-After' => '120'])
                ->push('not-valid-json', 200),
        ]);

        $driver = new GeoapifyDriver(apiKey: 'secret-key-xyz');

        try {
            $driver->forward(new GeocodeQuery('Dhaka'));
            $this->fail('Expected InvalidCredentialsException');
        } catch (InvalidCredentialsException $e) {
            $this->assertStringNotContainsString('secret-key-xyz', $e->getMessage());
            $this->assertSame(401, $e->statusCode);
        }

        try {
            $driver->forward(new GeocodeQuery('Dhaka'));
            $this->fail('Expected RateLimitExceededException');
        } catch (RateLimitExceededException $e) {
            $this->assertSame(120, $e->retryAfterSeconds);
            $this->assertTrue($e->isRateLimit);
        }

        $this->expectException(InvalidResponseException::class);
        $driver->forward(new GeocodeQuery('Dhaka'));
    }

    #[Test]
    public function locationiq_supports_eu_region_handles_missing_address_and_treats_404_unable_to_geocode_as_empty(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://eu1.locationiq.com/v1/search*' => Http::sequence()
                ->push([
                    [
                        'place_id' => '999',
                        'lat' => '23.8103',
                        'lon' => '90.4125',
                        'display_name' => 'Dhaka, Bangladesh',
                        // Intentionally omit 'address' key to verify null-safety.
                    ],
                ], 200)
                ->push(['error' => 'Unable to geocode'], 404),
            'https://eu1.locationiq.com/v1/reverse*' => Http::response([
                'place_id' => '1001',
                'lat' => '23.8103',
                'lon' => '90.4125',
                'display_name' => 'Motijheel, Dhaka, Bangladesh',
                'address' => [
                    'suburb' => 'Motijheel',
                    'city' => 'Dhaka',
                    'country_code' => 'bd',
                ],
            ]),
        ]);

        $driver = new LocationIQDriver(apiKey: 'secret-liq', region: 'eu');

        $this->assertSame(172800, $driver->capabilities()->cachePolicy->maxTtlSeconds);

        $results = $driver->forward(new GeocodeQuery('Dhaka', 5, ['bd']));
        $this->assertCount(1, $results);
        $this->assertSame([], $results[0]->components);

        // HTTP 404 "Unable to geocode" must return empty array, not throw.
        $empty = $driver->forward(new GeocodeQuery('NonexistentPlaceXYZ', 5, ['bd']));
        $this->assertSame([], $empty);

        $reverse = $driver->reverse(new ReverseGeocodeQuery(23.8103, 90.4125));
        $this->assertCount(1, $reverse);
        $this->assertSame('BD', $reverse[0]->components['country_code']);
    }

    #[Test]
    public function locationiq_rejects_invalid_region(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        new LocationIQDriver(apiKey: 'test', region: 'ap');
    }

    #[Test]
    public function nominatim_sends_custom_user_agent_and_enforces_public_tos_capabilities(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://nominatim.openstreetmap.org/search*' => Http::response([
                [
                    'place_id' => 42,
                    'lat' => '23.8103',
                    'lon' => '90.4125',
                    'display_name' => 'Dhaka, Bangladesh',
                    'addresstype' => 'city',
                    'address' => [
                        'city' => 'Dhaka',
                        'country' => 'Bangladesh',
                        'country_code' => 'bd',
                    ],
                ],
            ]),
            'https://nominatim.openstreetmap.org/reverse*' => Http::response([
                'place_id' => 42,
                'lat' => '23.8103',
                'lon' => '90.4125',
                'display_name' => 'Dhaka, Bangladesh',
                'address' => [
                    'city' => 'Dhaka',
                    'country_code' => 'bd',
                ],
            ]),
        ]);

        $publicDriver = new NominatimDriver(
            timeout: 10,
            userAgent: 'MyApp/2.0 (ops@example.com)',
            hostResolver: static fn (string $host): array => ['130.117.76.9'],
        );

        $this->assertFalse($publicDriver->capabilities()->supportsParallel);
        $this->assertFalse($publicDriver->capabilities()->supportsAutocomplete);

        $results = $publicDriver->forward(new GeocodeQuery('Dhaka', 5, ['bd'], 'bn'));
        $this->assertCount(1, $results);
        $this->assertSame('BD', $results[0]->components['country_code']);

        $reverse = $publicDriver->reverse(new ReverseGeocodeQuery(23.8103, 90.4125, 1, 'en'));
        $this->assertCount(1, $reverse);

        Http::assertSent(static fn (Request $r): bool => $r->hasHeader('User-Agent', 'MyApp/2.0 (ops@example.com)')
            && str_contains($r->url(), 'countrycodes=bd'));

        // Self-hosted Nominatim enables parallel by default.
        $selfHosted = new NominatimDriver(
            timeout: 10,
            userAgent: 'MyApp/2.0',
            baseUrl: 'http://127.0.0.1:8080',
            allowPrivateBaseUrl: true,
        );
        $this->assertTrue($selfHosted->capabilities()->supportsParallel);
    }
}
