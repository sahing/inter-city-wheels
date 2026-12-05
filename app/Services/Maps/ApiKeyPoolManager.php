<?php

namespace App\Services\Maps;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Manages per-provider API key arrays and timely rotation/shuffling.
 *
 * Supports round-robin, time-window shuffle, random shuffle, and least-used
 * selection across active keys, with automatic cooldown & failover when a key
 * hits rate limits (HTTP 429) or quota/auth errors (401/402/403).
 */
class ApiKeyPoolManager
{
    public const VALID_PROVIDERS = ['mapbox', 'google'];

    public const VALID_MODES = ['time_window', 'round_robin', 'random_shuffle', 'least_used'];

    /**
     * Load raw key pool entries for a provider (server-side only).
     *
     * @return list<array{
     *   id: string,
     *   label: string,
     *   key: string,
     *   is_active: bool,
     *   usage_count: int,
     *   error_count: int,
     *   last_used_at: ?string,
     *   cooldown_until: ?string,
     *   last_error: ?string
     * }>
     */
    public function getPool(string $provider): array
    {
        $provider = $this->normalizeProvider($provider);
        $rawJson = PlatformSetting::safeGet($this->poolSettingKey($provider), '');
        $decoded = is_string($rawJson) && $rawJson !== '' ? json_decode($rawJson, true) : null;

        $entries = [];
        $seenKeys = [];

        if (is_array($decoded)) {
            foreach ($decoded as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $secret = trim((string) ($row['key'] ?? ''));
                if ($secret === '' || isset($seenKeys[$secret])) {
                    continue;
                }
                $seenKeys[$secret] = true;
                $entries[] = $this->normalizeEntry($row, count($entries) + 1);
            }
        }

        // Backwards compatibility: include legacy single stored key or .env config key if not already in pool.
        $legacySecret = $this->legacySingleKey($provider);
        if ($legacySecret !== '' && ! isset($seenKeys[$legacySecret])) {
            $entries[] = $this->normalizeEntry([
                'id' => 'default_1',
                'label' => 'Primary Key',
                'key' => $legacySecret,
                'is_active' => true,
            ], count($entries) + 1);
        }

        return $entries;
    }

    /**
     * Admin-safe pool summary (never exposes raw secrets).
     *
     * @return list<array<string, mixed>>
     */
    public function safePoolSummary(string $provider): array
    {
        $nowTs = now()->timestamp;

        return array_map(function (array $entry) use ($nowTs): array {
            $cooldownTs = ! empty($entry['cooldown_until']) ? strtotime((string) $entry['cooldown_until']) : false;
            $inCooldown = $cooldownTs !== false && $cooldownTs > $nowTs;

            return [
                'id' => $entry['id'],
                'label' => $entry['label'],
                'masked' => $this->maskSecret($entry['key']),
                'is_active' => (bool) $entry['is_active'],
                'usage_count' => (int) $entry['usage_count'],
                'error_count' => (int) $entry['error_count'],
                'last_used_at' => $entry['last_used_at'],
                'cooldown_until' => $entry['cooldown_until'],
                'in_cooldown' => $inCooldown,
                'last_error' => $entry['last_error'],
            ];
        }, $this->getPool($provider));
    }

