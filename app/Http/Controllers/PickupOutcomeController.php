<?php

namespace App\Http\Controllers;

use App\Http\Requests\ResetRobotBinsRequest;
use App\Http\Requests\StorePickupOutcomeRequest;
use App\Models\RobotLog;
use Illuminate\Http\JsonResponse;

class PickupOutcomeController extends Controller
{
    private const LOAD_CAPACITY_LIMIT = 20;

    public function store(StorePickupOutcomeRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $robotId = (string) $validated['robot_id'];
        $outcome = (string) $validated['outcome'];
        $bin = (string) $validated['bin'];
        $method = (string) $validated['verification_method'];

        $latest = RobotLog::query()
            ->telemetry()
            ->where('robot_id', $robotId)
            ->latest()
            ->orderByDesc('id')
            ->first();

        $detectedCount = (int) ($latest?->detected_trash_count ?? 0) + 1;
        $successfulCount = (int) ($latest?->successful_pickup_count ?? 0) + ($outcome === 'success' ? 1 : 0);
        $failedCount = (int) ($latest?->failed_pickup_count ?? 0) + ($outcome === 'failed' ? 1 : 0);
        $plasticCount = (int) ($latest?->plastic_waste_count ?? 0) + ($outcome === 'success' && $bin === 'plastic' ? 1 : 0);
        $generalCount = (int) ($latest?->general_waste_count ?? 0) + ($outcome === 'success' && $bin === 'general' ? 1 : 0);

        $totalPickups = $successfulCount + $failedCount;
        $successRate = $totalPickups > 0 ? (int) round(($successfulCount / $totalPickups) * 100) : 0;
        $totalWaste = $plasticCount + $generalCount;
        $loadUsage = (int) min(100, round(($totalWaste / self::LOAD_CAPACITY_LIMIT) * 100));

        $trashType = $bin === 'plastic' ? 'Plastic Waste' : 'General Waste';
        $defaultRemark = $outcome === 'success'
            ? sprintf('Software verification (%s): pickup succeeded and sorted to %s bin.', $method, $bin)
            : sprintf('Software verification (%s): pickup failed; target remained uncollected.', $method);

        $log = RobotLog::query()->create([
            'robot_id' => $robotId,
            'battery_level' => (float) ($latest?->battery_level ?? 0),
            'movement_status' => $outcome === 'success' ? 'Collecting' : 'Idle',
            'detected_trash_count' => $detectedCount,
            'successful_pickup_count' => $successfulCount,
            'failed_pickup_count' => $failedCount,
            'obstacle_count' => (int) ($latest?->obstacle_count ?? 0),
            'operating_duration' => (int) ($latest?->operating_duration ?? 0),
            'plastic_waste_count' => $plasticCount,
            'general_waste_count' => $generalCount,
            'last_detected_trash_type' => $trashType,
            'detection_source' => 'robot_sensor',
            'detected_object_label' => $validated['detected_object_label'] ?? null,
            'detection_confidence' => $validated['detection_confidence'] ?? null,
            'plastic_bin_level' => $this->binLevel($plasticCount),
            'general_bin_level' => $this->binLevel($generalCount),
            'remarks' => $validated['remarks'] ?? $defaultRemark,
        ]);

        return response()->json([
            'success' => true,
            'message' => $outcome === 'success'
                ? sprintf('Recorded successful %s pickup (load %d%%).', $bin, $loadUsage)
                : sprintf('Recorded failed pickup attempt (%d%% success rate).', $successRate),
            'data' => $log,
            'summary' => [
                'outcome' => $outcome,
                'bin' => $bin,
                'total_waste_count' => $totalWaste,
                'load_capacity_usage' => $loadUsage,
                'success_rate' => $successRate,
            ],
        ], 201);
    }

    public function resetBins(ResetRobotBinsRequest $request): JsonResponse
    {
        $robotId = (string) $request->validated('robot_id');

        $latest = RobotLog::query()
            ->telemetry()
            ->where('robot_id', $robotId)
            ->latest()
            ->orderByDesc('id')
            ->first();

        $log = RobotLog::query()->create([
            'robot_id' => $robotId,
            'battery_level' => (float) ($latest?->battery_level ?? 0),
            'movement_status' => 'Idle',
            'detected_trash_count' => (int) ($latest?->detected_trash_count ?? 0),
            'successful_pickup_count' => (int) ($latest?->successful_pickup_count ?? 0),
            'failed_pickup_count' => (int) ($latest?->failed_pickup_count ?? 0),
            'obstacle_count' => (int) ($latest?->obstacle_count ?? 0),
            'operating_duration' => (int) ($latest?->operating_duration ?? 0),
            'plastic_waste_count' => 0,
            'general_waste_count' => 0,
            'last_detected_trash_type' => $latest?->last_detected_trash_type,
            'detection_source' => 'robot_sensor',
            'plastic_bin_level' => 'Empty',
            'general_bin_level' => 'Empty',
            'remarks' => 'Bins emptied by operator; waste counts and reference load reset to 0%.',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Bins emptied — plastic waste, general waste, and reference load reset to 0%.',
            'data' => $log,
        ]);
    }

    private function binLevel(int $count): string
    {
        if ($count <= 0) {
            return 'Empty';
        }

        if ($count <= 3) {
            return 'Low';
        }

        if ($count <= 6) {
            return 'Medium';
        }

        if ($count <= 9) {
            return 'High';
        }

        return 'Full';
    }
}
