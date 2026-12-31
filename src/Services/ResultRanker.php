<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Services;

use Topukhan\Geokit\Data\ConfidenceBreakdown;
use Topukhan\Geokit\Data\GeocodeResult;

final class ResultRanker
{
    private const EARTH_RADIUS_METERS = 6371000.0;

    /** @var list<string> */
    private const COMPLETENESS_KEYS = [
        'house_number',
        'street',
        'suburb',
        'city',
        'district',
        'state',
        'postcode',
        'country',
        'country_code',
    ];

    public function __construct(
        private readonly float $deduplicationDistanceMeters = 150.0,
        private readonly float $agreementWeight = 0.30,
        private readonly float $completenessWeight = 0.30,
        private readonly float $relevanceWeight = 0.25,
        private readonly float $providerWeight = 0.15,
    ) {}

    /**
     * Cluster nearby duplicates across providers, preserve provenance, score deterministically, and sort best-first.
     *
     * @param  list<GeocodeResult>  $results
     * @param  array<string, float>  $providerWeights
     * @return list<GeocodeResult>
     */
    public function rank(
        array $results,
        string $query,
        array $providerWeights = [],
        int $contributingProviderCount = 1,
        bool $isCoordinateQuery = false,
    ): array {
        if ($results === []) {
            return [];
        }

        $clusters = $this->clusterResults($results, $contributingProviderCount);
        $queryTokens = $isCoordinateQuery ? [] : $this->tokenize($query);

        // Exclude agreementWeight from normalization when only a single provider contributed
        // so fallback results can normalize across [0.0, 1.0] instead of capping at 0.70.
        $effectiveAgreementWeight = $contributingProviderCount > 1 ? $this->agreementWeight : 0.0;
        $weightSum = $effectiveAgreementWeight + $this->completenessWeight + $this->relevanceWeight + $this->providerWeight;
        $normFactor = $weightSum > 0.0 ? $weightSum : 1.0;

        $ranked = [];

        foreach ($clusters as $cluster) {
            $primary = $this->selectPrimary($cluster, $queryTokens, $providerWeights, $isCoordinateQuery);
            $mergedComponents = $primary->components;
            $sourceProviders = $primary->sourceProviders;

            foreach ($cluster as $candidate) {
                foreach ($candidate->sourceProviders as $source) {
                    $sourceProviders[] = $source;
                }

                foreach ($candidate->components as $key => $value) {
                    if (trim($mergedComponents[$key] ?? '') === '' && trim($value) !== '') {
                        $mergedComponents[$key] = trim($value);
                    }
                }
            }

            $uniqueSources = array_values(array_unique($sourceProviders));

            $agreementScore = $contributingProviderCount > 1
                ? min(1.0, (count($uniqueSources) - 1) / max(1, $contributingProviderCount - 1))
                : 0.0;

            $completenessScore = $this->completenessScore($primary->formatted, $mergedComponents);
            $relevanceScore = $isCoordinateQuery
                ? (trim($primary->formatted) !== '' ? 1.0 : 0.0)
                : $this->relevanceScore($queryTokens, $primary->formatted, $mergedComponents);
            $provScore = max(0.0, min(1.0, $providerWeights[$primary->provider] ?? 0.5));

            $weightedAgreement = ($agreementScore * $effectiveAgreementWeight) / $normFactor;
            $weightedCompleteness = ($completenessScore * $this->completenessWeight) / $normFactor;
            $weightedRelevance = ($relevanceScore * $this->relevanceWeight) / $normFactor;
            $weightedProvider = ($provScore * $this->providerWeight) / $normFactor;

            $total = round(
                min(1.0, $weightedAgreement + $weightedCompleteness + $weightedRelevance + $weightedProvider),
                4
            );

            $breakdown = new ConfidenceBreakdown(
                total: $total,
                agreement: round($weightedAgreement, 4),
                completeness: round($weightedCompleteness, 4),
                relevance: round($weightedRelevance, 4),
                providerWeight: round($weightedProvider, 4),
            );

            $ranked[] = $primary->withRanking(
                confidence: $total,
                breakdown: $breakdown,
                sourceProviders: $uniqueSources,
                components: $mergedComponents,
            );
        }

        usort($ranked, static function (GeocodeResult $a, GeocodeResult $b) use ($providerWeights): int {
            $scoreDiff = ($b->confidence ?? 0.0) <=> ($a->confidence ?? 0.0);
            if ($scoreDiff !== 0) {
                return $scoreDiff;
            }

            $weightDiff = ($providerWeights[$b->provider] ?? 0.5) <=> ($providerWeights[$a->provider] ?? 0.5);
            if ($weightDiff !== 0) {
                return $weightDiff;
            }

            $formattedDiff = strcmp($a->formatted, $b->formatted);
            if ($formattedDiff !== 0) {
                return $formattedDiff;
            }

            $providerDiff = strcmp($a->provider, $b->provider);
            if ($providerDiff !== 0) {
                return $providerDiff;
            }

            $latDiff = $a->lat <=> $b->lat;
            if ($latDiff !== 0) {
                return $latDiff;
            }

            return $a->lng <=> $b->lng;
        });

        return $ranked;
    }