    public function hasActiveKey(string $provider): bool
    {
        foreach ($this->getPool($provider) as $entry) {
            if ($entry['is_active'] && trim($entry['key']) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Return ordered candidate keys to try for the next live API call.
     *
     * Active non-cooldown keys are ordered first using the configured rotation
     * strategy; keys currently in cooldown are appended only if no non-cooldown
     * keys remain? Actually, if all active keys are in cooldown we skip them,
     * unless zero non-cooldown keys exist — in which case we keep cooldown respected
     * so rate-limited keys are not hammered.
     *
     * @return list<array<string, mixed>>
     */
    public function candidateKeys(string $provider): array
    {
        $provider = $this->normalizeProvider($provider);
        $pool = $this->getPool($provider);
        $nowTs = now()->timestamp;

        $eligible = array_values(array_filter($pool, static function (array $entry) use ($nowTs): bool {
            if (! $entry['is_active'] || trim($entry['key']) === '') {
                return false;
            }
            if (! empty($entry['cooldown_until'])) {
                $cdTs = strtotime((string) $entry['cooldown_until']);
                if ($cdTs !== false && $cdTs > $nowTs) {
                    return false;
                }
            }

            return true;
        }));

        if (count($eligible) <= 1) {
            return $eligible;
        }

        $mode = $this->rotationMode();

        if ($mode === 'random_shuffle') {
            shuffle($eligible);

            return $eligible;
        }

        if ($mode === 'least_used') {
            usort($eligible, static function (array $a, array $b): int {
                return ($a['usage_count'] <=> $b['usage_count'])
                    ?: strcmp((string) ($a['last_used_at'] ?? ''), (string) ($b['last_used_at'] ?? ''));
            });

            return $eligible;
        }

        if ($mode === 'round_robin') {
            $cursorKey = "maps:key_cursor:{$provider}";
            $idx = 0;
            try {
                $seq = (int) Cache::increment($cursorKey);
                if ($seq <= 0) {
                    Cache::put($cursorKey, 1, 86400 * 30);
                    $seq = 1;
                }
                $idx = ($seq - 1) % count($eligible);
            } catch (\Throwable) {
                $idx = 0;
            }

            return $this->rotateList($eligible, $idx);
        }

        // Default: 'time_window' — deterministic time-bucketed shuffle/rotation so keys rotate on a timely basis.
        $intervalMin = $this->rotationIntervalMinutes();
        $slot = intdiv((int) floor(now()->timestamp / 60), max(1, $intervalMin));
        $idx = $slot % count($eligible);

        // Deterministic shuffle per time slot when >2 keys, starting from rotated slot.
        return $this->rotateList($eligible, $idx);
    }

    /**
     * Add one or more keys (array of strings or ['label' => ..., 'key' => ...]) to a provider's pool.
     *
     * @param  array<int, string|array{label?: ?string, key: string, is_active?: bool}>  $items
     * @return list<array<string, mixed>>
     */
    public function addKeys(string $provider, array $items): array
    {
        $provider = $this->normalizeProvider($provider);
        $pool = $this->getPool($provider);
        $existingSecrets = array_flip(array_map(static fn (array $e): string => $e['key'], $pool));

        foreach ($items as $item) {
            $secret = is_array($item) ? trim((string) ($item['key'] ?? '')) : trim((string) $item);
            if ($secret === '' || isset($existingSecrets[$secret])) {
                continue;
            }
            $existingSecrets[$secret] = true;
            $label = is_array($item) && ! empty($item['label'])
                ? trim((string) $item['label'])
                : 'Key #'.(count($pool) + 1);
            $isActive = is_array($item) ? (bool) ($item['is_active'] ?? true) : true;

            $pool[] = $this->normalizeEntry([
                'id' => 'k_'.Str::lower(Str::random(8)),
                'label' => $label,
                'key' => $secret,
                'is_active' => $isActive,
            ], count($pool) + 1);
        }

        $this->savePool($provider, $pool);

        return $this->safePoolSummary($provider);
    }

    public function toggleKey(string $provider, string $keyId): ?array
    {
        $provider = $this->normalizeProvider($provider);
        $pool = $this->getPool($provider);
        $updated = null;

        foreach ($pool as &$entry) {
            if ($entry['id'] === $keyId) {
                $entry['is_active'] = ! $entry['is_active'];
                $updated = $entry;
                break;
            }
        }
        unset($entry);

        if ($updated === null) {
            return null;
        }

        $this->savePool($provider, $pool);

        return collect($this->safePoolSummary($provider))->firstWhere('id', $keyId);
    }

    public function resetCooldown(string $provider, string $keyId): ?array
    {
        $provider = $this->normalizeProvider($provider);
        $pool = $this->getPool($provider);
        $found = false;

        foreach ($pool as &$entry) {
            if ($entry['id'] === $keyId) {
                $entry['cooldown_until'] = null;
                $entry['last_error'] = null;
                $found = true;
                break;
            }
        }
        unset($entry);

        if (! $found) {
            return null;
        }

        $this->savePool($provider, $pool);

        return collect($this->safePoolSummary($provider))->firstWhere('id', $keyId);
    }

    public function removeKey(string $provider, string $keyId): bool
    {
        $provider = $this->normalizeProvider($provider);
        $pool = $this->getPool($provider);
        $removed = null;

        $remaining = [];
        foreach ($pool as $entry) {
            if ($entry['id'] === $keyId) {
                $removed = $entry;
                continue;
            }
            $remaining[] = $entry;
        }

        if ($removed === null) {
            return false;
        }

        // If the removed key matched the legacy single setting, clear it too so it does not reappear.
        $legacyKeyName = $provider === 'mapbox' ? 'mapbox_access_token' : 'google_maps_api_key';
        if (PlatformSetting::safeGet($legacyKeyName, '') === $removed['key']) {
            PlatformSetting::set($legacyKeyName, '');
        }

        $this->savePool($provider, $remaining);

        return true;
    }

    public function recordSuccess(string $provider, string $keyId): void
    {
        $provider = $this->normalizeProvider($provider);
        $pool = $this->getPool($provider);
        $changed = false;

        foreach ($pool as &$entry) {
            if ($entry['id'] === $keyId) {
                $entry['usage_count'] = ((int) $entry['usage_count']) + 1;
                $entry['last_used_at'] = now()->toIso8601String();
                $entry['cooldown_until'] = null;
                $entry['last_error'] = null;
                $changed = true;
                break;
            }
        }
        unset($entry);

        if ($changed) {
            $this->savePool($provider, $pool);
        }
    }

    public function recordFailure(string $provider, string $keyId, ?int $httpStatus, ?string $errorMessage): void
    {
        $provider = $this->normalizeProvider($provider);
        $pool = $this->getPool($provider);
        $changed = false;

        $shouldCooldown = in_array($httpStatus, [401, 402, 403, 429], true);
        $cooldownMins = $this->cooldownMinutes();

        foreach ($pool as &$entry) {
            if ($entry['id'] === $keyId) {
                $entry['error_count'] = ((int) $entry['error_count']) + 1;
                $entry['last_used_at'] = now()->toIso8601String();
                $entry['last_error'] = $errorMessage ? mb_substr($errorMessage, 0, 180) : ($httpStatus ? "HTTP {$httpStatus}" : 'Request failed');
                if ($shouldCooldown && $cooldownMins > 0) {
                    $entry['cooldown_until'] = now()->addMinutes($cooldownMins)->toIso8601String();
                }
                $changed = true;
                break;
            }
        }
        unset($entry);

        if ($changed) {
            $this->savePool($provider, $pool);
        }
    }

    public function isRetryableKeyError(?int $httpStatus): bool
    {
        return in_array($httpStatus, [401, 402, 403, 429], true);
    }

    public function rotationMode(): string
    {
        $raw = strtolower(trim((string) PlatformSetting::safeGet('map_key_rotation_mode', 'time_window')));

        return in_array($raw, self::VALID_MODES, true) ? $raw : 'time_window';
    }

    public function rotationIntervalMinutes(): int
    {
        $raw = PlatformSetting::safeGet('map_key_rotation_interval_minutes', '60');

        return is_numeric($raw) ? max(1, min(10080, (int) $raw)) : 60;
    }

    public function cooldownMinutes(): int
    {
        $raw = PlatformSetting::safeGet('map_key_cooldown_minutes', '15');

        return is_numeric($raw) ? max(0, min(1440, (int) $raw)) : 15;
    }

    /**
     * @param  list<array<string, mixed>>  $pool
     */
    private function savePool(string $provider, array $pool): void
    {
        try {
            PlatformSetting::set($this->poolSettingKey($provider), json_encode(array_values($pool)));
        } catch (\Throwable) {
            // Non-fatal if platform_settings table is absent in isolated schema tests.
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalizeEntry(array $row, int $index): array
    {
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '') {
            $id = 'k_'.$index.'_'.substr(md5((string) ($row['key'] ?? '')), 0, 6);
        }

        $label = trim((string) ($row['label'] ?? ''));
        if ($label === '') {
            $label = 'Key #'.$index;
        }

        return [
            'id' => mb_substr($id, 0, 40),
            'label' => mb_substr($label, 0, 80),
            'key' => trim((string) ($row['key'] ?? '')),
            'is_active' => (bool) ($row['is_active'] ?? true),
            'usage_count' => max(0, (int) ($row['usage_count'] ?? 0)),
            'error_count' => max(0, (int) ($row['error_count'] ?? 0)),
            'last_used_at' => ! empty($row['last_used_at']) ? (string) $row['last_used_at'] : null,
            'cooldown_until' => ! empty($row['cooldown_until']) ? (string) $row['cooldown_until'] : null,
            'last_error' => ! empty($row['last_error']) ? (string) $row['last_error'] : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function rotateList(array $items, int $startIdx): array
    {
        $count = count($items);
        if ($count <= 1 || $startIdx <= 0) {
            return $items;
        }

        $startIdx %= $count;

        return array_values(array_merge(
            array_slice($items, $startIdx),
            array_slice($items, 0, $startIdx)
        ));
    }

    private function normalizeProvider(string $provider): string
    {
        $p = strtolower(trim($provider));

        return in_array($p, self::VALID_PROVIDERS, true) ? $p : 'mapbox';
    }

    private function poolSettingKey(string $provider): string
    {
        return $provider === 'google' ? 'google_api_keys_json' : 'mapbox_api_keys_json';
    }

    private function legacySingleKey(string $provider): string
    {
        if ($provider === 'google') {
            $stored = trim((string) (PlatformSetting::safeGet('google_maps_api_key', '') ?? ''));
            if ($stored !== '') {
                return $stored;
            }

            return trim((string) (config('services.google_maps.api_key') ?? ''));
        }

        $stored = trim((string) (PlatformSetting::safeGet('mapbox_access_token', '') ?? ''));
        if ($stored !== '') {
            return $stored;
        }

        return trim((string) (config('services.mapbox.access_token') ?? ''));
    }

    private function maskSecret(string $secret): string
    {
        $len = strlen($secret);
        if ($len === 0) {
            return '';
        }
        if ($len <= 8) {
            return str_repeat('•', $len);
        }

        return substr($secret, 0, 6).'••••'.substr($secret, -4);
    }
}
