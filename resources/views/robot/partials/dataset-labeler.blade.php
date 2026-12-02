@php
    $classPalette = [
        ['id' => 0, 'key' => 'plastic_bottle', 'label' => '1 · Plastic Bottle', 'dot' => 'bg-emerald-500'],
        ['id' => 1, 'key' => 'other_plastic', 'label' => '2 · Other Plastic', 'dot' => 'bg-cyan-500'],
        ['id' => 2, 'key' => 'plastic_wrapper', 'label' => '3 · Plastic Wrapper', 'dot' => 'bg-violet-500'],
        ['id' => 3, 'key' => 'paper', 'label' => '4 · Paper', 'dot' => 'bg-amber-500'],
        ['id' => 4, 'key' => 'metal_can', 'label' => '5 · Metal Can', 'dot' => 'bg-blue-500'],
        ['id' => 5, 'key' => 'aluminum_can', 'label' => '6 · Aluminum Can', 'dot' => 'bg-rose-500'],
    ];
@endphp

<section id="dataset-labeler" class="flex min-w-0 flex-col gap-5" data-dataset-labeler-page>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-3">
            <h2 class="text-base font-semibold">YOLO26n Box Labeler</h2>
            <span id="labelerProgressBadge" class="status-badge bg-emerald-50 text-emerald-700 ring-emerald-200" role="status">Loading captures...</span>
            <span id="labelerBackgroundBadge" class="status-badge bg-zinc-100 text-zinc-700 ring-zinc-200">0 background ready</span>
        </div>
        <a href="{{ route('robot.dashboard.dataset-capture', ['robot_id' => $robotId]) }}" class="button button-secondary">
            <img src="{{ asset('icons/camera.svg') }}" class="size-4" alt="" aria-hidden="true">
            <span>Back to Dataset Capture</span>
        </a>
    </div>

    <div class="workspace-panel flex flex-col gap-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2">
                <label for="labelerCategoryFilter" class="sr-only">Filter category</label>
                <select id="labelerCategoryFilter" class="form-input min-h-9 w-auto py-1.5 text-xs">
                    <option value="all">All waste folders</option>
                    <option value="plastic_bottle">plastic_bottle</option>
                    <option value="other_plastic">other_plastic</option>
                    <option value="plastic_wrapper">plastic_wrapper</option>
                    <option value="paper">paper</option>
                    <option value="metal_can">metal_can</option>
                    <option value="aluminum_can">aluminum_can</option>
                    <option value="trash">trash (mixed)</option>
                </select>
                <div class="inline-flex rounded-xl border border-zinc-200 bg-zinc-50 p-0.5 text-xs" role="group" aria-label="Label status filter">
                    <button type="button" data-labeler-status="unlabeled" class="rounded-lg bg-white px-3 py-1.5 font-semibold text-zinc-900 shadow-2xs">Unlabeled</button>
                    <button type="button" data-labeler-status="all" class="rounded-lg px-3 py-1.5 font-medium text-zinc-600 hover:text-zinc-900">All</button>
                    <button type="button" data-labeler-status="labeled" class="rounded-lg px-3 py-1.5 font-medium text-zinc-600 hover:text-zinc-900">Labeled</button>
                </div>
            </div>
            <label class="flex cursor-pointer items-center gap-2 text-xs font-medium text-zinc-700">
                <input type="checkbox" id="labelerAutoSuggestToggle" class="size-4 accent-emerald-700">
                <span>Auto-suggest box on unlabeled photos</span>
            </label>
        </div>
        <div class="progress-track"><span id="labelerProgressBar" class="progress-fill bg-emerald-600" style="width: 0%"></span></div>
    </div>

    <div class="grid min-w-0 gap-6 xl:grid-cols-[minmax(0,1.7fr)_minmax(290px,1fr)]">
        <div class="flex min-w-0 flex-col gap-3">
            <div class="relative flex aspect-[4/3] w-full items-center justify-center overflow-hidden rounded-2xl border border-zinc-200 bg-zinc-950 select-none">
                <canvas id="labelerCanvas" class="max-h-full max-w-full cursor-crosshair touch-none" aria-label="Bounding box drawing canvas"></canvas>
                <div id="labelerEmptyState" class="hidden flex-col items-center gap-2 px-6 text-center text-zinc-300">
                    <p class="text-sm font-semibold">No photos match this filter</p>
                    <span class="text-xs text-zinc-400">Switch to All / Labeled, or capture more photos in Dataset Capture.</span>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-zinc-200/80 bg-zinc-50/70 p-2.5">
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" id="labelerPrevButton" class="button button-secondary text-xs">
                        <span>&larr; Prev</span>
                    </button>
                    <button type="button" id="labelerSuggestButton" class="button button-secondary text-xs">
                        <img src="{{ asset('icons/scan-line.svg') }}" class="size-4" alt="" aria-hidden="true">
                        <span>Suggest Box (A)</span>
                    </button>
                    <button type="button" id="labelerClearButton" class="button button-secondary text-xs">
                        <span>Clear (C)</span>
                    </button>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" id="labelerSaveNextButton" class="button button-primary text-xs">
                        <img src="{{ asset('icons/check.svg') }}" class="size-4 invert" alt="" aria-hidden="true">
                        <span>Save &amp; Next (Enter)</span>
                    </button>
                    <button type="button" id="labelerNextButton" class="button button-secondary text-xs">
                        <span>Skip &rarr;</span>
                    </button>
                </div>
            </div>

            <p id="labelerMessage" class="message message-neutral" role="status" aria-live="polite">Click and drag on the photo to draw a box, or press A for an editable auto-suggestion.</p>
        </div>

        <aside class="workspace-panel flex min-w-0 flex-col gap-4 self-start">
            <div class="flex items-start justify-between gap-2 border-b border-zinc-100 pb-3">
                <div class="min-w-0">
                    <p id="labelerCounter" class="text-xs font-medium text-zinc-500">0 / 0</p>
                    <p id="labelerFilename" class="mt-0.5 truncate text-sm font-semibold text-zinc-900">No photo loaded</p>
                </div>
                <span id="labelerItemStatus" class="status-badge bg-zinc-100 text-zinc-600 ring-zinc-200">--</span>
            </div>

            <div>
                <p class="field-label mb-2">Active waste class (keys 1&ndash;6)</p>
                <div class="grid grid-cols-2 gap-1.5" id="labelerClassButtons">
                    @foreach ($classPalette as $cls)
                        <button
                            type="button"
                            data-labeler-class="{{ $cls['id'] }}"
                            class="flex items-center gap-2 rounded-lg border border-zinc-200 bg-white px-2.5 py-2 text-left text-xs font-medium text-zinc-800 transition hover:bg-zinc-50"
                        >
                            <span class="size-2.5 shrink-0 rounded-full {{ $cls['dot'] }}" aria-hidden="true"></span>
                            <span class="truncate">{{ $cls['label'] }}</span>
                        </button>
                    @endforeach
                </div>
                <p class="mt-1.5 text-[11px] text-zinc-500">Selecting a class updates the selected box and sets the class for your next box.</p>
            </div>

            <div class="border-t border-zinc-100 pt-3">
                <div class="flex items-center justify-between gap-2">
                    <h3 class="text-xs font-semibold tracking-wide text-zinc-700 uppercase">Boxes on this photo</h3>
                    <span id="labelerBoxCount" class="text-xs font-semibold tabular-nums text-zinc-500">0</span>
                </div>
                <div id="labelerBoxList" class="mt-2 flex max-h-44 flex-col gap-1.5 overflow-y-auto">
                    <p class="text-xs text-zinc-400">No boxes yet — drag on the image to draw one.</p>
                </div>
            </div>

            <div class="border-t border-zinc-100 pt-3">
                <button type="button" id="labelerDeletePhotoButton" class="button w-full border-red-200 bg-red-50 text-xs text-red-800 hover:bg-red-100">
                    <span>Delete Bad Photo</span>
                </button>
                <dl class="mt-3 grid grid-cols-2 gap-x-3 gap-y-1 text-[11px] text-zinc-500">
                    <div><dt class="inline font-semibold text-zinc-700">Drag empty:</dt> <dd class="inline">Draw box</dd></div>
                    <div><dt class="inline font-semibold text-zinc-700">Drag handles:</dt> <dd class="inline">Resize box</dd></div>
                    <div><dt class="inline font-semibold text-zinc-700">Drag inside:</dt> <dd class="inline">Move box</dd></div>
                    <div><dt class="inline font-semibold text-zinc-700">A:</dt> <dd class="inline">Suggest box</dd></div>
                    <div><dt class="inline font-semibold text-zinc-700">Del / Backspace:</dt> <dd class="inline">Remove box</dd></div>
                    <div><dt class="inline font-semibold text-zinc-700">Enter / Space:</dt> <dd class="inline">Save &amp; next</dd></div>
                </dl>
            </div>
        </aside>
    </div>
</section>
