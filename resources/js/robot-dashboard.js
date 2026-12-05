import { requestJson, setMessage, setPill, setText } from './robot-ui';
import { setupCamera } from './robot-camera';

const dashboard = window.robotDashboard;

if (dashboard) {
    const percent = (value) => Math.max(0, Math.min(100, Math.round(Number(value) || 0)));
    const count = (value) => Math.max(0, Number(value) || 0);
    const duration = (value) => {
        const seconds = Math.round(count(value));
        return seconds >= 60 ? `${Math.floor(seconds / 60)}m ${seconds % 60}s` : `${seconds}s`;
    };
    const progress = (id, value) => {
        const element = document.getElementById(id);
        if (element) {
            element.style.width = `${percent(value)}%`;
        }
    };
    let pollTimer;
    let polling = false;
    const pendingCommands = new Set();
    const commandButtons = [...document.querySelectorAll('[data-command]')];
    const commandHistory = document.getElementById('commandHistory');
    const commandMessage = document.getElementById('commandMessage');
    let controlTelemetry = dashboard.latestLog;
    let readinessTimer;
    let latestDetectionId = dashboard.latestDetection?.id ?? null;

    const robotControlBase = (dashboard.urls?.robotControl || 'http://192.168.4.1').replace(/\/+$/, '');
    const robotControlHost = (() => {
        try {
            return new URL(robotControlBase).host;
        } catch {
            return robotControlBase.replace(/^https?:\/\//, '');
        }
    })();
    const isMixedContentDirect = window.location.protocol === 'https:' && robotControlBase.startsWith('http://');

    const COMMAND_LABELS = {
        START: 'Start Auto-Cleaning',
        STOP: 'Stop Robot',
        RESET: 'Manual Mode',
        GRAB_PLASTIC: 'Grab -> Plastic Bin (Left)',
        GRAB_GENERAL: 'Grab -> General Bin (Right)',
        OPEN_GRIPPER: 'Open Gripper',
        CLOSE_GRIPPER: 'Close Gripper',
        HOME_ARM: 'Home Arm',
    };

    const formatCommandLabel = (code) => COMMAND_LABELS[code] ?? code;

    function getStateTone(statusText) {
        const lower = String(statusText ?? '').trim().toLowerCase();
        if (['moving', 'running', 'active', 'started', 'start', 'collecting', 'detecting', 'camera detection'].includes(lower)) {
            return 'success';
        }
        if (['stopped', 'stop', 'emergency stop'].includes(lower)) {
            return 'danger';
        }
        if (['idle', 'reset', 'paused', 'manual mode'].includes(lower)) {
            return 'warning';
        }
        return 'secondary';
    }

    function normalizeReportedState(statusText) {
        const raw = String(statusText ?? '').trim();
        if (!raw || ['no data', 'stopped', 'stop'].includes(raw.toLowerCase())) {
            return 'Idle';
        }
        return raw;
    }

    function applyReportedStatePill(statusText) {
        const label = normalizeReportedState(statusText);
        const tone = getStateTone(label);
        setPill(document.getElementById('command_reported_state'), tone, label);
    }

    async function sendDirectRobotCmd(c) {
        if (isMixedContentDirect) {
            setText('directRobotStatus', 'Blocked on HTTPS (use Cloud Queue or APK)');
            return null;
        }
        try {
            const res = await fetch(`${robotControlBase}/cmd?c=${encodeURIComponent(c)}`, {
                method: 'GET',
                mode: 'cors',
                cache: 'no-store',
                signal: AbortSignal.timeout(3000),
            });
            if (!res.ok) {
                setText('directRobotStatus', `HTTP ${res.status} (${robotControlHost})`);
                return null;
            }
            const txt = (await res.text()).trim();
            setText('directRobotStatus', txt || `Sent (${c})`);
            return txt || 'OK';
        } catch {
            setText('directRobotStatus', `Offline (${robotControlHost})`);
            return null;
        }
    }

    function robotReady() {
        if (dashboard.urls?.robotControl && !isMixedContentDirect) {
            return true;
        }
        const age = Date.now() - Date.parse(controlTelemetry?.created_at ?? '');
        return Number.isFinite(age) && age >= 0 && age <= 15000
            && [null, undefined, 'robot_sensor'].includes(controlTelemetry?.detection_source);
    }

    function updateCommandControls() {
        const ready = robotReady();
        commandButtons.forEach((button) => {
            button.disabled = (pendingCommands.size > 0 && (button.dataset.command !== 'STOP' || pendingCommands.has('STOP')))
                || (dashboard.controlApp && button.dataset.command !== 'STOP' && !ready);
        });
        const readiness = document.querySelector('[data-control-readiness]');
        if (readiness) {
            if (isMixedContentDirect && !ready) {
                setMessage(readiness, `Cloud HTTPS active — direct local Wi-Fi (${robotControlHost}) is blocked by browser security. Use the Android APK for local Wi-Fi steering, or wait for cloud telemetry to queue commands.`, 'info');
            } else {
                setMessage(readiness, ready
                    ? (isMixedContentDirect
                        ? 'Cloud telemetry connected. Auto-Cleaning and Stop commands will queue through the server.'
                        : `Direct Wi-Fi Control active (${robotControlHost}). Auto-Cleaning starts autonomous collection; Stop halts immediately.`)
                    : 'Waiting for recent robot telemetry. Auto-Cleaning is unavailable; Stop can still be queued.',
                ready ? 'success' : 'warning');
            }
        }
    }

    function resumeReadiness() {
        clearInterval(readinessTimer);
        updateCommandControls();
        if (dashboard.controlApp && !document.hidden) readinessTimer = setInterval(updateCommandControls, 1000);
    }

    function updateTelemetry(data) {
        controlTelemetry = data;
        updateCommandControls();
        const status = normalizeReportedState(data?.movement_status);
        applyReportedStatePill(status);
        const age = data?.created_at ? Date.now() - Date.parse(data.created_at) : Infinity;
        const fresh = Number.isFinite(age) && age < 15000;
        setPill(document.getElementById('connection_status'), navigator.onLine === false ? 'warning' : 'success', navigator.onLine === false ? 'Browser Offline' : 'Server Ready');
        setText('wireless_status', !data ? 'No telemetry' : fresh ? 'Connected' : 'No recent signal');
        setText('last_updated', data?.created_at ? new Date(data.created_at).toLocaleString() : 'Not received');
        setText('command_last_updated', data?.updated_at ? new Date(data.updated_at).toLocaleString() : (data?.created_at ? new Date(data.created_at).toLocaleString() : 'Not received'));
        const battery = percent(data?.battery_level);
        setText('battery_level', data ? battery : '--');
        progress('battery_bar', battery);
        const batteryBar = document.getElementById('battery_bar');
        if (batteryBar) {
            batteryBar.className = `block h-full rounded-full ${battery <= 20 ? 'bg-red-600' : battery <= 45 ? 'bg-amber-500' : 'bg-emerald-600'}`;
        }
        for (const id of ['detected_trash_count', 'successful_pickup_count', 'failed_pickup_count', 'obstacle_count', 'plastic_waste_count', 'general_waste_count']) {
            setText(id, data ? count(data[id]) : '--');
        }
        for (const id of ['plastic_bin_level', 'general_bin_level', 'last_detected_trash_type']) {
            setText(id, data?.[id] ?? 'Not reported');
        }
        setText('operating_duration', data ? duration(data.operating_duration) : '--');
        const attempts = count(data?.successful_pickup_count) + count(data?.failed_pickup_count);
        const success = attempts ? percent(count(data.successful_pickup_count) / attempts * 100) : null;
        const plasticTotal = count(data?.plastic_waste_count);
        const generalTotal = count(data?.general_waste_count);
        const total = plasticTotal + generalTotal;
        const capacity = count(dashboard.loadCapacityLimit);
        const load = capacity ? percent(total / capacity * 100) : 0;
        setText('success_rate', success);
        setText('total_waste_count', data ? total : '--');
        setText('load_capacity_label', `${load}%`);
        progress('load_capacity_bar', load);
        setText('daily_bin_plastic_count', `${plasticTotal} / 10`);
        setText('daily_bin_general_count', `${generalTotal} / 10`);
        setText('daily_bin_capacity_label', `${total} / ${capacity} items (${load}%)`);
        const dailyBinLabel = document.getElementById('daily_bin_capacity_label');
        if (dailyBinLabel) {
            const labelTone = load >= 90
                ? 'bg-red-50 text-red-800 ring-red-200'
                : (load >= 70 ? 'bg-amber-50 text-amber-900 ring-amber-200' : 'bg-emerald-50 text-emerald-900 ring-emerald-200');
            dailyBinLabel.className = `inline-flex items-center rounded-full px-3.5 py-1 text-sm font-bold tabular-nums ring-1 ring-inset sm:text-base ${labelTone}`;
        }
        progress('daily_bin_capacity_bar', load);
        const dailyBinBar = document.getElementById('daily_bin_capacity_bar');
        if (dailyBinBar) {
            dailyBinBar.className = `progress-fill ${load >= 90 ? 'bg-red-600' : load >= 70 ? 'bg-amber-500' : 'bg-emerald-600'}`;
        }
        setText('evaluation_collection_success', success);
        setText('evaluation_battery_endurance', data ? battery : '--');
        setText('evaluation_load_capacity', data ? load : '--');
        setText('evaluation_obstacle_count', data ? count(data.obstacle_count) : '--');
        setText('overview_collection_note', attempts ? `${attempts} pickup attempts` : 'Awaiting pickups');
        setText('evaluation_collection_note', `${attempts} pickup attempts`);
        setText('evaluation_battery_note', `Runtime ${duration(data?.operating_duration)}`);
        setText('evaluation_load_note', `${total} / ${capacity} items`);
        progress('evaluation_collection_success_bar', success);
        progress('evaluation_battery_endurance_bar', battery);
        progress('evaluation_load_capacity_bar', load);
        if (data?.detection_confidence !== null && data?.detection_confidence !== undefined) {
            setText('evaluation_detection_accuracy', percent(data.detection_confidence));
            progress('evaluation_detection_accuracy_bar', data.detection_confidence);
            setText('evaluation_detection_note', data.detected_object_label ?? data.last_detected_trash_type ?? 'Verified pickup');
        }
        window.dispatchEvent(new CustomEvent('robot:telemetry', { detail: data }));
    }

    function showCommands(commands) {
        if (!commandHistory || !Array.isArray(commands)) {
            return;
        }
        if (!commands.length) {
            const empty = document.createElement('p');
            empty.className = 'empty-state';
            empty.textContent = 'No commands have been sent yet.';
            commandHistory.replaceChildren(empty);
            return;
        }
        const rows = commands.map((command) => {
            const row = document.createElement('div');
            row.className = 'flex items-center justify-between gap-3 border-b border-zinc-100 py-3 last:border-0';
            const content = document.createElement('div');
            const title = document.createElement('p');
            title.className = 'text-sm font-semibold text-zinc-900';
            title.textContent = formatCommandLabel(command.command);
            const meta = document.createElement('p');
            meta.className = 'mt-0.5 text-xs text-zinc-500';
            meta.textContent = new Date(command.created_at).toLocaleTimeString();
            const badge = document.createElement('span');
            const dot = document.createElement('span');
            dot.className = 'size-1.5 shrink-0 rounded-full bg-current';
            dot.setAttribute('aria-hidden', 'true');
            const labelEl = document.createElement('span');
            labelEl.dataset.statusLabel = '';
            badge.append(dot, labelEl);
            const normalizedStatus = String(command.status ?? '').toLowerCase();
            const badgeTone = ['completed', 'received', 'executed', 'acknowledged'].includes(normalizedStatus)
                ? 'success'
                : ['failed', 'cancelled', 'expired'].includes(normalizedStatus)
                    ? 'danger'
                    : ['pending', 'queued'].includes(normalizedStatus)
                        ? 'warning'
                        : 'secondary';
            const displayStatus = normalizedStatus ? normalizedStatus.charAt(0).toUpperCase() + normalizedStatus.slice(1) : 'Unknown';
            setPill(badge, badgeTone, displayStatus);
            content.append(title, meta);
            row.append(content, badge);
            return row;
        });
        commandHistory.replaceChildren(...rows);
    }

    async function refresh() {
        clearTimeout(pollTimer);
        if (polling || document.hidden) {
            return;
        }
        polling = true;
        try {
            const url = new URL(dashboard.urls.latest, location.href);
            url.searchParams.set('robot_id', dashboard.robotId);
            const telemetry = await requestJson(url);
            updateTelemetry(telemetry?.id ? telemetry : null);
            setText('refreshStatus', '');
            if (commandHistory && dashboard.urls.commands) {
                const commandsUrl = new URL(dashboard.urls.commands, location.href);
                commandsUrl.searchParams.set('robot_id', dashboard.robotId);
                showCommands(await requestJson(commandsUrl));
            }
            if (dashboard.urls.detections && (document.getElementById('cameraDetectionHistory') || document.getElementById('evaluation_detection_accuracy'))) {
                const historyUrl = new URL(dashboard.urls.detections, location.href);
                historyUrl.searchParams.set('robot_id', dashboard.robotId);
                const detections = await requestJson(historyUrl);
                const latestObservation = detections[0];
                const telemetryConfidence = controlTelemetry?.detection_confidence !== null && controlTelemetry?.detection_confidence !== undefined
                    ? controlTelemetry
                    : null;
                const latest = telemetryConfidence && (!latestObservation || Number(telemetryConfidence.id) >= Number(latestObservation.id))
                    ? telemetryConfidence
                    : latestObservation;
                setText('evaluation_detection_accuracy', latest?.detection_confidence !== null && latest?.detection_confidence !== undefined ? percent(latest.detection_confidence) : '--');
                progress('evaluation_detection_accuracy_bar', latest?.detection_confidence);
                setText('evaluation_detection_note', latest?.detected_object_label ?? 'Awaiting a saved detection');
                if ((latestObservation?.id ?? null) !== latestDetectionId) {
                    latestDetectionId = latestObservation?.id ?? null;
                    window.dispatchEvent(new CustomEvent('robot:detections', { detail: detections }));
                }
            }
        } catch (error) {
            controlTelemetry = null;
            updateCommandControls();
            setPill(document.getElementById('connection_status'), 'danger', 'Server Offline');
            setText('wireless_status', 'Connection interrupted');
            setText('refreshStatus', error.message);
        } finally {
            polling = false;
            if (!document.hidden) {
                pollTimer = setTimeout(refresh, 3000);
            }
        }
    }

    async function recordCommandExecution(command, { executed = false, failed = false } = {}) {
        if (!dashboard.urls?.command) {
            return null;
        }
        try {
            const payload = { robot_id: dashboard.robotId, command };
            if (executed) {
                payload.executed = true;
            } else if (failed) {
                payload.failed = true;
            }
            const result = await requestJson(dashboard.urls.command, {
                method: 'POST',
                body: JSON.stringify(payload),
            });
            if (result?.telemetry) {
                updateTelemetry(result.telemetry);
            }
            return result;
        } catch {
            return null;
        }
    }

    async function sendCommand(command) {
        if (dashboard.controlApp && command !== 'STOP' && !robotReady()) {
            updateCommandControls();
            setMessage(commandMessage, 'Reconnect and wait for recent robot telemetry before sending this command.', 'warning');
            return;
        }
        if (pendingCommands.has(command) || (pendingCommands.size && command !== 'STOP')) {
            return;
        }
        pendingCommands.add(command);
        updateCommandControls();
        const friendly = formatCommandLabel(command);
        setMessage(commandMessage, `Sending ${friendly}...`);
        try {
            // Map START -> Autonomous Patrol ('A'), STOP -> Stop ('S'), RESET -> Manual Mode ('M')
            const directCode = command === 'START' ? 'A' : (command === 'STOP' ? 'S' : 'M');
            const espResponse = await sendDirectRobotCmd(directCode);
            const executed = Boolean(espResponse);
            const failed = !executed && !isMixedContentDirect;

            window.dispatchEvent(new CustomEvent('robot:mode-command', {
                detail: { command, executed },
            }));

            const result = await recordCommandExecution(command, { executed, failed });

            if (executed) {
                const stateLabel = command === 'START' ? 'Collecting' : 'Idle';
                applyReportedStatePill(stateLabel);
                setMessage(commandMessage, `${friendly} executed — robot state is now ${stateLabel}.`, 'success');
            } else if (!isMixedContentDirect) {
                setMessage(commandMessage, `Could not reach Main ESP32 (${robotControlHost}) — ${friendly} marked as failed.`, 'danger');
            } else if (result?.success) {
                setMessage(commandMessage, `${friendly} queued in cloud database (direct local Wi-Fi requires HTTP or the Android APK).`, 'warning');
            } else {
                throw new Error(`Could not reach Main ESP32 (${robotControlHost}) or record command.`);
            }
            refresh();
        } catch (error) {
            setMessage(commandMessage, error.message, 'danger');
        } finally {
            pendingCommands.delete(command);
            updateCommandControls();
        }
    }

    commandButtons.forEach((button) => button.addEventListener('click', () => sendCommand(button.dataset.command)));
    document.querySelectorAll('[data-direct-drive]').forEach((btn) => {
        const c = btn.dataset.directDrive;
        let activePointerId = null;

        const startDrive = (event) => {
            if (activePointerId !== null) {
                return;
            }
            event.preventDefault();
            activePointerId = event.pointerId;
            try {
                btn.setPointerCapture(event.pointerId);
            } catch {
                // Ignore if pointer capture is unavailable
            }
            btn.classList.add('is-driving');
            sendDirectRobotCmd(c);
        };

        const stopDrive = (event) => {
            if (activePointerId === null || (event?.pointerId !== undefined && event.pointerId !== activePointerId)) {
                return;
            }
            activePointerId = null;
            btn.classList.remove('is-driving');
            sendDirectRobotCmd('S');
        };

        btn.addEventListener('pointerdown', startDrive);
        btn.addEventListener('pointerup', stopDrive);
        btn.addEventListener('pointercancel', stopDrive);
        btn.addEventListener('lostpointercapture', stopDrive);
    });
    document.querySelectorAll('[data-direct-cmd]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const cmdCode = btn.dataset.directCmd;
            const logCmd = btn.dataset.logCommand;
            const espResponse = await sendDirectRobotCmd(cmdCode);
            if (logCmd) {
                const executed = Boolean(espResponse);
                const failed = !executed && !isMixedContentDirect;
                const friendly = formatCommandLabel(logCmd);
                await recordCommandExecution(logCmd, { executed, failed });
                setMessage(
                    commandMessage,
                    executed
                        ? `${friendly} executed on robot.`
                        : `Could not reach Main ESP32 (${robotControlHost}) — ${friendly} failed.`,
                    executed ? 'success' : 'danger'
                );
                refresh();
            }
        });
    });

    // 6-DOF Arm Live Servo Angle & Pose Calibration Controls (192.168.4.1)
    const servoRanges = [0, 1, 2, 3, 4, 5].map((ch) => document.querySelector(`[data-servo-range="${ch}"]`));
    const speedSelect = document.getElementById('armServoSpeedSelect');
    const aimSpanRange = document.getElementById('armAimSpanRange');
    const flatRollRange = document.getElementById('armFlatRollRange');
    const hasArmCalibration = servoRanges.some(Boolean);
    const STORAGE_KEY = 'robotSys_armPoses_v4';
    const LEGACY_STORAGE_KEY = 'robotSys_armPoses_v3';
    const defaultPoses = () => ({
        home: [110, 90, 90, 90, 90, 40],
        front: [110, 135, 90, 90, 90, 40],
        shovel: [110, 135, 90, 90, 90, 40],
        plastic: [135, 45, 50, 60, 90, 180],
        general: [85, 45, 50, 60, 90, 180],
        gripperOpen: 40,
        gripperClosed: 180,
        stepDelay: 30,
        aimSpanDeg: 35,
        flatRollAngle: 180,
    });

    const loadSavedArmPoses = () => {
        const poses = defaultPoses();
        try {
            const rawV4 = localStorage.getItem(STORAGE_KEY);
            const rawV3 = !rawV4 ? localStorage.getItem(LEGACY_STORAGE_KEY) : null;
            const parsed = rawV4 ? JSON.parse(rawV4) : (rawV3 ? JSON.parse(rawV3) : null);
            if (parsed) {
                if (Array.isArray(parsed.home) && parsed.home.length === 6) poses.home = parsed.home.map(Number);
                if (Array.isArray(parsed.front) && parsed.front.length === 6) poses.front = parsed.front.map(Number);
                if (Array.isArray(parsed.shovel) && parsed.shovel.length === 6) {
                    poses.shovel = parsed.shovel.map(Number);
                } else {
                    poses.shovel = [...poses.front];
                }
                if (Array.isArray(parsed.plastic) && parsed.plastic.length === 6) {
                    poses.plastic = parsed.plastic.map(Number);
                } else if (Array.isArray(parsed.rear) && parsed.rear.length === 6) {
                    poses.plastic = parsed.rear.map(Number);
                }
                if (Array.isArray(parsed.general) && parsed.general.length === 6) {
                    poses.general = parsed.general.map(Number);
                } else {
                    const offset = poses.plastic[0] - poses.home[0];
                    poses.general = [
                        Math.max(0, Math.min(180, poses.home[0] - offset)),
                        ...poses.plastic.slice(1),
                    ];
                }
                if (Number.isFinite(parsed.gripperOpen)) poses.gripperOpen = Number(parsed.gripperOpen);
                if (Number.isFinite(parsed.gripperClosed)) poses.gripperClosed = Number(parsed.gripperClosed);
                if (Number.isFinite(parsed.stepDelay)) poses.stepDelay = Number(parsed.stepDelay);
                if (Number.isFinite(parsed.aimSpanDeg)) poses.aimSpanDeg = Math.max(10, Math.min(60, Number(parsed.aimSpanDeg)));
                if (Number.isFinite(parsed.flatRollAngle)) poses.flatRollAngle = Math.max(90, Math.min(180, Number(parsed.flatRollAngle)));
            }
        } catch {
            // Ignore localStorage parse errors
        }
        return poses;
    };

    let savedPoses = loadSavedArmPoses();
    dashboard.armPoses = savedPoses;

    const persistLocalPoses = () => {
        dashboard.armPoses = savedPoses;
        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify(savedPoses));
        } catch {
            // Ignore localStorage write errors
        }
    };

    const mergeEspArmConfig = (cfg) => {
        if (!cfg?.ok) {
            return false;
        }
        if (Array.isArray(cfg.home) && cfg.home.length === 6) {
            savedPoses.home = cfg.home.map(Number);
        }
        if (Array.isArray(cfg.front) && cfg.front.length === 6) {
            savedPoses.front = cfg.front.map(Number);
        }
        if (Array.isArray(cfg.shovel) && cfg.shovel.length === 6) {
            savedPoses.shovel = cfg.shovel.map(Number);
        } else {
            savedPoses.shovel = [...savedPoses.front];
        }
        if (Array.isArray(cfg.plastic) && cfg.plastic.length === 6) {
            savedPoses.plastic = cfg.plastic.map(Number);
        } else if (Array.isArray(cfg.rear) && cfg.rear.length === 6) {
            savedPoses.plastic = cfg.rear.map(Number);
        }
        if (Array.isArray(cfg.general) && cfg.general.length === 6) {
            savedPoses.general = cfg.general.map(Number);
        }
        if (Number.isFinite(cfg.gripperOpen)) savedPoses.gripperOpen = Number(cfg.gripperOpen);
        if (Number.isFinite(cfg.gripperClosed)) savedPoses.gripperClosed = Number(cfg.gripperClosed);
        if (Number.isFinite(cfg.stepDelay)) savedPoses.stepDelay = Number(cfg.stepDelay);
        if (Number.isFinite(cfg.aimSpan)) savedPoses.aimSpanDeg = Math.max(10, Math.min(60, Number(cfg.aimSpan)));
        if (Number.isFinite(cfg.flatRoll)) savedPoses.flatRollAngle = Math.max(90, Math.min(180, Number(cfg.flatRoll)));
        persistLocalPoses();
        return true;
    };

    // Keep Camera tab arm poses synced with ESP32 Flash even when Commands calibration sliders aren't mounted
    if (!hasArmCalibration && !isMixedContentDirect && document.getElementById('cameraFeed')) {
        fetch(`${robotControlBase}/arm/config`, {
            method: 'GET',
            mode: 'cors',
            cache: 'no-store',
            signal: globalThis.AbortSignal?.timeout?.(1800),
        })
            .then((res) => (res.ok ? res.json() : null))
            .then((cfg) => {
                if (cfg) {
                    mergeEspArmConfig(cfg);
                }
            })
            .catch(() => null);
    }

    if (hasArmCalibration) {

        const setSlidersTo = (angles) => {
            if (!Array.isArray(angles)) {
                return;
            }
            angles.forEach((angle, ch) => {
                const clamped = Math.max(0, Math.min(180, Math.round(Number(angle) || 0)));
                const range = servoRanges[ch];
                if (range) {
                    range.value = String(clamped);
                }
                setText(`armServoValue${ch}`, `${clamped}°`);
            });
        };

        const getSliderAngles = () =>
            servoRanges.map((range, ch) => Math.max(0, Math.min(180, Math.round(Number(range?.value ?? savedPoses.home[ch]) || 0))));

        const updateSummaryText = () => {
            if (speedSelect) {
                speedSelect.value = String(savedPoses.stepDelay);
            }
            if (aimSpanRange) {
                aimSpanRange.value = String(savedPoses.aimSpanDeg);
            }
            setText('armAimSpanValue', `±${savedPoses.aimSpanDeg}°`);
            if (flatRollRange) {
                flatRollRange.value = String(savedPoses.flatRollAngle);
            }
            setText('armFlatRollValue', `${savedPoses.flatRollAngle}°`);
            setText(
                'armSavedPosesSummary',
                `Saved -> Home [${savedPoses.home.join(', ')}] | Front [${savedPoses.front.join(', ')}] | Shovel [${savedPoses.shovel.join(', ')}] | Plastic Left [${savedPoses.plastic.join(', ')}] | General Right [${savedPoses.general.join(', ')}] | Grip ${savedPoses.gripperOpen}°/${savedPoses.gripperClosed}° | Aim ±${savedPoses.aimSpanDeg}° | Flat Roll ${savedPoses.flatRollAngle}° | Speed ${savedPoses.stepDelay} ms`
            );
        };

        let userMovedArmSlider = false;

        const applyArmConfig = (cfg, { updateSliders = true, preferLocalPoses = false, skipSlidersIfMoved = false } = {}) => {
            if (!cfg?.ok) {
                updateSummaryText();
                return;
            }
            if (updateSliders && !(skipSlidersIfMoved && userMovedArmSlider) && Array.isArray(cfg.current) && cfg.current.length === 6) {
                setSlidersTo(cfg.current);
            }
            if (!preferLocalPoses) {
                mergeEspArmConfig(cfg);
            }
            updateSummaryText();
        };

        const fetchArmEndpoint = async (path, statusText, options = {}) => {
            if (isMixedContentDirect) {
                updateSummaryText();
                setText('armCalibrationStatus', `Saved locally (direct Wi-Fi ${robotControlHost} blocked on HTTPS)`);
                return null;
            }
            if (statusText) {
                setText('armCalibrationStatus', statusText);
            }
            try {
                const res = await fetch(`${robotControlBase}${path}`, {
                    method: 'GET',
                    mode: 'cors',
                    cache: 'no-store',
                    signal: AbortSignal.timeout(3000),
                });
                const cfg = await res.json();
                applyArmConfig(cfg, options);
                setText('armCalibrationStatus', statusText ? `${statusText.replace('...', '')} OK` : 'Synced');
                return cfg;
            } catch {
                updateSummaryText();
                setText('armCalibrationStatus', `Saved locally (Main ESP32 ${robotControlHost} offline)`);
                return null;
            }
        };

        // Per-channel sequential "latest-angle-wins" queue so fast slider drags or rapid +5 clicks
        // never flood ESP32's single-threaded WebServer or overwrite 180 deg with an earlier mid-drag value
        const servoInFlight = [false, false, false, false, false, false];
        const servoPendingAngle = [null, null, null, null, null, null];
        const servoSendTimers = [null, null, null, null, null, null];

        const flushServoChannel = async (ch) => {
            if (servoInFlight[ch] || servoPendingAngle[ch] === null) {
                return;
            }
            servoInFlight[ch] = true;
            try {
                while (servoPendingAngle[ch] !== null) {
                    const target = servoPendingAngle[ch];
                    servoPendingAngle[ch] = null;
                    let cfg = await fetchArmEndpoint(`/servo?ch=${ch}&angle=${target}`, `Moving Ch ${ch} -> ${target}°...`, {
                        updateSliders: false,
                        preferLocalPoses: true,
                    });
                    if (!cfg && !isMixedContentDirect && servoPendingAngle[ch] === null) {
                        await new Promise((resolve) => setTimeout(resolve, 120));
                        if (servoPendingAngle[ch] === null) {
                            cfg = await fetchArmEndpoint(`/servo?ch=${ch}&angle=${target}`, `Retrying Ch ${ch} -> ${target}°...`, {
                                updateSliders: false,
                                preferLocalPoses: true,
                            });
                        }
                    }
                }
            } finally {
                servoInFlight[ch] = false;
            }
        };

        const sendServoAngle = (ch, angle, immediate = false) => {
            const clamped = Math.max(0, Math.min(180, Math.round(Number(angle) || 0)));
            userMovedArmSlider = true;
            if (servoRanges[ch]) {
                servoRanges[ch].value = String(clamped);
            }
            setText(`armServoValue${ch}`, `${clamped}°`);
            servoPendingAngle[ch] = clamped;

            clearTimeout(servoSendTimers[ch]);
            if (immediate) {
                flushServoChannel(ch);
                return;
            }
            servoSendTimers[ch] = setTimeout(() => {
                flushServoChannel(ch);
            }, 60);
        };

        servoRanges.forEach((range, ch) => {
            if (!range) {
                return;
            }
            range.addEventListener('input', () => sendServoAngle(ch, range.value, false));
            range.addEventListener('change', () => sendServoAngle(ch, range.value, true));
        });

        document.querySelectorAll('[data-servo-step]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const ch = Number(btn.dataset.servoCh);
                const step = Number(btn.dataset.servoStep);
                const current = Number(servoRanges[ch]?.value ?? 90);
                sendServoAngle(ch, current + step, true);
            });
        });

        speedSelect?.addEventListener('change', () => {
            const delay = Math.max(8, Math.min(80, Number(speedSelect.value) || 30));
            savedPoses.stepDelay = delay;
            persistLocalPoses();
            updateSummaryText();
            fetchArmEndpoint(`/arm/speed?delay=${delay}`, `Setting speed (${delay} ms/deg)...`, {
                updateSliders: false,
                preferLocalPoses: true,
            });
        });

        const syncDynamicSettings = (statusText) => {
            persistLocalPoses();
            updateSummaryText();
            fetchArmEndpoint(
                `/arm/dynamic?aimSpan=${encodeURIComponent(savedPoses.aimSpanDeg)}&flatRoll=${encodeURIComponent(savedPoses.flatRollAngle)}`,
                statusText,
                { updateSliders: false, preferLocalPoses: true }
            );
        };

        aimSpanRange?.addEventListener('input', () => {
            savedPoses.aimSpanDeg = Math.max(10, Math.min(60, Math.round(Number(aimSpanRange.value) || 30)));
            setText('armAimSpanValue', `±${savedPoses.aimSpanDeg}°`);
        });
        aimSpanRange?.addEventListener('change', () => {
            savedPoses.aimSpanDeg = Math.max(10, Math.min(60, Math.round(Number(aimSpanRange.value) || 30)));
            syncDynamicSettings(`Saving Aim Span (±${savedPoses.aimSpanDeg}°)...`);
        });

        flatRollRange?.addEventListener('input', () => {
            savedPoses.flatRollAngle = Math.max(90, Math.min(180, Math.round(Number(flatRollRange.value) || 180)));
            setText('armFlatRollValue', `${savedPoses.flatRollAngle}°`);
        });
        flatRollRange?.addEventListener('change', () => {
            savedPoses.flatRollAngle = Math.max(90, Math.min(180, Math.round(Number(flatRollRange.value) || 180)));
            syncDynamicSettings(`Saving Flat Wrist Roll (${savedPoses.flatRollAngle}° R)...`);
        });

        document.querySelectorAll('[data-arm-preview]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const pose = btn.dataset.armPreview;
                if (['home', 'front', 'shovel', 'plastic', 'general'].includes(pose)) {
                    setSlidersTo(savedPoses[pose]);
                } else if (pose === 'open') {
                    const current = getSliderAngles();
                    current[5] = savedPoses.gripperOpen;
                    setSlidersTo(current);
                } else if (pose === 'closed') {
                    const current = getSliderAngles();
                    current[5] = savedPoses.gripperClosed;
                    setSlidersTo(current);
                }

                const cfg = await fetchArmEndpoint(`/arm/preview?pose=${encodeURIComponent(pose)}`, `Moving to ${pose}...`, {
                    updateSliders: false,
                    preferLocalPoses: true,
                });

                // If ESP32 is on older firmware lacking shovel/plastic/general arrays, move servos individually
                if (cfg && ['home', 'front', 'shovel', 'plastic', 'general'].includes(pose) && !Array.isArray(cfg.general)) {
                    const target = savedPoses[pose];
                    for (let ch = 0; ch < 6; ch++) {
                        await fetch(`${robotControlBase}/servo?ch=${ch}&angle=${target[ch]}`, { method: 'GET', mode: 'cors', cache: 'no-store' }).catch(() => null);
                    }
                }
            });
        });

        document.querySelectorAll('[data-arm-save]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const pose = btn.dataset.armSave;
                const current = getSliderAngles();

                if (['home', 'front', 'shovel', 'plastic', 'general'].includes(pose)) {
                    savedPoses[pose] = [...current];
                } else if (pose === 'open') {
                    savedPoses.gripperOpen = current[5];
                    savedPoses.home[5] = current[5];
                    savedPoses.front[5] = current[5];
                    savedPoses.shovel[5] = current[5];
                } else if (pose === 'closed') {
                    savedPoses.gripperClosed = current[5];
                    savedPoses.plastic[5] = current[5];
                    savedPoses.general[5] = current[5];
                }
                persistLocalPoses();
                updateSummaryText();

                const query = current.map((val, idx) => `s${idx}=${encodeURIComponent(val)}`).join('&');
                fetchArmEndpoint(`/arm/save?pose=${encodeURIComponent(pose)}&${query}`, `Saving ${pose} pose...`, {
                    updateSliders: false,
                    preferLocalPoses: true,
                });
            });
        });

        document.getElementById('syncArmConfigBtn')?.addEventListener('click', () => {
            fetchArmEndpoint('/arm/config', 'Syncing...', { updateSliders: true, preferLocalPoses: false });
        });

        document.getElementById('resetArmCalibrationBtn')?.addEventListener('click', () => {
            if (window.confirm('Reset all 6-DOF arm poses (Home, Front, Shovel, Plastic Left, General Right) to defaults?')) {
                savedPoses = defaultPoses();
                persistLocalPoses();
                setSlidersTo(savedPoses.home);
                updateSummaryText();
                fetchArmEndpoint('/arm/reset', 'Resetting defaults...', { updateSliders: true, preferLocalPoses: false });
            }
        });

        updateSummaryText();
        fetchArmEndpoint('/arm/config', null, {
            updateSliders: true,
            preferLocalPoses: Boolean(localStorage.getItem(STORAGE_KEY)),
            skipSlidersIfMoved: true,
        });
    }
    document.getElementById('refreshDashboardButton')?.addEventListener('click', refresh);
    window.addEventListener('robot:pickup-recorded', ({ detail }) => {
        if (detail) {
            updateTelemetry(detail);
        } else {
            refresh();
        }
    });

    const resetBinsBtn = document.getElementById('resetBinsButton');
    const resetBinsDialog = document.getElementById('resetBinsWarningDialog');
    const cancelResetBinsBtn = document.getElementById('cancelResetBinsButton');
    const confirmResetBinsBtn = document.getElementById('confirmResetBinsButton');
    if (resetBinsBtn && dashboard.urls?.resetBins) {
        const executeResetBins = async () => {
            resetBinsBtn.disabled = true;
            if (confirmResetBinsBtn) {
                confirmResetBinsBtn.disabled = true;
            }
            setText('resetBinsStatus', 'Resetting bin counts...');
            try {
                const result = await requestJson(dashboard.urls.resetBins, {
                    method: 'POST',
                    body: JSON.stringify({ robot_id: dashboard.robotId }),
                });
                if (result?.data) {
                    updateTelemetry(result.data);
                }
                setText('resetBinsStatus', result?.message || 'Bins emptied — counts reset to 0%.');
            } catch (error) {
                setText('resetBinsStatus', error.message || 'Could not reset bins.');
            } finally {
                resetBinsBtn.disabled = false;
                if (confirmResetBinsBtn) {
                    confirmResetBinsBtn.disabled = false;
                }
                if (resetBinsDialog?.open) {
                    resetBinsDialog.close();
                }
            }
        };

        resetBinsBtn.addEventListener('click', () => {
            const plasticCount = count(controlTelemetry?.plastic_waste_count);
            const generalCount = count(controlTelemetry?.general_waste_count);
            setText('resetBinsWarningCounts', `Plastic ${plasticCount} · General ${generalCount}`);

            if (resetBinsDialog && typeof resetBinsDialog.showModal === 'function') {
                resetBinsDialog.showModal();
                return;
            }
            if (window.confirm('Warning: Empty both rear recycle bins and reset Plastic Waste, General Waste, and Collection Load to 0%?')) {
                executeResetBins();
            }
        });

        cancelResetBinsBtn?.addEventListener('click', () => resetBinsDialog?.close());
        confirmResetBinsBtn?.addEventListener('click', executeResetBins);
        resetBinsDialog?.addEventListener('click', (event) => {
            if (event.target === resetBinsDialog) {
                resetBinsDialog.close();
            }
        });
    }
    document.addEventListener('visibilitychange', () => document.hidden ? clearTimeout(pollTimer) : refresh());
    window.addEventListener('pagehide', () => clearTimeout(pollTimer));
    window.addEventListener('pagehide', () => clearInterval(readinessTimer));
    window.addEventListener('pageshow', (event) => {
        resumeReadiness();
        if (event.persisted) refresh();
    });
    window.addEventListener('online', () => { resumeReadiness(); refresh(); });
    window.addEventListener('offline', resumeReadiness);
    document.addEventListener('visibilitychange', resumeReadiness);
    resumeReadiness();
    updateTelemetry(dashboard.latestLog);
    refresh();

    if (document.getElementById('cameraFeed')) {
        setupCamera(dashboard);
    }
}
