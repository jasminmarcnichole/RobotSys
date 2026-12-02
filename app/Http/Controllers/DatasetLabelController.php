<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveDatasetLabelsRequest;
use App\Http\Requests\SuggestDatasetLabelsRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DatasetLabelController extends Controller
{
    /**
     * Canonical YOLO26n class order matching resources/ml/trash_detection.py.
     *
     * @var list<string>
     */
    public const CLASSES = [
        'plastic_bottle',
        'other_plastic',
        'plastic_wrapper',
        'paper',
        'metal_can',
        'aluminum_can',
    ];

    public function index(): JsonResponse
    {
        $snapshot = $this->scanDataset();

        return response()->json([
            'ok' => true,
            'classes' => self::CLASSES,
            'summary' => $snapshot['summary'],
            'items' => $snapshot['items'],
        ]);
    }

    public function image(string $category, string $filename): BinaryFileResponse
    {
        if (! in_array($category, SaveDatasetLabelsRequest::LABELABLE_CATEGORIES, true)
            || preg_match('/^[a-z0-9_]+\.jpg$/', $filename) !== 1) {
            abort(404);
        }

        $path = $this->outputRoot().DIRECTORY_SEPARATOR.$category.DIRECTORY_SEPARATOR.$filename;

        if (! File::isFile($path)) {
            abort(404);
        }

        return response()->file($path, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function store(SaveDatasetLabelsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $category = (string) $validated['category'];
        $filename = (string) $validated['filename'];
        $jpgPath = $this->outputRoot().DIRECTORY_SEPARATOR.$category.DIRECTORY_SEPARATOR.$filename;

        if (! File::isFile($jpgPath)) {
            return response()->json([
                'ok' => false,
                'message' => 'That capture image no longer exists.',
            ], 404);
        }

        $boxes = [];
        $lines = [];

        foreach ($validated['boxes'] as $box) {
            $classId = (int) $box['class_id'];
            $w = max(0.006, min(1.0, (float) $box['w']));
            $h = max(0.006, min(1.0, (float) $box['h']));
            $cx = max($w / 2, min(1.0 - $w / 2, (float) $box['cx']));
            $cy = max($h / 2, min(1.0 - $h / 2, (float) $box['cy']));

            $boxes[] = [
                'class_id' => $classId,
                'cx' => round($cx, 6),
                'cy' => round($cy, 6),
                'w' => round($w, 6),
                'h' => round($h, 6),
            ];
            $lines[] = sprintf('%d %.6f %.6f %.6f %.6f', $classId, $cx, $cy, $w, $h);
        }

        $txtPath = preg_replace('/\.jpg$/', '.txt', $jpgPath);
        if (! is_string($txtPath)) {
            return response()->json(['ok' => false, 'message' => 'Could not resolve label file path.'], 500);
        }

        File::put($txtPath, $lines === [] ? '' : implode("\n", $lines)."\n");
        $snapshot = $this->scanDataset();

        return response()->json([
            'ok' => true,
            'message' => sprintf('Saved %d box%s for %s/%s.', count($boxes), count($boxes) === 1 ? '' : 'es', $category, $filename),
            'boxes' => $boxes,
            'labeled' => true,
            'summary' => $snapshot['summary'],
        ]);
    }

    public function suggest(SuggestDatasetLabelsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $category = (string) $validated['category'];
        $filename = (string) $validated['filename'];
        $jpgPath = $this->outputRoot().DIRECTORY_SEPARATOR.$category.DIRECTORY_SEPARATOR.$filename;

        if (! File::isFile($jpgPath)) {
            return response()->json(['ok' => false, 'message' => 'Capture image not found.'], 404);
        }

        $baseUrl = config('services.robot.yolo_infer_url');
        if (! is_string($baseUrl) || ! filter_var($baseUrl, FILTER_VALIDATE_URL)) {
            return response()->json([
                'ok' => false,
                'message' => 'YOLO26n auto-suggest is not configured — draw the box manually.',
            ], 503);
        }

        $bytes = File::get($jpgPath);
        $dimensions = @getimagesizefromstring($bytes);
        if ($dimensions === false || $dimensions[0] <= 0 || $dimensions[1] <= 0) {
            return response()->json(['ok' => false, 'message' => 'Could not read image dimensions.'], 422);
        }

        $inferUrl = rtrim($baseUrl, '/').'/infer';

        try {
            $response = Http::connectTimeout(2)
                ->timeout(6)
                ->withoutRedirecting()
                ->withBody($bytes, $dimensions['mime'] ?? 'image/jpeg')
                ->post($inferUrl);
        } catch (ConnectionException) {
            return response()->json([
                'ok' => false,
                'message' => 'YOLO26n server is offline — start start-local.bat for auto-suggest, or draw manually.',
            ], 503);
        }

        $payload = $response->json();
        if (! $response->successful() || ! is_array($payload) || ($payload['ok'] ?? false) !== true || ! is_array($payload['detections'] ?? null)) {
            return response()->json([
                'ok' => false,
                'message' => 'YOLO26n could not suggest a box for this frame — draw manually.',
            ], 502);
        }

        $imgW = (float) $dimensions[0];
        $imgH = (float) $dimensions[1];
        $defaultClassId = array_search($category, self::CLASSES, true);
        $boxes = [];

        foreach ($payload['detections'] as $det) {
            $bbox = $det['bbox'] ?? null;
            if (! is_array($bbox)) {
                continue;
            }
            $x = (float) ($bbox['x'] ?? 0);
            $y = (float) ($bbox['y'] ?? 0);
            $bw = (float) ($bbox['width'] ?? 0);
            $bh = (float) ($bbox['height'] ?? 0);
            if ($bw <= 1 || $bh <= 1) {
                continue;
            }

            $w = max(0.01, min(1.0, $bw / $imgW));
            $h = max(0.01, min(1.0, $bh / $imgH));
            $cx = max($w / 2, min(1.0 - $w / 2, ($x + $bw / 2) / $imgW));
            $cy = max($h / 2, min(1.0 - $h / 2, ($y + $bh / 2) / $imgH));

            $predictedId = isset($det['category_id']) && is_numeric($det['category_id'])
                ? max(0, min(count(self::CLASSES) - 1, ((int) $det['category_id']) - 1))
                : 0;
            $classId = is_int($defaultClassId) ? $defaultClassId : $predictedId;

            $boxes[] = [
                'class_id' => $classId,
                'cx' => round($cx, 6),
                'cy' => round($cy, 6),
                'w' => round($w, 6),
                'h' => round($h, 6),
                'confidence' => isset($det['score']) && is_numeric($det['score']) ? round((float) $det['score'] * 100, 1) : null,
            ];
        }

        return response()->json([
            'ok' => true,
            'message' => $boxes === []
                ? 'No auto-suggestion found — click and drag to draw the box.'
                : sprintf('Suggested %d editable box%s — adjust handles if needed, then Save.', count($boxes), count($boxes) === 1 ? '' : 'es'),
            'boxes' => $boxes,
        ]);
    }

    /**
     * @return array{
     *     summary: array{
     *         total_waste: int,
     *         labeled_waste: int,
     *         unlabeled_waste: int,
     *         background_ready: int,
     *         by_category: array<string, array{total: int, labeled: int}>
     *     },
     *     items: list<array<string, mixed>>
     * }
     */
    private function scanDataset(): array
    {
        $root = $this->outputRoot();
        $items = [];
        $byCategory = [];
        $totalWaste = 0;
        $labeledWaste = 0;

        foreach (SaveDatasetLabelsRequest::LABELABLE_CATEGORIES as $category) {
            $folder = $root.DIRECTORY_SEPARATOR.$category;
            $defaultClassId = array_search($category, self::CLASSES, true);
            $catTotal = 0;
            $catLabeled = 0;

            if (File::isDirectory($folder)) {
                $files = File::glob($folder.DIRECTORY_SEPARATOR.'*.jpg');
                sort($files);

                foreach ($files as $jpgPath) {
                    $filename = basename($jpgPath);
                    if (preg_match('/^[a-z0-9_]+\.jpg$/', $filename) !== 1) {
                        continue;
                    }

                    $txtPath = preg_replace('/\.jpg$/', '.txt', $jpgPath);
                    $isLabeled = is_string($txtPath) && File::isFile($txtPath);
                    $boxes = $isLabeled ? $this->parseYoloLabelFile($txtPath) : [];

                    $catTotal++;
                    $totalWaste++;
                    if ($isLabeled) {
                        $catLabeled++;
                        $labeledWaste++;
                    }

                    $items[] = [
                        'category' => $category,
                        'filename' => $filename,
                        'default_class_id' => is_int($defaultClassId) ? $defaultClassId : 0,
                        'labeled' => $isLabeled,
                        'boxes' => $boxes,
                        'image_url' => route('dashboard.camera.dataset-labels.image', [
                            'category' => $category,
                            'filename' => $filename,
                        ]),
                    ];
                }
            }

            $byCategory[$category] = [
                'total' => $catTotal,
                'labeled' => $catLabeled,
            ];
        }

        $bgFolder = $root.DIRECTORY_SEPARATOR.'background';
        $backgroundReady = File::isDirectory($bgFolder)
            ? count(File::glob($bgFolder.DIRECTORY_SEPARATOR.'*.jpg'))
            : 0;

        return [
            'summary' => [
                'total_waste' => $totalWaste,
                'labeled_waste' => $labeledWaste,
                'unlabeled_waste' => $totalWaste - $labeledWaste,
                'background_ready' => $backgroundReady,
                'by_category' => $byCategory,
            ],
            'items' => $items,
        ];
    }

    /**
     * @return list<array{class_id: int, cx: float, cy: float, w: float, h: float}>
     */
    private function parseYoloLabelFile(string $txtPath): array
    {
        $boxes = [];
        $content = File::get($txtPath);

        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            $parts = preg_split('/\s+/', $trimmed);
            if (! is_array($parts) || count($parts) < 5) {
                continue;
            }
            if (! is_numeric($parts[0]) || ! is_numeric($parts[1]) || ! is_numeric($parts[2]) || ! is_numeric($parts[3]) || ! is_numeric($parts[4])) {
                continue;
            }

            $classId = max(0, min(count(self::CLASSES) - 1, (int) $parts[0]));
            $cx = max(0.0, min(1.0, (float) $parts[1]));
            $cy = max(0.0, min(1.0, (float) $parts[2]));
            $w = max(0.006, min(1.0, (float) $parts[3]));
            $h = max(0.006, min(1.0, (float) $parts[4]));

            $boxes[] = [
                'class_id' => $classId,
                'cx' => round($cx, 6),
                'cy' => round($cy, 6),
                'w' => round($w, 6),
                'h' => round($h, 6),
            ];
        }

        return $boxes;
    }

    private function outputRoot(): string
    {
        $configured = config('services.robot.dataset_capture_dir');

        return is_string($configured) && $configured !== ''
            ? $configured
            : storage_path('app/private/waste-training/esp32-captures');
    }
}
