<?php

use App\Services\Okf\OkfImporter;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('OKF 取り込み')] class extends Component
{
    use WithFileUploads;

    public mixed $upload = null;

    public string $markdown = '';

    public bool $allowCreate = false;

    public bool $force = false;

    public string $reason = '';

    /** @var array<string, mixed>|null */
    public ?array $previewData = null;

    /** @var array{knowhow_id: int, title: string, reembedded: bool, trace_ids: list<int>, warnings: list<string>}|null */
    public ?array $appliedResult = null;

    public function updatedUpload(): void
    {
        if (! $this->upload) {
            return;
        }

        $this->validate([
            'upload' => ['file', 'max:512'],
        ]);

        $this->markdown = (string) file_get_contents($this->upload->getRealPath());
        $this->previewData = null;
        $this->appliedResult = null;
    }

    public function preview(): void
    {
        $this->resetErrorBag();
        $this->appliedResult = null;

        if (trim($this->markdown) === '') {
            $this->addError('markdown', 'OKF ファイルを選択するか、内容を貼り付けてください。');

            return;
        }

        $result = app(OkfImporter::class)->inspectString(
            markdown: $this->markdown,
            actorType: 'human',
            allowCreate: $this->allowCreate,
            force: $this->force,
            sourcePath: $this->upload?->getClientOriginalName() ?: 'web-paste.okf.md',
        );

        $this->previewData = [
            'status' => $result->status,
            'valid' => $result->isValid(),
            'errors' => $result->allErrors(),
            'warnings' => $result->allWarnings(),
            'action' => $result->diff?->action,
            'knowhow_id' => $result->diff?->knowhowId,
            'source_id' => $result->diff?->sourceId,
            'field_changes' => $result->diff?->fieldChanges ?? [],
            'needs_reembed' => $result->diff?->needsReembed ?? false,
            'concepts' => $result->diff?->conceptsToAdd ?? [],
            'relations' => $result->diff?->relationsToSync ?? [],
            'has_changes' => $result->diff?->hasChanges() ?? false,
        ];
    }

    public function apply(): void
    {
        $this->resetErrorBag('reason', 'apply');

        if (trim($this->markdown) === '') {
            $this->addError('markdown', 'OKF ファイルを選択するか、内容を貼り付けてください。');

            return;
        }

        try {
            $result = app(OkfImporter::class)->importString(
                markdown: $this->markdown,
                reason: $this->reason,
                actorType: 'human',
                actorId: (string) auth()->id(),
                allowCreate: $this->allowCreate,
                force: $this->force,
                sourcePath: $this->upload?->getClientOriginalName() ?: 'web-paste.okf.md',
            );
        } catch (DomainException $e) {
            $this->addError('reason', $e->getMessage());

            return;
        }

        if (! $result->isApplied() || ! $result->knowhow) {
            $this->previewData = [
                'status' => $result->status,
                'valid' => $result->isValid(),
                'errors' => $result->allErrors(),
                'warnings' => $result->allWarnings(),
                'action' => $result->diff?->action,
                'knowhow_id' => $result->diff?->knowhowId,
                'source_id' => $result->diff?->sourceId,
                'field_changes' => $result->diff?->fieldChanges ?? [],
                'needs_reembed' => $result->diff?->needsReembed ?? false,
                'concepts' => $result->diff?->conceptsToAdd ?? [],
                'relations' => $result->diff?->relationsToSync ?? [],
                'has_changes' => $result->diff?->hasChanges() ?? false,
            ];

            return;
        }

        $this->appliedResult = [
            'knowhow_id' => $result->knowhow->id,
            'title' => (string) $result->knowhow->title,
            'reembedded' => $result->reembedded,
            'trace_ids' => array_map(static fn ($t): int => $t->id, $result->traces),
            'warnings' => $result->allWarnings(),
        ];
        $this->previewData = null;
        $this->reason = '';
    }
};
?>