    /**
     * Compute Haversine distance in meters between two WGS84 points.
     */
    public function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $latDelta = deg2rad($lat2 - $lat1);
        $lngDelta = deg2rad($lng2 - $lng1);

        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * (sin($lngDelta / 2) ** 2);

        $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));

        return self::EARTH_RADIUS_METERS * $c;
    }

    /**
     * Cluster nearby results across distinct providers without collapsing distinct nearby POIs from the same provider.
     *
     * @param  list<GeocodeResult>  $results
     * @return list<list<GeocodeResult>>
     */
    private function clusterResults(array $results, int $contributingProviderCount): array
    {
        if ($this->deduplicationDistanceMeters <= 0.0) {
            return array_map(static fn (GeocodeResult $r): array => [$r], $results);
        }

        /** @var list<list<GeocodeResult>> $clusters */
        $clusters = [];

        foreach ($results as $result) {
            $matchedIndex = null;

            foreach ($clusters as $index => $cluster) {
                $anchor = $cluster[0];
                $sameProvider = $this->clusterContainsProvider($cluster, $result->provider);

                // Never merge distinct nearby locations from the same provider unless they are exact duplicates.
                if ($sameProvider || $contributingProviderCount <= 1) {
                    if ($this->isExactDuplicate($anchor, $result)) {
                        $matchedIndex = $index;
                        break;
                    }

                    continue;
                }

                if ($this->distanceMeters($anchor->lat, $anchor->lng, $result->lat, $result->lng) <= $this->deduplicationDistanceMeters) {
                    $matchedIndex = $index;
                    break;
                }
            }

            if ($matchedIndex !== null) {
                $clusters[$matchedIndex][] = $result;
            } else {
                $clusters[] = [$result];
            }
        }

        return $clusters;
    }

    /**
     * @param  list<GeocodeResult>  $cluster
     */
    private function clusterContainsProvider(array $cluster, string $provider): bool
    {
        foreach ($cluster as $item) {
            if ($item->provider === $provider) {
                return true;
            }
        }

        return false;
    }

    private function isExactDuplicate(GeocodeResult $a, GeocodeResult $b): bool
    {
        return abs($a->lat - $b->lat) < 0.00001
            && abs($a->lng - $b->lng) < 0.00001
            && mb_strtolower(trim($a->formatted)) === mb_strtolower(trim($b->formatted));
    }

    /**
     * @param  list<GeocodeResult>  $cluster
     * @param  list<string>  $queryTokens
     * @param  array<string, float>  $providerWeights
     */
    private function selectPrimary(
        array $cluster,
        array $queryTokens,
        array $providerWeights,
        bool $isCoordinateQuery,
    ): GeocodeResult {
        $best = $cluster[0];
        $bestScore = -1.0;

        $subSum = $this->completenessWeight + $this->relevanceWeight + $this->providerWeight;
        $norm = $subSum > 0.0 ? $subSum : 1.0;

        foreach ($cluster as $candidate) {
            $comp = $this->completenessScore($candidate->formatted, $candidate->components);
            $rel = $isCoordinateQuery
                ? (trim($candidate->formatted) !== '' ? 1.0 : 0.0)
                : $this->relevanceScore($queryTokens, $candidate->formatted, $candidate->components);
            $prov = max(0.0, min(1.0, $providerWeights[$candidate->provider] ?? 0.5));

            $score = (($comp * $this->completenessWeight) + ($rel * $this->relevanceWeight) + ($prov * $this->providerWeight)) / $norm;

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * @param  array<string, string>  $components
     */
    private function completenessScore(string $formatted, array $components): float
    {
        $totalSlots = count(self::COMPLETENESS_KEYS) + 1;
        $filled = trim($formatted) !== '' ? 1 : 0;

        foreach (self::COMPLETENESS_KEYS as $key) {
            if (isset($components[$key]) && trim($components[$key]) !== '') {
                $filled++;
            }
        }

        return $filled / $totalSlots;
    }

    /**
     * @param  list<string>  $queryTokens
     * @param  array<string, string>  $components
     */
    private function relevanceScore(array $queryTokens, string $formatted, array $components): float
    {
        if ($queryTokens === []) {
            return trim($formatted) !== '' ? 1.0 : 0.0;
        }

        $haystack = mb_strtolower($formatted.' '.implode(' ', $components));
        $matched = 0;

        foreach ($queryTokens as $token) {
            if (str_contains($haystack, $token)) {
                $matched++;
            }
        }

        return $matched / count($queryTokens);
    }

    /**
     * @return list<string>
     */
    private function tokenize(string $text): array
    {
        $parts = preg_split('/[\s,;|\/\-]+/u', mb_strtolower(trim($text)));

        if (! is_array($parts)) {
            return [];
        }

        $tokens = [];
        $fallbackSingleChar = [];

        foreach ($parts as $part) {
            $len = mb_strlen($part);
            if ($len >= 2) {
                $tokens[] = $part;
            } elseif ($len === 1) {
                $fallbackSingleChar[] = $part;
            }
        }

        return array_values(array_unique($tokens !== [] ? $tokens : $fallbackSingleChar));
    }
}
