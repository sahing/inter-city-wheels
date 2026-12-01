<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LocationSearchRequest extends Model
{
    protected $fillable = [
        'query_key',
        'query',
        'status',
        'search_count',
        'request_count',
        'cache_hits',
        'first_seen_at',
        'last_seen_at',
        'last_geocode_attempt_at',
        'requested_at',
        'resolved_at',
        'service_location_id',
    ];

    protected $casts = [
        'search_count' => 'integer',
        'request_count' => 'integer',
        'cache_hits' => 'integer',
        'service_location_id' => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'last_geocode_attempt_at' => 'datetime',
        'requested_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];
}
