<section aria-labelledby="arm-calibration-heading" class="{{ in_array($activePage, ['commands', 'advanced'], true) ? 'workspace-panel' : 'mt-6 border-t border-zinc-200 pt-5' }} xl:col-span-2">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200/80 pb-4">
        <div>
            <h3 id="arm-calibration-heading" class="text-lg font-bold tracking-tight text-zinc-950">6-DOF Arm Settings &amp; Divided Basket Calibration (192.168.4.1)</h3>
            <p class="mt-1 text-sm leading-6 text-zinc-700">Single divided rear basket: <strong class="font-semibold text-zinc-950">Left = Plastic Waste</strong>, <strong class="font-semibold text-zinc-950">Right = General Waste</strong>. Move sliders to calibrate Front Floor, Shovel Scoop, and both drop compartments permanently in ESP32 flash.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2.5">
            <label for="armServoSpeedSelect" class="text-sm font-semibold text-zinc-800">Servo Speed:</label>
            <select id="armServoSpeedSelect" class="form-input min-h-10 w-auto py-1.5 text-sm font-medium text-zinc-900">
                <option value="45">Ultra Gentle (45 ms/deg &mdash; No Sway)</option>
                <option value="30" selected>Slow &amp; Smooth (30 ms/deg &mdash; Default)</option>
                <option value="20">Medium (20 ms/deg)</option>
                <option value="12">Fast (12 ms/deg)</option>
            </select>
            <span id="armCalibrationStatus" class="rounded-full bg-zinc-100 px-3 py-1 text-sm font-semibold text-zinc-800 ring-1 ring-inset ring-zinc-200">Ready</span>
            <button type="button" id="syncArmConfigBtn" class="button button-secondary min-h-10 px-4 text-sm font-semibold text-zinc-900">Sync from Robot</button>
        </div>
    </div>

    @php
        $armChannels = [
            ['ch' => 0, 'name' => 'Ch 0: Base Rotation', 'default' => 110, 'hint' => '0° Right (General Bin) <-> 180° Left (Plastic Bin)'],
            ['ch' => 1, 'name' => 'Ch 1: Shoulder', 'default' => 90, 'hint' => '0° Rear <-> 90° Up <-> 180° Front'],
            ['ch' => 2, 'name' => 'Ch 2: Elbow', 'default' => 90, 'hint' => '50° Rear <-> 90° Up <-> 125° Front'],
            ['ch' => 3, 'name' => 'Ch 3: Wrist Pitch', 'default' => 90, 'hint' => '60° Rear <-> 90° Level <-> 115° Down'],
            ['ch' => 4, 'name' => 'Ch 4: Wrist Roll', 'default' => 90, 'hint' => '0° <-> 180° Twist'],
            ['ch' => 5, 'name' => 'Ch 5: Gripper', 'default' => 40, 'hint' => '40° Open <-> 180° Full Close'],
        ];
    @endphp

    <div class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($armChannels as $servo)
            <div class="rounded-xl border border-zinc-200/90 bg-zinc-50/70 p-4" data-servo-card="{{ $servo['ch'] }}">
                <div class="flex items-center justify-between gap-2">
                    <label for="armServoRange{{ $servo['ch'] }}" class="text-sm font-bold text-zinc-950">{{ $servo['name'] }}</label>
                    <output id="armServoValue{{ $servo['ch'] }}" class="rounded-lg bg-white px-2.5 py-1 text-sm font-bold tabular-nums text-emerald-800 ring-1 ring-zinc-200">{{ $servo['default'] }}&deg;</output>
                </div>
                <p class="mt-1 text-xs font-medium leading-5 text-zinc-600">{{ $servo['hint'] }}</p>
                <div class="mt-3 flex items-center gap-1.5">
                    <button type="button" data-servo-step="-5" data-servo-ch="{{ $servo['ch'] }}" class="button button-secondary min-h-9 px-2.5 text-xs font-bold text-zinc-900">-5</button>
                    <button type="button" data-servo-step="-1" data-servo-ch="{{ $servo['ch'] }}" class="button button-secondary min-h-9 px-2.5 text-xs font-semibold text-zinc-900">-1</button>
                    <input type="range" id="armServoRange{{ $servo['ch'] }}" data-servo-range="{{ $servo['ch'] }}" min="0" max="180" value="{{ $servo['default'] }}" step="1" class="min-h-9 w-full accent-emerald-700">
                    <button type="button" data-servo-step="1" data-servo-ch="{{ $servo['ch'] }}" class="button button-secondary min-h-9 px-2.5 text-xs font-semibold text-zinc-900">+1</button>
                    <button type="button" data-servo-step="5" data-servo-ch="{{ $servo['ch'] }}" class="button button-secondary min-h-9 px-2.5 text-xs font-bold text-zinc-900">+5</button>
                </div>
            </div>
        @endforeach
    </div>

    <div class="mt-4 grid gap-4 rounded-xl border border-zinc-200/90 bg-zinc-50/60 p-4 sm:grid-cols-2">
        <div>
            <div class="flex items-center justify-between gap-2">
                <label for="armAimSpanRange" class="text-sm font-bold text-zinc-950">Dynamic Left/Right Aim Span (Ch 0)</label>
                <output id="armAimSpanValue" for="armAimSpanRange" class="rounded-lg bg-white px-2.5 py-1 text-sm font-bold tabular-nums text-emerald-800 ring-1 ring-zinc-200">&plusmn;35&deg;</output>
            </div>
            <p class="mt-1 text-xs font-medium leading-5 text-zinc-600">How far Base swings proportionally from center when trash is detected left or right.</p>
            <input type="range" id="armAimSpanRange" min="10" max="60" value="35" step="1" class="mt-2 min-h-9 w-full accent-emerald-700">
        </div>
        <div>
            <div class="flex items-center justify-between gap-2">
                <label for="armFlatRollRange" class="text-sm font-bold text-zinc-950">Wide / Flat Trash Wrist Roll Right (Ch 4)</label>
                <output id="armFlatRollValue" for="armFlatRollRange" class="rounded-lg bg-white px-2.5 py-1 text-sm font-bold tabular-nums text-emerald-800 ring-1 ring-zinc-200">180&deg;</output>
            </div>
            <p class="mt-1 text-xs font-medium leading-5 text-zinc-600">Right-side only twist (90&deg;&ndash;180&deg;) used automatically when trash is genuinely wide or lying flat.</p>
            <input type="range" id="armFlatRollRange" min="90" max="180" value="180" step="5" class="mt-2 min-h-9 w-full accent-emerald-700">
        </div>
    </div>

    <div class="mt-5 grid gap-4 border-t border-zinc-200/80 pt-5 lg:grid-cols-2">
        <div class="rounded-xl border border-zinc-200/90 bg-zinc-50/65 p-4">
            <p class="text-sm font-bold text-zinc-950">Test / Preview Saved Poses (Moves Arm)</p>
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" data-arm-preview="home" class="button button-secondary min-h-10 px-3.5 text-sm font-semibold text-zinc-900">Go Home Upright</button>
                <button type="button" data-arm-preview="front" class="button button-secondary min-h-10 px-3.5 text-sm font-semibold text-zinc-900">Test Front Floor</button>
                <button type="button" data-arm-preview="shovel" class="button button-secondary min-h-10 px-3.5 text-sm font-semibold text-zinc-900">Test Shovel Scoop</button>
                <button type="button" data-arm-preview="plastic" class="button button-secondary min-h-10 px-3.5 text-sm font-semibold text-zinc-900">Test Plastic Drop (Left)</button>
                <button type="button" data-arm-preview="general" class="button button-secondary min-h-10 px-3.5 text-sm font-semibold text-zinc-900">Test General Drop (Right)</button>
                <button type="button" data-arm-preview="open" class="button button-secondary min-h-10 px-3.5 text-sm font-semibold text-zinc-900">Test Open</button>
                <button type="button" data-arm-preview="closed" class="button button-secondary min-h-10 px-3.5 text-sm font-semibold text-zinc-900">Test Close</button>
            </div>
        </div>
        <div class="rounded-xl border border-emerald-200/90 bg-emerald-50/50 p-4">
            <p class="text-sm font-bold text-zinc-950">Save Current Slider Position As (Permanent in Flash)</p>
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" data-arm-save="home" class="button button-primary min-h-10 px-3.5 text-sm font-semibold">Save Home (All 6 Ch)</button>
                <button type="button" data-arm-save="front" class="button button-primary min-h-10 px-3.5 text-sm font-semibold">Save Front Floor (All 6 Ch)</button>
                <button type="button" data-arm-save="shovel" class="button button-primary min-h-10 px-3.5 text-sm font-semibold">Save Shovel Scoop (All 6 Ch)</button>
                <button type="button" data-arm-save="plastic" class="button button-primary min-h-10 px-3.5 text-sm font-semibold">Save Plastic Drop Left (All 6 Ch)</button>
                <button type="button" data-arm-save="general" class="button button-primary min-h-10 px-3.5 text-sm font-semibold">Save General Drop Right (All 6 Ch)</button>
                <button type="button" data-arm-save="open" class="button button-secondary min-h-10 px-3.5 text-sm font-semibold text-zinc-900">Save Grip Open (Ch 5)</button>
                <button type="button" data-arm-save="closed" class="button button-secondary min-h-10 px-3.5 text-sm font-semibold text-zinc-900">Save Grip Closed (Ch 5)</button>
                <button type="button" id="resetArmCalibrationBtn" class="button button-danger min-h-10 px-3.5 text-sm font-semibold">Reset Defaults</button>
            </div>
        </div>
    </div>
    <p id="armSavedPosesSummary" class="mt-3 text-sm font-medium text-zinc-700">Saved poses: sync with Main ESP32 (192.168.4.1) to view stored angles.</p>
</section>
