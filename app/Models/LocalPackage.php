<?php

namespace App\Models;

use App\Services\RegionalLocationService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LocalPackage extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'duration_hours' => 'integer',
        'included_km' => 'integer',
        'sedan_fare' => 'float',
        'suv_fare' => 'float',
        'car_fares' => 'array',
        'extra_km_rate' => 'float',
        'extra_hour_rate' => 'float',
        'is_active' => 'boolean',
    ];

    /**
     * Whether this package applies across all cities.
     */
    public function isAllCities(): bool
    {
        $raw = strtolower(trim((string) ($this->city ?? '')));

        return $raw === '' || in_array($raw, ['all', 'all cities', 'all city', 'any', 'any city', 'everywhere', '*'], true);
    }

    /**
     * Primary city configured on this package when scoped to specific city/cities.
     */
    public function defaultCityName(): ?string
    {
        if ($this->isAllCities()) {
            return null;
        }

        $rawCities = preg_split('/[,\/|;]+/', (string) $this->city) ?: [];
        foreach ($rawCities as $token) {
            $clean = trim((string) $token);
            if ($clean !== '') {
                return $clean;
            }
        }

        return null;
    }

    /**
     * Whether this package is eligible for the given city input.
     */
    public function matchesCity(?string $city): bool
    {
        if ($this->isAllCities()) {
            return true;
        }

        $target = trim((string) ($city ?? ''));
        if ($target === '') {
            return false;
        }

        $targetVariants = self::expandCityTokens($target);
        $rawCities = preg_split('/[,\/|;]+/', (string) $this->city) ?: [];

        foreach ($rawCities as $token) {
            $token = trim((string) $token);
            if ($token === '') {
                continue;
            }
            $tokenVariants = self::expandCityTokens($token);
            if (array_intersect($targetVariants, $tokenVariants) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Format the user-facing dropdown label including included KM when omitted from the name.
     */
    public function displayLabel(): string
    {
        $name = trim((string) ($this->name ?? ''));
        $km = (int) ($this->included_km ?? 0);

        if ($km > 0 && preg_match('/\bkm\b/i', $name) !== 1) {
            return "{$name} ({$km} KM)";
        }

        return $name;
    }

    /**
     * Base display fare for the package dropdown, preferring the configured car type fare when present.
     */
    public function displayBaseFare(): float
    {
        $carKey = strtolower(trim((string) ($this->default_car_type ?? '')));
        if ($carKey !== '' && is_array($this->car_fares) && isset($this->car_fares[$carKey]) && (float) $this->car_fares[$carKey] > 0) {
            return (float) $this->car_fares[$carKey];
        }

        if ($carKey === 'suv' && (float) $this->suv_fare > 0) {
            return (float) $this->suv_fare;
        }

        return (float) $this->sedan_fare;
    }

    /**
     * @return list<string>
     */
    private static function expandCityTokens(string $raw): array
    {
        $clean = trim(explode(',', $raw)[0]);
        $withoutParen = trim((string) preg_replace('/\([^)]*\)/', '', $clean));
        $candidates = RegionalLocationService::normalizeAliases($clean);

        if ($withoutParen !== '' && $withoutParen !== $clean) {
            $candidates = array_merge($candidates, RegionalLocationService::normalizeAliases($withoutParen));
        }

        $normalized = [];
        foreach ($candidates as $variant) {
            $lower = strtolower(trim((string) $variant));
            if ($lower !== '') {
                $normalized[] = $lower;
            }
            $slug = preg_replace('/[^a-z0-9]/', '', $lower) ?? '';
            if ($slug !== '') {
                $normalized[] = $slug;
            }
        }

        return array_values(array_unique($normalized));
    }
}
