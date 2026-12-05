<?php

namespace App\Http\Controllers;

use App\Http\Requests\SendRobotCommandRequest;
use App\Http\Requests\UpdateRobotCommandStatusRequest;
use App\Models\RobotCommand;
use App\Models\RobotLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RobotCommandController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $robotId = $request->query('robot_id', 'ROBOT-001');
        $robotId = is_string($robotId) ? $robotId : 'ROBOT-001';
        $this->expirePendingCommands($robotId);

        return response()->json(RobotCommand::query()
            ->where('robot_id', $robotId)
            ->latest()->orderByDesc('id')->limit(8)->get());
    }

    public function store(SendRobotCommandRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $executed = (bool) ($validated['executed'] ?? false);
        $failed = ! $executed && (bool) ($validated['failed'] ?? false);

        [$command, $telemetry] = RobotCommand::query()->getConnection()->transaction(function () use ($request, $validated, $executed, $failed): array {
            $robotId = $validated['robot_id'] ?? 'ROBOT-001';
            $commandName = (string) $validated['command'];

            if ($commandName === 'STOP' || $executed) {
                RobotCommand::query()->where('robot_id', $robotId)
                    ->where('status', 'pending')
                    ->when($commandName === 'STOP', fn ($query) => $query->where('command', '!=', 'STOP'))
                    ->update(['status' => 'cancelled']);
            }

            $status = $executed ? 'executed' : ($failed ? 'failed' : 'pending');
            $expiresAt = ($status === 'pending' && $request->routeIs('dashboard.robot.control') && $commandName !== 'STOP')
                ? now()->addSeconds(5)
                : null;

            $created = RobotCommand::create([
                'robot_id' => $robotId,
                'command' => $commandName,
                'status' => $status,
                'expires_at' => $expiresAt,
            ]);

            $latestLog = null;
            if ($executed) {
                $latestLog = $this->syncReportedMovementState($robotId, $commandName);
            }

            return [$created, $latestLog];
        });

        $message = match ($command->status) {
            'executed' => 'Command executed by robot.',
            'failed' => 'Robot unreachable — command was not executed.',
            default => 'Command queued. Waiting for the robot to acknowledge it.',
        };

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $command,
            'telemetry' => $telemetry,
        ]);
    }

    public function pending(Request $request): JsonResponse
    {
        $robotId = $request->query('robot_id', 'ROBOT-001');

        if (is_string($robotId)) {
            $this->expirePendingCommands($robotId);
        }

        $pending = RobotCommand::query()
            ->where('robot_id', $robotId)
            ->where('status', 'pending');

        $command = (clone $pending)->where('command', 'STOP')->latest()->orderByDesc('id')->first()
            ?? $pending->latest()->orderByDesc('id')->first();

        return response()->json($command);
    }

    public function acknowledge(Request $request, RobotCommand $robotCommand): JsonResponse
    {
        $this->abortWhenRobotDoesNotMatch($request, $robotCommand);
        $this->abortWhenCommandIsNoLongerAvailable($robotCommand);

        if ($robotCommand->status === 'pending') {
            $robotCommand->update([
                'status' => 'received',
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Command acknowledged by robot.',
            'data' => $robotCommand->refresh(),
        ]);
    }

    public function updateStatus(UpdateRobotCommandStatusRequest $request, RobotCommand $robotCommand): JsonResponse
    {
        $this->abortWhenRobotDoesNotMatch($request, $robotCommand);
        $this->abortWhenCommandIsNoLongerAvailable($robotCommand);

        $robotCommand->update([
            'status' => $request->validated('status'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Command status updated successfully.',
            'data' => $robotCommand->refresh(),
        ]);
    }

    private function syncReportedMovementState(string $robotId, string $command): ?RobotLog
    {
        $reportedState = match ($command) {
            'START', 'GRAB_PLASTIC', 'GRAB_GENERAL' => 'Collecting',
            'STOP', 'RESET' => 'Idle',
            default => null,
        };

        if ($reportedState === null) {
            return null;
        }

        $latest = RobotLog::query()
            ->telemetry()
            ->where('robot_id', $robotId)
            ->latest()
            ->orderByDesc('id')
            ->first();

        if ($latest !== null) {
            $latest->movement_status = $reportedState;
            $latest->save();

            return $latest->refresh();
        }

        return RobotLog::query()->create([
            'robot_id' => $robotId,
            'battery_level' => 0,
            'movement_status' => $reportedState,
            'detected_trash_count' => 0,
            'successful_pickup_count' => 0,
            'failed_pickup_count' => 0,
            'obstacle_count' => 0,
            'operating_duration' => 0,
            'plastic_waste_count' => 0,
            'general_waste_count' => 0,
            'detection_source' => 'robot_sensor',
            'plastic_bin_level' => 'Empty',
            'general_bin_level' => 'Empty',
            'remarks' => sprintf('Operator updated robot state to %s.', $reportedState),
        ]);
    }

    private function expirePendingCommands(string $robotId): void
    {
        RobotCommand::query()->where('robot_id', $robotId)->where('status', 'pending')
            ->whereNotNull('expires_at')->where('expires_at', '<=', now())->update(['status' => 'expired']);
    }

    private function abortWhenCommandIsNoLongerAvailable(RobotCommand $robotCommand): void
    {
        if ($robotCommand->expires_at?->lessThanOrEqualTo(now()) && $robotCommand->status === 'pending') {
            $robotCommand->update(['status' => 'expired']);
        }

        abort_if(in_array($robotCommand->status, ['expired', 'cancelled'], true), 409, 'This command has expired or was cancelled.');
    }

    private function abortWhenRobotDoesNotMatch(Request $request, RobotCommand $robotCommand): void
    {
        $robotId = $request->input('robot_id', $request->query('robot_id'));

        if ($robotId === null) {
            return;
        }

        abort_if((string) $robotId !== (string) $robotCommand->robot_id, 404);
    }
}
