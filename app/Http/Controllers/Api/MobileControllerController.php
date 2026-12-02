<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResetRobotBinsRequest;
use App\Http\Requests\SendRobotCommandRequest;
use App\Http\Resources\RobotCommandResource;
use App\Http\Resources\RobotTelemetryResource;
use App\Models\RobotCommand;
use App\Models\RobotLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MobileControllerController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $robotId = $request->query('robot_id', 'ROBOT-001');
        $robotId = is_string($robotId) && $robotId !== '' ? $robotId : 'ROBOT-001';

        $this->expirePendingCommands($robotId);

        $latestTelemetry = RobotLog::query()
            ->telemetry()
            ->where('robot_id', $robotId)
            ->latest()
            ->orderByDesc('id')
            ->first();

        $recentCommands = RobotCommand::query()
            ->where('robot_id', $robotId)
            ->latest()
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $knownRobots = RobotLog::query()
            ->select('robot_id')
            ->whereNotNull('robot_id')
            ->distinct()
            ->orderBy('robot_id')
            ->pluck('robot_id')
            ->push('ROBOT-001')
            ->unique()
            ->values();

        return response()->json([
            'robot_id' => $robotId,
            'robots' => $knownRobots,
            'telemetry' => $latestTelemetry ? new RobotTelemetryResource($latestTelemetry) : null,
            'recent_commands' => RobotCommandResource::collection($recentCommands),
        ]);
    }

    public function commands(Request $request): AnonymousResourceCollection
    {
        $robotId = $request->query('robot_id', 'ROBOT-001');
        $robotId = is_string($robotId) && $robotId !== '' ? $robotId : 'ROBOT-001';

        $this->expirePendingCommands($robotId);

        $paginator = RobotCommand::query()
            ->where('robot_id', $robotId)
            ->latest()
            ->orderByDesc('id')
            ->paginate(15);

        return RobotCommandResource::collection($paginator);
    }

    public function sendCommand(SendRobotCommandRequest $request): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403, 'Administrator access is required.');

        $validated = $request->validated();

        $command = RobotCommand::query()->getConnection()->transaction(function () use ($validated): RobotCommand {
            $robotId = $validated['robot_id'] ?? 'ROBOT-001';

            if ($validated['command'] === 'STOP') {
                RobotCommand::query()
                    ->where('robot_id', $robotId)
                    ->where('status', 'pending')
                    ->where('command', '!=', 'STOP')
                    ->update(['status' => 'cancelled']);
            }

            return RobotCommand::create([
                'robot_id' => $robotId,
                'command' => $validated['command'],
                'status' => 'pending',
                'expires_at' => $validated['command'] !== 'STOP' ? now()->addSeconds(5) : null,
            ]);
        });

        return response()->json([
            'message' => 'Command '.$command->command.' queued for '.$command->robot_id.'.',
            'data' => new RobotCommandResource($command),
        ], 201);
    }

    public function resetBins(ResetRobotBinsRequest $request): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403, 'Administrator access is required.');

        $robotId = (string) $request->validated('robot_id');

        $log = RobotLog::query()->getConnection()->transaction(function () use ($robotId): RobotLog {
            $latest = RobotLog::query()
                ->telemetry()
                ->where('robot_id', $robotId)
                ->latest()
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            return RobotLog::query()->create([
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
                'remarks' => 'Bins emptied by mobile operator; waste counts and reference load reset to 0%.',
            ]);
        });

        return response()->json([
            'message' => 'Bins emptied — plastic waste, general waste, and reference load reset to 0%.',
            'telemetry' => new RobotTelemetryResource($log),
        ], 201);
    }

    private function expirePendingCommands(string $robotId): void
    {
        RobotCommand::query()
            ->where('robot_id', $robotId)
            ->where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => 'expired']);
    }
}
