<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Catchment extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'reference_id',
        'gauges',
    ];

    protected $casts = [
        'gauges' => 'array',
    ];

    public function caveSystems(): HasMany
    {
        return $this->hasMany(CaveSystem::class);
    }

    /**
     * This catchment's usable gauges, keyed "type:ref".
     *
     * @return array<string, array{type: string, ref: string, name: string}>
     */
    public function gaugeList(): array
    {
        $gauges = [];

        foreach ($this->gauges ?? [] as $gauge) {
            $type = empty($gauge['type']) ? GaugeStatistic::TYPE_RIVER : $gauge['type'];
            $ref = $type === GaugeStatistic::TYPE_RIVER ? ($gauge['rloi_id'] ?? null) : ($gauge['station_id'] ?? null);
            if (empty($ref) || !in_array($type, [GaugeStatistic::TYPE_RIVER, GaugeStatistic::TYPE_RAIN], true)) {
                continue;
            }

            $gauges["{$type}:{$ref}"] ??= ['type' => $type, 'ref' => (string) $ref, 'name' => $gauge['name'] ?? (string) $ref];
        }

        return $gauges;
    }

    /**
     * Every distinct gauge across all catchments.
     *
     * @return array<string, array{type: string, ref: string, name: string}>
     */
    public static function allGauges(): array
    {
        $gauges = [];
        foreach (self::all() as $catchment) {
            $gauges += $catchment->gaugeList();
        }

        return $gauges;
    }
}
