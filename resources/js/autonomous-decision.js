export const DEFAULT_DYNAMIC_ARM_CONFIG = {
    aimSpanDeg: 35,
    flatRollAngle: 180,
    flatAspectRatio: 1.75,
    flatThinAspectRatio: 1.75,
    edgeGuardMargin: 0.25,
};

export const GRAB_ZONE_THRESHOLDS = {
    frontBottomRatio: 0.72,
    shovelBottomRatio: 0.86,
    emergencyUltrasonicCm: 15,
    emergencyMinBottomRatio: 0.55,
    blindSpotMinBottomRatio: 0.78,
    blindSpotMaxAgeMs: 2800,
    maxApproachSteps: 10,
};

const clamp = (value, min, max) => Math.max(min, Math.min(max, value));
const lerp = (start, end, t) => start + (end - start) * clamp(t, 0, 1);

const FLAT_WASTE_KEYWORDS = ['paper', 'wrapper', 'bag', 'cardboard', 'foil', 'sachet', 'tissue'];

export function isFlatTrashLabel(label) {
    const normalized = String(label ?? '').trim().toLowerCase();
    return FLAT_WASTE_KEYWORDS.some((keyword) => normalized.includes(keyword));
}

export function getAimDirection(detection, frameSize) {
    if (!detection?.bbox || !frameSize?.width) {
        return 'center';
    }
    const centerX = detection.bbox.x + detection.bbox.width / 2;
    if (centerX < frameSize.width / 3) {
        return 'left';
    }
    if (centerX > (frameSize.width * 2) / 3) {
        return 'right';
    }
    return 'center';
}

export function selectPriorityDetection(detections, frameSize, options = {}) {
    if (!Array.isArray(detections) || !detections.length || !frameSize?.width || !frameSize?.height) {
        return null;
    }
    const { previousLabel = null, previousCenterXRatio = null } = options;
    let best = null;

    detections.forEach((detection, index) => {
        if (!detection?.bbox) {
            return;
        }
        const centerXRatio = clamp((detection.bbox.x + detection.bbox.width / 2) / frameSize.width, 0, 1);
        const bottomRatio = clamp((detection.bbox.y + detection.bbox.height) / frameSize.height, 0, 1);
        const centerBonus = (1 - Math.abs(centerXRatio - 0.5) * 2) * 0.06;
        const sameLabel = previousLabel && String(detection.label ?? '').toLowerCase() === String(previousLabel).toLowerCase();
        const closeHorizontal = Number.isFinite(previousCenterXRatio) && Math.abs(centerXRatio - previousCenterXRatio) <= 0.18;
        const stickinessBonus = sameLabel && closeHorizontal ? 0.05 : 0;
        const priorityScore = bottomRatio + centerBonus + stickinessBonus;

        if (!best || priorityScore > best.priorityScore) {
            best = { detection, index, bottomRatio, centerXRatio, priorityScore };
        }
    });

    return best;
}

export function classifyDetectionZone(detection, frameSize, centerCm = null, options = {}) {
    const {
        frontBottomRatio = GRAB_ZONE_THRESHOLDS.frontBottomRatio,
        shovelBottomRatio = GRAB_ZONE_THRESHOLDS.shovelBottomRatio,
        emergencyUltrasonicCm = GRAB_ZONE_THRESHOLDS.emergencyUltrasonicCm,
        emergencyMinBottomRatio = GRAB_ZONE_THRESHOLDS.emergencyMinBottomRatio,
    } = options;

    if (!detection?.bbox || !frameSize?.width || !frameSize?.height) {
        return {
            action: 'approach',
            zone: 'front',
            aimDir: 'center',
            steerCmd: 'F',
            bottomRatio: 0,
            centerXRatio: 0.5,
        };
    }

    const centerXRatio = (detection.bbox.x + detection.bbox.width / 2) / frameSize.width;
    const bottomRatio = (detection.bbox.y + detection.bbox.height) / frameSize.height;
    const aimDir = getAimDirection(detection, frameSize);

    // Camera-first zone classification: low trash passes beneath HC-SR04 beams, while walls behind trash
    // can read <30cm. Rely on camera bottomRatio for grab range, using ultrasonic only as an ultra-close safety stop.
    const hasCenter = Number.isFinite(centerCm) && centerCm > 0 && centerCm < 400;
    const inShovelByVision = bottomRatio >= shovelBottomRatio;
    const inFrontByVision = bottomRatio >= frontBottomRatio;
    const inCloseSafetyStop = hasCenter && centerCm <= emergencyUltrasonicCm && bottomRatio >= emergencyMinBottomRatio;

    if (inShovelByVision) {
        return {
            action: 'grab',
            zone: 'shovel',
            aimDir,
            steerCmd: 'S',
            bottomRatio,
            centerXRatio,
        };
    }

    if (inFrontByVision || inCloseSafetyStop) {
        return {
            action: 'grab',
            zone: 'front',
            aimDir,
            steerCmd: 'S',
            bottomRatio,
            centerXRatio,
        };
    }

    let steerCmd = 'F';
    if (centerXRatio < 0.36) {
        steerCmd = 'L';
    } else if (centerXRatio > 0.64) {
        steerCmd = 'R';
    }

    return {
        action: 'approach',
        zone: 'front',
        aimDir,
        steerCmd,
        bottomRatio,
        centerXRatio,
    };
}

