@php
    $dailyBinBarColor = $loadCapacityUsage >= 90
        ? 'bg-red-600'
        : ($loadCapacityUsage >= 70 ? 'bg-amber-500' : 'bg-emerald-600');
    $dailyBinTotalBadgeTone = $loadCapacityUsage >= 90
        ? 'bg-red-50 text-red-800 ring-red-200'
        : ($loadCapacityUsage >= 70 ? 'bg-amber-50 text-amber-900 ring-amber-200' : 'bg-emerald-50 text-emerald-900 ring-emerald-200');
@endphp

<section id="daily-operation" aria-labelledby="daily-operation-heading" class="{{ $activePage === 'control' ? 'control-panel' : 'workspace-panel' }} flex flex-col gap-5 border-emerald-200/90 bg-linear-to-br from-emerald-50/75 via-white to-white p-5 sm:p-6">
    <div class="flex flex-wrap items-center justify-between gap-4 border-b border-emerald-200/70 pb-4">
        <div>
            <p class="text-xs font-semibold tracking-wider text-emerald-800 uppercase">Simple Daily Controls</p>
            <h2 id="daily-operation-heading" class="mt-0.5 text-xl font-bold tracking-tight text-zinc-950 sm:text-2xl">Daily Operation</h2>
        </div>

        <dl class="flex flex-wrap items-center gap-x-6 gap-y-2 rounded-2xl border border-zinc-200/80 bg-white/90 px-4 py-2.5 shadow-xs">
            <div class="flex items-center gap-2.5">
                <dt class="text-xs font-medium text-zinc-500">Last reported state</dt>
                <dd>
                    <span id="command_reported_state" class="status-badge {{ $statusToneClass }}" data-pill-size="lg" role="status">
                        <span class="size-2 shrink-0 rounded-full bg-current" aria-hidden="true"></span>
                        <span data-status-label>{{ $latestStatus }}</span>
                    </span>
                </dd>
            </div>
            <div class="flex items-center gap-2 border-zinc-200/80 text-xs sm:border-l sm:pl-5">
                <dt class="text-zinc-500">Last updated</dt>
                <dd id="command_last_updated" class="font-semibold text-zinc-800">{{ $lastUpdated }}</dd>
            </div>
        </dl>
    </div>

    <ol class="grid gap-3 md:grid-cols-3">
        <li class="flex items-start gap-3 rounded-xl border border-emerald-200/70 bg-white/85 p-3.5">
            <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-emerald-700 text-xs font-bold text-white">1</span>
            <p class="text-sm leading-5 text-zinc-700">Connect to <strong class="font-semibold text-zinc-950">TrashCollector_Robot</strong> Wi-Fi on your device.</p>
        </li>
        <li class="flex items-start gap-3 rounded-xl border border-emerald-200/70 bg-white/85 p-3.5">
            <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-emerald-700 text-xs font-bold text-white">2</span>
            <p class="text-sm leading-5 text-zinc-700">Tap <strong class="font-semibold text-zinc-950">Start Auto-Cleaning</strong> to start autonomous trash pickup.</p>
        </li>
        <li class="flex items-start gap-3 rounded-xl border border-emerald-200/70 bg-white/85 p-3.5">
            <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-emerald-700 text-xs font-bold text-white">3</span>
            <p class="text-sm leading-5 text-zinc-700">Tap <strong class="font-semibold text-zinc-950">STOP ROBOT</strong> when finished or when bins are full in <a href="{{ route('robot.dashboard.logs', ['robot_id' => $robotId]) }}" class="font-semibold text-emerald-800 underline-offset-2 hover:underline">Logs</a>.</p>
        </li>
    </ol>

    <div class="grid gap-3 {{ $activePage === 'control' ? 'sm:grid-cols-2' : 'sm:grid-cols-3' }}">
        <button type="button" id="quickStartAutoCleanButton" data-command="START" class="button button-primary min-h-14 text-base font-semibold">
            <img src="{{ asset('icons/play.svg') }}" class="size-5 invert" alt="" aria-hidden="true">
            Start Auto-Cleaning
        </button>
        <button type="button" id="quickStopRobotButton" data-command="STOP" class="button button-danger min-h-14 text-base font-semibold">
            <img src="{{ asset('icons/square.svg') }}" class="size-5 invert" alt="" aria-hidden="true">
            STOP ROBOT
        </button>
        @if ($activePage !== 'control')
            <button type="button" data-command="RESET" class="button button-secondary min-h-14 text-sm font-semibold">
                <img src="{{ asset('icons/refresh-cw.svg') }}" class="size-4" alt="" aria-hidden="true">
                Switch to Manual Mode
            </button>
        @endif
    </div>

    <div class="flex flex-col gap-3">
        <div class="grid gap-2.5 {{ $activePage === 'control' ? 'lg:grid-cols-2' : '' }}">
            <p id="commandMessage" class="message message-neutral text-sm" role="status" aria-live="polite">Ready — tap Start Auto-Cleaning to begin or use the manual controller below.</p>
            @if ($activePage === 'control')
                <p data-control-readiness class="message message-neutral text-sm" role="status">Checking robot connection…</p>
            @endif
        </div>

        <div class="rounded-xl border border-zinc-200/80 bg-white/95 p-4" aria-label="Bin trash capacity">
            <div class="flex flex-wrap items-center justify-between gap-2.5">
                <span class="text-sm font-bold text-zinc-900">Bin Trash Capacity</span>
                <span id="daily_bin_capacity_label" class="inline-flex items-center rounded-full px-3.5 py-1 text-sm font-bold tabular-nums ring-1 ring-inset sm:text-base {{ $dailyBinTotalBadgeTone }}">{{ $totalWasteCount }} / {{ $loadCapacityLimit }} items ({{ $loadCapacityUsage }}%)</span>
            </div>
            <div class="progress-track mt-2.5 h-2.5 bg-zinc-200/80">
                <span id="daily_bin_capacity_bar" class="progress-fill {{ $dailyBinBarColor }}" style="width: {{ $loadCapacityUsage }}%"></span>
            </div>
            <div class="mt-3 flex flex-wrap items-center gap-2.5">
                <span id="daily_bin_plastic_pill" class="inline-flex items-center gap-2 rounded-full bg-blue-50 px-3.5 py-1.5 text-sm font-semibold text-blue-900 ring-1 ring-inset ring-blue-200">
                    <span class="size-2 shrink-0 rounded-full bg-blue-600" aria-hidden="true"></span>
                    <span>Plastic: <strong id="daily_bin_plastic_count" class="font-bold tabular-nums">{{ $plasticWasteCount }} / 10</strong></span>
                </span>
                <span id="daily_bin_general_pill" class="inline-flex items-center gap-2 rounded-full bg-amber-50 px-3.5 py-1.5 text-sm font-semibold text-amber-950 ring-1 ring-inset ring-amber-200">
                    <span class="size-2 shrink-0 rounded-full bg-amber-600" aria-hidden="true"></span>
                    <span>General: <strong id="daily_bin_general_count" class="font-bold tabular-nums">{{ $generalWasteCount }} / 10</strong></span>
                </span>
            </div>
        </div>
    </div>
</section>
