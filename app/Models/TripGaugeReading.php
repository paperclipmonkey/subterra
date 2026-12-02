<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One catchment gauge's readings around a trip. See
 * App\Services\TripGaugeReadingsService for the shape of `readings`.
 *
 * @property int $trip_id
 * @property string $gauge_type
 * @property string $gauge_ref
 * @property string $gauge_name
 * @property array $readings
 */
class TripGaugeReading extends Model
{
    protected $fillable = [
        'trip_id',
        'gauge_type',
        'gauge_ref',
        'gauge_name',
        'readings',
    ];

    protected $casts = [
        'readings' => 'array',
    ];

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }
}