export function computeDynamicArmTarget(detection, frameSize, options = {}) {
    const {
        centerCm = null,
        armPoses = null,
        dynamicConfig = {},
        zoneOverride = null,
        frontBottomRatio = GRAB_ZONE_THRESHOLDS.frontBottomRatio,
        shovelBottomRatio = GRAB_ZONE_THRESHOLDS.shovelBottomRatio,
        emergencyUltrasonicCm = GRAB_ZONE_THRESHOLDS.emergencyUltrasonicCm,
        emergencyMinBottomRatio = GRAB_ZONE_THRESHOLDS.emergencyMinBottomRatio,
    } = options;

    const config = {
        ...DEFAULT_DYNAMIC_ARM_CONFIG,
        ...dynamicConfig,
    };

    const homePose = Array.isArray(armPoses?.home) && armPoses.home.length === 6 ? armPoses.home : [110, 90, 90, 90, 90, 40];
    const frontPose = Array.isArray(armPoses?.front) && armPoses.front.length === 6 ? armPoses.front : [110, 135, 90, 90, 90, 40];
    const shovelPose = Array.isArray(armPoses?.shovel) && armPoses.shovel.length === 6 ? armPoses.shovel : [...frontPose];

    const aimSpanDeg = clamp(
        Math.round(Number(armPoses?.aimSpanDeg ?? config.aimSpanDeg) || DEFAULT_DYNAMIC_ARM_CONFIG.aimSpanDeg),
        10,
        60
    );
    const neutralRoll = clamp(Math.round(Number(homePose[4]) || 90), 0, 180);
    // Ch 4 Wrist Roll rotates freely only toward the right side (neutralRoll -> 180 deg)
    const configuredFlatRoll = Number(armPoses?.flatRollAngle ?? config.flatRollAngle);
    const rightFlatRoll = clamp(
        Math.round(Number.isFinite(configuredFlatRoll) ? Math.max(neutralRoll, configuredFlatRoll) : 180),
        neutralRoll,
        180
    );

    const zoneInfo = classifyDetectionZone(detection, frameSize, centerCm, {
        frontBottomRatio,
        shovelBottomRatio,
        emergencyUltrasonicCm,
        emergencyMinBottomRatio,
    });
    const effectiveZone = zoneOverride === 'shovel' || zoneOverride === 'front' ? zoneOverride : zoneInfo.zone;

    const bbox = detection?.bbox ?? null;
    const width = Math.max(1, Number(bbox?.width) || 1);
    const height = Math.max(1, Number(bbox?.height) || 1);
    const aspectRatio = width / height;

    // Continuous left/right Base aiming (Ch 0: higher angle = left, lower angle = right)
    const anchorBase = effectiveZone === 'shovel' ? Number(shovelPose[0]) : Number(frontPose[0]);
    const horizontalOffset = clamp((0.5 - zoneInfo.centerXRatio) * 2, -1, 1);
    const aimDeg = clamp(Math.round(anchorBase + horizontalOffset * aimSpanDeg), 0, 180);

    // Camera-only near-to-far reach ratio (0.0 = closest in Shovel -> 1.0 = farthest in Front Floor)
    const visionSpan = Math.max(0.01, shovelBottomRatio - frontBottomRatio);
    const visionReach = clamp((shovelBottomRatio - zoneInfo.bottomRatio) / visionSpan, 0, 1);
    const reachRatio = zoneOverride === 'shovel' ? 0 : visionReach;

    // If Shovel and Front poses are calibrated distinctly, interpolate smoothly between them;
    // otherwise apply a camera-driven dynamic reach delta around the saved Front pose so reach still adapts!
    const hasDistinctReachPoses = Math.abs(Number(frontPose[1]) - Number(shovelPose[1])) >= 4
        || Math.abs(Number(frontPose[2]) - Number(shovelPose[2])) >= 4
        || Math.abs(Number(frontPose[3]) - Number(shovelPose[3])) >= 4;

    let shoulderDeg;
    let elbowDeg;
    let wristPitchDeg;
    if (hasDistinctReachPoses) {
        shoulderDeg = clamp(Math.round(lerp(Number(shovelPose[1]), Number(frontPose[1]), reachRatio)), 0, 180);
        elbowDeg = clamp(Math.round(lerp(Number(shovelPose[2]), Number(frontPose[2]), reachRatio)), 0, 180);
        wristPitchDeg = clamp(Math.round(lerp(Number(shovelPose[3]), Number(frontPose[3]), reachRatio)), 0, 180);
    } else {
        const deltaFactor = (reachRatio - 0.5) * 2; // -1.0 (near/shovel) .. 0.0 (mid) .. +1.0 (far front)
        const shoulderDelta = deltaFactor >= 0 ? deltaFactor * 8 : deltaFactor * 6;
        const elbowDelta = deltaFactor >= 0 ? deltaFactor * 10 : deltaFactor * 8;
        const wristDelta = deltaFactor >= 0 ? deltaFactor * 6 : deltaFactor * 5;
        shoulderDeg = clamp(Math.round(Number(frontPose[1]) + shoulderDelta), 0, 180);
        elbowDeg = clamp(Math.round(Number(frontPose[2]) + elbowDelta), 0, 180);
        wristPitchDeg = clamp(Math.round(Number(frontPose[3]) + wristDelta), 0, 180);
    }

    // Strict Right-Only Auto Wrist Roll (Ch 4): only twist right when box is genuinely lying flat horizontally
    const flatLabel = isFlatTrashLabel(detection?.label);
    const rollThreshold = flatLabel ? config.flatThinAspectRatio : config.flatAspectRatio;
    const isWideFlat = Boolean(bbox) && aspectRatio >= rollThreshold;
    const wristRollDeg = isWideFlat ? rightFlatRoll : neutralRoll;

    // Trash-type adaptive grip mode (flat/thin waste closes fully flush)
    const gripMode = flatLabel ? 'flat' : 'rigid';

    // Edge-guard wheel micro-centering for extreme frame edges
    const edgeMargin = clamp(Number(config.edgeGuardMargin) || DEFAULT_DYNAMIC_ARM_CONFIG.edgeGuardMargin, 0.05, 0.35);
    const needsEdgeCentering = zoneInfo.action === 'grab'
        && (zoneInfo.centerXRatio < edgeMargin || zoneInfo.centerXRatio > (1 - edgeMargin));
    const edgeSteerCmd = zoneInfo.centerXRatio < 0.5 ? 'L' : 'R';

    return {
        ...zoneInfo,
        zone: effectiveZone,
        aimDeg,
        shoulderDeg,
        elbowDeg,
        wristPitchDeg,
        wristRollDeg,
        neutralRoll,
        isWideFlat,
        hasDistinctReachPoses,
        aspectRatio: Number(aspectRatio.toFixed(2)),
        reachRatio: Number(reachRatio.toFixed(3)),
        reachPercent: Math.round(reachRatio * 100),
        gripMode,
        needsEdgeCentering,
        edgeSteerCmd,
    };
}

