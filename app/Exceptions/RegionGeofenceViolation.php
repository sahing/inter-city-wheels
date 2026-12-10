<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when a trip's pickup/drop endpoints violate the configured regional geofence.
 */
class RegionGeofenceViolation extends RuntimeException
{
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly string $mode,
        public readonly string $regionLabel,
        public readonly bool $fromInRegion,
        public readonly bool $toInRegion,
    ) {
        $msg = $mode === 'both_in_region'
            ? "Both pickup and drop locations must be within our {$regionLabel} service region."
            : "Either the pickup or drop location must be within our {$regionLabel} service region.";

        parent::__construct($msg);
    }

    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'geofence_mode' => $this->mode,
            'region_label' => $this->regionLabel,
            'from_in_region' => $this->fromInRegion,
            'to_in_region' => $this->toInRegion,
        ];
    }
}
