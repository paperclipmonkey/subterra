<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Catchment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatchmentController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Catchment::withCount('caveSystems')->orderBy('name')->get(),
        ]);
    }

    public function show(Catchment $catchment): JsonResponse
    {
        return response()->json([
            'data' => $catchment->loadCount('caveSystems'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'reference_id' => 'required|string|unique:catchments,reference_id',
            'gauges' => 'nullable|array',
            ...self::gaugeRules(),
        ]);

        $catchment = Catchment::create($validated);

        return response()->json([
            'data' => $catchment,
        ], 201);
    }

    public function update(Request $request, Catchment $catchment): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'reference_id' => 'required|string|unique:catchments,reference_id,'.$catchment->id,
            'gauges' => 'nullable|array',
            ...self::gaugeRules(),
        ]);

        $catchment->update($validated);

        return response()->json([
            'data' => $catchment,
        ]);
    }

    public function destroy(Catchment $catchment): JsonResponse
    {
        if ($catchment->caveSystems()->count() > 0) {
            return response()->json([
                'message' => 'Cannot delete catchment with associated cave systems',
            ], 422);
        }

        $catchment->delete();

        return response()->json(null, 204);
    }

    /**
     * An EA gauge needs its RLOI ID (river) or station ID (rain); an NRW one its
     * river-level parameter and station; a ThingSpeak one its channel and field.
     */
    private static function gaugeRules(): array
    {
        return [
            'gauges.*.name' => 'required|string',
            'gauges.*.type' => 'nullable|string|in:river,rain',
            'gauges.*.source' => 'nullable|string|in:ea,nrw,thingspeak',
            'gauges.*.rloi_id' => 'exclude_if:gauges.*.source,nrw,thingspeak|required_without:gauges.*.station_id|nullable|string',
            'gauges.*.station_id' => 'exclude_if:gauges.*.source,thingspeak|required_if:gauges.*.source,nrw|required_without:gauges.*.rloi_id|nullable|string',
            'gauges.*.parameter_id' => 'exclude_unless:gauges.*.source,nrw|required|string',
            'gauges.*.channel_id' => 'exclude_unless:gauges.*.source,thingspeak|required|string',
            'gauges.*.field' => 'exclude_unless:gauges.*.source,thingspeak|required|integer|between:1,8',
            'gauges.*.scale' => 'exclude_unless:gauges.*.source,thingspeak|nullable|numeric|gt:0',
        ];
    }
}
