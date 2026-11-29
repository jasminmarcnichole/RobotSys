<section id="overview" class="flex flex-col gap-7">
    <div class="workspace-welcome"><div><p class="text-xs font-semibold tracking-wider text-emerald-200 uppercase">Your operations, in focus</p><h2 class="mt-3 text-2xl font-semibold tracking-tight sm:text-3xl">A clear view. A confident next step.</h2><p class="mt-3 max-w-xl text-sm leading-7 text-emerald-100">Review reported performance, keep an eye on the camera, and follow every action from one workspace.</p></div><a href="{{ route('robot.dashboard.control', ['robot_id' => $robotId]) }}" class="button border-white/25 bg-white/10 text-white hover:bg-white/20">Open robot app<img src="{{ asset('icons/arrow-right.svg') }}" class="size-4 invert" alt="" aria-hidden="true"></a></div>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-base font-semibold">Robot monitoring</h2>
        <a href="{{ route('robot.dashboard.camera', ['robot_id' => $robotId]) }}" class="button button-primary">
            <img src="{{ asset('icons/camera.svg') }}" class="size-4 invert" alt="" aria-hidden="true">
            Open camera
        </a>
    </div>
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-4" data-primary-metrics>
        <article class="metric-card">
            <div class="metric-heading"><h3>Detected trash</h3><img src="{{ asset('icons/scan-line.svg') }}" class="size-4" alt="" aria-hidden="true"></div>
            <p id="detected_trash_count" class="metric-value">{{ (int) ($latestLog?->detected_trash_count ?? 0) }}</p>
            <p class="mt-4 text-xs text-zinc-500">Latest category</p>
            <p id="last_detected_trash_type" class="mt-1 break-words text-sm font-medium text-zinc-700">{{ $latestLog?->last_detected_trash_type ?? 'Not reported' }}</p>
        </article>
        <article class="metric-card">
            <div class="metric-heading"><h3>Pickup success</h3><img src="{{ asset('icons/check.svg') }}" class="size-4" alt="" aria-hidden="true"></div>
            <p class="metric-value"><span id="success_rate">{{ $totalPickups > 0 ? $successRate : '--' }}</span><span class="metric-unit">%</span></p>
            <p class="mt-4 text-xs text-zinc-500">Successful / total attempts</p>
            <p id="overview_collection_note" class="mt-1 text-sm font-medium text-zinc-700">{{ $totalPickups > 0 ? $totalPickups.' pickup attempts' : 'Awaiting pickups' }}</p>
        </article>
    </div>
    <section aria-labelledby="collection-heading" class="workspace-panel">
        <div class="section-heading"><h2 id="collection-heading">Collection activity</h2></div>
        <dl class="divide-y divide-zinc-100">
            <div class="data-row"><dt class="flex items-center gap-3"><span class="size-2 rounded-full bg-emerald-600" aria-hidden="true"></span>Successful pickups</dt><dd id="successful_pickup_count" class="text-lg font-semibold tabular-nums">{{ $successfulPickups }}</dd></div>
            <div class="data-row"><dt class="flex items-center gap-3"><span class="size-2 rounded-full bg-red-500" aria-hidden="true"></span>Failed pickups</dt><dd id="failed_pickup_count" class="text-lg font-semibold tabular-nums">{{ $failedPickups }}</dd></div>
            <div class="data-row"><dt class="flex items-center gap-3"><span class="size-2 rounded-full bg-amber-500" aria-hidden="true"></span>Obstacle events</dt><dd id="obstacle_count" class="text-lg font-semibold tabular-nums">{{ $obstacleCount }}</dd></div>
        </dl>
    </section>
    <section id="evaluation" class="flex flex-col gap-6" aria-labelledby="evaluation-heading">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="evaluation-heading" class="text-base font-semibold">Performance Evaluation</h2>
            <a href="{{ route('robot.dashboard.logs', ['robot_id' => $robotId]) }}" class="text-link">View records<img src="{{ asset('icons/arrow-right.svg') }}" class="size-4" alt="" aria-hidden="true"></a>
        </div>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <article class="metric-card">
                <div class="metric-heading"><h3>Object confidence</h3><img src="{{ asset('icons/scan-line.svg') }}" class="size-4" alt="" aria-hidden="true"></div>
                <p class="metric-value"><span id="evaluation_detection_accuracy">{{ ($latestDetection ?? null)?->detection_confidence !== null ? $detectionConfidence : '--' }}</span><span class="metric-unit">%</span></p>
                <div class="progress-track mt-4"><span id="evaluation_detection_accuracy_bar" class="progress-fill bg-blue-600" style="width: {{ $detectionConfidence }}%"></span></div>
                <p id="evaluation_detection_note" class="mt-3 text-xs text-zinc-500">{{ ($latestDetection ?? null)?->detected_object_label ?? 'Awaiting a saved detection' }}</p>
            </article>
            <article class="metric-card">
                <div class="metric-heading"><h3>Pickup success</h3><img src="{{ asset('icons/check.svg') }}" class="size-4" alt="" aria-hidden="true"></div>
                <p class="metric-value"><span id="evaluation_collection_success">{{ $totalPickups > 0 ? $successRate : '--' }}</span><span class="metric-unit">%</span></p>
                <div class="progress-track mt-4"><span id="evaluation_collection_success_bar" class="progress-fill bg-emerald-600" style="width: {{ $successRate }}%"></span></div>
                <p id="evaluation_collection_note" class="mt-3 text-xs text-zinc-500">{{ $totalPickups }} pickup attempts</p>
            </article>
            <article class="metric-card">
                <div class="metric-heading"><h3>Reference load</h3><img src="{{ asset('icons/package.svg') }}" class="size-4" alt="" aria-hidden="true"></div>
                <p class="metric-value"><span id="evaluation_load_capacity">{{ $latestLog ? $loadCapacityUsage : '--' }}</span><span class="metric-unit">%</span></p>
                <div class="progress-track mt-4"><span id="evaluation_load_capacity_bar" class="progress-fill bg-amber-500" style="width: {{ $loadCapacityUsage }}%"></span></div>
                <p id="evaluation_load_note" class="mt-3 text-xs text-zinc-500">{{ $totalWasteCount }} / {{ $loadCapacityLimit }}-item reference</p>
            </article>
            <article class="metric-card">
                <div class="metric-heading"><h3>Measured accuracy</h3><img src="{{ asset('icons/chart-no-axes-combined.svg') }}" class="size-4" alt="" aria-hidden="true"></div>
                <p class="mt-5 text-xl font-semibold">Not evaluated</p>
                <p class="mt-4 text-xs leading-5 text-zinc-500">No labelled validation results available.</p>
            </article>
        </div>
        <div class="flex items-start gap-3 border-y border-zinc-200 py-4 text-sm leading-6 text-zinc-600">
            <img src="{{ asset('icons/circle-help.svg') }}" class="mt-1 size-4 shrink-0" alt="" aria-hidden="true">
            <p>Confidence is the model's score for an object, not measured accuracy. Load is an item-count estimate, not measured bin volume.</p>
        </div>
    </section>
</section>
