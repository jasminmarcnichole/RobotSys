<?php

namespace Tests\Feature;

use App\Models\RobotLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PickupOutcomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_pickup_endpoints_require_admin_authorization(): void
    {
        $payload = [
            'robot_id' => 'ROBOT-001',
            'outcome' => 'success',
            'bin' => 'plastic',
            'verification_method' => 'camera_only',
        ];

        $this->postJson(route('dashboard.robot.pickups.store'), $payload)->assertUnauthorized();
        $this->postJson(route('dashboard.robot.bins.reset'), ['robot_id' => 'ROBOT-001'])->assertUnauthorized();

        $user = User::factory()->create();
        $this->actingAs($user)->postJson(route('dashboard.robot.pickups.store'), $payload)->assertForbidden();
        $this->actingAs($user)->postJson(route('dashboard.robot.bins.reset'), ['robot_id' => 'ROBOT-001'])->assertForbidden();
    }

    public function test_recording_successful_and_failed_pickups_updates_counts_bin_levels_and_reference_load(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->postJson(route('dashboard.robot.pickups.store'), [
                'robot_id' => 'ROBOT-001',
                'outcome' => 'success',
                'bin' => 'plastic',
                'detected_object_label' => 'plastic_bottle',
                'detection_confidence' => 88.5,
                'verification_method' => 'camera_only',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.detected_trash_count', 1)
            ->assertJsonPath('data.successful_pickup_count', 1)
            ->assertJsonPath('data.failed_pickup_count', 0)
            ->assertJsonPath('data.plastic_waste_count', 1)
            ->assertJsonPath('data.general_waste_count', 0)
            ->assertJsonPath('data.plastic_bin_level', 'Low')
            ->assertJsonPath('data.general_bin_level', 'Empty')
            ->assertJsonPath('summary.load_capacity_usage', 5)
            ->assertJsonPath('summary.success_rate', 100);

        $this->actingAs($admin)
            ->postJson(route('dashboard.robot.pickups.store'), [
                'robot_id' => 'ROBOT-001',
                'outcome' => 'success',
                'bin' => 'general',
                'detected_object_label' => 'aluminum_can',
                'detection_confidence' => 91.0,
                'verification_method' => 'camera_only',
            ])
            ->assertCreated()
            ->assertJsonPath('data.detected_trash_count', 2)
            ->assertJsonPath('data.successful_pickup_count', 2)
            ->assertJsonPath('data.plastic_waste_count', 1)
            ->assertJsonPath('data.general_waste_count', 1)
            ->assertJsonPath('data.plastic_bin_level', 'Low')
            ->assertJsonPath('data.general_bin_level', 'Low')
            ->assertJsonPath('summary.load_capacity_usage', 10);

        $this->actingAs($admin)
            ->postJson(route('dashboard.robot.pickups.store'), [
                'robot_id' => 'ROBOT-001',
                'outcome' => 'failed',
                'bin' => 'plastic',
                'detected_object_label' => 'plastic_bottle',
                'detection_confidence' => 76.0,
                'verification_method' => 'camera_only',
            ])
            ->assertCreated()
            ->assertJsonPath('data.detected_trash_count', 3)
            ->assertJsonPath('data.successful_pickup_count', 2)
            ->assertJsonPath('data.failed_pickup_count', 1)
            ->assertJsonPath('data.plastic_waste_count', 1)
            ->assertJsonPath('data.general_waste_count', 1)
            ->assertJsonPath('summary.load_capacity_usage', 10)
            ->assertJsonPath('summary.success_rate', 67);

        $this->actingAs($admin)
            ->get(route('robot.dashboard', ['robot_id' => 'ROBOT-001']))
            ->assertOk()
            ->assertSee('67')
            ->assertSee('76')
            ->assertSee('plastic_bottle')
            ->assertSee('3 pickup attempts')
            ->assertSee('2 / 20-item reference');

        $this->actingAs($admin)
            ->get(route('robot.dashboard.logs', ['robot_id' => 'ROBOT-001']))
            ->assertOk()
            ->assertSee('Waste Sorting')
            ->assertSee('10%')
            ->assertSee('Empty / Reset Bins');
    }

    public function test_bin_levels_scale_to_full_and_reset_bins_preserves_pickup_history(): void
    {
        $admin = User::factory()->admin()->create();

        RobotLog::factory()->create([
            'robot_id' => 'ROBOT-001',
            'detection_source' => 'robot_sensor',
            'detected_trash_count' => 15,
            'successful_pickup_count' => 13,
            'failed_pickup_count' => 2,
            'plastic_waste_count' => 9,
            'general_waste_count' => 4,
            'plastic_bin_level' => 'High',
            'general_bin_level' => 'Medium',
        ]);

        $this->actingAs($admin)
            ->postJson(route('dashboard.robot.pickups.store'), [
                'robot_id' => 'ROBOT-001',
                'outcome' => 'success',
                'bin' => 'plastic',
                'verification_method' => 'manual_override',
            ])
            ->assertCreated()
            ->assertJsonPath('data.plastic_waste_count', 10)
            ->assertJsonPath('data.plastic_bin_level', 'Full')
            ->assertJsonPath('data.general_bin_level', 'Medium')
            ->assertJsonPath('summary.load_capacity_usage', 70);

        $this->actingAs($admin)
            ->postJson(route('dashboard.robot.bins.reset'), ['robot_id' => 'ROBOT-001'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.plastic_waste_count', 0)
            ->assertJsonPath('data.general_waste_count', 0)
            ->assertJsonPath('data.plastic_bin_level', 'Empty')
            ->assertJsonPath('data.general_bin_level', 'Empty')
            ->assertJsonPath('data.successful_pickup_count', 14)
            ->assertJsonPath('data.failed_pickup_count', 2)
            ->assertJsonPath('data.detected_trash_count', 16);
    }

    public function test_pickup_outcome_validates_inputs(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->postJson(route('dashboard.robot.pickups.store'), [
                'robot_id' => 'ROBOT-001',
                'outcome' => 'maybe',
                'bin' => 'organic',
                'verification_method' => 'magic',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['outcome', 'bin', 'verification_method']);
    }

    public function test_software_pickup_verification_module_evaluates_camera_and_ultrasonic_cases(): void
    {
        $node = (new ExecutableFinder)->find('node');
        $this->assertNotNull($node);

        $code = <<<'JS'
import assert from 'node:assert/strict';
import { pathToFileURL } from 'node:url';
const { boxesOverlap, evaluatePickupOutcome } = await import(pathToFileURL(process.argv[2]));

const target = { label: 'plastic_bottle', score: 0.9, bbox: { x: 100, y: 120, width: 80, height: 100 } };

// 1. Object cleared from both post-grab frames -> camera_only success
let res = evaluatePickupOutcome({ targetDetection: target, afterFrames: [[], []] });
assert.equal(res.outcome, 'success');
assert.equal(res.method, 'camera_only');

// 2. Object still sitting in same spot -> camera_only failed
res = evaluatePickupOutcome({
    targetDetection: target,
    afterFrames: [[], [{ label: 'plastic_bottle', score: 0.85, bbox: { x: 108, y: 124, width: 78, height: 96 } }]],
});
assert.equal(res.outcome, 'failed');
assert.equal(res.method, 'camera_only');

// 3. Object tipped/shifted slightly nearby -> still caught as failed
assert.equal(boxesOverlap(target.bbox, { x: 130, y: 150, width: 90, height: 70 }), true);

// 4. Unrelated object far away on opposite side of frame -> success
res = evaluatePickupOutcome({
    targetDetection: target,
    afterFrames: [[{ label: 'paper', score: 0.8, bbox: { x: 420, y: 10, width: 50, height: 50 } }]],
});
assert.equal(res.outcome, 'success');

// 5. Camera cleared + center ultrasonic cleared -> camera_and_ultrasonic success
res = evaluatePickupOutcome({
    targetDetection: target,
    afterFrames: [[], []],
    beforeCenterCm: 18.0,
    afterCenterCm: 95.0,
});
assert.equal(res.outcome, 'success');
assert.equal(res.method, 'camera_and_ultrasonic');

// 6. Camera cleared but ultrasonic stayed blocked right in front -> camera_and_ultrasonic failed
res = evaluatePickupOutcome({
    targetDetection: target,
    afterFrames: [[], []],
    beforeCenterCm: 18.0,
    afterCenterCm: 19.5,
});
assert.equal(res.outcome, 'failed');
assert.equal(res.method, 'camera_and_ultrasonic');

console.log('Pickup verification module verified');
JS;

        $process = new Process([$node, '--input-type=module', '-', resource_path('js/pickup-verification.js')], base_path());
        $process->setInput($code)->setTimeout(30)->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
    }

    public function test_autonomous_decision_and_shovel_recovery_module_cases(): void
    {
        $node = (new ExecutableFinder)->find('node');
        $this->assertNotNull($node);

        $code = <<<'JS'
import assert from 'node:assert/strict';
import { pathToFileURL } from 'node:url';
const { classifyDetectionZone, shouldShovelNudge, evaluateBinFullSafety } = await import(pathToFileURL(process.argv[2]));

const frame = { width: 800, height: 600 };

// 1. Far bottle centered -> steer F (approach)
let res = classifyDetectionZone({ bbox: { x: 350, y: 120, width: 80, height: 100 } }, frame, 95);
assert.equal(res.action, 'approach');
assert.equal(res.steerCmd, 'F');
assert.equal(res.aimDir, 'center');

// 2. Far bottle on left -> steer L to center toward front shovel
res = classifyDetectionZone({ bbox: { x: 80, y: 150, width: 80, height: 100 } }, frame, 95);
assert.equal(res.action, 'approach');
assert.equal(res.steerCmd, 'L');
assert.equal(res.aimDir, 'left');

// 3. Far bottle on right -> steer R
res = classifyDetectionZone({ bbox: { x: 640, y: 150, width: 80, height: 100 } }, frame, 95);
assert.equal(res.action, 'approach');
assert.equal(res.steerCmd, 'R');
assert.equal(res.aimDir, 'right');

// 4. Flat wrapper/paper entered lower floor grab zone (bottom >= 72%, ultrasonic missed) -> grab_front
res = classifyDetectionZone({ bbox: { x: 320, y: 310, width: 140, height: 130 } }, frame, 999);
assert.equal(res.action, 'grab');
assert.equal(res.zone, 'front');
assert.equal(res.steerCmd, 'S');

// 5. Bottle settled inside front shovel zone (bottom >= 86%) -> grab_shovel
res = classifyDetectionZone({ bbox: { x: 330, y: 400, width: 120, height: 120 } }, frame, 999);
assert.equal(res.action, 'grab');
assert.equal(res.zone, 'shovel');

// 5b. Far trash with wall at 24cm behind it must keep approaching (camera-first, not premature sonar grab)
res = classifyDetectionZone({ bbox: { x: 350, y: 170, width: 80, height: 100 } }, frame, 24);
assert.equal(res.action, 'approach');
assert.equal(res.steerCmd, 'F');

// 6. Shovel nudge allowed only once and blocked against ultra-close wall (<8 cm)
assert.equal(shouldShovelNudge(22, 0), true);
assert.equal(shouldShovelNudge(null, 0), true);
assert.equal(shouldShovelNudge(6.5, 0), false);
assert.equal(shouldShovelNudge(22, 1), false);

// 7. Full bin safety stops patrol
assert.equal(evaluateBinFullSafety({ plastic_bin_level: 'Low', general_bin_level: 'Medium' }).full, false);
assert.deepEqual(evaluateBinFullSafety({ plastic_bin_level: 'Full', general_bin_level: 'Low' }), { full: true, bins: ['plastic'] });
assert.deepEqual(evaluateBinFullSafety({ plastic_bin_level: 'Low', general_waste_count: 10 }), { full: true, bins: ['general'] });

console.log('Autonomous decision module verified');
JS;

        $process = new Process([$node, '--input-type=module', '-', resource_path('js/autonomous-decision.js')], base_path());
        $process->setInput($code)->setTimeout(30)->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
    }

    public function test_dynamic_arm_targeting_wrist_roll_and_median_smoothing(): void
    {
        $node = (new ExecutableFinder)->find('node');
        $this->assertNotNull($node);

        $code = <<<'JS'
import assert from 'node:assert/strict';
import { pathToFileURL } from 'node:url';
const { computeDynamicArmTarget, smoothDetectionSamples } = await import(pathToFileURL(process.argv[2]));

const frame = { width: 800, height: 600 };
const armPoses = {
    home: [110, 90, 90, 90, 90, 40],
    front: [110, 150, 100, 110, 90, 40],
    shovel: [110, 130, 80, 90, 90, 40],
    aimSpanDeg: 30,
    flatRollAngle: 180,
};

// 1. Standing upright bottle slightly left, halfway between shovel (86%) and front (72%) with ultrasonic missing low trash (999cm)
let plan = computeDynamicArmTarget(
    { label: 'plastic_bottle', score: 0.9, bbox: { x: 260, y: 334, width: 80, height: 140 } },
    frame,
    { centerCm: 999, armPoses }
);
assert.equal(plan.action, 'grab');
assert.equal(plan.aimDeg, 118);
assert.equal(plan.reachPercent, 50);
assert.equal(plan.shoulderDeg, 140);
assert.equal(plan.elbowDeg, 90);
assert.equal(plan.wristPitchDeg, 100);
assert.equal(plan.isWideFlat, false);
assert.equal(plan.wristRollDeg, 90);
assert.equal(plan.gripMode, 'rigid');
assert.equal(plan.needsEdgeCentering, false);

// 2. Truly lying-flat bottle (aspect 1.78 >= 1.75) on the right -> continuous right Base aim & Ch4 twists right to 180 deg
plan = computeDynamicArmTarget(
    { label: 'plastic_bottle', score: 0.88, bbox: { x: 460, y: 400, width: 160, height: 90 } },
    frame,
    { centerCm: 999, armPoses }
);
assert.equal(plan.aimDeg, 100);
assert.equal(plan.isWideFlat, true);
assert.equal(plan.wristRollDeg, 180);
assert.equal(plan.gripMode, 'rigid');

// 3. Crumpled wrapper (aspect 1.33 < 1.75) inside front shovel -> NO false wrist twist (stays 90), still uses flat flush grip
plan = computeDynamicArmTarget(
    { label: 'plastic_wrapper', score: 0.84, bbox: { x: 320, y: 430, width: 120, height: 90 } },
    frame,
    { centerCm: 999, armPoses }
);
assert.equal(plan.zone, 'shovel');
assert.equal(plan.shoulderDeg, 130);
assert.equal(plan.elbowDeg, 80);
assert.equal(plan.wristPitchDeg, 90);
assert.equal(plan.isWideFlat, false);
assert.equal(plan.wristRollDeg, 90);
assert.equal(plan.gripMode, 'flat');

// 4. Ch4 right-only safety clamp: never twists left below neutral home[4] (90 deg) even on wide flat paper
plan = computeDynamicArmTarget(
    { label: 'paper', score: 0.85, bbox: { x: 300, y: 400, width: 180, height: 90 } },
    frame,
    { armPoses: { ...armPoses, flatRollAngle: 20 } }
);
assert.equal(plan.isWideFlat, true);
assert.equal(plan.wristRollDeg, 90);

// 4b. Identical default Front & Shovel poses still adapt dynamically near vs far from camera bottomRatio
const samePoses = { ...armPoses, front: [110, 135, 90, 90, 90, 40], shovel: [110, 135, 90, 90, 90, 40] };
const farPlan = computeDynamicArmTarget(
    { label: 'plastic_bottle', score: 0.9, bbox: { x: 360, y: 312, width: 80, height: 120 } },
    frame,
    { armPoses: samePoses }
);
const nearPlan = computeDynamicArmTarget(
    { label: 'plastic_bottle', score: 0.9, bbox: { x: 360, y: 408, width: 80, height: 120 } },
    frame,
    { armPoses: samePoses }
);
assert.equal(farPlan.shoulderDeg, 143);
assert.equal(farPlan.elbowDeg, 100);
assert.equal(farPlan.wristPitchDeg, 96);
assert.equal(nearPlan.shoulderDeg, 129);
assert.equal(nearPlan.elbowDeg, 82);
assert.equal(nearPlan.wristPitchDeg, 85);

// 5. Extreme left edge inside grab zone triggers wheel micro-centering guard
plan = computeDynamicArmTarget(
    { label: 'metal_can', score: 0.9, bbox: { x: 20, y: 380, width: 80, height: 100 } },
    frame,
    { centerCm: 22, armPoses }
);
assert.equal(plan.needsEdgeCentering, true);
assert.equal(plan.edgeSteerCmd, 'L');

// 6. 3-frame median smoothing rejects a noisy outlier frame
const smoothed = smoothDetectionSamples([
    { detection: { label: 'plastic_bottle', score: 0.85, bbox: { x: 300, y: 340, width: 80, height: 120 } }, frameSize: frame, centerCm: 24 },
    { detection: { label: 'plastic_bottle', score: 0.72, bbox: { x: 520, y: 200, width: 90, height: 110 } }, frameSize: frame, centerCm: 38 },
    { detection: { label: 'plastic_bottle', score: 0.91, bbox: { x: 304, y: 344, width: 82, height: 122 } }, frameSize: frame, centerCm: 25 },
]);
assert.equal(smoothed.sampleCount, 3);
assert.equal(smoothed.detection.bbox.x, 304);
assert.equal(smoothed.detection.bbox.y, 340);
assert.equal(smoothed.centerCm, 25);

console.log('Dynamic arm targeting module verified');
JS;

        $process = new Process([$node, '--input-type=module', '-', resource_path('js/autonomous-decision.js')], base_path());
        $process->setInput($code)->setTimeout(30)->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
    }

    public function test_smart_approach_priority_blind_spot_and_obstacle_guard_cases(): void
    {
        $node = (new ExecutableFinder)->find('node');
        $this->assertNotNull($node);

        $code = <<<'JS'
import assert from 'node:assert/strict';
import { pathToFileURL } from 'node:url';
const {
    selectPriorityDetection,
    computeApproachPulse,
    shouldTriggerBlindSpotShovelGrab,
    shouldAbortApproachLoop,
} = await import(pathToFileURL(process.argv[2]));

const frame = { width: 800, height: 600 };

// 1. Closest-first priority picks nearby bottle (bottom 80%, score 0.72) over far higher-confidence bottle (bottom 35%, score 0.95)
const picked = selectPriorityDetection([
    { label: 'plastic_bottle', score: 0.95, bbox: { x: 360, y: 110, width: 60, height: 100 } },
    { label: 'plastic_bottle', score: 0.72, bbox: { x: 340, y: 360, width: 90, height: 120 } },
], frame);
assert.equal(picked.index, 1);

// 2. Proportional forward pulses: far target gets longer pulse than almost-in-reach target
const farPulse = computeApproachPulse({ steerCmd: 'F', bottomRatio: 0.30, centerXRatio: 0.5 });
const nearPulse = computeApproachPulse({ steerCmd: 'F', bottomRatio: 0.68, centerXRatio: 0.5 });
assert.equal(farPulse.blocked, false);
assert.equal(farPulse.cmd, 'F');
assert.ok(farPulse.durationMs > nearPulse.durationMs, `expected ${farPulse.durationMs} > ${nearPulse.durationMs}`);
assert.ok(nearPulse.durationMs >= 150 && nearPulse.durationMs <= 210);

// 3. Proportional turn pulses: slightly off-center gets shorter nudge than far edge
const smallTurn = computeApproachPulse({ steerCmd: 'L', bottomRatio: 0.5, centerXRatio: 0.34 });
const bigTurn = computeApproachPulse({ steerCmd: 'L', bottomRatio: 0.5, centerXRatio: 0.05 });
assert.ok(bigTurn.durationMs > smallTurn.durationMs);

// 4. Obstacle safety guard blocks forward pulse when wall < 18cm ahead while trash is still far
const blockedPulse = computeApproachPulse(
    { steerCmd: 'F', bottomRatio: 0.45, centerXRatio: 0.5 },
    { centerCm: 14, leftCm: 90, rightCm: 25 }
);
assert.equal(blockedPulse.blocked, true);
assert.equal(blockedPulse.cmd, 'S');
assert.equal(blockedPulse.avoidCmd, 'L');

// 5. Blind-spot front shovel grab triggers only when centered bottom target vanishes right after forward drive
const now = 10000;
assert.equal(shouldTriggerBlindSpotShovelGrab({
    detection: { label: 'plastic_wrapper', score: 0.85, bbox: { x: 320, y: 400, width: 120, height: 90 } },
    bottomRatio: 0.82,
    centerXRatio: 0.48,
    droveForward: true,
    seenAt: now - 700,
}, { now }), true);

assert.equal(shouldTriggerBlindSpotShovelGrab({
    detection: { label: 'plastic_wrapper', score: 0.85, bbox: { x: 320, y: 200, width: 120, height: 90 } },
    bottomRatio: 0.48,
    centerXRatio: 0.48,
    droveForward: true,
    seenAt: now - 700,
}, { now }), false);

assert.equal(shouldTriggerBlindSpotShovelGrab({
    detection: { label: 'plastic_wrapper', score: 0.85, bbox: { x: 320, y: 400, width: 120, height: 90 } },
    bottomRatio: 0.82,
    centerXRatio: 0.48,
    droveForward: true,
    seenAt: now - 5000,
}, { now }), false);

// 6. Max-approach anti-stuck guard
assert.equal(shouldAbortApproachLoop(9), false);
assert.equal(shouldAbortApproachLoop(10), true);

console.log('Smart approach module verified');
JS;

        $process = new Process([$node, '--input-type=module', '-', resource_path('js/autonomous-decision.js')], base_path());
        $process->setInput($code)->setTimeout(30)->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
    }

    public function test_commands_page_exposes_divided_basket_and_shovel_arm_calibration(): void
    {
        $admin = User::factory()->admin()->create();

        foreach ([route('robot.dashboard.commands'), route('robot.dashboard.advanced')] as $url) {
            $this->actingAs($admin)
                ->get($url)
                ->assertOk()
                ->assertSee('Test Plastic Drop (Left)')
                ->assertSee('Test General Drop (Right)')
                ->assertSee('Test Shovel Scoop')
                ->assertSee('Save Plastic Drop Left (All 6 Ch)')
                ->assertSee('Save General Drop Right (All 6 Ch)')
                ->assertSee('Save Shovel Scoop (All 6 Ch)')
                ->assertSee('id="armAimSpanRange"', false)
                ->assertSee('id="armFlatRollRange"', false);
        }

        $this->actingAs($admin)
            ->get(route('robot.dashboard.advanced'))
            ->assertOk()
            ->assertSee('Advanced Settings')
            ->assertSee('Camera Settings')
            ->assertSee('Camera Workbench')
            ->assertSee('Dataset Capture')
            ->assertSee('Box Labeler');

        $this->actingAs($admin)
            ->get(route('robot.dashboard.control'))
            ->assertOk()
            ->assertSee('id="quickStartAutoCleanButton"', false)
            ->assertSee('id="quickStopRobotButton"', false)
            ->assertSee('id="showGrabGuidesToggle"', false)
            ->assertSee('id="autonomousApproachToggle"', false)
            ->assertSee('Auto-Pick Up Trash')
            ->assertSee('Drive Closer to Trash')
            ->assertSee('Show Pickup Guide Lines')
            ->assertSee('id="testAimOnlyButton"', false)
            ->assertSee('id="cameraArmReach"', false)
            ->assertSee('id="cameraWristRoll"', false)
            ->assertSee('Left = Plastic Waste')
            ->assertSee('Right = General Waste')
            ->assertDontSee('id="armServoRange0"', false)
            ->assertDontSee('id="resetArmCalibrationBtn"', false);
    }
}
