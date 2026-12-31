<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Topukhan\Geokit\Support\ConfigParser;

final class ConfigParserTest extends TestCase
{
    #[Test]
    public function it_parses_country_codes_unambiguously(): void
    {
        $this->assertSame(['bd'], ConfigParser::parseCountryCodes('bd'));
        $this->assertSame(['bd', 'in'], ConfigParser::parseCountryCodes('IN, bd, bd'));
        $this->assertSame(['gb', 'us'], ConfigParser::parseCountryCodes(['US', 'gb', 'invalid-code']));

        $this->assertNull(ConfigParser::parseCountryCodes(null));
        $this->assertNull(ConfigParser::parseCountryCodes('*'));
        $this->assertNull(ConfigParser::parseCountryCodes('global'));
        $this->assertNull(ConfigParser::parseCountryCodes('null'));
        $this->assertNull(ConfigParser::parseCountryCodes(''));
        $this->assertNull(ConfigParser::parseCountryCodes([]));
    }

    #[Test]
    public function it_parses_provider_lists(): void
    {
        $this->assertSame(['geoapify', 'locationiq'], ConfigParser::parseProviderList('Geoapify, locationiq, geoapify'));
        $this->assertSame(['nominatim'], ConfigParser::parseProviderList([' NOMINATIM ', '']));
    }
}
