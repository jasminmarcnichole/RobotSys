<section id="advanced-settings" class="flex flex-col gap-6" aria-labelledby="advanced-settings-heading">
    <div class="workspace-panel flex flex-col gap-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <p class="portal-eyebrow">Technician &amp; Calibration Tools</p>
                <h2 id="advanced-settings-heading" class="mt-1 text-xl font-semibold tracking-tight text-zinc-950">Advanced Settings</h2>
                <p class="mt-1 text-sm text-zinc-500">Calibrate the 6-DOF arm, configure ESP32-CAM image quality, or manage YOLO26n training datasets. Daily utility staff only need the <a href="{{ route('robot.dashboard.control', ['robot_id' => $robotId]) }}" class="font-medium text-emerald-700 hover:underline">Robot app</a>.</p>
            </div>
            <a href="{{ route('robot.dashboard.control', ['robot_id' => $robotId]) }}" class="button button-secondary text-xs">
                &larr; Back to Robot App
            </a>
        </div>

        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <a href="{{ route('robot.dashboard.camera-settings', ['robot_id' => $robotId]) }}" class="flex flex-col gap-1.5 rounded-xl border border-zinc-200/80 bg-zinc-50/60 p-4 transition-colors hover:border-emerald-300 hover:bg-emerald-50/40">
                <div class="flex items-center gap-2 text-sm font-semibold text-zinc-900">
                    <img src="{{ asset('icons/settings-2.svg') }}" class="size-4 opacity-75" alt="" aria-hidden="true">
                    <span>Camera Settings</span>
                </div>
                <p class="text-xs leading-5 text-zinc-500">ESP32-CAM resolution, brightness, flip/mirror, LED, and saved detection defaults.</p>
            </a>

            <a href="{{ route('robot.dashboard.camera', ['robot_id' => $robotId]) }}" class="flex flex-col gap-1.5 rounded-xl border border-zinc-200/80 bg-zinc-50/60 p-4 transition-colors hover:border-emerald-300 hover:bg-emerald-50/40">
                <div class="flex items-center gap-2 text-sm font-semibold text-zinc-900">
                    <img src="{{ asset('icons/scan-line.svg') }}" class="size-4 opacity-75" alt="" aria-hidden="true">
                    <span>Camera Workbench</span>
                </div>
                <p class="text-xs leading-5 text-zinc-500">Full vision diagnostics, model switcher, grab-zone guides, and Test Aim Only.</p>
            </a>

            <a href="{{ route('robot.dashboard.dataset-capture', ['robot_id' => $robotId]) }}" class="flex flex-col gap-1.5 rounded-xl border border-zinc-200/80 bg-zinc-50/60 p-4 transition-colors hover:border-emerald-300 hover:bg-emerald-50/40">
                <div class="flex items-center gap-2 text-sm font-semibold text-zinc-900">
                    <img src="{{ asset('icons/camera.svg') }}" class="size-4 opacity-75" alt="" aria-hidden="true">
                    <span>Dataset Capture</span>
                </div>
                <p class="text-xs leading-5 text-zinc-500">Capture new YOLO26n waste &amp; background photos remotely from phone or laptop.</p>
            </a>

            <a href="{{ route('robot.dashboard.dataset-labeler', ['robot_id' => $robotId]) }}" class="flex flex-col gap-1.5 rounded-xl border border-zinc-200/80 bg-zinc-50/60 p-4 transition-colors hover:border-emerald-300 hover:bg-emerald-50/40">
                <div class="flex items-center gap-2 text-sm font-semibold text-zinc-900">
                    <img src="{{ asset('icons/clipboard-list.svg') }}" class="size-4 opacity-75" alt="" aria-hidden="true">
                    <span>Box Labeler</span>
                </div>
                <p class="text-xs leading-5 text-zinc-500">Draw and edit bounding boxes on captured photos for YOLO26n fine-tuning.</p>
            </a>
        </div>
    </div>

    @include('robot.partials.arm-calibration')
</section>
