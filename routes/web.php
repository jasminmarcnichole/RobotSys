<?php

use App\Http\Controllers\Auth\AdminAuthenticatedSessionController;
use App\Http\Controllers\CameraDetectionController;
use App\Http\Controllers\CameraSettingController;
use App\Http\Controllers\DatasetCaptureController;
use App\Http\Controllers\DatasetLabelController;
use App\Http\Controllers\OnboardVisionController;
use App\Http\Controllers\PickupOutcomeController;
use App\Http\Controllers\RobotCommandController;
use App\Http\Controllers\RobotDashboardController;
use App\Http\Controllers\RobotInsightsController;
use App\Http\Controllers\RobotLogController;
use App\Http\Controllers\RobotLogExportController;
use App\Http\Middleware\PreventStaleRobotCommands;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('robot.dashboard');
});

Route::view('/manual', 'auth.manual')->name('manual');

Route::middleware('guest')->group(function (): void {
    Route::get('/admin/login', [AdminAuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::post('/admin/login', [AdminAuthenticatedSessionController::class, 'store'])
        ->name('admin.login.store');
});

Route::post('/admin/logout', [AdminAuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('admin.logout');

Route::middleware(['auth', 'can:access-admin'])
    ->group(function (): void {
        Route::get('/dashboard/logs/export', RobotLogExportController::class)
            ->middleware('throttle:10,1,robot-log-export')
            ->name('robot.dashboard.logs.export');

        Route::controller(RobotDashboardController::class)
            ->group(function (): void {
                Route::get('/dashboard', 'index')
                    ->defaults('page', 'overview')
                    ->name('robot.dashboard');

                Route::get('/dashboard/control', 'index')
                    ->defaults('page', 'control')
                    ->name('robot.dashboard.control');

                Route::get('/dashboard/camera', 'index')
                    ->defaults('page', 'camera')
                    ->name('robot.dashboard.camera');

                Route::get('/dashboard/camera-settings', 'index')
                    ->defaults('page', 'camera-settings')
                    ->name('robot.dashboard.camera-settings');

                Route::get('/dashboard/dataset-capture', 'index')
                    ->defaults('page', 'dataset-capture')
                    ->name('robot.dashboard.dataset-capture');

                Route::get('/dashboard/dataset-labeler', 'index')
                    ->defaults('page', 'dataset-labeler')
                    ->name('robot.dashboard.dataset-labeler');

                Route::get('/dashboard/commands', 'index')
                    ->defaults('page', 'commands')
                    ->name('robot.dashboard.commands');

                Route::get('/dashboard/advanced', 'index')
                    ->defaults('page', 'advanced')
                    ->name('robot.dashboard.advanced');

                Route::get('/dashboard/logs', 'index')
                    ->defaults('page', 'logs')
                    ->name('robot.dashboard.logs');
            });

        Route::prefix('/dashboard/api')->group(function (): void {
            Route::get('/vision/latest', [OnboardVisionController::class, 'latest'])
                ->middleware('throttle:120,1,onboard-vision-read')->name('dashboard.vision.latest');
            Route::get('/vision/frames/{onboardVisionFrame}/image', [OnboardVisionController::class, 'image'])
                ->middleware('throttle:180,1,onboard-vision-image')->name('dashboard.vision.image');

            Route::get('/insights', RobotInsightsController::class)
                ->middleware('throttle:60,1')->name('dashboard.robot.insights');
            Route::post('/control/command', [RobotCommandController::class, 'store'])
                ->middleware(['throttle:robot-command', PreventStaleRobotCommands::class])
                ->name('dashboard.robot.control');

            Route::get('/camera/detections', [CameraDetectionController::class, 'index'])
                ->name('dashboard.camera.history');

            Route::get('/camera/snapshot', [CameraDetectionController::class, 'snapshot'])
                ->middleware('throttle:120,1,robot-camera-snapshot')
                ->name('dashboard.camera.snapshot');

            Route::post('/camera/infer', [CameraDetectionController::class, 'infer'])
                ->middleware('throttle:240,1,robot-camera-infer')
                ->name('dashboard.camera.infer');

            Route::post('/camera/detections', [CameraDetectionController::class, 'store'])
                ->middleware('throttle:30,1,robot-camera-save')
                ->name('dashboard.camera.detections');

            Route::get('/camera/settings', [CameraSettingController::class, 'show'])
                ->name('dashboard.camera.settings.show');

            Route::put('/camera/settings', [CameraSettingController::class, 'update'])
                ->middleware('throttle:60,1,robot-camera-settings')
                ->name('dashboard.camera.settings.update');

            Route::post('/camera/settings/reset', [CameraSettingController::class, 'reset'])
                ->middleware('throttle:30,1,robot-camera-settings-reset')
                ->name('dashboard.camera.settings.reset');

            Route::get('/camera/dataset-capture', [DatasetCaptureController::class, 'index'])
                ->name('dashboard.camera.dataset-capture.index');

            Route::post('/camera/dataset-capture', [DatasetCaptureController::class, 'store'])
                ->middleware('throttle:120,1,robot-dataset-capture')
                ->name('dashboard.camera.dataset-capture.store');

            Route::delete('/camera/dataset-capture', [DatasetCaptureController::class, 'destroy'])
                ->middleware('throttle:60,1,robot-dataset-capture-delete')
                ->name('dashboard.camera.dataset-capture.destroy');

            Route::get('/camera/dataset-labels', [DatasetLabelController::class, 'index'])
                ->name('dashboard.camera.dataset-labels.index');

            Route::get('/camera/dataset-labels/image/{category}/{filename}', [DatasetLabelController::class, 'image'])
                ->name('dashboard.camera.dataset-labels.image');

            Route::post('/camera/dataset-labels', [DatasetLabelController::class, 'store'])
                ->middleware('throttle:180,1,robot-dataset-labels-save')
                ->name('dashboard.camera.dataset-labels.store');

            Route::post('/camera/dataset-labels/suggest', [DatasetLabelController::class, 'suggest'])
                ->middleware('throttle:120,1,robot-dataset-labels-suggest')
                ->name('dashboard.camera.dataset-labels.suggest');

            Route::get('/robot/latest', [RobotLogController::class, 'latest'])
                ->name('dashboard.robot.latest');

            Route::post('/robot/log', [RobotLogController::class, 'store'])
                ->name('dashboard.robot.log');

            Route::post('/robot/pickups', [PickupOutcomeController::class, 'store'])
                ->middleware('throttle:60,1,robot-pickups')
                ->name('dashboard.robot.pickups.store');

            Route::post('/robot/bins/reset', [PickupOutcomeController::class, 'resetBins'])
                ->middleware('throttle:20,1,robot-bins-reset')
                ->name('dashboard.robot.bins.reset');

            Route::post('/robot/command', [RobotCommandController::class, 'store'])
                ->middleware('throttle:robot-command')
                ->name('dashboard.robot.command');

            Route::get('/robot/commands', [RobotCommandController::class, 'index'])
                ->name('dashboard.robot.commands');
        });
    });
