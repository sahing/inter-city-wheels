<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MapApiLog extends Model
{
    public const STATUS_SUCCESS = 'success';
    public const STATUS_CACHE_HIT = 'cache_hit';
    public const STATUS_NEGATIVE_CACHE_HIT = 'negative_cache_hit';
    public const STATUS_EMPTY = 'empty';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    protected $table = 'map_api_logs';

    protected $guarded = [];

    protected $casts = [
        'is_billable' => 'boolean',
        'cache_hit' => 'boolean',
        'http_status' => 'integer',
        'latency_ms' => 'integer',
        'distance_km' => 'integer',
        'duration_min' => 'integer',
        'meta' => 'array',
        'user_id' => 'integer',
    ];
}
