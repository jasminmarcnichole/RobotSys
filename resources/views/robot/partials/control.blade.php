<section class="control-workspace flex flex-col gap-6" aria-labelledby="control-heading" data-control-app>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <p class="portal-eyebrow">RobotSys on your device</p>
            <h2 id="control-heading" class="mt-2 text-2xl font-semibold tracking-tight">Control & machine vision</h2>
            <p class="mt-2 text-sm leading-6 text-zinc-500">Simple daily controls for starting autonomous trash collection, watching live camera detection, and steering the robot.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('robot.dashboard.advanced', ['robot_id' => $robotId]) }}" class="button button-secondary">
                <img src="{{ asset('icons/settings-2.svg') }}" class="size-4" alt="" aria-hidden="true">
                Advanced Settings
            </a>
            <a href="{{ asset('downloads/robotsys-controller.apk') }}" download="RobotSys-Controller.apk" class="button button-primary" data-apk-download>
                <img src="{{ asset('icons/arrow-down-to-line.svg') }}" class="size-4 invert" alt="" aria-hidden="true">
                Download Android APK
            </a>
        </div>
    </div>

    <nav aria-label="Robot app sections" class="control-navigation">
        <a href="#daily-operation" class="button button-primary"><img src="{{ asset('icons/play.svg') }}" class="size-4 invert" alt="" aria-hidden="true">Daily operation</a>
        <a href="#camera" class="button button-secondary"><img src="{{ asset('icons/scan-line.svg') }}" class="size-4" alt="" aria-hidden="true">Camera &amp; vision</a>
        <a href="#commands" class="button button-secondary"><img src="{{ asset('icons/command.svg') }}" class="size-4" alt="" aria-hidden="true">Controller</a>
        <a href="{{ route('manual') }}#install-app" class="text-link">Installation help</a>
    </nav>

    @include('robot.partials.daily-operation')

    <div class="grid min-w-0 items-start gap-6 xl:grid-cols-[minmax(0,1.55fr)_minmax(320px,0.95fr)]">
        <div class="control-panel min-w-0" data-control-camera>
            @include('robot.partials.camera')
        </div>

        <div class="control-panel min-w-0 xl:sticky xl:top-20">
            @include('robot.partials.commands', ['embedDailyOperation' => false])
            <p class="mt-5 border-t border-zinc-200 pt-4 text-sm leading-6 text-zinc-600">This version supports Auto-Cleaning and Stop. Directional steering requires compatible ESP32 motor-control firmware.</p>
        </div>
    </div>
</section>
