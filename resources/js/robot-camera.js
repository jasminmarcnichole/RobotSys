import { TensorFlowLiteVision } from './tflite-vision';
import { requestJson, setMessage, setPill, setText } from './robot-ui';
import { evaluatePickupOutcome } from './pickup-verification';
import {
    GRAB_ZONE_THRESHOLDS,
    classifyDetectionZone,
    computeApproachPulse,
    computeDynamicArmTarget,
    evaluateBinFullSafety,
    getAimDirection,
    selectPriorityDetection,
    shouldAbortApproachLoop,
    shouldShovelNudge,
    shouldTriggerBlindSpotShovelGrab,
    smoothDetectionSamples,
} from './autonomous-decision';

export function setupCamera(dashboard) {
    const get = (id) => document.getElementById(id);
    const video = get('cameraFeed');
    const streamImage = get('cameraStream');
    const snapshot = get('cameraSnapshot');
    const overlay = get('detectionOverlay');
    const placeholder = get('cameraPlaceholder');
    const material = get('cameraTrashType');
    const objectSelect = get('cameraObjectSelect');
    const preview = get('cameraEvidencePreview');
    const modelSelect = get('cameraModelSelect');
    let modelId = dashboard.vision.defaultModel;
    const createVision = () => {
        const model = dashboard.vision.models[modelId];
        const v = new TensorFlowLiteVision(model.url, model.inputSize);
        v.labels = model.labels || null;
        v.inferUrl = model.backendInfer ? (dashboard.urls?.cameraInfer ?? null) : null;
        return v;
    };
    let vision = createVision();
    let stream = null;
    let source = null;
    let mode = 'idle';
    let generation = 0;
    let timer = null;
    let fetching = null;
    let lastFrame = null;
    let selectedIndex = 0;
    let saving = false;
    let lastVideoTime = null;
    let waitingSince = null;
    let previewGeneration = 0;
    let previewTimer = null;
    let streamPreviewState = 'idle';
    let consecutiveDetections = 0;
    let noDetectionFrames = 0;
    let approachActive = false;
    let binFullHalted = false;
    let lastAutoGrabAt = 0;
    let verifyingPickup = false;
    let lastTargetMeta = null;
    let espLastProbeAt = 0;
    let espLastStatus = null;
    let targetSampleBuffer = [];
    let edgeCenterAttempts = 0;
    let approachSteps = 0;
    let lastTrackedApproach = null;
    const frameTimeout = 5000;
    const robotControlBase = (dashboard.urls?.robotControl || 'http://192.168.4.1').replace(/\/+$/, '');
    const isMixedContentControl = window.location?.protocol === 'https:' && robotControlBase.startsWith('http://');
    const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

    async function readEsp32Status({ force = false } = {}) {
        if (isMixedContentControl) {
            return null;
        }
        if (!force && espLastStatus === null && espLastProbeAt > 0 && (Date.now() - espLastProbeAt < 2500)) {
            return null;
        }
        try {
            const response = await fetch(`${robotControlBase}/status`, {
                method: 'GET',
                mode: 'cors',
                cache: 'no-store',
                signal: globalThis.AbortSignal?.timeout?.(850),
            });
            espLastProbeAt = Date.now();
            if (!response.ok) {
                espLastStatus = null;
                return null;
            }
            const data = await response.json();
            espLastStatus = data;
            return data;
        } catch {
            espLastProbeAt = Date.now();
            espLastStatus = null;
            return null;
        }
    }

    async function sendEsp32Cmd(c) {
        if (isMixedContentControl) {
            return null;
        }
        try {
            const response = await fetch(`${robotControlBase}/cmd?c=${encodeURIComponent(c)}`, {
                method: 'GET',
                mode: 'cors',
                cache: 'no-store',
                signal: globalThis.AbortSignal?.timeout?.(850),
            });
            return response.ok ? await response.text() : null;
        } catch {
            return null;
        }
    }

    async function pulseEsp32Drive(c, durationMs) {
        await sendEsp32Cmd(c);
        await sleep(durationMs);
        await sendEsp32Cmd('S');
    }

    async function captureFreshDetectionFrame(runToken) {
        if (runToken !== generation || mode !== 'live' || !source || source === 'uploaded_image') {
            return null;
        }
        const capturedCanvas = await captureFrame();
        if (!capturedCanvas || runToken !== generation || mode !== 'live') {
            return null;
        }
        const result = await vision.detect(capturedCanvas);
        if (runToken !== generation || mode !== 'live') {
            return null;
        }
        const rawDetections = normalizeDetections(result, capturedCanvas);
        const filtered = rawDetections.filter((item) => item.score >= threshold());
        lastFrame = {
            canvas: capturedCanvas,
            rawDetections,
            detections: filtered,
            inferenceMs: result.inferenceMs,
            engine: result.engine ?? null,
            engineMode: result.engineMode ?? null,
            saved: false,
            source,
            modelId,
        };
        if (source === 'esp32_camera' && streamPreviewState !== 'live') {
            showFrame(capturedCanvas);
        }
        selectedIndex = 0;
        updateResult();
        return { canvas: capturedCanvas, detections: filtered };
    }

    async function executeEsp32Grab({
        dir,
        bin,
        zone,
        aimDeg = null,
        s1 = null,
        s2 = null,
        s3 = null,
        s4 = null,
        grip = 'rigid',
        runToken,
    }) {
        if (isMixedContentControl) {
            return { started: false, busy: false, afterCenterCm: null };
        }
        const params = new URLSearchParams({ dir, bin, zone, grip });
        if (Number.isFinite(aimDeg)) params.set('aimDeg', String(Math.round(aimDeg)));
        if (Number.isFinite(s1)) params.set('s1', String(Math.round(s1)));
        if (Number.isFinite(s2)) params.set('s2', String(Math.round(s2)));
        if (Number.isFinite(s3)) params.set('s3', String(Math.round(s3)));
        if (Number.isFinite(s4)) params.set('s4', String(Math.round(s4)));
        const url = `${robotControlBase}/grab?${params.toString()}`;
        let text = '';
        try {
            let response = await fetch(url, {
                method: 'GET',
                mode: 'cors',
                cache: 'no-store',
                signal: globalThis.AbortSignal?.timeout?.(1500),
            });
            text = (await response.text()).trim();
            if (text.includes('BUSY_OR_COOLDOWN')) {
                await sleep(1100);
                if (runToken !== generation) {
                    return { started: false, busy: true, afterCenterCm: null };
                }
                response = await fetch(url, {
                    method: 'GET',
                    mode: 'cors',
                    cache: 'no-store',
                    signal: globalThis.AbortSignal?.timeout?.(1500),
                });
                text = (await response.text()).trim();
            }
        } catch {
            return { started: false, busy: false, afterCenterCm: null };
        }

        if (text.includes('BUSY_OR_COOLDOWN')) {
            return { started: false, busy: true, afterCenterCm: null };
        }
        if (!text.includes('GRAB_STARTED')) {
            return { started: false, busy: false, afterCenterCm: null };
        }

        const aimTag = Number.isFinite(aimDeg) ? `S0=${Math.round(aimDeg)}°` : dir.toUpperCase();
        const rollTag = Number.isFinite(s4) ? `, S4=${Math.round(s4)}°` : '';
        setText('armGrabStatus', `Arm grabbing (${zone.toUpperCase()} ${aimTag}${rollTag} -> ${bin.toUpperCase()} ${bin === 'plastic' ? 'LEFT' : 'RIGHT'})...`);
        const deadline = Date.now() + 18000;
        while (Date.now() < deadline && runToken === generation) {
            await sleep(500);
            const currentStatus = await readEsp32Status({ force: true });
            if (!currentStatus || currentStatus.state !== 'GRABBING') {
                break;
            }
        }
        await sleep(750);
        const afterStatus = await readEsp32Status({ force: true });
        const afterCenterCm = Number.isFinite(Number(afterStatus?.center)) ? Number(afterStatus.center) : null;
        return { started: true, busy: false, afterCenterCm };
    }

    async function testDynamicAimOnly() {
        const detection = selectedDetection();
        if (!detection || !lastFrame?.canvas || verifyingPickup) {
            return;
        }
        if (isMixedContentControl) {
            setText('armGrabStatus', 'Aim preview blocked on HTTPS — open RobotSys via local HTTP to talk to 192.168.4.1.');
            return;
        }
        verifyingPickup = true;
        controls();
        try {
            const espStatus = await readEsp32Status({ force: true });
            const centerCm = Number.isFinite(Number(espStatus?.center)) ? Number(espStatus.center) : null;
            const smoothed = targetSampleBuffer.length ? smoothDetectionSamples(targetSampleBuffer) : null;
            const useTarget = smoothed && String(smoothed.detection.label).toLowerCase() === String(detection.label).toLowerCase()
                ? smoothed.detection
                : detection;
            const plan = computeDynamicArmTarget(useTarget, lastFrame.canvas, {
                centerCm: smoothed?.centerCm ?? centerCm,
                armPoses: dashboard.armPoses,
            });
            const params = new URLSearchParams({
                aimDeg: String(plan.aimDeg),
                s1: String(plan.shoulderDeg),
                s2: String(plan.elbowDeg),
                s3: String(plan.wristPitchDeg),
                s4: String(plan.wristRollDeg),
            });
            setText('armGrabStatus', `Aiming preview -> S0:${plan.aimDeg}° S1:${plan.shoulderDeg}° S2:${plan.elbowDeg}° S3:${plan.wristPitchDeg}° S4:${plan.wristRollDeg}° (${plan.isWideFlat ? 'FLAT R' : 'UPRIGHT'})...`);
            const res = await fetch(`${robotControlBase}/arm/aim?${params.toString()}`, {
                method: 'GET',
                mode: 'cors',
                cache: 'no-store',
                signal: globalThis.AbortSignal?.timeout?.(2500),
            });
            if (!res.ok) {
                throw new Error('ESP32 /arm/aim unavailable');
            }
            setText('armGrabStatus', `Aim preview OK — S0:${plan.aimDeg}° | Reach ${plan.reachPercent}% (S1:${plan.shoulderDeg}°) | S4:${plan.wristRollDeg}° (${plan.isWideFlat ? 'Flat Right' : 'Upright'}). Tap Home Arm when done.`);
        } catch {
            setText('armGrabStatus', 'Could not reach Main ESP32 (192.168.4.1) for Aim Preview — check Wi-Fi or re-upload firmware.');
        } finally {
            verifyingPickup = false;
            controls();
        }
    }

    async function collectVerificationFrames(runToken) {
        const frames = [];
        for (let attempt = 0; attempt < 2; attempt++) {
            if (runToken !== generation || mode !== 'live') {
                return frames;
            }
            if (attempt > 0) {
                await sleep(450);
            }
            const next = await captureFreshDetectionFrame(runToken);
            if (next) {
                frames.push(next.detections);
            }
        }
        return frames;
    }

    async function recordPickupOutcome({ outcome, bin, label = null, confidence = null, method = 'camera_only', remarks = null }) {
        if (!dashboard.urls?.pickups) {
            return null;
        }
        const result = await requestJson(dashboard.urls.pickups, {
            method: 'POST',
            body: JSON.stringify({
                robot_id: dashboard.robotId,
                outcome,
                bin,
                detected_object_label: label,
                detection_confidence: confidence,
                verification_method: method,
                remarks,
            }),
        });
        if (result?.data) {
            window.dispatchEvent(new CustomEvent('robot:pickup-recorded', { detail: result.data }));
        }
        const prefix = outcome === 'success' ? 'Verified SUCCESS' : 'Verified FAILED';
        setText('armGrabStatus', `${prefix} (${method.replace(/_/g, ' ')}) — ${result?.message ?? `${bin} bin updated.`}`);
        return result;
    }

    async function recordManualPickup(outcome) {
        if (verifyingPickup) {
            return;
        }
        const detection = selectedDetection();
        const bin = detection ? getTargetBin(detection) : (lastTargetMeta?.bin ?? 'general');
        const label = detection?.label ?? lastTargetMeta?.label ?? null;
        const confidence = detection?.score !== undefined
            ? Number((detection.score * 100).toFixed(2))
            : (lastTargetMeta?.score !== undefined ? Number((lastTargetMeta.score * 100).toFixed(2)) : null);
        if (!label && !lastTargetMeta) {
            return;
        }
        verifyingPickup = true;
        controls();
        setText('armGrabStatus', `Recording manual ${outcome} (${bin} bin)...`);
        try {
            await recordPickupOutcome({
                outcome,
                bin,
                label,
                confidence,
                method: 'manual_override',
                remarks: `Operator manually recorded ${outcome} pickup for ${bin} bin.`,
            });
        } catch (error) {
            setText('armGrabStatus', error.message || 'Could not record pickup outcome.');
        } finally {
            verifyingPickup = false;
            controls();
        }
    }

    function getTargetBin(detection) {
        if (material?.value) {
            return material.value.toLowerCase().includes('plastic') ? 'plastic' : 'general';
        }
        const label = String(detection?.label ?? '').toLowerCase();
        if (label.includes('plastic') || label.includes('bottle') || label.includes('wrapper')) {
            return 'plastic';
        }
        return 'general';
    }

    async function triggerRobotGrab(detection = selectedDetection(), canvas = lastFrame?.canvas, options = {}) {
        if (!detection || verifyingPickup) {
            return;
        }
        let target = {
            label: detection.label,
            score: detection.score,
            bbox: detection.bbox ? { ...detection.bbox } : null,
        };
        let bin = getTargetBin(target);
        verifyingPickup = true;
        const runToken = generation;
        controls();

        try {
            const beforeStatus = await readEsp32Status({ force: true });
            const beforeCenterCm = Number.isFinite(Number(options.centerCm))
                ? Number(options.centerCm)
                : (Number.isFinite(Number(beforeStatus?.center)) ? Number(beforeStatus.center) : null);
            const plan = computeDynamicArmTarget(target, canvas, {
                centerCm: beforeCenterCm,
                armPoses: dashboard.armPoses,
                zoneOverride: options.zone ?? null,
            });
            const dir = plan.aimDir;
            const initialZone = options.zone ?? (plan.zone === 'shovel' ? 'shovel' : 'front');
            lastTargetMeta = { ...target, dir, bin, zone: initialZone, aimDeg: plan.aimDeg, wristRollDeg: plan.wristRollDeg };

            if (beforeStatus?.ok) {
                await sendEsp32Cmd('S');
            }

            setText('armGrabStatus', `Contacting ESP32 (${initialZone.toUpperCase()} S0=${plan.aimDeg}° S1=${plan.shoulderDeg}° S4=${plan.wristRollDeg}° ${plan.gripMode.toUpperCase()} -> ${bin.toUpperCase()})...`);
            const grabResult = await executeEsp32Grab({
                dir,
                bin,
                zone: initialZone,
                aimDeg: plan.aimDeg,
                s1: plan.shoulderDeg,
                s2: plan.elbowDeg,
                s3: plan.wristPitchDeg,
                s4: plan.wristRollDeg,
                grip: plan.gripMode,
                runToken,
            });

            if (grabResult.busy) {
                setText('armGrabStatus', 'Robot ESP32 is busy or cooling down — try again in a moment.');
                return;
            }

            const esp32GrabStarted = grabResult.started;
            let afterCenterCm = grabResult.afterCenterCm;
            const canCheckLiveCamera = runToken === generation && mode === 'live' && source && source !== 'uploaded_image';

            if (!esp32GrabStarted) {
                if (!canCheckLiveCamera) {
                    setText('armGrabStatus', 'ESP32 offline — start a live camera for auto-verify, or tap Record Success / Record Failed.');
                    return;
                }
                for (let seconds = 3; seconds >= 1; seconds--) {
                    if (runToken !== generation || mode !== 'live') {
                        return;
                    }
                    setText('armGrabStatus', `Software verify (${bin.toUpperCase()} ${bin === 'plastic' ? 'LEFT' : 'RIGHT'}): remove/move object now — checking camera in ${seconds}s...`);
                    await sleep(1000);
                }
            }

            if (runToken !== generation || mode !== 'live' || !source || source === 'uploaded_image') {
                if (esp32GrabStarted) {
                    setText('armGrabStatus', 'Arm grab finished (camera not live) — tap Record Success or Record Failed to log.');
                }
                return;
            }

            setText('armGrabStatus', 'Verifying pickup from live camera (2 frames)...');
            const afterFrames = await collectVerificationFrames(runToken);
            if (!afterFrames.length) {
                setText('armGrabStatus', 'Could not capture verification frame — tap Record Success or Record Failed.');
                return;
            }

            let evaluation = evaluatePickupOutcome({
                targetDetection: target,
                afterFrames,
                beforeCenterCm,
                afterCenterCm,
            });
            let recoveryNote = '';

            // Shovel Scoop Recovery: if Attempt 1 failed and ESP32 is online, nudge forward slightly
            // so the missed object enters the front shovel, re-detect it, and retry once with zone=shovel.
            if (evaluation.outcome === 'failed'
                && esp32GrabStarted
                && (options.allowShovelRecovery !== false)
                && shouldShovelNudge(beforeCenterCm, 0)) {
                setText('armGrabStatus', 'Missed grab — nudging onto front shovel & re-scanning...');
                await pulseEsp32Drive('F', 280);
                await sleep(500);

                const rescan = await captureFreshDetectionFrame(runToken);
                if (rescan?.detections?.length) {
                    const retryDet = rescan.detections[0];
                    const retryTarget = {
                        label: retryDet.label,
                        score: retryDet.score,
                        bbox: retryDet.bbox ? { ...retryDet.bbox } : null,
                    };
                    const retryPlan = computeDynamicArmTarget(retryTarget, rescan.canvas, {
                        armPoses: dashboard.armPoses,
                        zoneOverride: 'shovel',
                    });
                    const retryBin = material?.value ? bin : getTargetBin(retryTarget);

                    setText('armGrabStatus', `Shovel re-detected ${retryTarget.label} — re-aiming S0=${retryPlan.aimDeg}° S4=${retryPlan.wristRollDeg}° from scoop...`);
                    const retryGrab = await executeEsp32Grab({
                        dir: retryPlan.aimDir,
                        bin: retryBin,
                        zone: 'shovel',
                        aimDeg: retryPlan.aimDeg,
                        s1: retryPlan.shoulderDeg,
                        s2: retryPlan.elbowDeg,
                        s3: retryPlan.wristPitchDeg,
                        s4: retryPlan.wristRollDeg,
                        grip: retryPlan.gripMode,
                        runToken,
                    });

                    if (retryGrab.started && runToken === generation && mode === 'live') {
                        const retryFrames = await collectVerificationFrames(runToken);
                        if (retryFrames.length) {
                            const retryEval = evaluatePickupOutcome({
                                targetDetection: retryTarget,
                                afterFrames: retryFrames,
                                beforeCenterCm,
                                afterCenterCm: retryGrab.afterCenterCm,
                            });
                            target = retryTarget;
                            bin = retryBin;
                            evaluation = retryEval;
                            recoveryNote = retryEval.outcome === 'success'
                                ? ' Recovered via front shovel re-detection.'
                                : ' Still uncollected after front shovel retry.';
                        }
                    }
                } else {
                    recoveryNote = ' Front shovel nudge ran; item left camera view before retry.';
                }
            }

            const savedResult = await recordPickupOutcome({
                outcome: evaluation.outcome,
                bin,
                label: target.label,
                confidence: Number((target.score * 100).toFixed(2)),
                method: evaluation.method,
                remarks: `${evaluation.reason}${recoveryNote}`,
            });
            lastAutoGrabAt = Date.now();

            const binSafety = evaluateBinFullSafety(savedResult?.data);
            if (binSafety.full) {
                binFullHalted = true;
                if (esp32GrabStarted) {
                    await sendEsp32Cmd('S');
                }
                setText('armGrabStatus', `Bin FULL (${binSafety.bins.join(' & ')}) — Autonomous patrol stopped. Empty / Reset Bins to continue.`);
            } else if (options.resumeAutoAfter && esp32GrabStarted && runToken === generation && get('autoGrabToggle')?.checked && get('autonomousApproachToggle')?.checked) {
                if (evaluation.outcome === 'failed') {
                    setText('armGrabStatus', 'Pickup failed after shovel retry — bypassing obstacle & resuming AUTO patrol...');
                    await pulseEsp32Drive('B', 280);
                    await pulseEsp32Drive('L', 350);
                } else {
                    await sleep(450);
                }
                if (runToken === generation && get('autoGrabToggle')?.checked) {
                    await sendEsp32Cmd('A');
                }
            }
        } catch (error) {
            setText('armGrabStatus', error.message || 'Pickup verification failed.');
        } finally {
            verifyingPickup = false;
            controls();
        }
    }

    const message = (text, tone = 'secondary') => setMessage(get('cameraMessage'), text, tone);
    const status = (label, tone = 'secondary') => setPill(get('camera_status'), tone, label);
    const engineStatus = (label, tone = 'secondary') => setPill(get('cameraEngineBadge'), tone, label);
    const threshold = () => Number(get('cameraThreshold')?.value ?? 60) / 100;
    const selectedDetection = () => lastFrame?.detections[selectedIndex];
    const setDisabled = (id, disabled) => { if (get(id)) { get(id).disabled = disabled; } };

    function updateModelWarning() {
        const warning = get('cameraModelWarning');
        if (warning) {
            warning.textContent = dashboard.vision.models[modelId].warning ?? '';
            warning.classList[warning.textContent ? 'remove' : 'add']('hidden');
        }
    }

    function controls() {
        const busy = mode === 'loading' || saving;
        setDisabled('startCameraButton', busy || Boolean(source && source !== 'uploaded_image'));
        setDisabled('startEspCameraButton', busy || !dashboard.urls.cameraSnapshot || Boolean(source && source !== 'uploaded_image'));
        setDisabled('stopCameraButton', !source && mode !== 'loading');
        setDisabled('liveDetectionButton', busy || !source || source === 'uploaded_image');
        setDisabled('captureDetectionButton', busy || mode !== 'live' || !selectedDetection());
        setDisabled('grabDetectedWasteButton', busy || verifyingPickup || !selectedDetection());
        setDisabled('testAimOnlyButton', busy || verifyingPickup || !selectedDetection());
        setDisabled('recordPickupSuccessButton', busy || verifyingPickup || (!selectedDetection() && !lastTargetMeta));
        setDisabled('recordPickupFailedButton', busy || verifyingPickup || (!selectedDetection() && !lastTargetMeta));
        setDisabled('saveCameraDetectionButton', saving || mode !== 'review' || !selectedDetection() || !material.value || lastFrame?.saved);
        setDisabled('cameraImageInput', busy);
        setDisabled('cameraDeviceSelect', busy || Boolean(source && source !== 'uploaded_image'));
        setDisabled('cameraModelSelect', busy || Boolean(source && source !== 'uploaded_image'));
        setDisabled('cameraTrashType', saving || mode !== 'review' || lastFrame?.saved || !selectedDetection());
        setDisabled('cameraObjectSelect', saving || mode !== 'review' || lastFrame?.saved);
        setDisabled('cameraThreshold', saving || mode === 'loading');
        const retryStream = get('retryEspStreamButton');
        if (retryStream) {
            const canRetry = source === 'esp32_camera' && mode === 'live' && streamPreviewState === 'failed';
            retryStream.classList[canRetry ? 'remove' : 'add']('hidden');
            retryStream.disabled = !canRetry || busy;
        }
        const toggle = get('liveDetectionButton');
        if (toggle) {
            const label = toggle.querySelector('[data-button-label]');
            (label ?? toggle).textContent = mode === 'live' ? 'Pause detection' : 'Resume detection';
        }
    }

    function showFrame(canvas) {
        snapshot.width = canvas.width;
        snapshot.height = canvas.height;
        snapshot.getContext('2d').drawImage(canvas, 0, 0);
        snapshot.classList.remove('hidden');
        video.classList.add('hidden');
        streamImage?.classList.add('hidden');
        placeholder.classList.add('hidden');
    }

    function stopStreamPreview() {
        previewGeneration++;
        clearTimeout(previewTimer);
        if (streamImage) {
            streamImage.onload = null;
            streamImage.onerror = null;
            streamImage.removeAttribute('src');
            streamImage.classList.add('hidden');
        }
        streamPreviewState = 'idle';
    }

    function startStreamPreview() {
        if (streamPreviewState === 'connecting' || streamPreviewState === 'live') {
            return;
        }
        stopStreamPreview();
        if (!streamImage || !dashboard.urls.cameraStream) {
            streamPreviewState = 'unavailable';
            setText('cameraPreviewStatus', 'Snapshot preview');
            return;
        }
        const token = previewGeneration;
        const fail = (label = 'Snapshot preview (stream unavailable)') => {
            if (token !== previewGeneration || source !== 'esp32_camera') {
                return;
            }
            stopStreamPreview();
            streamPreviewState = 'failed';
            setText('cameraPreviewStatus', label);
            if (lastFrame && mode === 'live') {
                showFrame(lastFrame.canvas);
                drawOverlay();
            }
            controls();
        };
        let url;
        try {
            url = new URL(dashboard.urls.cameraStream);
            if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) {
                throw new Error('Invalid stream address.');
            }
        } catch {
            fail('Snapshot preview (invalid stream address)');
            return;
        }
        if (window.location?.protocol === 'https:' && url.protocol === 'http:') {
            fail('Snapshot preview (HTTPS stream required)');
            return;
        }
        streamPreviewState = 'connecting';
        setText('cameraPreviewStatus', 'Connecting live stream');
        streamImage.onload = () => {
            if (token !== previewGeneration || source !== 'esp32_camera' || !['live', 'loading'].includes(mode)) {
                return;
            }
            clearTimeout(previewTimer);
            streamPreviewState = 'live';
            streamImage.classList.remove('hidden');
            snapshot.classList.add('hidden');
            video.classList.add('hidden');
            placeholder.classList.add('hidden');
            setText('cameraPreviewStatus', 'Live MJPEG stream');
            controls();
        };
        streamImage.onerror = () => fail();
        previewTimer = setTimeout(() => fail(), 8000);
        streamImage.src = url.href;
        controls();
    }

    function drawOverlay() {
        if (lastFrame) {
            overlay.classList.remove('hidden');
        }
        const bounds = overlay.getBoundingClientRect();
        const ratio = window.devicePixelRatio || 1;
        overlay.width = Math.round(bounds.width * ratio);
        overlay.height = Math.round(bounds.height * ratio);
        const context = overlay.getContext('2d');
        context.scale(ratio, ratio);
        context.clearRect(0, 0, bounds.width, bounds.height);
        if (!lastFrame || !bounds.width) {
            return;
        }
        overlay.classList.remove('hidden');
        const { width, height } = lastFrame.canvas;
        const scale = Math.min(bounds.width / width, bounds.height / height);
        const offsetX = (bounds.width - width * scale) / 2;
        const offsetY = (bounds.height - height * scale) / 2;
        const drawWidth = width * scale;
        const drawHeight = height * scale;

        if (get('showGrabGuidesToggle')?.checked) {
            const frontY = offsetY + drawHeight * GRAB_ZONE_THRESHOLDS.frontBottomRatio;
            const shovelY = offsetY + drawHeight * GRAB_ZONE_THRESHOLDS.shovelBottomRatio;
            const leftLaneX = offsetX + drawWidth * 0.25;
            const rightLaneX = offsetX + drawWidth * 0.75;
            const drawDashedHorizontal = (yPos, color) => {
                context.fillStyle = color;
                for (let xPos = offsetX; xPos < offsetX + drawWidth; xPos += 14) {
                    context.fillRect(xPos, yPos, Math.min(8, offsetX + drawWidth - xPos), 2);
                }
            };

            drawDashedHorizontal(frontY, 'rgba(245, 158, 11, 0.88)');
            drawDashedHorizontal(shovelY, 'rgba(16, 185, 129, 0.92)');

            context.fillStyle = 'rgba(255, 255, 255, 0.45)';
            for (let yPos = frontY; yPos < offsetY + drawHeight; yPos += 12) {
                const segH = Math.min(6, offsetY + drawHeight - yPos);
                context.fillRect(leftLaneX, yPos, 2, segH);
                context.fillRect(rightLaneX, yPos, 2, segH);
            }

            context.font = '600 10px system-ui';
            context.fillStyle = 'rgba(24, 24, 27, 0.78)';
            context.fillRect(offsetX + 6, Math.max(offsetY + 2, frontY - 16), 112, 14);
            context.fillRect(offsetX + 6, Math.max(offsetY + 2, shovelY - 16), 116, 14);
            context.fillStyle = '#fbbf24';
            context.fillText(`FRONT REACH (${Math.round(GRAB_ZONE_THRESHOLDS.frontBottomRatio * 100)}%)`, offsetX + 10, Math.max(offsetY + 12, frontY - 6));
            context.fillStyle = '#34d399';
            context.fillText(`SHOVEL ZONE (${Math.round(GRAB_ZONE_THRESHOLDS.shovelBottomRatio * 100)}%)`, offsetX + 10, Math.max(offsetY + 12, shovelY - 6));
        }

        lastFrame.detections.forEach((detection, index) => {
            const { x, y, width: boxWidth, height: boxHeight } = detection.bbox;
            const left = offsetX + x * scale;
            const top = offsetY + y * scale;
            context.strokeStyle = index === selectedIndex ? '#34d399' : '#60a5fa';
            context.lineWidth = index === selectedIndex ? 3 : 1.5;
            context.strokeRect(left, top, boxWidth * scale, boxHeight * scale);
            context.font = '600 12px system-ui';
            const label = `${detection.label} ${Math.round(detection.score * 100)}%`;
            const labelWidth = Math.min(context.measureText(label).width + 12, bounds.width);
            const labelX = Math.max(0, Math.min(left, bounds.width - labelWidth));
            const labelY = Math.max(0, top - 24);
            context.fillStyle = '#18181b';
            context.fillRect(labelX, labelY, labelWidth, 22);
            context.fillStyle = '#ffffff';
            context.fillText(label, labelX + 6, labelY + 15, labelWidth - 12);
            if (index === selectedIndex) {
                const centerX = left + (boxWidth * scale) / 2;
                const centerY = top + (boxHeight * scale) / 2;
                context.fillStyle = '#34d399';
                context.fillRect(centerX - 8, centerY - 1, 16, 2);
                context.fillRect(centerX - 1, centerY - 8, 2, 16);
            }
        });
    }

    function updateResult() {
        const detection = selectedDetection();
        setText('cameraObjectLabel', detection?.label ?? 'No object detected');
        const confidence = detection ? Math.round(detection.score * 100) : 0;
        setText('cameraConfidenceLabel', `${confidence}%`);
        get('cameraConfidenceBar').style.width = `${confidence}%`;
        setText('cameraObjectCount', lastFrame?.detections.length ?? 0);
        setText('cameraInferenceTime', lastFrame ? Math.round(lastFrame.inferenceMs) : '--');
        if (lastFrame?.engine) {
            const tone = lastFrame.engineMode === 'backend'
                ? 'success'
                : (lastFrame.engineMode === 'fallback' ? 'warning' : 'info');
            engineStatus(lastFrame.engine, tone);
            const activeModelName = dashboard.vision.models[lastFrame.modelId]?.name ?? dashboard.vision.models[modelId].name;
            const runtimeLabel = lastFrame.engineMode === 'browser' ? 'TensorFlow Lite' : lastFrame.engine;
            setText('cameraActiveModel', `${runtimeLabel} / ${activeModelName}`);
        } else {
            engineStatus('Engine: Idle', 'secondary');
        }
        if (detection && lastFrame?.canvas) {
            const centerCm = Number.isFinite(Number(espLastStatus?.center)) ? Number(espLastStatus.center) : null;
            const plan = computeDynamicArmTarget(detection, lastFrame.canvas, {
                centerCm,
                armPoses: dashboard.armPoses,
            });
            const bin = getTargetBin(detection);
            const defaultPlasticDeg = dashboard.armPoses?.plastic?.[0] ?? 135;
            const defaultGeneralDeg = dashboard.armPoses?.general?.[0] ?? 85;
            const binDeg = bin === 'plastic' ? defaultPlasticDeg : defaultGeneralDeg;
            const zoneTag = plan.action === 'grab' ? plan.zone.toUpperCase() : 'APPROACH';
            setText('cameraAimDirection', `${plan.aimDeg}° ${plan.aimDir.toUpperCase()} · ${zoneTag}`);
            setText('cameraTargetBin', `${bin === 'plastic' ? 'LEFT' : 'RIGHT'} · ${bin.toUpperCase()} (${binDeg}°)`);
            setText('cameraArmReach', `${plan.reachPercent}% · S1:${plan.shoulderDeg}° S2:${plan.elbowDeg}°`);
            setText('cameraWristRoll', `${plan.wristRollDeg}° ${plan.isWideFlat ? 'FLAT R' : 'UPRIGHT'}`);
        } else {
            setText('cameraAimDirection', '--');
            setText('cameraTargetBin', '--');
            setText('cameraArmReach', '--');
            setText('cameraWristRoll', '--');
        }
        if (objectSelect) {
            objectSelect.replaceChildren(...(lastFrame?.detections ?? []).map((item, index) => new Option(`${item.label} (${Math.round(item.score * 100)}%)`, String(index))));
            objectSelect.value = String(selectedIndex);
        }
        drawOverlay();
        controls();
    }

    function filterDetections() {
        if (!lastFrame) {
            return;
        }
        lastFrame.detections = lastFrame.rawDetections.filter((detection) => detection.score >= threshold());
        selectedIndex = 0;
        material.value = '';
        updateResult();
    }

    function normalizeDetections(result, canvas) {
        return result.detections.flatMap((detection) => {
            const box = detection.boundingBox;
            const category = detection.categories?.[0];
            if (!box || !category || !Number.isFinite(category.score)) {
                return [];
            }
            const x = Math.max(0, Math.min(canvas.width - 1, Math.round(box.originX)));
            const y = Math.max(0, Math.min(canvas.height - 1, Math.round(box.originY)));
            const width = Math.min(canvas.width - x, Math.round(box.width));
            const height = Math.min(canvas.height - y, Math.round(box.height));
            if (width < 1 || height < 1) {
                return [];
            }
            return [{ label: category.categoryName || category.displayName || 'Object', score: category.score, bbox: { x, y, width, height } }];
        }).sort((left, right) => right.score - left.score);
    }

    function makeFrame(image, width, height) {
        const scale = Math.min(1, 1280 / Math.max(width, height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(width * scale));
        canvas.height = Math.max(1, Math.round(height * scale));
        canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
        return canvas;
    }

    async function captureFrame() {
        if (source === 'esp32_camera') {
            // 1. If the live MJPEG stream is already active in <img id="cameraStream">,
            // grab the frame directly from streamImage (avoids port 80 /capture vs port 81 /stream camera lockup!)
            if (streamPreviewState === 'live' && streamImage?.complete && streamImage.naturalWidth > 0 && streamImage.naturalHeight > 0) {
                try {
                    return makeFrame(streamImage, streamImage.naturalWidth, streamImage.naturalHeight);
                } catch {
                    // Fall through to snapshot fetch if canvas is tainted
                }
            }

            const controller = new AbortController();
            fetching = controller;
            const timeout = setTimeout(() => controller.abort(), 7000);
            try {
                let response = await fetch(dashboard.urls.cameraSnapshot, {
                    headers: { Accept: 'image/jpeg, application/json' }, cache: 'no-store', signal: controller.signal,
                });
                if (!response.ok && response.status === 503) {
                    try {
                        response = await fetch(`http://192.168.4.2/capture?_cb=${Date.now()}`, {
                            mode: 'cors', cache: 'no-store', signal: controller.signal,
                        });
                    } catch {
                        // Keep the original 503 response when AP-mode fallback is unreachable
                    }
                }
                if (!response.ok) {
                    const result = await response.json().catch(() => null);
                    throw new Error(result?.message ?? 'The ESP32-CAM snapshot is unavailable.');
                }
                const bitmap = await createImageBitmap(await response.blob());
                try {
                    return makeFrame(bitmap, bitmap.width, bitmap.height);
                } finally {
                    bitmap.close();
                }
            } finally {
                clearTimeout(timeout);
                if (fetching === controller) {
                    fetching = null;
                }
            }
        }
        if (video.requestVideoFrameCallback) {
            const controller = new AbortController();
            fetching = controller;
            let callback;
            let timeout;
            let aborted;
            try {
                return await new Promise((resolve, reject) => {
                    aborted = () => reject(new DOMException('Frame capture stopped.', 'AbortError'));
                    controller.signal.addEventListener('abort', aborted, { once: true });
                    timeout = setTimeout(() => reject(new Error('No new camera frame arrived. Check the camera and resume detection.')), frameTimeout);
                    callback = video.requestVideoFrameCallback(() => {
                        try {
                            resolve(makeFrame(video, video.videoWidth, video.videoHeight));
                        } catch (error) {
                            reject(error);
                        }
                    });
                });
            } finally {
                clearTimeout(timeout);
                if (callback !== undefined) {
                    video.cancelVideoFrameCallback(callback);
                }
                controller.signal.removeEventListener('abort', aborted);
                if (fetching === controller) {
                    fetching = null;
                }
            }
        }
        if (video.readyState >= 2 && video.videoWidth && video.videoHeight && video.currentTime !== lastVideoTime) {
            lastVideoTime = video.currentTime;
            waitingSince = null;
            return makeFrame(video, video.videoWidth, video.videoHeight);
        }
        waitingSince ??= performance.now();
        if (performance.now() - waitingSince >= frameTimeout) {
            throw new Error('No new camera frame arrived. Check the camera and resume detection.');
        }
        return null;
    }

    async function infer(frame, token) {
        if (token !== generation) {
            return false;
        }
        const frameSource = source;
        const frameModel = modelId;
        const startedAt = performance.now();
        const result = await vision.detect(frame);
        if (token !== generation) {
            return false;
        }
        if (mode === 'live' && performance.now() - startedAt > frameTimeout) {
            throw new Error('Detection took too long. Resume detection or choose the faster model.');
        }
        lastFrame = {
            canvas: frame,
            rawDetections: normalizeDetections(result, frame),
            inferenceMs: result.inferenceMs,
            engine: result.engine ?? null,
            engineMode: result.engineMode ?? null,
            saved: false,
            source: frameSource,
            modelId: frameModel,
        };
        filterDetections();
        return true;
    }

    async function tick(token) {
        if (mode !== 'live' || token !== generation) {
            return;
        }
        if (verifyingPickup) {
            timer = setTimeout(() => tick(token), 500);
            return;
        }
        try {
            const frame = await captureFrame();
            if (token !== generation || mode !== 'live' || verifyingPickup) {
                if (mode === 'live' && token === generation && verifyingPickup) {
                    timer = setTimeout(() => tick(token), 500);
                }
                return;
            }
            if (frame && await infer(frame, token)) {
                if (source === 'esp32_camera' && streamPreviewState !== 'live') {
                    showFrame(frame);
                    drawOverlay();
                }
                if (lastFrame.detections.length) {
                    noDetectionFrames = 0;
                    if (get('autoGrabToggle')?.checked && lastFrame.detections.length > 1) {
                        const preferred = selectPriorityDetection(lastFrame.detections, frame, {
                            previousLabel: lastTrackedApproach?.detection?.label ?? null,
                            previousCenterXRatio: lastTrackedApproach?.centerXRatio ?? null,
                        });
                        if (preferred && preferred.index !== selectedIndex) {
                            selectedIndex = preferred.index;
                            updateResult();
                        }
                    }

                    const topDetection = selectedDetection();
                    if (topDetection?.bbox) {
                        const prevLabel = targetSampleBuffer.at(-1)?.detection?.label;
                        if (prevLabel && String(prevLabel).toLowerCase() !== String(topDetection.label).toLowerCase()) {
                            targetSampleBuffer = [];
                            edgeCenterAttempts = 0;
                            approachSteps = 0;
                        }
                        targetSampleBuffer.push({
                            detection: { label: topDetection.label, score: topDetection.score, bbox: { ...topDetection.bbox } },
                            frameSize: { width: frame.width, height: frame.height },
                            centerCm: Number.isFinite(Number(espLastStatus?.center)) ? Number(espLastStatus.center) : null,
                        });
                        if (targetSampleBuffer.length > 3) {
                            targetSampleBuffer.shift();
                        }
                    }

                    if (get('autoGrabToggle')?.checked && !verifyingPickup && !binFullHalted) {
                        const steerEnabled = Boolean(get('autonomousApproachToggle')?.checked);
                        const espStatus = steerEnabled ? await readEsp32Status() : null;
                        const espOnline = Boolean(espStatus?.ok);
                        if (espOnline && targetSampleBuffer.length) {
                            targetSampleBuffer[targetSampleBuffer.length - 1].centerCm = Number.isFinite(Number(espStatus.center))
                                ? Number(espStatus.center)
                                : null;
                        }
                        const smoothed = smoothDetectionSamples(targetSampleBuffer);
                        const lockedTarget = smoothed?.detection ?? topDetection;
                        const lockedFrame = smoothed?.frameSize ?? frame;
                        const lockedCenterCm = smoothed?.centerCm ?? (espOnline ? Number(espStatus.center) : null);

                        // Camera-first autonomous approach & grabbing: never skip approach and fire an early grab
                        // just because ultrasonic saw 999cm or one /status poll blipped!
                        if (steerEnabled) {
                            const decision = computeDynamicArmTarget(lockedTarget, lockedFrame, {
                                centerCm: lockedCenterCm,
                                armPoses: dashboard.armPoses,
                            });
                            lastTrackedApproach = {
                                detection: lockedTarget,
                                frameSize: lockedFrame,
                                bottomRatio: decision.bottomRatio,
                                centerXRatio: decision.centerXRatio,
                                droveForward: false,
                                seenAt: Date.now(),
                            };

                            if (decision.action === 'approach') {
                                consecutiveDetections = 0;
                                edgeCenterAttempts = 0;
                                if (shouldAbortApproachLoop(approachSteps)) {
                                    approachSteps = 0;
                                    approachActive = false;
                                    lastTrackedApproach = null;
                                    targetSampleBuffer = [];
                                    setText('armGrabStatus', 'Target stayed out of reach — bypassing obstacle and resuming patrol...');
                                    await pulseEsp32Drive('B', 320);
                                    await pulseEsp32Drive('L', 350);
                                    await sendEsp32Cmd('A');
                                } else {
                                    const pulse = computeApproachPulse(decision, {
                                        centerCm: lockedCenterCm,
                                        leftCm: espOnline ? Number(espStatus.left) : null,
                                        rightCm: espOnline ? Number(espStatus.right) : null,
                                        mode: 'approach',
                                    });
                                    if (pulse.blocked) {
                                        approachSteps = 0;
                                        lastTrackedApproach = null;
                                        setText('armGrabStatus', 'Obstacle too close ahead while approaching — steering clear...');
                                        await sendEsp32Cmd('S');
                                        await pulseEsp32Drive(pulse.avoidCmd, 260);
                                    } else {
                                        approachSteps++;
                                        approachActive = true;
                                        if (pulse.cmd === 'F') {
                                            lastTrackedApproach.droveForward = true;
                                        }
                                        setText('armGrabStatus', `Moving toward ${lockedTarget.label} (${pulse.cmd} ${pulse.durationMs}ms)...`);
                                        await pulseEsp32Drive(pulse.cmd, pulse.durationMs);
                                    }
                                }
                            } else if (decision.needsEdgeCentering && edgeCenterAttempts < 2) {
                                consecutiveDetections = 0;
                                edgeCenterAttempts++;
                                targetSampleBuffer = [];
                                approachActive = true;
                                const edgePulse = computeApproachPulse(decision, { mode: 'edge' });
                                setText('armGrabStatus', `Centering ${lockedTarget.label} (${edgePulse.cmd} ${edgePulse.durationMs}ms) before grab...`);
                                await pulseEsp32Drive(edgePulse.cmd, edgePulse.durationMs);
                            } else {
                                consecutiveDetections++;
                                if (consecutiveDetections >= 2 && (Date.now() - lastAutoGrabAt > 4000)) {
                                    lastAutoGrabAt = Date.now();
                                    consecutiveDetections = 0;
                                    edgeCenterAttempts = 0;
                                    approachSteps = 0;
                                    lastTrackedApproach = null;
                                    targetSampleBuffer = [];
                                    approachActive = false;
                                    await sendEsp32Cmd('S');
                                    await triggerRobotGrab(lockedTarget, lockedFrame, {
                                        zone: decision.zone,
                                        centerCm: lockedCenterCm,
                                        allowShovelRecovery: true,
                                        resumeAutoAfter: true,
                                    });
                                }
                            }
                        } else {
                            consecutiveDetections++;
                            if (consecutiveDetections >= 2 && (Date.now() - lastAutoGrabAt > 6500)) {
                                lastAutoGrabAt = Date.now();
                                consecutiveDetections = 0;
                                approachSteps = 0;
                                lastTrackedApproach = null;
                                targetSampleBuffer = [];
                                await triggerRobotGrab(lockedTarget, lockedFrame, { centerCm: lockedCenterCm });
                            }
                        }
                    } else {
                        consecutiveDetections++;
                    }
                } else {
                    consecutiveDetections = 0;
                    targetSampleBuffer = [];
                    edgeCenterAttempts = 0;
                    noDetectionFrames++;
                    const steerEnabled = Boolean(get('autonomousApproachToggle')?.checked);

                    // Blind-spot front shovel catch: if trash was right near the bottom edge and vanished right after driving forward
                    if (get('autoGrabToggle')?.checked
                        && steerEnabled
                        && !verifyingPickup
                        && !binFullHalted
                        && noDetectionFrames === 1
                        && (Date.now() - lastAutoGrabAt > 4000)
                        && shouldTriggerBlindSpotShovelGrab(lastTrackedApproach)) {
                        const blindTarget = lastTrackedApproach;
                        lastTrackedApproach = null;
                        approachSteps = 0;
                        approachActive = false;
                        lastAutoGrabAt = Date.now();
                        setText('armGrabStatus', `${blindTarget.detection.label} entered front shovel — scooping now...`);
                        await sendEsp32Cmd('S');
                        await triggerRobotGrab(blindTarget.detection, blindTarget.frameSize, {
                            zone: 'shovel',
                            allowShovelRecovery: false,
                            resumeAutoAfter: true,
                        });
                    } else if (get('autoGrabToggle')?.checked && steerEnabled && approachActive && !verifyingPickup && !binFullHalted && noDetectionFrames >= 3) {
                        approachActive = false;
                        approachSteps = 0;
                        lastTrackedApproach = null;
                        noDetectionFrames = 0;
                        await sendEsp32Cmd('A');
                        setText('armGrabStatus', 'Target cleared — resumed Autonomous Patrol (AUTO).');
                    }
                }
                message(lastFrame.detections.length ? `${lastFrame.detections.length} object(s) detected.` : 'No objects above the confidence threshold.');
            }
        } catch (error) {
            if (token === generation) {
                lastFrame = null;
                pause(true);
                updateResult();
                overlay.classList.add('hidden');
                status('Detection paused', 'warning');
                message(error.message, 'danger');
            }
            return;
        }
        if (mode === 'live' && token === generation) {
            const espDelay = get('autoGrabToggle')?.checked ? 500 : 1000;
            timer = setTimeout(() => tick(token), source === 'esp32_camera' ? espDelay : 650);
        }
    }

    function pause(keepLivePreview = false) {
        generation++;
        clearTimeout(timer);
        fetching?.abort();
        targetSampleBuffer = [];
        edgeCenterAttempts = 0;
        approachSteps = 0;
        lastTrackedApproach = null;
        if (approachActive) {
            approachActive = false;
            sendEsp32Cmd('S');
        }
        mode = 'paused';
        const previewContinues = keepLivePreview && source === 'esp32_camera' && streamPreviewState === 'live';
        if (!previewContinues) {
            stopStreamPreview();
            setText('cameraPreviewStatus', 'Paused frame');
        }
        if (lastFrame && !previewContinues) {
            showFrame(lastFrame.canvas);
            drawOverlay();
        }
        controls();
    }

    function review() {
        pause();
        if (!lastFrame) {
            status('Detection paused', 'warning');
            message('Detection paused before the first frame completed.');
            return;
        }
        mode = 'review';
        setText('cameraPreviewStatus', 'Review frame');
        material.value = '';
        preview.src = lastFrame.canvas.toDataURL('image/jpeg', 0.85);
        preview.classList.remove('hidden');
        status('Review frame', 'info');
        message(selectedDetection() ? 'Frame captured. Material category pending review.' : 'No objects above the confidence threshold.', 'info');
        controls();
    }

    function resume() {
        if (!source || source === 'uploaded_image' || saving) {
            return;
        }
        generation++;
        mode = 'live';
        lastFrame = null;
        lastVideoTime = null;
        waitingSince = null;
        material.value = '';
        preview.classList.add('hidden');
        preview.removeAttribute('src');
        if (source === 'browser_camera') {
            video.classList.remove('hidden');
            snapshot.classList.add('hidden');
            setText('cameraPreviewStatus', 'Device camera');
        } else if (source === 'esp32_camera') {
            applySavedEspCamSettings();
            startStreamPreview();
        }
        status('Live detection', 'success');
        updateResult();
        overlay.classList.add('hidden');
        message('Waiting for a new camera frame...');
        tick(generation);
    }

    function stop() {
        generation++;
        clearTimeout(timer);
        fetching?.abort();
        targetSampleBuffer = [];
        edgeCenterAttempts = 0;
        approachSteps = 0;
        lastTrackedApproach = null;
        if (approachActive) {
            approachActive = false;
            sendEsp32Cmd('S');
        }
        stopStreamPreview();
        const previousStream = stream;
        stream = null;
        previousStream?.getTracks().forEach((track) => track.stop());
        video.srcObject = null;
        source = null;
        mode = 'idle';
        lastFrame = null;
        lastVideoTime = null;
        waitingSince = null;
        material.value = '';
        video.classList.add('hidden');
        snapshot.classList.add('hidden');
        overlay.classList.add('hidden');
        preview.classList.add('hidden');
        preview.removeAttribute('src');
        placeholder.classList.remove('hidden');
        status('Camera off');
        setText('cameraPreviewStatus', 'Inactive');
        updateResult();
        message('No active camera.');
        vision.dispose();
        setPill(get('cameraModelLabel'), 'secondary', 'TensorFlow Lite');
    }

    async function start(nextSource) {
        if (saving || mode === 'loading') {
            return;
        }
        stop();
        mode = 'loading';
        source = nextSource;
        const token = generation;
        controls();
        status('Connecting', 'warning');
        try {
            if (source === 'browser_camera') {
                if (!navigator.mediaDevices?.getUserMedia) {
                    throw new Error('Camera access requires HTTPS or localhost and a supported browser.');
                }
                const deviceId = get('cameraDeviceSelect')?.value;
                const acquiredStream = await navigator.mediaDevices.getUserMedia({
                    video: { ...(deviceId ? { deviceId: { exact: deviceId } } : { facingMode: { ideal: 'environment' } }), width: { ideal: 1280 }, height: { ideal: 720 } },
                    audio: false,
                });
                if (token !== generation) {
                    acquiredStream.getTracks().forEach((track) => track.stop());
                    return;
                }
                stream = acquiredStream;
                video.srcObject = stream;
                await video.play();
                stream.getVideoTracks()[0]?.addEventListener('ended', () => {
                    if (stream === acquiredStream) {
                        stop();
                        message('The camera was disconnected.', 'warning');
                    }
                });
                await populateDevices();
            }
            if (token !== generation) {
                return;
            }
            placeholder.classList.add('hidden');
            message('Loading the detection model...');
            setPill(get('cameraModelLabel'), 'warning', 'Loading model');
            await vision.load();
            if (token !== generation) {
                return;
            }
            setPill(get('cameraModelLabel'), 'success', 'TensorFlow Lite ready');
            resume();
        } catch (error) {
            if (token !== generation) {
                return;
            }
            stop();
            status('Connection failed', 'danger');
            message(error.name === 'NotAllowedError' ? 'Camera permission was denied. Allow camera access in your browser to retry.' : error.message, 'danger');
        }
    }

    async function populateDevices() {
        const select = get('cameraDeviceSelect');
        if (!select || !navigator.mediaDevices?.enumerateDevices) {
            return;
        }
        try {
            const selected = stream?.getVideoTracks()[0]?.getSettings().deviceId ?? select.value;
            const devices = (await navigator.mediaDevices.enumerateDevices()).filter((device) => device.kind === 'videoinput');
            select.replaceChildren(new Option('Default camera', ''), ...devices.map((device, index) => new Option(device.label || `Camera ${index + 1}`, device.deviceId)));
            select.value = selected;
        } catch {
            select.replaceChildren(new Option('Default camera', ''));
        }
    }

    async function upload(event) {
        const file = event.target.files?.[0];
        if (!file || saving) {
            return;
        }
        event.target.value = '';
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 10000000) {
            message('Choose a JPEG, PNG, or WebP image smaller than 10 MB.', 'warning');
            return;
        }
        stop();
        source = 'uploaded_image';
        mode = 'loading';
        const token = generation;
        controls();
        status('Analyzing image', 'warning');
        message('Loading image and detection model...');
        try {
            const bitmap = await createImageBitmap(file);
            if (bitmap.width * bitmap.height > 16777216) {
                bitmap.close();
                throw new Error('Choose an image no larger than 16 megapixels.');
            }
            let frame;
            try {
                frame = makeFrame(bitmap, bitmap.width, bitmap.height);
            } finally {
                bitmap.close();
            }
            if (token !== generation) {
                return;
            }
            showFrame(frame);
            if (await infer(frame, token)) {
                setPill(get('cameraModelLabel'), 'success', 'TensorFlow Lite ready');
                review();
            }
        } catch (error) {
            if (token === generation) {
                stop();
                status('Image failed', 'danger');
                message(error.message, 'danger');
            }
        }
    }

    async function changeModel() {
        if (saving || mode === 'loading' || (source && source !== 'uploaded_image')) {
            return;
        }
        const frame = source === 'uploaded_image' ? lastFrame?.canvas : null;
        stop();
        modelId = modelSelect.value;
        vision = createVision();
        updateModelWarning();
        setText('cameraActiveModel', `TensorFlow Lite / ${dashboard.vision.models[modelId].name}`);
        if (!frame) {
            return;
        }
        source = 'uploaded_image';
        mode = 'loading';
        const token = generation;
        controls();
        showFrame(frame);
        status('Analyzing image', 'warning');
        setPill(get('cameraModelLabel'), 'warning', 'Loading model');
        message('Analyzing the image with the selected model...');
        try {
            if (await infer(frame, token)) {
                setPill(get('cameraModelLabel'), 'success', 'TensorFlow Lite ready');
                review();
            }
        } catch (error) {
            if (token === generation) {
                stop();
                message(error.message, 'danger');
            }
        }
    }

    function prependHistory(log) {
        const history = get('cameraDetectionHistory');
        if (!history) {
            return;
        }
        history.querySelector('.empty-state')?.remove();
        history.querySelector(`[data-detection-id="${Number(log.id)}"]`)?.remove();
        const row = document.createElement('div');
        row.dataset.detectionId = String(log.id);
        row.className = 'flex items-center gap-3 border-b border-zinc-100 py-3 last:border-0';
        const image = document.createElement('img');
        image.src = log.camera_snapshot_url;
        image.alt = log.detected_object_label;
        image.className = 'h-12 w-16 rounded-md object-cover';
        const detail = document.createElement('div');
        detail.className = 'min-w-0 flex-1';
        const title = document.createElement('p');
        title.className = 'text-sm font-semibold text-zinc-900';
        title.textContent = `${log.detected_object_label} / ${Math.round(Number(log.detection_confidence))}%`;
        const meta = document.createElement('p');
        meta.className = 'mt-1 text-xs text-zinc-500';
        meta.textContent = `${log.last_detected_trash_type} / ${new Date(log.created_at).toLocaleTimeString()}`;
        detail.append(title, meta);
        row.append(image, detail);
        history.prepend(row);
        while (history.children.length > 8) {
            history.lastElementChild.remove();
        }
    }

    window.addEventListener('robot:detections', ({ detail }) => {
        const history = get('cameraDetectionHistory');
        if (!history || !detail.length) {
            return;
        }
        history.replaceChildren();
        [...detail].reverse().forEach(prependHistory);
    });

    async function save() {
        const detection = selectedDetection();
        if (saving || mode !== 'review' || !detection || !material.value || lastFrame.saved) {
            return;
        }
        saving = true;
        controls();
        const frame = lastFrame;
        const saveGeneration = generation;
        const category = material.value;
        message('Saving reviewed evidence...');
        try {
            const result = await requestJson(dashboard.urls.log, {
                method: 'POST',
                body: JSON.stringify({
                    robot_id: dashboard.robotId,
                    last_detected_trash_type: category,
                    detected_object_label: detection.label,
                    detection_confidence: Number((detection.score * 100).toFixed(2)),
                    detection_bbox: detection.bbox,
                    camera_snapshot: frame.canvas.toDataURL('image/jpeg', 0.85),
                    capture_source: frame.source,
                    detection_model: frame.modelId,
                }),
            });
            if (!result?.success) {
                throw new Error('The evidence could not be saved.');
            }
            frame.saved = true;
            prependHistory(result.data);
            triggerRobotGrab(detection, frame.canvas);
            if (saveGeneration === generation && lastFrame === frame) {
                status('Evidence saved', 'success');
                message(`${category} observation saved & arm grab triggered.`, 'success');
            }
        } catch (error) {
            if (saveGeneration === generation) {
                message(error.message, 'danger');
            }
        } finally {
            saving = false;
            controls();
        }
    }

    get('startCameraButton')?.addEventListener('click', () => start('browser_camera'));
    get('startEspCameraButton')?.addEventListener('click', () => start('esp32_camera'));
    get('retryEspStreamButton')?.addEventListener('click', startStreamPreview);
    get('stopCameraButton')?.addEventListener('click', stop);
    get('liveDetectionButton')?.addEventListener('click', () => mode === 'live' ? review() : resume());
    get('captureDetectionButton')?.addEventListener('click', review);
    get('cameraImageInput')?.addEventListener('change', upload);
    modelSelect?.addEventListener('change', changeModel);
    get('saveCameraDetectionButton')?.addEventListener('click', save);
    get('grabDetectedWasteButton')?.addEventListener('click', () => triggerRobotGrab());
    get('testAimOnlyButton')?.addEventListener('click', () => testDynamicAimOnly());
    get('showGrabGuidesToggle')?.addEventListener('change', () => drawOverlay());
    window.addEventListener('robot:mode-command', ({ detail }) => {
        const command = detail?.command;
        if (command === 'START') {
            const autoGrab = get('autoGrabToggle');
            const autoApproach = get('autonomousApproachToggle');
            if (autoGrab) autoGrab.checked = true;
            if (autoApproach) autoApproach.checked = true;
            binFullHalted = false;
            if (mode === 'idle') {
                if (dashboard.urls?.cameraSnapshot) {
                    start('esp32_camera');
                } else {
                    start('browser_camera');
                }
            } else if (mode === 'paused' || mode === 'review') {
                resume();
            }
            setText('armGrabStatus', 'Auto-Cleaning active — watching for trash.');
        } else if (command === 'STOP') {
            const autoGrab = get('autoGrabToggle');
            if (autoGrab) autoGrab.checked = false;
            approachActive = false;
            approachSteps = 0;
            lastTrackedApproach = null;
            if (mode === 'live') {
                pause(true);
            }
            setText('armGrabStatus', 'Robot stopped safely.');
        } else if (command === 'RESET') {
            const autoGrab = get('autoGrabToggle');
            if (autoGrab) autoGrab.checked = false;
            approachActive = false;
            approachSteps = 0;
            lastTrackedApproach = null;
            setText('armGrabStatus', 'Manual Mode active — use steering pad or arm buttons.');
        }
    });
    get('autoGrabToggle')?.addEventListener('change', (event) => {
        if (event.target.checked) {
            binFullHalted = false;
        } else if (approachActive) {
            approachActive = false;
            sendEsp32Cmd('S');
        }
    });
    window.addEventListener('robot:pickup-recorded', ({ detail }) => {
        if (detail && !evaluateBinFullSafety(detail).full) {
            binFullHalted = false;
        }
    });
    get('recordPickupSuccessButton')?.addEventListener('click', () => recordManualPickup('success'));
    get('recordPickupFailedButton')?.addEventListener('click', () => recordManualPickup('failed'));
    material.addEventListener('change', () => {
        updateResult();
        controls();
    });

    objectSelect?.addEventListener('change', () => {
        selectedIndex = Number(objectSelect.value);
        material.value = '';
        updateResult();
    });
    get('cameraThreshold')?.addEventListener('input', () => {
        setText('cameraThresholdLabel', `${Math.round(threshold() * 100)}%`);
        filterDetections();
    });

    const getEspCamBaseUrl = () => {
        try {
            if (dashboard.urls?.cameraStream) {
                const parsed = new URL(dashboard.urls.cameraStream);
                return parsed.origin;
            }
        } catch {
            // Fall back to default static ESP32-CAM address
        }
        return 'http://192.168.4.2';
    };

    const sendEspCamSetting = async (variable, value, silent = false) => {
        if (!silent) {
            setText('espCamControlStatus', `Applying ${variable}...`);
        }
        try {
            const res = await fetch(`${getEspCamBaseUrl()}/control?var=${encodeURIComponent(variable)}&val=${encodeURIComponent(value)}`, {
                method: 'GET',
                mode: 'cors',
                cache: 'no-store',
                signal: globalThis.AbortSignal?.timeout?.(2500),
            });
            if (!res.ok) {
                throw new Error('Failed');
            }
            if (!silent) {
                setText('espCamControlStatus', `Saved (${variable}=${value})`);
            }
            return true;
        } catch {
            if (!silent) {
                setText('espCamControlStatus', 'Camera offline or unsupported resolution');
            }
            return false;
        }
    };

    const applySavedEspCamSettings = async () => {
        const saved = dashboard.cameraSettings;
        if (!saved || !saved.saved || (window.location?.protocol === 'https:' && getEspCamBaseUrl().startsWith('http://'))) {
            return;
        }
        const pairs = [
            ['framesize', saved.framesize],
            ['quality', saved.quality],
            ['brightness', saved.brightness],
            ['contrast', saved.contrast],
            ['saturation', saved.saturation],
            ['vflip', saved.vflip ? 1 : 0],
            ['hmirror', saved.hmirror ? 1 : 0],
            ['led_intensity', saved.led_intensity ?? 0],
        ];
        for (const [variable, value] of pairs) {
            if (value === undefined || value === null) {
                continue;
            }
            const ok = await sendEspCamSetting(variable, value, true);
            if (!ok) {
                break;
            }
        }
    };
    document.querySelectorAll?.('[data-esp-cam-var]')?.forEach((select) => {
        select.addEventListener('change', () => sendEspCamSetting(select.dataset.espCamVar, select.value));
    });
    document.querySelectorAll?.('[data-esp-cam-toggle]')?.forEach((checkbox) => {
        checkbox.addEventListener('change', () => sendEspCamSetting(checkbox.dataset.espCamToggle, checkbox.checked ? 1 : 0));
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden && (mode === 'live' || streamPreviewState === 'live' || streamPreviewState === 'connecting')) {
            review();
            status('Detection paused', 'warning');
        }
    });
    window.addEventListener('pagehide', stop);
    new ResizeObserver(drawOverlay).observe(overlay.parentElement);
    populateDevices();
    updateModelWarning();
    controls();
}
