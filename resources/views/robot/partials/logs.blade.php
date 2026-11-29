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
                <h2 class="text-base font-semibold">Waste Sorting</h2>
                <p class="mt-0.5 text-xs text-zinc-500">Live plastic and general waste totals, bin levels, and reference load.</p>
            </div>
            <a href="{{ route('robot.dashboard.logs.export', $filters) }}" class="button button-secondary">
                <img src="{{ asset('icons/arrow-down-to-line.svg') }}" class="size-4" alt="" aria-hidden="true">
                Export CSV
            </a>
        </div>
        <div class="grid gap-4 md:grid-cols-2">
            <article class="metric-card">
                <div class="metric-heading"><h3>Plastic waste</h3><img src="{{ asset('icons/trash-2.svg') }}" class="size-4" alt="" aria-hidden="true"></div>
                <p class="metric-value"><span id="plastic_waste_count">{{ $plasticWasteCount }}</span><span class="metric-unit">items</span></p>
                <div class="mt-5 flex items-center justify-between gap-3 border-t border-zinc-100 pt-4">
                    <span class="text-xs text-zinc-500">Reported bin level</span>
                    <span id="plastic_bin_level" class="status-badge bg-zinc-100 text-zinc-700 ring-zinc-200">{{ $latestLog?->plastic_bin_level ?? 'Not reported' }}</span>
                </div>
                <a href="{{ route('robot.dashboard.logs', array_merge(collect($filters)->except(['page', 'robot_id'])->all(), ['trash_type' => 'Plastic Waste'])) }}" class="text-link mt-3 text-xs">Filter plastic logs<img src="{{ asset('icons/arrow-right.svg') }}" class="size-3.5" alt="" aria-hidden="true"></a>
            </article>
            <article class="metric-card">
                <div class="metric-heading"><h3>General waste</h3><img src="{{ asset('icons/package.svg') }}" class="size-4" alt="" aria-hidden="true"></div>
                <p class="metric-value"><span id="general_waste_count">{{ $generalWasteCount }}</span><span class="metric-unit">items</span></p>
                <div class="mt-5 flex items-center justify-between gap-3 border-t border-zinc-100 pt-4">
                    <span class="text-xs text-zinc-500">Reported bin level</span>
                    <span id="general_bin_level" class="status-badge bg-zinc-100 text-zinc-700 ring-zinc-200">{{ $latestLog?->general_bin_level ?? 'Not reported' }}</span>
                </div>
                <a href="{{ route('robot.dashboard.logs', array_merge(collect($filters)->except(['page', 'robot_id'])->all(), ['trash_type' => 'General Waste'])) }}" class="text-link mt-3 text-xs">Filter general logs<img src="{{ asset('icons/arrow-right.svg') }}" class="size-3.5" alt="" aria-hidden="true"></a>
            </article>
        </div>
        <section aria-labelledby="load-heading" class="workspace-panel">
            <div class="section-heading">
                <h3 id="load-heading">Collection load</h3>
                <button id="resetBinsButton" type="button" class="button button-secondary text-xs">
                    <img src="{{ asset('icons/refresh-cw.svg') }}" class="size-3.5" alt="" aria-hidden="true">
                    <span>Empty / Reset Bins</span>
                </button>
            </div>
            <div class="flex flex-wrap items-end justify-between gap-4 py-5">
                <div>
                    <p class="text-sm text-zinc-500">Total collected</p>
                    <p class="mt-2 text-2xl font-semibold tabular-nums"><span id="total_waste_count">{{ $totalWasteCount }}</span><span class="ml-2 text-sm font-normal text-zinc-500">items</span></p>
                </div>
                <div class="text-right">
                    <p class="text-xs text-zinc-500">{{ $loadCapacityLimit }}-item reference capacity</p>
                    <p id="load_capacity_label" class="mt-2 text-xl font-semibold tabular-nums">{{ $latestLog ? $loadCapacityUsage.'%' : '--' }}</p>
                </div>
            </div>
            <div class="progress-track"><span id="load_capacity_bar" class="progress-fill bg-emerald-600" style="width: {{ $loadCapacityUsage }}%"></span></div>
            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-zinc-100 pt-4 text-xs text-zinc-500">
                <span id="resetBinsStatus" role="status" aria-live="polite">Count-based estimate from verified pickups and robot telemetry.</span>
                <a href="{{ route('robot.dashboard.camera', ['robot_id' => $robotId]) }}" class="text-link">Review camera detections<img src="{{ asset('icons/arrow-right.svg') }}" class="size-4" alt="" aria-hidden="true"></a>
            </div>
        </section>
    </section>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-base font-semibold">Recent Activity Logs</h2>
            <p class="mt-0.5 text-xs text-zinc-500">Backlog of verified pickups, waste counts, detected categories, and confidence records.</p>
        </div>
    </div>

    <div class="workspace-panel flex flex-col gap-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <nav class="flex flex-wrap items-center gap-2" aria-label="Waste sorting filters">
                <span class="mr-1 text-xs font-medium text-zinc-500">Waste bin</span>
                <a href="{{ route('robot.dashboard.logs', collect($filters)->except(['page', 'trash_type'])->all()) }}" class="filter-shortcut">All waste</a>
                <a href="{{ route('robot.dashboard.logs', array_merge(collect($filters)->except('page')->all(), ['trash_type' => 'Plastic Waste'])) }}" class="filter-shortcut">Plastic Waste</a>
                <a href="{{ route('robot.dashboard.logs', array_merge(collect($filters)->except('page')->all(), ['trash_type' => 'General Waste'])) }}" class="filter-shortcut">General Waste</a>
            </nav>
            <nav class="flex flex-wrap items-center gap-2" aria-label="Quick activity filters">
                <span class="mr-1 text-xs font-medium text-zinc-500">Quick range</span>
                @foreach (['Today' => 0, 'Last 7 days' => 6, 'Last 30 days' => 29] as $label => $days)
                    <a href="{{ route('robot.dashboard.logs', array_merge(collect($filters)->except('page')->all(), ['from' => now()->subDays($days)->toDateString(), 'to' => now()->toDateString()])) }}" class="filter-shortcut">{{ $label }}</a>
                @endforeach
                <a href="{{ route('robot.dashboard.logs', collect($filters)->except(['page', 'from', 'to'])->all()) }}" class="filter-shortcut">All time</a>
            </nav>
        </div>
        @if ($hasFilters)
            <div class="flex flex-wrap gap-2" aria-label="Active activity filters">
                @foreach ($visibleFilters as $key => $value)
                    <a href="{{ route('robot.dashboard.logs', collect($filters)->except([$key, 'page'])->all()) }}" class="filter-chip" aria-label="Remove {{ str_replace('_', ' ', $key) }} filter"><span>{{ str_replace('_', ' ', ucfirst($key)) }}: {{ $value }}</span><span aria-hidden="true">×</span></a>
                @endforeach
            </div>
        @endif
        @if ($errors->any())
            <div class="message bg-red-50 text-red-800" role="alert">
                <p class="font-medium">Check the activity filters.</p>
                <ul class="mt-1 list-inside list-disc">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        <form method="GET" action="{{ route('robot.dashboard.logs') }}" class="grid items-end gap-4 border-t border-zinc-100 pt-4 sm:grid-cols-2 xl:grid-cols-4">
            <div class="field-group">
                <label for="logTrashType" class="field-label">Waste sorting category</label>
                <select id="logTrashType" name="trash_type" class="form-input" aria-invalid="{{ $errors->has('trash_type') ? 'true' : 'false' }}">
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
                <label for="logFrom" class="field-label">From date</label>
                <input id="logFrom" type="date" name="from" value="{{ $filterValue('from') }}" class="form-input" aria-invalid="{{ $errors->has('from') ? 'true' : 'false' }}">
            </div>
            <div class="field-group">
                <label for="logTo" class="field-label">To date</label>
                <input id="logTo" type="date" name="to" value="{{ $filterValue('to') }}" class="form-input" aria-invalid="{{ $errors->has('to') ? 'true' : 'false' }}">
            </div>
            <div class="field-group">
                <label for="logPerPage" class="field-label">Records per page</label>
                <select id="logPerPage" name="per_page" class="form-input">
                    @foreach ([15, 25, 50] as $size)
                        <option value="{{ $size }}" @selected(($filterValue('per_page') ?: '15') === (string) $size)>{{ $size }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-3 sm:col-span-2 xl:col-span-4">
                <span class="text-xs text-zinc-500">Time zone: {{ config('app.timezone') }}</span>
                <div class="flex items-center gap-2">
                    <button type="submit" class="button button-primary">
                        <img src="{{ asset('icons/search.svg') }}" class="size-4 invert" alt="" aria-hidden="true">
                        Apply filters
                    </button>
                    <a href="{{ route('robot.dashboard.logs') }}" class="button button-secondary">Clear</a>
                </div>
            </div>
        </form>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-2 text-sm text-zinc-500">
        <p><strong class="font-semibold text-zinc-800">{{ number_format($logs->total()) }}</strong> {{ $logs->total() === 1 ? 'record' : 'records' }}{{ $hasFilters ? ' matching filters' : '' }}</p>
        @if ($logs->isNotEmpty())
            <span>{{ number_format($logs->firstItem()) }}&ndash;{{ number_format($logs->lastItem()) }} of {{ number_format($logs->total()) }}</span>
        @endif
    </div>

    @if ($logs->isEmpty())
        <div class="workspace-panel flex flex-col items-center gap-3 py-14 text-center">
            <img src="{{ asset('icons/clipboard-list.svg') }}" class="size-8 opacity-50" alt="" aria-hidden="true">
            @if ($logs->total() > 0)
                <p class="font-medium">No records on this page.</p>
                <a href="{{ $logs->url(1) }}" class="text-link">Return to first page<img src="{{ asset('icons/arrow-right.svg') }}" class="size-4" alt="" aria-hidden="true"></a>
            @else
                <p class="font-medium">{{ $hasFilters ? 'No activity matches these filters.' : 'No activity recorded yet.' }}</p>
            @endif
            @if ($hasFilters && $logs->total() === 0)
                <a href="{{ route('robot.dashboard.logs') }}" class="text-link">Clear filters<img src="{{ asset('icons/arrow-right.svg') }}" class="size-4" alt="" aria-hidden="true"></a>
            @endif
        </div>
    @else
        <div class="table-scroll overflow-hidden rounded-2xl border border-zinc-200/80 bg-white shadow-xs" role="region" aria-label="Activity logs" tabindex="0">
            <table class="operations-table min-w-[640px]">
                <caption class="sr-only">Successful pickups, waste counts, detected categories, and confidence records</caption>
                <thead>
                    <tr>
                        <th scope="col">Time</th>
                        <th scope="col">Successful pickups</th>
                        <th scope="col">Waste counts</th>
                        <th scope="col">Category / object</th>
                        <th scope="col" class="text-right">Confidence</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($logs as $log)
                        <tr>
                            <td class="whitespace-nowrap"><time datetime="{{ $log->created_at?->toIso8601String() }}" class="text-xs">{{ $log->created_at?->format('M d, Y') }}<span class="mt-1 block text-zinc-500">{{ $log->created_at?->format('h:i:s A') }}</span></time></td>
                            <td class="whitespace-nowrap text-xs">
                                @if ($log->detection_source === 'laptop_camera')
                                    <span class="text-zinc-400">--</span>
                                @else
                                    <span class="font-medium text-emerald-800">{{ $log->successful_pickup_count }} successful</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap text-xs">
                                @if ($log->detection_source === 'laptop_camera')
                                    <span class="text-zinc-400">--</span>
                                @else
                                    <span>{{ $log->plastic_waste_count }} plastic</span><span class="mt-1 block text-zinc-500">{{ $log->general_waste_count }} general</span>
                                @endif
                            </td>
                            <td class="max-w-56"><span class="break-words text-xs font-medium">{{ $log->last_detected_trash_type ?? '--' }}</span><span class="mt-1 block break-words text-xs text-zinc-500">{{ $log->detected_object_label ?? '--' }}</span></td>
                            <td class="text-right tabular-nums">{{ $log->detection_confidence !== null ? number_format((float) $log->detection_confidence, 0).'%' : '--' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if ($logs->total() > 0)
        <div class="pt-1">{{ $logs->links() }}</div>
    @endif

    <dialog id="evidenceDialog" class="evidence-dialog" aria-labelledby="evidenceTitle">
        <header class="flex items-center justify-between gap-3 border-b border-zinc-200 px-5 py-3">
            <div class="min-w-0">
                <h2 id="evidenceTitle" class="text-base font-semibold">Detection evidence</h2>
                <p data-evidence-field="time" class="mt-1 text-xs text-zinc-500"></p>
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
                    <p id="evidenceImageStatus" class="absolute inset-0 flex items-center justify-center bg-zinc-100 p-4 text-center text-sm text-zinc-500" role="status">Loading image...</p>
                </div>
                <a id="evidenceOriginal" class="text-link mt-2" target="_blank" rel="noopener noreferrer">
                    Open original
                    <img src="{{ asset('icons/arrow-right.svg') }}" class="size-4" alt="" aria-hidden="true">
                </a>
            </div>
            <div class="min-w-0">
                <dl class="divide-y divide-zinc-200">
                    @foreach (['robot' => 'Robot', 'object' => 'Detected object', 'category' => 'Waste category', 'confidence' => 'Model confidence', 'model' => 'Model'] as $field => $label)
                        <div class="flex flex-wrap justify-between gap-x-4 gap-y-1 py-3 first:pt-0">
                            <dt class="text-sm text-zinc-500">{{ $label }}</dt>
                            <dd data-evidence-field="{{ $field }}" class="min-w-0 text-sm font-medium [overflow-wrap:anywhere]"></dd>
                        </div>
                    @endforeach
                </dl>
                <h3 class="mt-4 text-sm font-medium">Remarks</h3>
                <p data-evidence-field="remarks" class="mt-2 whitespace-pre-wrap text-sm leading-6 text-zinc-600 [overflow-wrap:anywhere]"></p>
            </div>
        </div>
    </dialog>
</section>
