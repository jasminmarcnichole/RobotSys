export function boxesOverlap(beforeBox, afterBox) {
    if (!beforeBox || !afterBox) {
        return false;
    }

    const bx1 = Number(beforeBox.x);
    const by1 = Number(beforeBox.y);
    const bw = Number(beforeBox.width);
    const bh = Number(beforeBox.height);
    const ax1 = Number(afterBox.x);
    const ay1 = Number(afterBox.y);
    const aw = Number(afterBox.width);
    const ah = Number(afterBox.height);

    if (![bx1, by1, bw, bh, ax1, ay1, aw, ah].every(Number.isFinite) || bw <= 0 || bh <= 0 || aw <= 0 || ah <= 0) {
        return false;
    }

    const bx2 = bx1 + bw;
    const by2 = by1 + bh;
    const ax2 = ax1 + aw;
    const ay2 = ay1 + ah;

    const ix1 = Math.max(bx1, ax1);
    const iy1 = Math.max(by1, ay1);
    const ix2 = Math.min(bx2, ax2);
    const iy2 = Math.min(by2, ay2);
    const interW = Math.max(0, ix2 - ix1);
    const interH = Math.max(0, iy2 - iy1);
    const interArea = interW * interH;
    const unionArea = bw * bh + aw * ah - interArea;
    const iou = unionArea > 0 ? interArea / unionArea : 0;

    if (iou >= 0.2) {
        return true;
    }

    const bCx = bx1 + bw / 2;
    const bCy = by1 + bh / 2;
    const aCx = ax1 + aw / 2;
    const aCy = ay1 + ah / 2;
    const distance = Math.hypot(aCx - bCx, aCy - bCy);
    const tolerance = Math.max(bw, bh) * 0.65;

    return distance <= tolerance;
}

export function evaluatePickupOutcome({
    targetDetection,
    afterFrames = [],
    beforeCenterCm = null,
    afterCenterCm = null,
}) {
    const validFrames = Array.isArray(afterFrames) ? afterFrames : [];
    const stillPresent = validFrames.some(
        (detections) => Array.isArray(detections) && detections.some((item) => boxesOverlap(targetDetection?.bbox, item?.bbox)),
    );

    const hasBeforeUltrasonic = Number.isFinite(beforeCenterCm) && beforeCenterCm > 0 && beforeCenterCm < 30;
    const hasAfterUltrasonic = Number.isFinite(afterCenterCm) && afterCenterCm > 0;
    const ultrasonicAvailable = hasBeforeUltrasonic && hasAfterUltrasonic;

    if (ultrasonicAvailable) {
        const ultrasonicCleared = afterCenterCm >= 35 || afterCenterCm >= beforeCenterCm + 10;
        const succeeded = !stillPresent && ultrasonicCleared;

        return {
            outcome: succeeded ? 'success' : 'failed',
            method: 'camera_and_ultrasonic',
            stillPresent,
            reason: succeeded
                ? `Object cleared from camera view and center ultrasonic (${beforeCenterCm.toFixed(1)} cm -> ${afterCenterCm.toFixed(1)} cm).`
                : stillPresent
                    ? 'Object remained in the target floor region after grab.'
                    : `Center ultrasonic stayed obstructed (${beforeCenterCm.toFixed(1)} cm -> ${afterCenterCm.toFixed(1)} cm).`,
        };
    }

    return {
        outcome: stillPresent ? 'failed' : 'success',
        method: 'camera_only',
        stillPresent,
        reason: stillPresent
            ? 'Software camera check: object is still visible at the target spot after grab.'
            : 'Software camera check: target object cleared from the camera view after grab.',
    };
}
