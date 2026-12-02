<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DatasetLabelerTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = storage_path('framework/testing/dataset-labeler-'.uniqid());
        File::ensureDirectoryExists($this->tempDir.DIRECTORY_SEPARATOR.'aluminum_can');
        File::ensureDirectoryExists($this->tempDir.DIRECTORY_SEPARATOR.'background');

        $jpegBytes = UploadedFile::fake()->image('can.jpg', 800, 600)->getContent();
        File::put($this->tempDir.DIRECTORY_SEPARATOR.'aluminum_can'.DIRECTORY_SEPARATOR.'aluminum_can_20261130_000001_001.jpg', $jpegBytes);
        File::put($this->tempDir.DIRECTORY_SEPARATOR.'background'.DIRECTORY_SEPARATOR.'background_20261130_000001_001.jpg', $jpegBytes);
        File::put($this->tempDir.DIRECTORY_SEPARATOR.'background'.DIRECTORY_SEPARATOR.'background_20261130_000001_001.txt', '');

        config([
            'services.robot.dataset_capture_dir' => $this->tempDir,
            'services.robot.yolo_infer_url' => 'http://127.0.0.1:8765',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_dataset_labeler_requires_admin_access(): void
    {
        $this->get(route('robot.dashboard.dataset-labeler'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())
            ->get(route('robot.dashboard.dataset-labeler'))
            ->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('robot.dashboard.dataset-labeler'))
            ->assertOk()
            ->assertSee('YOLO26n Box Labeler')
            ->assertSee('Suggest Box (A)');
    }

    public function test_admin_can_list_stream_and_save_yolo_bounding_boxes(): void
    {
        $admin = User::factory()->admin()->create();
        $filename = 'aluminum_can_20261130_000001_001.jpg';

        $this->actingAs($admin)
            ->getJson(route('dashboard.camera.dataset-labels.index'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('summary.total_waste', 1)
            ->assertJsonPath('summary.labeled_waste', 0)
            ->assertJsonPath('summary.unlabeled_waste', 1)
            ->assertJsonPath('summary.background_ready', 1)
            ->assertJsonPath('items.0.category', 'aluminum_can')
            ->assertJsonPath('items.0.default_class_id', 5)
            ->assertJsonPath('items.0.labeled', false);

        $this->actingAs($admin)
            ->get(route('dashboard.camera.dataset-labels.image', ['category' => 'aluminum_can', 'filename' => $filename]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        $this->actingAs($admin)
            ->postJson(route('dashboard.camera.dataset-labels.store'), [
                'category' => 'aluminum_can',
                'filename' => $filename,
                'boxes' => [
                    ['class_id' => 5, 'cx' => 0.5, 'cy' => 0.4, 'w' => 0.25, 'h' => 0.3],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('labeled', true)
            ->assertJsonPath('summary.labeled_waste', 1)
            ->assertJsonPath('summary.unlabeled_waste', 0);

        $txtPath = $this->tempDir.DIRECTORY_SEPARATOR.'aluminum_can'.DIRECTORY_SEPARATOR.'aluminum_can_20261130_000001_001.txt';
        $this->assertFileExists($txtPath);
        $this->assertSame("5 0.500000 0.400000 0.250000 0.300000\n", File::get($txtPath));

        $this->actingAs($admin)
            ->getJson(route('dashboard.camera.dataset-labels.index'))
            ->assertOk()
            ->assertJsonPath('items.0.labeled', true)
            ->assertJsonPath('items.0.boxes.0.class_id', 5)
            ->assertJsonPath('items.0.boxes.0.cx', 0.5);
    }

    public function test_auto_suggest_converts_yolo_boxes_and_defaults_to_folder_class(): void
    {
        $admin = User::factory()->admin()->create();
        $filename = 'aluminum_can_20261130_000001_001.jpg';

        Http::fake([
            'http://127.0.0.1:8765/infer' => Http::response([
                'ok' => true,
                'detections' => [
                    [
                        'label' => 'other_plastic',
                        'category_id' => 2,
                        'score' => 0.82,
                        'bbox' => ['x' => 200, 'y' => 150, 'width' => 200, 'height' => 150],
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($admin)
            ->postJson(route('dashboard.camera.dataset-labels.suggest'), [
                'category' => 'aluminum_can',
                'filename' => $filename,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('boxes.0.class_id', 5)
            ->assertJsonPath('boxes.0.cx', 0.375)
            ->assertJsonPath('boxes.0.cy', 0.375)
            ->assertJsonPath('boxes.0.w', 0.25)
            ->assertJsonPath('boxes.0.h', 0.25);
    }

    public function test_dataset_labeler_rejects_invalid_paths_and_boxes(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get('/dashboard/api/camera/dataset-labels/image/background/secret.jpg')
            ->assertNotFound();

        $this->actingAs($admin)
            ->postJson(route('dashboard.camera.dataset-labels.store'), [
                'category' => 'aluminum_can',
                'filename' => '../../.env',
                'boxes' => [['class_id' => 9, 'cx' => 2, 'cy' => -1, 'w' => 0, 'h' => 0]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['filename', 'boxes.0.class_id', 'boxes.0.cx', 'boxes.0.cy', 'boxes.0.w', 'boxes.0.h']);
    }

    public function test_label_geometry_module_moves_resizes_and_hit_tests_boxes(): void
    {
        $node = (new ExecutableFinder)->find('node');
        $this->assertNotNull($node);

        $code = <<<'JS'
import assert from 'node:assert/strict';
import { pathToFileURL } from 'node:url';
const { fromRect, moveBox, resizeBoxByHandle, hitTestHandle, hitTestBox } = await import(pathToFileURL(process.argv[2]));

const box = fromRect({ x1: 0.2, y1: 0.3, x2: 0.6, y2: 0.7 }, 5);
assert.equal(box.class_id, 5);
assert.equal(box.cx, 0.4);
assert.equal(box.cy, 0.5);
assert.equal(box.w, 0.4);
assert.equal(box.h, 0.4);

const moved = moveBox(box, 0.5, 0.5);
assert.equal(moved.cx, 0.8);
assert.equal(moved.cy, 0.8);

const resized = resizeBoxByHandle(box, 'se', 0.8, 0.9);
assert.equal(resized.cx, 0.5);
assert.equal(resized.cy, 0.6);
assert.equal(resized.w, 0.6);
assert.equal(resized.h, 0.6);

assert.equal(hitTestHandle(box, 0.2, 0.3, 0.03, 0.03), 'nw');
assert.equal(hitTestHandle(box, 0.6, 0.5, 0.03, 0.03), 'e');
assert.equal(hitTestHandle(box, 0.4, 0.5, 0.03, 0.03), null);
assert.equal(hitTestBox([box], 0.4, 0.5), 0);
assert.equal(hitTestBox([box], 0.05, 0.05), -1);

console.log('Label geometry verified');
JS;

        $process = new Process([$node, '--input-type=module', '-', resource_path('js/label-geometry.js')], base_path());
        $process->setInput($code)->setTimeout(30)->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
    }
}
