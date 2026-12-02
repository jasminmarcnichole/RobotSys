<?php

namespace App\Http\Resources;

use App\Models\RobotLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin RobotLog */
class RobotTelemetryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $successful = (int) ($this->successful_pickup_count ?? 0);
        $failed = (int) ($this->failed_pickup_count ?? 0);
        $totalPickups = $successful + $failed;
        $pickupSuccessRate = $totalPickups > 0 ? (int) round(($successful / $totalPickups) * 100) : null;

        $plasticCount = (int) ($this->plastic_waste_count ?? 0);
        $generalCount = (int) ($this->general_waste_count ?? 0);
        $totalWaste = $plasticCount + $generalCount;
        $loadCapacityLimit = 20;
        $loadCapacityUsage = (int) min(100, round(($totalWaste / $loadCapacityLimit) * 100));

        return [
            'id' => $this->id,
            'robot_id' => $this->robot_id,
            'movement_status' => $this->movement_status,
            'battery_level' => (float) ($this->battery_level ?? 0),
            'detected_trash_count' => (int) ($this->detected_trash_count ?? 0),
            'successful_pickup_count' => $successful,
            'failed_pickup_count' => $failed,
            'pickup_success_rate' => $pickupSuccessRate,
            'obstacle_count' => (int) ($this->obstacle_count ?? 0),
            'operating_duration' => (int) ($this->operating_duration ?? 0),
            'plastic_waste_count' => $plasticCount,
            'general_waste_count' => $generalCount,
            'total_waste_count' => $totalWaste,
            'load_capacity_usage' => $loadCapacityUsage,
            'load_capacity_limit' => $loadCapacityLimit,
            'plastic_bin_level' => $this->plastic_bin_level ?? 'Not reported',
            'general_bin_level' => $this->general_bin_level ?? 'Not reported',
            'last_detected_trash_type' => $this->last_detected_trash_type,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_human' => $this->created_at?->diffForHumans() ?? 'No telemetry',
        ];
    }
}
