<?php

namespace App\Services\Ai;

use App\Models\Knowhow;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Image;

/**
 * Generates and manages on-demand AI visual diagrams for know-how items (D-0045).
 */
class KnowhowVisualService
{
    public const DISK = 'local';

    public const DIRECTORY = 'knowhow-visuals';

    public function __construct(
        private readonly DecisionRecorder $recorder,
    ) {}

    public function generateForKnowhow(Knowhow $knowhow, ?User $user = null): Knowhow
    {
        $prompt = $this->buildPrompt($knowhow);
        $provider = (string) config('ctg.image_provider', 'gemini');
        $model = config('ctg.image_model') ?: null;

        $response = Image::of($prompt)
            ->landscape()
            ->timeout(120)
            ->generate(provider: $provider, model: $model);

        $image = $response->firstImage();
        $extension = match ($image->mime()) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        };

        $filename = sprintf('knowhow-%d-%s.%s', $knowhow->id, now()->format('YmdHis').'-'.Str::lower(Str::random(6)), $extension);
        $path = $response->storeAs(self::DIRECTORY, $filename, self::DISK);

        $previousPath = $knowhow->visual_path;

        $knowhow->update([
            'visual_path' => $path,
            'visual_generated_at' => now(),
        ]);

        if (is_string($previousPath) && $previousPath !== '' && $previousPath !== $path) {
            Storage::disk(self::DISK)->delete($previousPath);
        }

        $usedModel = $response->meta->model ?? ($model ?? 'sdk-default');
        $this->recorder->record(
            action: 'knowhow.generate_visual',
            actorType: 'agent',
            actorId: self::class,
            subject: $knowhow,
            rationale: sprintf('ノウハウ「%s」の図解画像を生成した。', Str::limit($knowhow->title, 80)),
            outcome: 'applied',
            inputs: [
                'knowhow_id' => $knowhow->id,
                'requested_by' => $user?->id,
                'visual_path' => $path,
                'has_diagram_hint' => $knowhow->hasDiagram(),
            ],
            policyIds: ['P-006'],
            model: $usedModel,
            isPrecedent: false,
        );

        return $knowhow->fresh();
    }

    public function removeForKnowhow(Knowhow $knowhow): void
    {
        if ($knowhow->hasVisual()) {
            Storage::disk(self::DISK)->delete((string) $knowhow->visual_path);
        }

        $knowhow->update([
            'visual_path' => null,
            'visual_generated_at' => null,
        ]);
    }

    public function buildPrompt(Knowhow $knowhow): string
    {
        $lines = [
            'Create a clean, modern, flat vector-style Japanese infographic diagram on a light neutral background (#F8FAFC) with crisp typography, clear visual hierarchy, icons, boxes, and directional arrows.',
            'Do not clutter the image with paragraphs; summarize the key structure, flow, or comparison visually using concise Japanese labels.',
            'Aspect ratio: landscape 3:2.',
            '',
            'Title: '.$knowhow->title,
            'Category: '.$knowhow->category,
            'Summary / Body:',
            Str::limit(trim($knowhow->body), 800),
        ];

        if ($knowhow->hasDiagram()) {
            $lines[] = '';
            $lines[] = 'Reference structure (Mermaid):';
            $lines[] = Str::limit(trim((string) $knowhow->diagram_mermaid), 600);
        }

        return implode("\n", $lines);
    }
}
