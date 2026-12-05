@php
    $embedDailyOperation = $embedDailyOperation ?? ($activePage !== 'control');
@endphp

<section id="commands" class="flex flex-col gap-6">
    @if ($embedDailyOperation)
        @include('robot.partials.daily-operation')
    @endif

    <section aria-labelledby="command-panel-heading" class="{{ $activePage === 'commands' ? 'workspace-panel' : '' }} flex flex-col gap-5">
        <div class="section-heading">
            <h2 id="command-panel-heading" class="text-lg font-bold tracking-tight text-zinc-950">Command Panel</h2>
            <span id="directRobotStatus" class="rounded-full bg-emerald-50 px-3 py-1 text-sm font-semibold text-emerald-800 ring-1 ring-inset ring-emerald-200">Ready</span>
        </div>

        <div class="flex flex-col gap-5">
            <div>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-sm font-bold tracking-wide text-zinc-900 uppercase">Manual Driving</h3>
                    <span class="text-sm font-medium text-zinc-600">Hold to drive, release to stop</span>
                </div>
                <div class="mt-3 grid grid-cols-3 gap-2.5 rounded-2xl border border-zinc-200/90 bg-zinc-100/75 p-3 shadow-inner">
                    <div></div>
                    <button type="button" data-direct-drive="F" class="button button-secondary min-h-14 rounded-2xl px-2 text-sm font-bold tracking-wide text-zinc-900 whitespace-nowrap transition-transform active:scale-95 sm:rounded-xl">FORWARD</button>
                    <div></div>
                    <button type="button" data-direct-drive="L" class="button button-secondary min-h-14 rounded-2xl px-2 text-sm font-bold tracking-wide text-zinc-900 whitespace-nowrap transition-transform active:scale-95 sm:rounded-xl">LEFT</button>
                    <button type="button" data-command="STOP" class="button button-danger min-h-14 rounded-2xl px-2 text-sm font-bold tracking-wide whitespace-nowrap transition-transform active:scale-95 sm:rounded-xl">STOP</button>
                    <button type="button" data-direct-drive="R" class="button button-secondary min-h-14 rounded-2xl px-2 text-sm font-bold tracking-wide text-zinc-900 whitespace-nowrap transition-transform active:scale-95 sm:rounded-xl">RIGHT</button>
                    <div></div>
                    <button type="button" data-direct-drive="B" class="button button-secondary min-h-14 rounded-2xl px-2 text-sm font-bold tracking-wide text-zinc-900 whitespace-nowrap transition-transform active:scale-95 sm:rounded-xl">BACKWARD</button>
                    <div></div>
                </div>
            </div>

            <div class="border-t border-zinc-200/80 pt-5">
                <h3 class="text-sm font-bold tracking-wide text-zinc-900 uppercase">Quick Arm Actions</h3>
                <div class="mt-3 grid grid-cols-2 gap-2.5">
                    <button type="button" data-direct-cmd="P" data-log-command="GRAB_PLASTIC" class="button button-secondary min-h-12 text-sm font-semibold text-zinc-900">Grab &rarr; Plastic (Left)</button>
                    <button type="button" data-direct-cmd="G" data-log-command="GRAB_GENERAL" class="button button-secondary min-h-12 text-sm font-semibold text-zinc-900">Grab &rarr; General (Right)</button>
                    <button type="button" data-direct-cmd="O" data-log-command="OPEN_GRIPPER" class="button button-secondary min-h-12 text-sm font-semibold text-zinc-900">Open Gripper</button>
                    <button type="button" data-direct-cmd="C" data-log-command="CLOSE_GRIPPER" class="button button-secondary min-h-12 text-sm font-semibold text-zinc-900">Close Gripper</button>
                </div>
                @if ($activePage !== 'control')
                    <div class="mt-2.5 grid grid-cols-2 gap-2.5">
                        <button type="button" data-direct-cmd="[" class="button button-secondary min-h-11 text-sm font-semibold text-zinc-900" title="Shift Channel 0 Base Center +5 deg Left &amp; Save">Base Left (+5&deg;)</button>
                        <button type="button" data-direct-cmd="]" class="button button-secondary min-h-11 text-sm font-semibold text-zinc-900" title="Shift Channel 0 Base Center -5 deg Right &amp; Save">Base Right (-5&deg;)</button>
                    </div>
                @endif
            </div>
        </div>
    </section>

    @if ($activePage !== 'control')
        @include('robot.partials.arm-calibration')
    @else
        <div class="flex flex-col gap-2.5 rounded-xl border border-zinc-200/80 bg-zinc-50/75 p-4 text-sm leading-6 text-zinc-700">
            <span><strong class="font-semibold text-zinc-950">6-DOF Arm Calibration</strong> is kept safely in Advanced Settings so daily operators cannot accidentally overwrite saved arm poses.</span>
            <a href="{{ route('robot.dashboard.advanced', ['robot_id' => $robotId]) }}" class="button button-secondary min-h-11 w-full text-sm font-semibold text-zinc-900">Open Advanced Settings &rarr;</a>
        </div>
    @endif
</section>
