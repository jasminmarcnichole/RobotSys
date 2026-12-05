<?php

namespace Tests\Feature;

use App\Models\RobotCommand;
use App\Models\RobotLog;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RobotAppTest extends TestCase
{
    use RefreshDatabase;

    public function test_control_workspace_requires_an_administrator_and_contains_both_workflows(): void
    {
        $this->get(route('robot.dashboard.control'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('robot.dashboard.control'))->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())->get(route('robot.dashboard.control'))
            ->assertOk()->assertSee('Control & machine vision', false)
            ->assertSee('Command Panel')->assertSee('Camera Detection')
            ->assertSee('app.webmanifest')->assertSee('data-apk-download', false)
            ->assertSee('Download Android APK')
            ->assertDontSee('data-app-install', false)
            ->assertSee('data-control-app', false)
            ->assertSee('compatible ESP32 motor-control firmware');
    }

    public function test_manifest_and_icons_define_a_protected_installable_workspace(): void
    {
        $manifest = json_decode(file_get_contents(public_path('app.webmanifest')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('/dashboard/control', $manifest['start_url']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('/', $manifest['scope']);

        foreach ($manifest['icons'] as $icon) {
            $dimensions = getimagesize(public_path(ltrim($icon['src'], '/')));
            $this->assertSame($icon['sizes'], $dimensions[0].'x'.$dimensions[1]);
            $this->assertSame('image/png', $dimensions['mime']);
        }

        $this->get($manifest['start_url'])->assertRedirect(route('login'));
        $this->get(route('manual'))->assertOk()->assertSee('Install the app')->assertSee('Add to Home Screen');
    }

    public function test_app_commands_require_administrator_access(): void
    {
        $this->withoutMiddleware(PreventStaleRobotCommands::class);
        $this->postJson(route('dashboard.robot.control'), ['robot_id' => 'ROBOT-001', 'command' => 'STOP'])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson(route('dashboard.robot.control'), ['robot_id' => 'ROBOT-001', 'command' => 'STOP'])->assertForbidden();
        $this->assertDatabaseCount('robot_commands', 0);
    }

    public function test_signing_in_after_an_app_launch_returns_to_the_control_workspace(): void
    {
        $admin = User::factory()->admin()->create(['password' => 'password']);
        $this->get(route('robot.dashboard.control'))->assertRedirect(route('login'));

        $this->post(route('admin.login.store'), ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('robot.dashboard.control'));
    }

    public function test_start_and_reset_require_recent_robot_sensor_telemetry(): void
    {
        config(['services.robot.control_url' => null]);
        $this->actingAs(User::factory()->admin()->create());

        foreach (['START', 'RESET'] as $command) {
            $this->postJson(route('dashboard.robot.control'), ['robot_id' => 'ROBOT-001', 'command' => $command])->assertConflict();
        }

        RobotLog::factory()->create(['robot_id' => 'ROBOT-001', 'created_at' => now()->subSeconds(16)]);
        RobotLog::factory()->create(['robot_id' => 'ROBOT-002', 'detection_source' => null]);
        RobotLog::factory()->create(['robot_id' => 'ROBOT-001', 'detection_source' => 'laptop_camera']);
        RobotLog::factory()->create(['robot_id' => 'ROBOT-001', 'detection_source' => 'robot_camera']);
        RobotLog::factory()->create(['robot_id' => 'ROBOT-001', 'detection_source' => null, 'created_at' => now()->addMinute()]);

        $this->postJson(route('dashboard.robot.control'), ['robot_id' => 'ROBOT-001', 'command' => 'START'])->assertConflict();
        $this->assertDatabaseCount('robot_commands', 0);
    }

    public function test_direct_wifi_ap_control_url_allows_start_and_reset_without_recent_telemetry(): void
    {
        config(['services.robot.control_url' => 'http://192.168.4.1']);
        $this->actingAs(User::factory()->admin()->create());

        foreach (['START', 'RESET'] as $command) {
            $this->postJson(route('dashboard.robot.control'), ['robot_id' => 'ROBOT-001', 'command' => $command])
                ->assertOk()
                ->assertJsonPath('data.command', $command);
        }

        $this->assertDatabaseCount('robot_commands', 2);
    }

    public function test_app_start_expires_in_five_seconds_and_a_robot_can_acknowledge_before_expiry(): void
    {
        $this->withoutMiddleware(PreventStaleRobotCommands::class);
        $this->travelTo(now()->startOfSecond());
        $admin = User::factory()->admin()->create();
        RobotLog::factory()->create(['robot_id' => 'ROBOT-001', 'detection_source' => null]);

        $response = $this->actingAs($admin)->postJson(route('dashboard.robot.control'), ['robot_id' => 'ROBOT-001', 'command' => 'START'])
            ->assertOk()->assertJsonPath('data.status', 'pending');

        $command = RobotCommand::findOrFail($response->json('data.id'));
        $this->assertTrue($command->expires_at->equalTo(now()->addSeconds(5)));

        Sanctum::actingAs($admin, ['robot:command:ack']);
        $this->postJson(route('api.robot.command.acknowledge', $command), ['robot_id' => 'ROBOT-001'])
            ->assertOk()->assertJsonPath('data.status', 'received');
    }

    public function test_stop_can_be_queued_without_telemetry_and_cancels_pending_actions_only_for_that_robot(): void
    {
        $this->withoutMiddleware(PreventStaleRobotCommands::class);
        $older = RobotCommand::create(['robot_id' => 'ROBOT-001', 'command' => 'START', 'status' => 'pending']);
        $other = RobotCommand::create(['robot_id' => 'ROBOT-002', 'command' => 'START', 'status' => 'pending']);
        $active = RobotCommand::create(['robot_id' => 'ROBOT-001', 'command' => 'RESET', 'status' => 'received']);

        $this->actingAs(User::factory()->admin()->create())->postJson(route('dashboard.robot.control'), ['robot_id' => 'ROBOT-001', 'command' => 'STOP'])
            ->assertOk()->assertJsonPath('data.expires_at', null);

        $this->assertSame('cancelled', $older->fresh()->status);
        $this->assertSame('pending', $other->fresh()->status);
        $this->assertSame('received', $active->fresh()->status);
    }

    public function test_pending_api_excludes_expired_actions_and_prioritizes_stop(): void
    {
        $this->freezeTime();
        $expired = RobotCommand::create(['robot_id' => 'ROBOT-001', 'command' => 'START', 'status' => 'pending', 'expires_at' => now()]);
        $stop = RobotCommand::create(['robot_id' => 'ROBOT-001', 'command' => 'STOP', 'status' => 'pending']);
        RobotCommand::create(['robot_id' => 'ROBOT-001', 'command' => 'RESET', 'status' => 'pending', 'expires_at' => now()->addSeconds(5)]);

        Sanctum::actingAs(User::factory()->admin()->create(), ['robot:command:read']);
        $this->getJson(route('api.robot.command.pending'))->assertOk()->assertJsonPath('id', $stop->id);
        $this->assertSame('expired', $expired->fresh()->status);
    }

    public function test_history_reports_expiry_even_when_the_robot_has_not_polled_for_commands(): void
    {
        $expired = RobotCommand::create(['robot_id' => 'ROBOT-001', 'command' => 'START', 'status' => 'pending', 'expires_at' => now()->subSecond()]);
        $other = RobotCommand::create(['robot_id' => 'ROBOT-002', 'command' => 'START', 'status' => 'pending', 'expires_at' => now()->subSecond()]);

        $this->actingAs(User::factory()->admin()->create())
            ->getJson(route('dashboard.robot.commands', ['robot_id' => 'ROBOT-001']))
            ->assertOk()->assertJsonPath('0.id', $expired->id)->assertJsonPath('0.status', 'expired');

        $this->assertSame('pending', $other->fresh()->status);
    }

    public function test_expired_and_cancelled_commands_cannot_be_acknowledged_or_completed(): void
    {
        $this->freezeTime();
        Sanctum::actingAs(User::factory()->admin()->create(), ['robot:command:ack']);

        foreach (['pending', 'cancelled'] as $status) {
            $command = RobotCommand::create(['robot_id' => 'ROBOT-001', 'command' => 'START', 'status' => $status, 'expires_at' => now()]);
            $this->postJson(route('api.robot.command.acknowledge', $command))->assertConflict();
            $this->postJson(route('api.robot.command.status', $command), ['status' => 'completed'])->assertConflict();
            $this->assertContains($command->fresh()->status, ['expired', 'cancelled']);
        }
    }

    public function test_app_rejects_unsupported_commands_and_invalid_robot_ids(): void
    {
        $this->withoutMiddleware(PreventStaleRobotCommands::class);
        $this->actingAs(User::factory()->admin()->create());
        $this->postJson(route('dashboard.robot.control'), ['robot_id' => 'ROBOT-001', 'command' => 'FORWARD'])->assertUnprocessable()->assertJsonValidationErrors('command');
        $this->postJson(route('dashboard.robot.control'), ['robot_id' => ['ROBOT-001'], 'command' => 'START'])->assertUnprocessable()->assertJsonValidationErrors('robot_id');
        $this->assertDatabaseCount('robot_commands', 0);
    }

    public function test_pending_delivery_and_acknowledgement_remain_scoped_to_the_robot(): void
    {
        $command = RobotCommand::create(['robot_id' => 'ROBOT-002', 'command' => 'START', 'status' => 'pending']);
        Sanctum::actingAs(User::factory()->admin()->create(), ['robot:command:read', 'robot:command:ack']);
        $this->getJson(route('api.robot.command.pending', ['robot_id' => 'ROBOT-001']))->assertOk()->assertJsonCount(0);
        $this->postJson(route('api.robot.command.acknowledge', $command), ['robot_id' => 'ROBOT-001'])->assertNotFound();
        $this->assertSame('pending', $command->fresh()->status);
    }

    public function test_configured_proxy_preserves_https_links_for_hosted_camera_and_installation(): void
    {
        TrustProxies::flushState();
        config(['trustedproxy.proxies' => '127.0.0.1']);

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://robotsys.example/admin/login')->assertOk()
            ->assertSee('https://robotsys.example/app.webmanifest', false);

        TrustProxies::flushState();
    }

    public function test_railway_proxy_headers_generate_https_urls_without_env_override(): void
    {
        config(['trustedproxy.proxies' => null]);

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.25'])
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://robotsys.example/admin/login')->assertOk()
            ->assertSee('https://robotsys.example/app.webmanifest', false);
    }

    public function test_app_service_provider_forces_https_only_in_production(): void
    {
        $this->assertStringStartsWith('http://', URL::to('/admin/login'));

        $originalEnvironment = $this->app['env'];
        $this->app['env'] = 'production';
        (new AppServiceProvider($this->app))->boot();

        try {
            $this->assertStringStartsWith('https://', URL::to('/admin/login'));
            $this->assertStringStartsWith('https://', asset('app.webmanifest'));
        } finally {
            $this->app['env'] = $originalEnvironment;
            URL::forceScheme(null);
        }
    }

    public function test_executed_direct_commands_record_executed_status_and_update_reported_state_without_spamming_logs(): void
    {
        config(['services.robot.control_url' => null]);
        $admin = User::factory()->admin()->create();
        $log = RobotLog::factory()->create([
            'robot_id' => 'ROBOT-001',
            'movement_status' => 'Idle',
            'battery_level' => 84,
            'detection_source' => 'robot_sensor',
        ]);
        $stalePending = RobotCommand::create([
            'robot_id' => 'ROBOT-001',
            'command' => 'START',
            'status' => 'pending',
            'expires_at' => now()->addSeconds(5),
        ]);

        $this->actingAs($admin)->postJson(route('dashboard.robot.control'), [
            'robot_id' => 'ROBOT-001',
            'command' => 'START',
            'executed' => true,
        ])->assertOk()
            ->assertJsonPath('data.status', 'executed')
            ->assertJsonPath('data.expires_at', null)
            ->assertJsonPath('telemetry.movement_status', 'Collecting');

        $this->assertSame('cancelled', $stalePending->fresh()->status);
        $this->assertSame('Collecting', $log->fresh()->movement_status);
        $this->assertDatabaseCount('robot_logs', 1);

        $this->actingAs($admin)->postJson(route('dashboard.robot.control'), [
            'robot_id' => 'ROBOT-001',
            'command' => 'STOP',
            'executed' => true,
        ])->assertOk()
            ->assertJsonPath('data.status', 'executed')
            ->assertJsonPath('telemetry.movement_status', 'Idle');

        $this->assertSame('Idle', $log->fresh()->movement_status);
        $this->assertDatabaseCount('robot_logs', 1);

        $this->actingAs($admin)->postJson(route('dashboard.robot.control'), [
            'robot_id' => 'ROBOT-001',
            'command' => 'RESET',
            'executed' => true,
        ])->assertOk()
            ->assertJsonPath('data.status', 'executed')
            ->assertJsonPath('telemetry.movement_status', 'Idle');

        $this->assertSame('Idle', $log->fresh()->movement_status);
        $this->assertDatabaseCount('robot_logs', 1);

        $this->actingAs($admin)->postJson(route('dashboard.robot.control'), [
            'robot_id' => 'ROBOT-001',
            'command' => 'GRAB_PLASTIC',
            'executed' => true,
        ])->assertOk()
            ->assertJsonPath('data.status', 'executed')
            ->assertJsonPath('telemetry.movement_status', 'Collecting');

        $this->actingAs($admin)->postJson(route('dashboard.robot.control'), [
            'robot_id' => 'ROBOT-001',
            'command' => 'HOME_ARM',
            'executed' => true,
        ])->assertOk()
            ->assertJsonPath('data.status', 'executed')
            ->assertJsonPath('telemetry', null);

        $this->assertSame('Collecting', $log->fresh()->movement_status);
        $this->assertDatabaseCount('robot_logs', 1);

        $this->actingAs($admin)->postJson(route('dashboard.robot.control'), [
            'robot_id' => 'ROBOT-009',
            'command' => 'STOP',
            'executed' => true,
        ])->assertOk()
            ->assertJsonPath('data.status', 'executed')
            ->assertJsonPath('telemetry.movement_status', 'Idle');

        $this->assertDatabaseHas('robot_logs', [
            'robot_id' => 'ROBOT-009',
            'movement_status' => 'Idle',
        ]);
    }

    public function test_failed_direct_commands_are_recorded_as_failed_without_changing_reported_state(): void
    {
        config(['services.robot.control_url' => null]);
        $admin = User::factory()->admin()->create();
        $log = RobotLog::factory()->create([
            'robot_id' => 'ROBOT-001',
            'movement_status' => 'Idle',
            'detection_source' => 'robot_sensor',
        ]);

        $this->actingAs($admin)->postJson(route('dashboard.robot.control'), [
            'robot_id' => 'ROBOT-001',
            'command' => 'START',
            'failed' => true,
        ])->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.expires_at', null)
            ->assertJsonPath('telemetry', null);

        $this->assertSame('Idle', $log->fresh()->movement_status);
    }

    public function test_revamped_control_command_panel_unifies_buttons_and_highlights_reported_state_pill(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('robot.dashboard.control', ['robot_id' => 'ROBOT-001']))
            ->assertOk()
            ->assertSee('id="command_reported_state" class="status-badge bg-amber-50 text-amber-800 ring-amber-200"', false)
            ->assertSee('<span data-status-label>Idle</span>', false)
            ->assertDontSee('id="movement_status"', false)
            ->assertDontSee('Switch to Manual Mode')
            ->assertDontSee('Park Arm (Home)');

        $log = RobotLog::factory()->create([
            'robot_id' => 'ROBOT-001',
            'movement_status' => 'Collecting',
            'plastic_waste_count' => 4,
            'general_waste_count' => 3,
            'detection_source' => 'robot_sensor',
        ]);

        $response = $this->actingAs($admin)->get(route('robot.dashboard.control', ['robot_id' => 'ROBOT-001']));
        $html = $response->assertOk()
            ->assertSee('id="command_reported_state" class="status-badge bg-emerald-50 text-emerald-700 ring-emerald-200"', false)
            ->assertSee('data-pill-size="lg"', false)
            ->assertSee('Daily Operation')
            ->assertSee('Start Auto-Cleaning')
            ->assertSee('STOP ROBOT')
            ->assertSee('Bin Trash Capacity')
            ->assertSee('7 / 20 items (35%)')
            ->assertSee('id="daily_bin_capacity_bar"', false)
            ->assertSee('id="daily_bin_plastic_pill"', false)
            ->assertSee('id="daily_bin_general_pill"', false)
            ->assertSee('4 / 10')
            ->assertSee('3 / 10')
            ->assertSee('This version supports Auto-Cleaning and Stop.')
            ->assertDontSee('START, STOP, and RESET')
            ->assertSee('YOLO26n Waste (6-Class)')
            ->assertDontSee('7-Class')
            ->assertDontSee('Recent Commands')
            ->assertDontSee('id="commandHistory"', false)
            ->assertDontSee('AUTO SENSOR ON (A)')
            ->assertDontSee('MANUAL MODE (M)')
            ->getContent();

        $this->assertSame(1, substr_count($html, 'id="quickStartAutoCleanButton"'));
        $this->assertSame(1, substr_count($html, 'id="quickStopRobotButton"'));

        $dailyPos = strpos($html, 'id="daily-operation"');
        $readinessPos = strpos($html, 'data-control-readiness');
        $binBarPos = strpos($html, 'id="daily_bin_capacity_bar"');
        $plasticPillPos = strpos($html, 'id="daily_bin_plastic_pill"');
        $generalPillPos = strpos($html, 'id="daily_bin_general_pill"');
        $cameraPos = strpos($html, 'id="camera"');
        $reviewPos = strpos($html, 'id="detection-review-heading"');
        $commandsPos = strpos($html, 'id="commands"');

        $this->assertIsInt($dailyPos);
        $this->assertIsInt($readinessPos);
        $this->assertIsInt($binBarPos);
        $this->assertIsInt($plasticPillPos);
        $this->assertIsInt($generalPillPos);
        $this->assertIsInt($cameraPos);
        $this->assertIsInt($reviewPos);
        $this->assertIsInt($commandsPos);
        $this->assertTrue($dailyPos < $readinessPos && $readinessPos < $binBarPos && $binBarPos < $plasticPillPos && $plasticPillPos < $generalPillPos && $generalPillPos < $cameraPos && $cameraPos < $reviewPos && $reviewPos < $commandsPos);

        $log->update(['movement_status' => 'Idle']);
        $this->actingAs($admin)->get(route('robot.dashboard.control', ['robot_id' => 'ROBOT-001']))
            ->assertOk()
            ->assertSee('id="command_reported_state" class="status-badge bg-amber-50 text-amber-800 ring-amber-200"', false)
            ->assertSee('<span data-status-label>Idle</span>', false);
    }
}
