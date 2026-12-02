<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The long-run distribution of one gauge's readings. See
 * App\Services\GaugeStatisticsService for the shape of `statistics`.
 *
 * @property string $gauge_type
 * @property string $gauge_ref
 * @property \Illuminate\Support\Carbon $period_start
 * @property \Illuminate\Support\Carbon $period_end
 * @property int $sample_count
 * @property array $statistics
 * @property \Illuminate\Support\Carbon $computed_at
 */
class GaugeStatistic extends Model
{
    public const TYPE_RIVER = 'river';
    public const TYPE_RAIN = 'rain';

    protected $fillable = [
        'gauge_type',
        'gauge_ref',
        'period_start',
        'period_end',
        'sample_count',
        'statistics',
        'computed_at',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'sample_count' => 'integer',
        'statistics' => 'array',
        'computed_at' => 'datetime',
    ];

    /** The history the distribution covers, for captions. */
    public function period(): array
    {
        return [
            'period_start' => $this->period_start->toDateString(),
            'period_end' => $this->period_end->toDateString(),
            'computed_at' => $this->computed_at->toIso8601String(),
            'unit' => $this->statistics['unit'] ?? null,
        ];
    }
}