<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-semibold">OKF 取り込み（検証・同期）</h1>
        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
            編集した OKF v0.3 ファイル（<code>.okf.md</code>）を検証し、差分を確認してから PostgreSQL（正本）へ反映します。すべての反映は判断の記録（<code>okf.import</code>）として残ります。
        </p>
    </header>

    @if ($appliedResult)
        <section class="rounded-xl border border-emerald-200 bg-emerald-50 p-5 text-sm text-emerald-900 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200">
            <p class="font-semibold">
                DB へ反映しました:
                <a href="{{ route('knowhows.show', $appliedResult['knowhow_id']) }}" wire:navigate class="underline">
                    #{{ $appliedResult['knowhow_id'] }} {{ $appliedResult['title'] }}
                </a>
            </p>
            <p class="mt-1 text-xs">
                記録された判断 ID: {{ implode(', ', array_map(fn ($id) => '#'.$id, $appliedResult['trace_ids'])) }}
                @if ($appliedResult['reembedded']) · Embedding を再生成しました @endif
            </p>
            @foreach ($appliedResult['warnings'] as $warning)
                <p class="mt-1 text-xs text-amber-800 dark:text-amber-300">注意: {{ $warning }}</p>
            @endforeach
        </section>
    @endif

    <section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <div>
            <label class="block text-sm font-medium">OKF ファイルを選択（任意）</label>
            <input type="file" wire:model="upload" accept=".md,.txt" class="mt-1 block text-sm text-zinc-600 dark:text-zinc-400">
            @error('upload') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="block text-sm font-medium">OKF 本文（YAML frontmatter + Markdown）</label>
            <textarea wire:model="markdown" rows="14" placeholder="---&#10;okf: &quot;0.3&quot;&#10;type: knowhow&#10;..."
                      class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 font-mono text-xs dark:border-zinc-700 dark:bg-zinc-950"></textarea>
            @error('markdown') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>

        <div class="flex flex-wrap items-center gap-6 text-sm">
            <label class="inline-flex items-center gap-2">
                <input type="checkbox" wire:model="allowCreate">
                <span>ID 未指定時に新規ノウハウとして作成を許可（<code>--allow-create</code>）</span>
            </label>
            <label class="inline-flex items-center gap-2">
                <input type="checkbox" wire:model="force">
                <span><code>updated_at</code> の競合を上書き許可（<code>--force</code>）</span>
            </label>
        </div>

        <button type="button" wire:click="preview" wire:loading.attr="disabled" wire:target="preview"
                class="rounded-lg bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
            検証して差分を確認
        </button>
    </section>

    @if ($previewData)
        <section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-6 text-sm dark:border-zinc-800 dark:bg-zinc-900">
            <h2 class="text-lg font-semibold">検証・差分プレビュー</h2>

            @if (! empty($previewData['errors']))
                <div class="rounded-lg bg-red-50 p-4 text-red-800 dark:bg-red-950 dark:text-red-300">
                    <p class="font-semibold">エラー（修正するまで取り込めません）</p>
                    <ul class="mt-1 list-disc space-y-1 pl-5">
                        @foreach ($previewData['errors'] as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if (! empty($previewData['warnings']))
                <div class="rounded-lg bg-amber-50 p-4 text-amber-900 dark:bg-amber-950 dark:text-amber-300">
                    <p class="font-semibold">注意</p>
                    <ul class="mt-1 list-disc space-y-1 pl-5">
                        @foreach ($previewData['warnings'] as $warning)
                            <li>{{ $warning }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($previewData['valid'] && $previewData['status'] === 'unchanged')
                <p class="text-zinc-600 dark:text-zinc-400">DB の内容と差分がありません（反映不要）。</p>
            @elseif ($previewData['valid'] && $previewData['status'] === 'preview')
                <div class="space-y-3">
                    <p>
                        操作:
                        <strong>{{ $previewData['action'] === 'create' ? '新規作成' : '既存ノウハウ #'.$previewData['knowhow_id'].' を更新' }}</strong>
                        @if ($previewData['needs_reembed'])
                            <span class="ml-2 rounded bg-sky-100 px-2 py-0.5 text-xs text-sky-800 dark:bg-sky-950 dark:text-sky-300">Embedding 再生成あり</span>
                        @endif
                    </p>

                    @if (! empty($previewData['field_changes']))
                        <div class="overflow-x-auto">
                            <table class="w-full border-collapse text-left text-xs">
                                <thead>
                                    <tr class="border-b border-zinc-200 dark:border-zinc-800">
                                        <th class="py-1.5 pr-3">項目</th>
                                        <th class="py-1.5 pr-3">変更前（DB）</th>
                                        <th class="py-1.5">変更後（OKF）</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                    @foreach ($previewData['field_changes'] as $field => $change)
                                        <tr>
                                            <td class="py-2 pr-3 font-mono font-medium">{{ $field }}</td>
                                            <td class="py-2 pr-3 text-zinc-500">{{ is_array($change['before']) ? implode(', ', $change['before']) : ($change['before'] ?? '—') }}</td>
                                            <td class="py-2 text-zinc-900 dark:text-zinc-100">{{ is_array($change['after']) ? implode(', ', $change['after']) : ($change['after'] ?? '—') }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif

                    @if (! empty($previewData['concepts']))
                        <div>
                            <p class="font-medium">追加される概念エッジ</p>
                            <ul class="mt-1 list-disc pl-5 text-xs">
                                @foreach ($previewData['concepts'] as $c)
                                    <li>{{ $c['name'] }}（{{ $c['kind'] }} / <code>{{ $c['relation'] }}</code>）</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if (! empty($previewData['relations']))
                        <div>
                            <p class="font-medium">ノウハウ間の関係</p>
                            <ul class="mt-1 space-y-1 text-xs">
                                @foreach ($previewData['relations'] as $rel)
                                    @php
                                        $badge = match ($rel['disposition']) {
                                            'apply' => '適用',
                                            'needs_review' => 'レビュー待ちへ',
                                            'propose_relation' => '新語彙として提案',
                                            default => '既存（変更なし）',
                                        };
                                    @endphp
                                    <li>
                                        <span class="rounded bg-zinc-100 px-1.5 py-0.5 dark:bg-zinc-800">{{ $badge }}</span>
                                        <code>{{ $rel['relation'] }}</code> ({{ $rel['direction'] }}) → #{{ $rel['target_id'] }} {{ $rel['target_title'] }}
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>

                <div class="space-y-3 border-t border-zinc-200 pt-4 dark:border-zinc-800">
                    <div>
                        <label class="block text-sm font-medium">変更理由（{{ OkfImporter::MIN_REASON_CHARS }} 字以上・必須）</label>
                        <textarea wire:model="reason" rows="2" placeholder="なぜこの変更を DB に反映するか"
                                  class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"></textarea>
                        @error('reason') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <button type="button" wire:click="apply" wire:loading.attr="disabled" wire:target="apply"
                            class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-500 disabled:opacity-50">
                        DB へ反映する
                    </button>
                </div>
            @endif
        </section>
    @endif
</div>