export function computeApproachPulse(decision, options = {}) {
    const {
        centerCm = null,
        leftCm = null,
        rightCm = null,
        obstacleStopCm = 18,
        mode = 'approach',
    } = options;

    if (!decision) {
        return { blocked: false, cmd: 'S', durationMs: 0, avoidCmd: 'L', reason: 'no_target' };
    }

    const cmd = mode === 'edge' ? decision.edgeSteerCmd : decision.steerCmd;
    const bottomRatio = clamp(Number(decision.bottomRatio) || 0, 0, 1);
    const centerXRatio = clamp(Number(decision.centerXRatio ?? 0.5), 0, 1);

    // Wall / obstacle safety guard while creeping forward on camera
    const hasCenterWall = Number.isFinite(centerCm) && centerCm > 0 && centerCm <= obstacleStopCm;
    if (cmd === 'F' && hasCenterWall && bottomRatio < 0.65) {
        const leftSpace = Number.isFinite(leftCm) && leftCm > 0 ? leftCm : 999;
        const rightSpace = Number.isFinite(rightCm) && rightCm > 0 ? rightCm : 999;
        return {
            blocked: true,
            cmd: 'S',
            durationMs: 0,
            avoidCmd: leftSpace >= rightSpace ? 'L' : 'R',
            reason: 'obstacle_ahead',
        };
    }

    if (cmd === 'F') {
        // Longer pulse when trash is far, short gentle creep when almost in reach
        const farFactor = clamp((GRAB_ZONE_THRESHOLDS.frontBottomRatio - bottomRatio) / 0.4, 0, 1);
        const durationMs = Math.round(lerp(160, 440, farFactor));
        return { blocked: false, cmd: 'F', durationMs, avoidCmd: null, reason: 'proportional_forward' };
    }

    if (cmd === 'L' || cmd === 'R') {
        // Tiny turn pulse when slightly off-center, stronger turn when near the edge
        const offCenter = clamp(Math.abs(centerXRatio - 0.5) * 2, 0, 1);
        const durationMs = Math.round(lerp(115, 250, offCenter));
        return { blocked: false, cmd, durationMs, avoidCmd: null, reason: mode === 'edge' ? 'edge_center' : 'proportional_turn' };
    }

    return { blocked: false, cmd: 'S', durationMs: 0, avoidCmd: null, reason: 'stopped' };
}

