@php
    $filterValue = static function (string $key) use ($filters): string {
        $value = old($key, $filters[$key] ?? '');
        return is_scalar($value) ? (string) $value : '';
    };
    $activeTrashType = $filterValue('trash_type');
    $wasteCategoryOptions = ['Plastic Waste', 'General Waste'];
    $visibleFilters = collect($filters)->except(['per_page', 'robot_id'])->filter(fn ($value) => filled($value));
    $hasFilters = $visibleFilters->isNotEmpty();
@endphp
<section id="logs" class="flex min-w-0 flex-col gap-6">
    <section id="waste" class="flex flex-col gap-5" aria-label="Waste sorting summary">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-xl font-bold tracking-tight text-zinc-950">Waste Sorting</h2>
                <p class="mt-1 text-sm text-zinc-600">Live plastic and general waste totals, bin levels, and reference load.</p>
            </div>
            <a href="{{ route('robot.dashboard.logs.export', $filters) }}" class="button button-secondary min-h-11 px-4 text-sm font-semibold text-zinc-900">
                <img src="{{ asset('icons/arrow-down-to-line.svg') }}" class="size-4" alt="" aria-hidden="true">
                Export CSV
            </a>
        </div>
        <div class="grid gap-4 md:grid-cols-2">
            <article class="metric-card">
                <div class="flex items-center justify-between gap-3 text-base font-bold text-zinc-900">
                    <h3>Plastic waste</h3>
                    <img src="{{ asset('icons/trash-2.svg') }}" class="size-5 shrink-0 opacity-75" alt="" aria-hidden="true">
                </div>
                <p class="mt-4 flex flex-wrap items-baseline gap-2 text-4xl font-bold leading-tight tabular-nums text-zinc-950">
                    <span id="plastic_waste_count">{{ $plasticWasteCount }}</span>
                    <span class="text-base font-medium text-zinc-600">items</span>
                </p>
                <div class="mt-5 flex items-center justify-between gap-3 border-t border-zinc-200/80 pt-4">
                    <span class="text-sm font-medium text-zinc-600">Reported bin level</span>
                    <span id="plastic_bin_level" class="status-badge bg-blue-50 px-3 py-1 text-sm font-semibold text-blue-900 ring-blue-200">{{ $latestLog?->plastic_bin_level ?? 'Not reported' }}</span>
                </div>
                <a href="{{ route('robot.dashboard.logs', array_merge(collect($filters)->except(['page', 'robot_id'])->all(), ['trash_type' => 'Plastic Waste'])) }}" class="text-link mt-3 text-sm font-semibold">Filter plastic logs<img src="{{ asset('icons/arrow-right.svg') }}" class="size-4" alt="" aria-hidden="true"></a>
            </article>
            <article class="metric-card">
                <div class="flex items-center justify-between gap-3 text-base font-bold text-zinc-900">
                    <h3>General waste</h3>
                    <img src="{{ asset('icons/package.svg') }}" class="size-5 shrink-0 opacity-75" alt="" aria-hidden="true">
                </div>
                <p class="mt-4 flex flex-wrap items-baseline gap-2 text-4xl font-bold leading-tight tabular-nums text-zinc-950">
                    <span id="general_waste_count">{{ $generalWasteCount }}</span>
                    <span class="text-base font-medium text-zinc-600">items</span>
                </p>
                <div class="mt-5 flex items-center justify-between gap-3 border-t border-zinc-200/80 pt-4">
                    <span class="text-sm font-medium text-zinc-600">Reported bin level</span>
                    <span id="general_bin_level" class="status-badge bg-amber-50 px-3 py-1 text-sm font-semibold text-amber-950 ring-amber-200">{{ $latestLog?->general_bin_level ?? 'Not reported' }}</span>
                </div>
                <a href="{{ route('robot.dashboard.logs', array_merge(collect($filters)->except(['page', 'robot_id'])->all(), ['trash_type' => 'General Waste'])) }}" class="text-link mt-3 text-sm font-semibold">Filter general logs<img src="{{ asset('icons/arrow-right.svg') }}" class="size-4" alt="" aria-hidden="true"></a>
            </article>
        </div>
        <section aria-labelledby="load-heading" class="workspace-panel">
            <div class="section-heading">
                <h3 id="load-heading" class="text-lg font-bold tracking-tight text-zinc-950">Collection load</h3>
                <button id="resetBinsButton" type="button" class="button button-danger min-h-11 px-4 text-sm font-semibold">
                    <img src="{{ asset('icons/trash-2.svg') }}" class="size-4 invert" alt="" aria-hidden="true">
                    <span>Empty / Reset Bins</span>
                </button>
            </div>
            <div class="flex flex-wrap items-end justify-between gap-4 py-5">
                <div>
                    <p class="text-sm font-semibold text-zinc-600">Total collected</p>
                    <p class="mt-1.5 text-3xl font-bold tabular-nums text-zinc-950"><span id="total_waste_count">{{ $totalWasteCount }}</span><span class="ml-2 text-base font-medium text-zinc-600">items</span></p>
                </div>
                <div class="text-right">
                    <p class="text-sm font-medium text-zinc-600">{{ $loadCapacityLimit }}-item reference capacity</p>
                    <p id="load_capacity_label" class="mt-1.5 text-2xl font-bold tabular-nums text-zinc-950">{{ $latestLog ? $loadCapacityUsage.'%' : '--' }}</p>
                </div>
            </div>
            <div class="progress-track h-2.5 bg-zinc-200/80"><span id="load_capacity_bar" class="progress-fill bg-emerald-600" style="width: {{ $loadCapacityUsage }}%"></span></div>
            <p id="resetBinsStatus" class="mt-3 text-sm font-medium text-emerald-800 empty:hidden" role="status" aria-live="polite"></p>
        </section>
    </section>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold tracking-tight text-zinc-950">Recent Activity Logs</h2>
            <p class="mt-1 text-sm text-zinc-600">History of verified pickups, waste counts, detected categories, and confidence scores.</p>
        </div>
    </div>

    <div class="workspace-panel flex flex-col gap-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <nav class="flex flex-wrap items-center gap-2" aria-label="Waste sorting filters">
                <span class="mr-1 text-sm font-semibold text-zinc-700">Waste bin</span>
                <a href="{{ route('robot.dashboard.logs', collect($filters)->except(['page', 'trash_type'])->all()) }}" class="filter-shortcut min-h-10 px-3.5 text-sm font-semibold text-zinc-700">All waste</a>
                <a href="{{ route('robot.dashboard.logs', array_merge(collect($filters)->except('page')->all(), ['trash_type' => 'Plastic Waste'])) }}" class="filter-shortcut min-h-10 px-3.5 text-sm font-semibold text-zinc-700">Plastic Waste</a>
                <a href="{{ route('robot.dashboard.logs', array_merge(collect($filters)->except('page')->all(), ['trash_type' => 'General Waste'])) }}" class="filter-shortcut min-h-10 px-3.5 text-sm font-semibold text-zinc-700">General Waste</a>
            </nav>
            <nav class="flex flex-wrap items-center gap-2" aria-label="Quick activity filters">
                <span class="mr-1 text-sm font-semibold text-zinc-700">Quick range</span>
                @foreach (['Today' => 0, 'Last 7 days' => 6, 'Last 30 days' => 29] as $label => $days)
                    <a href="{{ route('robot.dashboard.logs', array_merge(collect($filters)->except('page')->all(), ['from' => now()->subDays($days)->toDateString(), 'to' => now()->toDateString()])) }}" class="filter-shortcut min-h-10 px-3.5 text-sm font-semibold text-zinc-700">{{ $label }}</a>
                @endforeach
                <a href="{{ route('robot.dashboard.logs', collect($filters)->except(['page', 'from', 'to'])->all()) }}" class="filter-shortcut min-h-10 px-3.5 text-sm font-semibold text-zinc-700">All time</a>
            </nav>
        </div>
        @if ($hasFilters)
            <div class="flex flex-wrap gap-2" aria-label="Active activity filters">
                @foreach ($visibleFilters as $key => $value)
                    <a href="{{ route('robot.dashboard.logs', collect($filters)->except([$key, 'page'])->all()) }}" class="filter-chip min-h-9 px-3.5 text-sm font-medium" aria-label="Remove {{ str_replace('_', ' ', $key) }} filter"><span>{{ str_replace('_', ' ', ucfirst($key)) }}: {{ $value }}</span><span aria-hidden="true">×</span></a>
                @endforeach
            </div>
        @endif
        @if ($errors->any())
            <div class="message bg-red-50 text-sm text-red-800" role="alert">
                <p class="font-semibold">Check the activity filters.</p>
                <ul class="mt-1 list-inside list-disc">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        <form method="GET" action="{{ route('robot.dashboard.logs') }}" class="grid items-end gap-4 border-t border-zinc-200/80 pt-4 sm:grid-cols-2 xl:grid-cols-4">
            <div class="field-group">
                <label for="logTrashType" class="field-label text-sm font-semibold text-zinc-800">Waste sorting category</label>
                <select id="logTrashType" name="trash_type" class="form-input min-h-11 text-sm font-medium text-zinc-900" aria-invalid="{{ $errors->has('trash_type') ? 'true' : 'false' }}">
                    <option value="">All waste categories</option>
                    @foreach ($wasteCategoryOptions as $option)
                        <option value="{{ $option }}" @selected($activeTrashType === $option)>{{ $option }}</option>
                    @endforeach
                    @if ($activeTrashType !== '' && ! in_array($activeTrashType, $wasteCategoryOptions, true))
                        <option value="{{ $activeTrashType }}" selected>{{ $activeTrashType }}</option>
                    @endif
                </select>
            </div>
            <div class="field-group">
                <label for="logFrom" class="field-label text-sm font-semibold text-zinc-800">From date</label>
                <input id="logFrom" type="date" name="from" value="{{ $filterValue('from') }}" class="form-input min-h-11 text-sm font-medium text-zinc-900" aria-invalid="{{ $errors->has('from') ? 'true' : 'false' }}">
            </div>
            <div class="field-group">
                <label for="logTo" class="field-label text-sm font-semibold text-zinc-800">To date</label>
                <input id="logTo" type="date" name="to" value="{{ $filterValue('to') }}" class="form-input min-h-11 text-sm font-medium text-zinc-900" aria-invalid="{{ $errors->has('to') ? 'true' : 'false' }}">
            </div>
            <div class="field-group">
                <label for="logPerPage" class="field-label text-sm font-semibold text-zinc-800">Records per page</label>
                <select id="logPerPage" name="per_page" class="form-input min-h-11 text-sm font-medium text-zinc-900">
                    @foreach ([15, 25, 50] as $size)
                        <option value="{{ $size }}" @selected(($filterValue('per_page') ?: '15') === (string) $size)>{{ $size }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-3 sm:col-span-2 xl:col-span-4">
                <span class="text-sm font-medium text-zinc-600">Time zone: {{ config('app.timezone') }}</span>
                <div class="flex items-center gap-2.5">
                    <button type="submit" class="button button-primary min-h-11 px-4 text-sm font-semibold">
                        <img src="{{ asset('icons/search.svg') }}" class="size-4 invert" alt="" aria-hidden="true">
                        Apply filters
                    </button>
                    <a href="{{ route('robot.dashboard.logs') }}" class="button button-secondary min-h-11 px-4 text-sm font-semibold text-zinc-900">Clear</a>
                </div>
            </div>
        </form>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-2 text-base text-zinc-600">
        <p><strong class="font-bold text-zinc-950">{{ number_format($logs->total()) }}</strong> {{ $logs->total() === 1 ? 'record' : 'records' }}{{ $hasFilters ? ' matching filters' : '' }}</p>
        @if ($logs->isNotEmpty())
            <span class="font-medium text-zinc-700">{{ number_format($logs->firstItem()) }}&ndash;{{ number_format($logs->lastItem()) }} of {{ number_format($logs->total()) }}</span>
        @endif
    </div>

    @if ($logs->isEmpty())
        <div class="workspace-panel flex flex-col items-center gap-3 py-14 text-center">
            <img src="{{ asset('icons/clipboard-list.svg') }}" class="size-9 opacity-55" alt="" aria-hidden="true">
            @if ($logs->total() > 0)
                <p class="text-base font-semibold text-zinc-900">No records on this page.</p>
                <a href="{{ $logs->url(1) }}" class="text-link text-sm font-semibold">Return to first page<img src="{{ asset('icons/arrow-right.svg') }}" class="size-4" alt="" aria-hidden="true"></a>
            @else
                <p class="text-base font-semibold text-zinc-900">{{ $hasFilters ? 'No activity matches these filters.' : 'No activity recorded yet.' }}</p>
            @endif
            @if ($hasFilters && $logs->total() === 0)
                <a href="{{ route('robot.dashboard.logs') }}" class="text-link text-sm font-semibold">Clear filters<img src="{{ asset('icons/arrow-right.svg') }}" class="size-4" alt="" aria-hidden="true"></a>
            @endif
        </div>
    @else
        <div class="table-scroll overflow-hidden rounded-2xl border border-zinc-200/80 bg-white shadow-xs" role="region" aria-label="Activity logs" tabindex="0">
            <table class="operations-table min-w-[680px]">
                <caption class="sr-only">Pickup results, waste counts, detected categories, and confidence records</caption>
                <thead>
                    <tr>
                        <th scope="col" class="py-3.5 text-sm font-bold text-zinc-800">Time</th>
                        <th scope="col" class="py-3.5 text-sm font-bold text-zinc-800">Pickup Results</th>
                        <th scope="col" class="py-3.5 text-sm font-bold text-zinc-800">Waste counts</th>
                        <th scope="col" class="py-3.5 text-sm font-bold text-zinc-800">Category / object</th>
                        <th scope="col" class="py-3.5 text-right text-sm font-bold text-zinc-800">Confidence</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($logs as $log)
                        <tr>
                            <td class="whitespace-nowrap py-4">
                                <time datetime="{{ $log->created_at?->toIso8601String() }}" class="text-sm font-semibold text-zinc-900">
                                    {{ $log->created_at?->format('M d, Y') }}
                                    <span class="mt-0.5 block text-sm font-normal text-zinc-600">{{ $log->created_at?->format('h:i:s A') }}</span>
                                </time>
                            </td>
                            <td class="whitespace-nowrap py-4 text-sm">
                                @if ($log->detection_source === 'laptop_camera')
                                    <span class="text-zinc-400">--</span>
                                @else
                                    <span class="font-semibold text-emerald-800">{{ $log->successful_pickup_count }} successful</span>
                                    <span class="mt-0.5 block font-semibold text-red-700">{{ $log->failed_pickup_count }} unsuccessful</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap py-4 text-sm">
                                @if ($log->detection_source === 'laptop_camera')
                                    <span class="text-zinc-400">--</span>
                                @else
                                    <span class="font-semibold text-zinc-900">{{ $log->plastic_waste_count }} plastic</span>
                                    <span class="mt-0.5 block font-medium text-zinc-600">{{ $log->general_waste_count }} general</span>
                                @endif
                            </td>
                            <td class="max-w-64 py-4">
                                <span class="break-words text-sm font-bold text-zinc-950">{{ $log->last_detected_trash_type ?? '--' }}</span>
                                <span class="mt-0.5 block break-words text-sm text-zinc-600">{{ $log->detected_object_label ?? '--' }}</span>
                            </td>
                            <td class="py-4 text-right text-base font-bold tabular-nums text-zinc-900">{{ $log->detection_confidence !== null ? number_format((float) $log->detection_confidence, 0).'%' : '--' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if ($logs->total() > 0)
        <div class="pt-1">{{ $logs->links() }}</div>
    @endif

    <dialog id="resetBinsWarningDialog" class="warning-dialog" aria-labelledby="resetBinsWarningTitle" aria-describedby="resetBinsWarningDesc">
        <div class="flex flex-col gap-5 p-6">
            <div class="flex items-start gap-4">
                <span class="flex size-12 shrink-0 animate-pulse items-center justify-center rounded-2xl bg-red-100 text-red-700 ring-4 ring-red-100/80" aria-hidden="true">
                    <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
                        <path d="M12 9v4" />
                        <path d="M12 17h.01" />
                    </svg>
                </span>
                <div class="min-w-0">
                    <p class="text-xs font-bold tracking-wider text-red-700 uppercase">Warning &middot; Bin Reset</p>
                    <h2 id="resetBinsWarningTitle" class="mt-0.5 text-lg font-bold tracking-tight text-zinc-950">Empty &amp; Reset Recycle Bins?</h2>
                    <p id="resetBinsWarningDesc" class="mt-2 text-sm leading-6 text-zinc-700">Make sure you have physically emptied the robot's rear bins first. This will reset <strong>Plastic Waste</strong>, <strong>General Waste</strong>, and <strong>Collection Load</strong> back to <strong>0%</strong>.</p>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-red-200 bg-red-50/75 px-4 py-3 text-sm font-semibold text-red-950">
                <span>Current bin counts to clear:</span>
                <span id="resetBinsWarningCounts" class="font-bold tabular-nums">Plastic {{ $plasticWasteCount }} &middot; General {{ $generalWasteCount }}</span>
            </div>

            <div class="flex flex-wrap items-center justify-end gap-2.5 border-t border-zinc-200 pt-4">
                <button type="button" id="cancelResetBinsButton" class="button button-secondary min-h-11 px-4 text-sm font-semibold text-zinc-900" autofocus>Cancel</button>
                <button type="button" id="confirmResetBinsButton" class="button button-danger min-h-11 px-4 text-sm font-semibold">
                    <img src="{{ asset('icons/trash-2.svg') }}" class="size-4 invert" alt="" aria-hidden="true">
                    <span>Yes, Empty &amp; Reset Bins</span>
                </button>
            </div>
        </div>
    </dialog>

    <dialog id="evidenceDialog" class="evidence-dialog" aria-labelledby="evidenceTitle">
        <header class="flex items-center justify-between gap-3 border-b border-zinc-200 px-5 py-4">
            <div class="min-w-0">
                <h2 id="evidenceTitle" class="text-lg font-bold text-zinc-950">Detection evidence</h2>
                <p data-evidence-field="time" class="mt-1 text-sm text-zinc-600"></p>
            </div>
            <form method="dialog">
                <button class="icon-button" aria-label="Close evidence" title="Close evidence" autofocus>
                    <img src="{{ asset('icons/x.svg') }}" class="size-5" alt="" aria-hidden="true">
                </button>
            </form>
        </header>
        <div class="grid min-w-0 gap-5 p-5 md:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]">
            <div class="min-w-0">
                <div class="relative flex aspect-[4/3] items-center justify-center overflow-hidden rounded-md bg-zinc-100">
                    <img id="evidenceImage" class="h-full w-full object-contain" alt="">
                    <p id="evidenceImageStatus" class="absolute inset-0 flex items-center justify-center bg-zinc-100 p-4 text-center text-sm font-medium text-zinc-600" role="status">Loading image...</p>
                </div>
                <a id="evidenceOriginal" class="text-link mt-2.5 text-sm font-semibold" target="_blank" rel="noopener noreferrer">
                    Open original
                    <img src="{{ asset('icons/arrow-right.svg') }}" class="size-4" alt="" aria-hidden="true">
                </a>
            </div>
            <div class="min-w-0">
                <dl class="divide-y divide-zinc-200">
                    @foreach (['robot' => 'Robot', 'object' => 'Detected object', 'category' => 'Waste category', 'confidence' => 'Model confidence', 'model' => 'Model'] as $field => $label)
                        <div class="flex flex-wrap justify-between gap-x-4 gap-y-1 py-3 first:pt-0">
                            <dt class="text-sm font-medium text-zinc-600">{{ $label }}</dt>
                            <dd data-evidence-field="{{ $field }}" class="min-w-0 text-sm font-semibold text-zinc-950 [overflow-wrap:anywhere]"></dd>
                        </div>
                    @endforeach
                </dl>
                <h3 class="mt-4 text-sm font-bold text-zinc-900">Remarks</h3>
                <p data-evidence-field="remarks" class="mt-2 whitespace-pre-wrap text-sm leading-6 text-zinc-700 [overflow-wrap:anywhere]"></p>
            </div>
        </div>
    </dialog>
</section>
