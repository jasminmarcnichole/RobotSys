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

export function classifyDetectionZone(detection, frameSize, centerCm = null, options = {}) {
    const {
        frontBottomRatio = 0.68,
        shovelBottomRatio = 0.84,
        frontUltrasonicCm = 30,
        shovelUltrasonicCm = 18,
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

    const hasCenter = Number.isFinite(centerCm) && centerCm > 0 && centerCm < 400;
    const inShovelByVision = bottomRatio >= shovelBottomRatio;
    const inShovelByUltrasonic = hasCenter && centerCm <= shovelUltrasonicCm;
    const inFrontByVision = bottomRatio >= frontBottomRatio;
    const inFrontByUltrasonic = hasCenter && centerCm <= frontUltrasonicCm;

    if (inShovelByVision || inShovelByUltrasonic) {
        return {
            action: 'grab',
            zone: 'shovel',
            aimDir,
            steerCmd: 'S',
            bottomRatio,
            centerXRatio,
        };
    }

    if (inFrontByVision || inFrontByUltrasonic) {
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