export function shouldTriggerBlindSpotShovelGrab(lastTracked, options = {}) {
    if (!lastTracked?.detection?.bbox || !lastTracked.droveForward) {
        return false;
    }
    const {
        now = Date.now(),
        minBottomRatio = GRAB_ZONE_THRESHOLDS.blindSpotMinBottomRatio,
        maxAgeMs = GRAB_ZONE_THRESHOLDS.blindSpotMaxAgeMs,
    } = options;

    if (Number.isFinite(lastTracked.seenAt) && (now - lastTracked.seenAt) > maxAgeMs) {
        return false;
    }

    const bottomRatio = Number(lastTracked.bottomRatio) || 0;
    const centerXRatio = Number(lastTracked.centerXRatio ?? 0.5);
    return bottomRatio >= minBottomRatio && centerXRatio >= 0.2 && centerXRatio <= 0.8;
}

export function shouldAbortApproachLoop(approachSteps, maxSteps = GRAB_ZONE_THRESHOLDS.maxApproachSteps) {
    return Number(approachSteps) >= maxSteps;
}

function median(values) {
    if (!values.length) {
        return 0;
    }
    const sorted = [...values].sort((a, b) => a - b);
    const mid = Math.floor(sorted.length / 2);
    return sorted.length % 2 === 1
        ? sorted[mid]
        : (sorted[mid - 1] + sorted[mid]) / 2;
}

export function smoothDetectionSamples(samples) {
    const valid = (Array.isArray(samples) ? samples : []).filter((item) => item?.detection?.bbox && item?.frameSize?.width && item?.frameSize?.height);
    if (!valid.length) {
        return null;
    }
    const latest = valid[valid.length - 1];
    const targetLabel = String(latest.detection.label ?? '').toLowerCase();
    const matched = valid.filter((item) => String(item.detection.label ?? '').toLowerCase() === targetLabel);
    const pool = matched.length ? matched : [latest];

    const normX = median(pool.map((item) => item.detection.bbox.x / item.frameSize.width));
    const normY = median(pool.map((item) => item.detection.bbox.y / item.frameSize.height));
    const normW = median(pool.map((item) => item.detection.bbox.width / item.frameSize.width));
    const normH = median(pool.map((item) => item.detection.bbox.height / item.frameSize.height));

    const frameW = latest.frameSize.width;
    const frameH = latest.frameSize.height;
    const x = clamp(Math.round(normX * frameW), 0, Math.max(0, frameW - 1));
    const y = clamp(Math.round(normY * frameH), 0, Math.max(0, frameH - 1));
    const width = clamp(Math.round(normW * frameW), 1, Math.max(1, frameW - x));
    const height = clamp(Math.round(normH * frameH), 1, Math.max(1, frameH - y));

    const validCenterCm = pool
        .map((item) => Number(item.centerCm))
        .filter((value) => Number.isFinite(value) && value > 0 && value < 400);

    return {
        detection: {
            label: latest.detection.label,
            score: Number(median(pool.map((item) => Number(item.detection.score) || 0)).toFixed(4)),
            bbox: { x, y, width, height },
        },
        frameSize: latest.frameSize,
        centerCm: validCenterCm.length ? Number(median(validCenterCm).toFixed(1)) : null,
        sampleCount: pool.length,
    };
}

export function shouldShovelNudge(beforeCenterCm = null, retryCount = 0) {
    if (retryCount >= 1) {
        return false;
    }
    if (Number.isFinite(beforeCenterCm) && beforeCenterCm > 0 && beforeCenterCm < 8) {
        return false;
    }
    return true;
}

export function evaluateBinFullSafety(telemetry) {
    if (!telemetry || typeof telemetry !== 'object') {
        return { full: false, bins: [] };
    }
    const bins = [];
    if (String(telemetry.plastic_bin_level ?? '').trim().toLowerCase() === 'full' || Number(telemetry.plastic_waste_count) >= 10) {
        bins.push('plastic');
    }
    if (String(telemetry.general_bin_level ?? '').trim().toLowerCase() === 'full' || Number(telemetry.general_waste_count) >= 10) {
        bins.push('general');
    }
    return { full: bins.length > 0, bins };
}
