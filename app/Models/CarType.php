<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

class CarType extends Model
{
    use HasFactory;

    /**
     * Built-in fallback fleet classes used when the car_types table is empty.
     *
     * @var array<string, string>
     */
    public const LEGACY_CATEGORIES = [
        'sedan' => 'Comfort Sedan',
        'prime' => 'Prime Sedan',
        'suv' => 'SUV',
        'luxury' => 'Luxury',
        'sleeper_van' => 'Sleeper Van',
    ];

    protected $guarded = [];

    protected $casts = [
        'rate_per_km' => 'float',
        'extra_km_rate' => 'float',
        'base_fare_min' => 'float',
        'order_index' => 'integer',
        'is_active' => 'boolean',
    ];

    public function bookingTypeRates()
    {
        return $this->hasMany(BookingTypeCarRate::class, 'car_type_id');
    }

    /**
     * Scope for active car types ordered by order_index.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('order_index');
    }

    /**
     * Active car types ordered deterministically for dropdown selectors.
     *
     * @return Collection<int, self>
     */
    public static function activeForDropdown(): Collection
    {
        try {
            if (! Schema::hasTable('car_types')) {
                return collect();
            }

            return self::query()
                ->where('is_active', true)
                ->orderBy('order_index')
                ->orderBy('id')
                ->get();
        } catch (\Throwable) {
            return collect();
        }
    }

    /**
     * Ordered [category_key => label] options for active fleet selection dropdowns.
     * Falls back to LEGACY_CATEGORIES only when no CarType records exist at all.
     *
     * @return array<string, string>
     */
    public static function dropdownOptions(?Collection $carTypes = null): array
    {
        try {
            if ($carTypes === null) {
                if (! Schema::hasTable('car_types')) {
                    return self::LEGACY_CATEGORIES;
                }

                $allRows = self::query()
                    ->orderBy('order_index')
                    ->orderBy('id')
                    ->get(['category_key', 'name', 'is_active']);

                if ($allRows->isEmpty()) {
                    return self::LEGACY_CATEGORIES;
                }

                $carTypes = $allRows->filter(fn (self $ct) => (bool) $ct->is_active);
            } elseif ($carTypes->isEmpty()) {
                return self::LEGACY_CATEGORIES;
            } else {
                $carTypes = $carTypes->filter(fn ($ct) => (bool) ($ct->is_active ?? true));
            }
        } catch (\Throwable) {
            return self::LEGACY_CATEGORIES;
        }

        $options = [];
        foreach ($carTypes as $ct) {
            $key = strtolower(trim((string) ($ct->category_key ?? '')));
            if ($key === '' || isset($options[$key])) {
                continue;
            }
            $label = trim((string) ($ct->name ?? ''));
            $options[$key] = $label !== '' ? $label : ucfirst($key);
        }

        return $options;
    }

    /**
     * Allowed fleet_category keys for validation.
     *
     * Includes active car_types keys (or all car_types keys when $includeInactive is true)
     * plus legacy compatibility keys that are not explicitly deactivated in car_types.
     *
     * @return list<string>
     */
    public static function allowedCategoryKeys(bool $includeInactive = false): array
    {
        $legacyKeys = array_keys(self::LEGACY_CATEGORIES);

        try {
            if (! Schema::hasTable('car_types')) {
                return $legacyKeys;
            }

            $rows = self::query()->get(['category_key', 'is_active']);
        } catch (\Throwable) {
            return $legacyKeys;
        }

        $allDbKeys = $rows->pluck('category_key')
            ->map(fn ($k) => strtolower(trim((string) $k)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $activeDbKeys = $rows->filter(fn (self $ct) => (bool) $ct->is_active)
            ->pluck('category_key')
            ->map(fn ($k) => strtolower(trim((string) $k)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $compatKeys = array_values(array_diff($legacyKeys, $allDbKeys));
        $baseKeys = $includeInactive ? $allDbKeys : $activeDbKeys;

        return array_values(array_unique(array_merge($baseKeys, $compatKeys)));
    }

    /**
     * Build a Laravel In validation rule for fleet_category.
     */
    public static function validationRule(bool $includeInactive = false): In
    {
        return Rule::in(self::allowedCategoryKeys($includeInactive));
    }
}
