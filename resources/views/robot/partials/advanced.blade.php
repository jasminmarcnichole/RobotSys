<section id="advanced-settings" class="flex flex-col gap-6" aria-labelledby="advanced-settings-heading">
    <div class="workspace-panel flex flex-col gap-5">
        <div class="flex flex-wrap items-start justify-between gap-4 border-b border-zinc-200/80 pb-4">
            <div>
                <p class="portal-eyebrow">Technician &amp; Calibration Tools</p>
                <h2 id="advanced-settings-heading" class="mt-1.5 text-2xl font-bold tracking-tight text-zinc-950">Advanced Settings</h2>
                <p class="mt-1.5 max-w-2xl text-sm leading-6 text-zinc-700 sm:text-base">Calibrate the 6-DOF arm, adjust ESP32-CAM image quality, or manage YOLO26n training datasets. Daily utility staff only need the <a href="{{ route('robot.dashboard.control', ['robot_id' => $robotId]) }}" class="font-semibold text-emerald-800 underline-offset-2 hover:underline">Robot app</a>.</p>
            </div>
            <a href="{{ route('robot.dashboard.control', ['robot_id' => $robotId]) }}" class="button button-secondary min-h-11 px-4 text-sm font-semibold text-zinc-900">
                &larr; Back to Robot App
            </a>
        </div>

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <a href="{{ route('robot.dashboard.camera-settings', ['robot_id' => $robotId]) }}" class="group flex flex-col justify-between gap-3 rounded-2xl border-2 border-emerald-300 bg-emerald-50/75 p-5 shadow-xs transition-all hover:border-emerald-500 hover:bg-emerald-100/75 hover:shadow-md">
                <div class="flex flex-col gap-2.5">
                    <div class="flex items-center gap-3">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-emerald-700 shadow-xs">
                            <img src="{{ asset('icons/settings-2.svg') }}" class="size-5 invert" alt="" aria-hidden="true">
                        </span>
                        <span class="text-base font-bold text-emerald-950">Camera Settings</span>
                    </div>
                    <p class="text-sm leading-6 text-emerald-950/85">ESP32-CAM resolution, brightness, flip/mirror, LED, and saved detection defaults.</p>
                </div>
                <span class="inline-flex items-center gap-1.5 self-start rounded-full bg-emerald-700 px-3 py-1 text-xs font-semibold text-white group-hover:bg-emerald-800">Open Camera Settings &rarr;</span>
            </a>

            <a href="{{ route('robot.dashboard.camera', ['robot_id' => $robotId]) }}" class="group flex flex-col justify-between gap-3 rounded-2xl border-2 border-blue-300 bg-blue-50/75 p-5 shadow-xs transition-all hover:border-blue-500 hover:bg-blue-100/75 hover:shadow-md">
                <div class="flex flex-col gap-2.5">
                    <div class="flex items-center gap-3">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-blue-700 shadow-xs">
                            <img src="{{ asset('icons/scan-line.svg') }}" class="size-5 invert" alt="" aria-hidden="true">
                        </span>
                        <span class="text-base font-bold text-blue-950">Camera Workbench</span>
                    </div>
                    <p class="text-sm leading-6 text-blue-950/85">Full vision diagnostics, model switcher, grab-zone guides, and Test Aim.</p>
                </div>
                <span class="inline-flex items-center gap-1.5 self-start rounded-full bg-blue-700 px-3 py-1 text-xs font-semibold text-white group-hover:bg-blue-800">Open Workbench &rarr;</span>
            </a>

            <a href="{{ route('robot.dashboard.dataset-capture', ['robot_id' => $robotId]) }}" class="group flex flex-col justify-between gap-3 rounded-2xl border-2 border-amber-300 bg-amber-50/75 p-5 shadow-xs transition-all hover:border-amber-500 hover:bg-amber-100/75 hover:shadow-md">
                <div class="flex flex-col gap-2.5">
                    <div class="flex items-center gap-3">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-amber-600 shadow-xs">
                            <img src="{{ asset('icons/camera.svg') }}" class="size-5 invert" alt="" aria-hidden="true">
                        </span>
                        <span class="text-base font-bold text-amber-950">Dataset Capture</span>
                    </div>
                    <p class="text-sm leading-6 text-amber-950/85">Capture new YOLO26n waste &amp; background photos remotely from phone or laptop.</p>
                </div>
                <span class="inline-flex items-center gap-1.5 self-start rounded-full bg-amber-600 px-3 py-1 text-xs font-semibold text-white group-hover:bg-amber-700">Open Dataset Capture &rarr;</span>
            </a>

            <a href="{{ route('robot.dashboard.dataset-labeler', ['robot_id' => $robotId]) }}" class="group flex flex-col justify-between gap-3 rounded-2xl border-2 border-indigo-300 bg-indigo-50/75 p-5 shadow-xs transition-all hover:border-indigo-500 hover:bg-indigo-100/75 hover:shadow-md">
                <div class="flex flex-col gap-2.5">
                    <div class="flex items-center gap-3">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-indigo-700 shadow-xs">
                            <img src="{{ asset('icons/clipboard-list.svg') }}" class="size-5 invert" alt="" aria-hidden="true">
                        </span>
                        <span class="text-base font-bold text-indigo-950">Box Labeler</span>
                    </div>
                    <p class="text-sm leading-6 text-indigo-950/85">Draw and edit bounding boxes on captured photos for YOLO26n fine-tuning.</p>
                </div>
                <span class="inline-flex items-center gap-1.5 self-start rounded-full bg-indigo-700 px-3 py-1 text-xs font-semibold text-white group-hover:bg-indigo-800">Open Box Labeler &rarr;</span>
            </a>
        </div>
    </div>

    @include('robot.partials.arm-calibration')
</section>
