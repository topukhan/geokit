<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Tests\Feature;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Topukhan\Geokit\Contracts\ForwardGeocoderInterface;
use Topukhan\Geokit\Data\GeocodeQuery;
use Topukhan\Geokit\Data\GeocodeResult;
use Topukhan\Geokit\Data\ProviderCapabilities;
use Topukhan\Geokit\Enums\CircuitState;
use Topukhan\Geokit\Enums\Strategy;
use Topukhan\Geokit\Events\GeocodingFailed;
use Topukhan\Geokit\Events\GeocodingRequested;
use Topukhan\Geokit\Events\GeocodingResolved;
use Topukhan\Geokit\Events\ProviderFailed;
use Topukhan\Geokit\Facades\Geokit;
use Topukhan\Geokit\Tests\TestCase;

final class ExtensibilityAndObservabilityTest extends TestCase
{
    #[Test]
    public function custom_driver_can_be_registered_without_extending_abstract_geocoder(): void
    {
        Geokit::extend('custom_local', static fn (): ForwardGeocoderInterface => new class implements ForwardGeocoderInterface
        {
            public function getName(): string
            {
                return 'custom_local';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function capabilities(): ProviderCapabilities
            {
                return new ProviderCapabilities(
                    supportsForward: true,
                    supportsReverse: false,
                    supportsAutocomplete: false,
                    supportsParallel: true,
                );
            }

            public function forward(GeocodeQuery $query): array
            {
                return [
                    new GeocodeResult(
                        provider: 'custom_local',
                        formatted: 'Custom Match: '.$query->query,
                        lat: 23.8103,
                        lng: 90.4125,
                        components: ['city' => 'Dhaka', 'country_code' => 'BD'],
                    ),
                ];
            }
        });

        $fallbackResponse = Geokit::forward('Banani')->using('custom_local')->get();
        $this->assertSame('custom_local', $fallbackResponse->first()?->provider);
        $this->assertSame('Custom Match: Banani', $fallbackResponse->first()?->formatted);

        $parallelResponse = Geokit::forward('Banani')
            ->using('custom_local')
            ->strategy(Strategy::Parallel)
            ->withoutCache()
            ->get();
        $this->assertSame('custom_local', $parallelResponse->first()?->provider);
    }

    #[Test]
    public function health_report_and_artisan_commands_work_cleanly_without_exposing_keys(): void
    {
        $this->app['config']->set('geokit.providers.geoapify.api_key', 'super-secret-geoapify');
        $this->app['config']->set('geokit.providers.locationiq.api_key', null);
        Geokit::forgetDrivers();

        $health = Geokit::health();

        $this->assertArrayHasKey('geoapify', $health);
        $this->assertArrayHasKey('locationiq', $health);
        $this->assertArrayHasKey('nominatim', $health);

        $this->assertTrue($health['geoapify']->configured);
        $this->assertTrue($health['geoapify']->available);
        $this->assertSame(CircuitState::Closed, $health['geoapify']->circuitState);

        $this->assertFalse($health['locationiq']->configured);
        $this->assertFalse($health['locationiq']->available);

        $encoded = json_encode($health, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('super-secret-geoapify', $encoded);

        $this->artisan('geokit:health')->assertSuccessful();
        $this->artisan('geokit:health', ['--json' => true])->assertSuccessful();
        $this->artisan('geokit:cache-clear')->assertSuccessful();
    }

    #[Test]
    public function lifecycle_events_are_dispatched_on_success_and_failure(): void
    {
        Event::fake();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/v1/geocode/search*' => Http::response(['message' => 'error'], 500),
            'https://us1.locationiq.com/v1/search*' => Http::response(['message' => 'error'], 500),
        ]);

        Geokit::forward('Mirpur')->using(['geoapify', 'locationiq'])->withoutCache()->get();

        Event::assertDispatched(GeocodingRequested::class);
        Event::assertDispatched(ProviderFailed::class, 2);
        Event::assertDispatched(GeocodingFailed::class);
        Event::assertDispatched(GeocodingResolved::class);
    }
}
