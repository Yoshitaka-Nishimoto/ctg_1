<?php

use App\Services\Okf\OkfExporter;
use App\Services\Okf\OkfImporter;
use Illuminate\Support\Facades\File;
use Livewire\Attributes\Computed;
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

    /** all | changed | unchanged */
    public string $listFilter = 'all';

    public ?string $selectedFile = null;

    public ?string $syncNotice = null;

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
        $this->selectedFile = null;
        $this->previewData = null;
        $this->appliedResult = null;
    }

    public function updatedForce(): void
    {
        unset($this->localFiles);
    }

    public function updatedAllowCreate(): void
    {
        unset($this->localFiles);
    }

    public function refreshList(): void
    {
        $this->syncNotice = null;
        unset($this->localFiles);
    }

    /** Re-export active know-hows from PostgreSQL and remove stale/merged leftover files (D-0046). */
    public function syncFromDb(): void
    {
        $exporter = app(OkfExporter::class);
        $result = $exporter->exportAll();

        $knowhowDir = $exporter->baseDirectory().DIRECTORY_SEPARATOR.'knowhows';
        $exportedSet = array_flip(array_map('realpath', $result['files']));
        $removed = 0;

        if (File::isDirectory($knowhowDir)) {
            foreach (File::files($knowhowDir) as $file) {
                if (! str_ends_with($file->getFilename(), '.okf.md')) {
                    continue;
                }
                $real = realpath($file->getPathname());
                if ($real !== false && ! isset($exportedSet[$real])) {
                    File::delete($real);
                    $removed++;
                }
            }
        }

        $this->previewData = null;
        $this->selectedFile = null;
        $this->syncNotice = sprintf(
            'DB の最新状態で OKF を再出力しました（出典 %d 件・ノウハウ %d 件%s）。',
            $result['sources'],
            $result['knowhows'],
            $removed > 0 ? "・統合済み等の古いファイル {$removed} 件を削除" : '',
        );
        unset($this->localFiles);
    }

    /** Load one local knowhow-*.okf.md file and immediately open its validation & diff preview (D-0046). */
    public function selectLocalFile(string $filename): void
    {
        $this->resetErrorBag();
        $this->appliedResult = null;

        $path = $this->resolveLocalKnowhowPath($filename);
        if ($path === null) {
            $this->addError('markdown', '指定された OKF ファイルが見つかりません。');

            return;
        }

        $this->selectedFile = basename($path);
        $this->markdown = (string) file_get_contents($path);
        $this->preview();
    }

    public function preview(): void
    {
        $this->resetErrorBag();
        $this->appliedResult = null;

        if (trim($this->markdown) === '') {
            $this->addError('markdown', 'OKF ファイルを選択するか、内容を貼り付けてください。');

            return;
        }

        $sourcePath = $this->selectedFile ?: ($this->upload?->getClientOriginalName() ?: 'web-paste.okf.md');

        $result = app(OkfImporter::class)->inspectString(
            markdown: $this->markdown,
            actorType: 'human',
            allowCreate: $this->allowCreate,
            force: $this->force,
            sourcePath: $sourcePath,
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

        $sourcePath = $this->selectedFile ?: ($this->upload?->getClientOriginalName() ?: 'web-paste.okf.md');

        try {
            $result = app(OkfImporter::class)->importString(
                markdown: $this->markdown,
                reason: $this->reason,
                actorType: 'human',
                actorId: (string) auth()->id(),
                allowCreate: $this->allowCreate,
                force: $this->force,
                sourcePath: $sourcePath,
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
        unset($this->localFiles);
    }

    /**
     * Scan exported OKF know-how files under storage/app/private/okf/knowhows/ and report diff status (D-0046).
     *
     * @return array{
     *     dir: string,
     *     counts: array{all: int, diff: int, error: int, unchanged: int},
     *     items: list<array{filename: string, knowhow_id: ?int, title: string, state: 'diff'|'unchanged'|'error', summary: string}>
     * }
     */
    #[Computed]
    public function localFiles(): array
    {
        $dir = app(OkfExporter::class)->baseDirectory().DIRECTORY_SEPARATOR.'knowhows';
        $counts = ['all' => 0, 'diff' => 0, 'error' => 0, 'unchanged' => 0];

        if (! File::isDirectory($dir)) {
            return ['dir' => $dir, 'counts' => $counts, 'items' => []];
        }

        $paths = [];
        foreach (File::files($dir) as $file) {
            if (str_ends_with($file->getFilename(), '.okf.md')) {
                $paths[] = $file->getPathname();
            }
        }
        natsort($paths);

        $importer = app(OkfImporter::class);
        $items = [];

        foreach ($paths as $path) {
            $filename = basename($path);
            $res = $importer->inspectFile($path, 'human', $this->allowCreate, $this->force);

            $knowhowId = $res->document?->knowhowId();
            $title = $res->document?->resolvedTitle() ?: $filename;

            if (! $res->isValid()) {
                $state = 'error';
                $summary = $res->allErrors()[0] ?? '検証エラー';
                $counts['error']++;
            } elseif ($res->status === 'unchanged') {
                $state = 'unchanged';
                $summary = '差分なし';
                $counts['unchanged']++;
            } else {
                $state = 'diff';
                $parts = [];
                $fieldCount = count($res->diff?->fieldChanges ?? []);
                $conceptCount = count($res->diff?->conceptsToAdd ?? []);
                $relCount = count(array_filter(
                    $res->diff?->relationsToSync ?? [],
                    static fn (array $r): bool => $r['disposition'] !== 'already_exists'
                ));
                if ($fieldCount > 0) {
                    $parts[] = "項目 {$fieldCount} 件";
                }
                if ($conceptCount > 0) {
                    $parts[] = "概念 +{$conceptCount}";
                }
                if ($relCount > 0) {
                    $parts[] = "関係 {$relCount} 件";
                }
                $summary = $parts === [] ? '変更あり' : implode(' / ', $parts);
                $counts['diff']++;
            }

            $counts['all']++;
            $items[] = [
                'filename' => $filename,
                'knowhow_id' => $knowhowId,
                'title' => $title,
                'state' => $state,
                'summary' => $summary,
            ];
        }

        return ['dir' => $dir, 'counts' => $counts, 'items' => $items];
    }

    /** @return list<array{filename: string, knowhow_id: ?int, title: string, state: 'diff'|'unchanged'|'error', summary: string}> */
    #[Computed]
    public function filteredLocalFiles(): array
    {
        $items = $this->localFiles['items'];

        return match ($this->listFilter) {
            'changed' => array_values(array_filter($items, static fn (array $i): bool => $i['state'] !== 'unchanged')),
            'unchanged' => array_values(array_filter($items, static fn (array $i): bool => $i['state'] === 'unchanged')),
            default => $items,
        };
    }

    private function resolveLocalKnowhowPath(string $filename): ?string
    {
        $safe = basename($filename);
        if ($safe === '' || $safe !== $filename || ! str_ends_with($safe, '.okf.md')) {
            return null;
        }

        $dir = realpath(app(OkfExporter::class)->baseDirectory().DIRECTORY_SEPARATOR.'knowhows');
        if ($dir === false) {
            return null;
        }

        $candidate = realpath($dir.DIRECTORY_SEPARATOR.$safe);
        if ($candidate === false || ! str_starts_with($candidate, $dir.DIRECTORY_SEPARATOR) || ! is_file($candidate)) {
            return null;
        }

        return $candidate;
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

    @php $local = $this->localFiles; @endphp
    <section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="text-lg font-semibold">出力済み OKF ノウハウ一覧（差分チェック）</h2>
                <p class="mt-0.5 font-mono text-xs text-zinc-500">{{ $local['dir'] }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <span class="rounded-full bg-zinc-100 px-2.5 py-1 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">全 {{ $local['counts']['all'] }} 件</span>
                <span class="rounded-full bg-sky-100 px-2.5 py-1 font-medium text-sky-800 dark:bg-sky-950 dark:text-sky-300">差分あり {{ $local['counts']['diff'] }} 件</span>
                @if ($local['counts']['error'] > 0)
                    <span class="rounded-full bg-red-100 px-2.5 py-1 font-medium text-red-800 dark:bg-red-950 dark:text-red-300">競合・エラー {{ $local['counts']['error'] }} 件</span>
                @endif
                <span class="rounded-full bg-zinc-100 px-2.5 py-1 text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400">差分なし {{ $local['counts']['unchanged'] }} 件</span>
                <button type="button" wire:click="syncFromDb" wire:loading.attr="disabled" wire:target="syncFromDb"
                        class="rounded-lg bg-zinc-900 px-2.5 py-1 text-xs font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
                    <span wire:loading.remove wire:target="syncFromDb">DB → OKF 再出力（最新化）</span>
                    <span wire:loading wire:target="syncFromDb">再出力中…</span>
                </button>
                <button type="button" wire:click="refreshList" wire:loading.attr="disabled" wire:target="refreshList"
                        class="rounded-lg border border-zinc-300 bg-white px-2.5 py-1 text-xs font-medium text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
                    再スキャン
                </button>
            </div>
        </div>

        @if ($syncNotice)
            <p class="rounded-lg bg-emerald-50 px-3 py-2 text-xs text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">{{ $syncNotice }}</p>
        @endif

        @if ($local['counts']['all'] === 0)
            <p class="text-sm text-zinc-500"><code>knowhows/*.okf.md</code> がまだ出力されていません。<code>./vendor/bin/sail artisan ctg:export-okf --all</code> で出力するとここに一覧表示されます。</p>
        @else
            <div class="flex flex-wrap items-center gap-2 text-xs">
                @foreach (['all' => 'すべて', 'changed' => '差分あり・エラーのみ', 'unchanged' => '差分なしのみ'] as $key => $label)
                    <button type="button" wire:click="$set('listFilter', '{{ $key }}')"
                            @class([
                                'rounded-lg px-3 py-1.5 font-medium',
                                'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' => $listFilter === $key,
                                'border border-zinc-300 bg-white text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800' => $listFilter !== $key,
                            ])>
                        {{ $label }}
                    </button>
                @endforeach
            </div>

            @if ($this->filteredLocalFiles === [])
                <p class="text-sm text-zinc-500">該当するファイルはありません。</p>
            @else
                <div class="max-h-96 overflow-y-auto rounded-lg border border-zinc-200 dark:border-zinc-800">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead class="sticky top-0 bg-zinc-50 text-zinc-500 dark:bg-zinc-950">
                            <tr class="border-b border-zinc-200 dark:border-zinc-800">
                                <th class="px-3 py-2 font-medium">ファイル</th>
                                <th class="px-3 py-2 font-medium">タイトル</th>
                                <th class="px-3 py-2 font-medium">差分</th>
                                <th class="px-3 py-2 text-right font-medium">操作</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @foreach ($this->filteredLocalFiles as $item)
                                @php
                                    $isSelected = $selectedFile === $item['filename'];
                                @endphp
                                <tr wire:key="local-{{ $item['filename'] }}" @class(['bg-sky-50/70 dark:bg-sky-950/30' => $isSelected])>
                                    <td class="whitespace-nowrap px-3 py-2 font-mono text-zinc-700 dark:text-zinc-300">{{ $item['filename'] }}</td>
                                    <td class="px-3 py-2 text-zinc-800 dark:text-zinc-200">
                                        @if ($item['knowhow_id'])
                                            <a href="{{ route('knowhows.show', $item['knowhow_id']) }}" wire:navigate class="hover:underline">{{ $item['title'] }}</a>
                                        @else
                                            {{ $item['title'] }}
                                        @endif
                                    </td>
                                    <td class="px-3 py-2">
                                        @if ($item['state'] === 'diff')
                                            <span class="rounded bg-sky-100 px-1.5 py-0.5 font-medium text-sky-800 dark:bg-sky-950 dark:text-sky-300">有り</span>
                                            <span class="ml-1 text-zinc-600 dark:text-zinc-400">{{ $item['summary'] }}</span>
                                        @elseif ($item['state'] === 'error')
                                            <span class="rounded bg-red-100 px-1.5 py-0.5 font-medium text-red-800 dark:bg-red-950 dark:text-red-300">競合・エラー</span>
                                            <span class="ml-1 text-red-700 dark:text-red-400">{{ \Illuminate\Support\Str::limit($item['summary'], 60) }}</span>
                                        @else
                                            <span class="rounded bg-zinc-100 px-1.5 py-0.5 text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400">無し</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right">
                                        @if ($item['state'] !== 'unchanged')
                                            <button type="button" wire:click="selectLocalFile('{{ $item['filename'] }}')"
                                                    class="rounded-md bg-zinc-900 px-2.5 py-1 text-xs font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900">
                                                確認・反映
                                            </button>
                                        @else
                                            <button type="button" wire:click="selectLocalFile('{{ $item['filename'] }}')"
                                                    class="rounded-md border border-zinc-300 px-2.5 py-1 text-xs text-zinc-600 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-400 dark:hover:bg-zinc-800">
                                                確認
                                            </button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
    </section>

    @if ($previewData)
        <section class="space-y-4 rounded-xl border-2 border-sky-200 bg-white p-6 text-sm dark:border-sky-900 dark:bg-zinc-900">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="text-lg font-semibold">
                    検証・差分プレビュー
                    @if ($selectedFile)
                        <span class="ml-2 font-mono text-sm font-normal text-sky-700 dark:text-sky-400">{{ $selectedFile }}</span>
                    @endif
                </h2>
                <button type="button" wire:click="$set('previewData', null)" class="text-xs text-zinc-500 hover:underline">閉じる</button>
            </div>

            @if (! empty($previewData['errors']))
                <div class="rounded-lg bg-red-50 p-4 text-red-800 dark:bg-red-950 dark:text-red-300">
                    <p class="font-semibold">エラー（修正するまで取り込めません）</p>
                    <ul class="mt-1 list-disc space-y-1 pl-5">
                        @foreach ($previewData['errors'] as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                    <p class="mt-2 text-xs text-red-700 dark:text-red-400">
                        ※再分析などで DB 側が最新になっている場合は、上の「DB → OKF 再出力（最新化）」を押すと OKF 側を DB に揃えられます。
                    </p>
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

    <section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <div>
            <label class="block text-sm font-medium">OKF ファイルを選択（任意）</label>
            <input type="file" wire:model="upload" accept=".md,.txt" class="mt-1 block text-sm text-zinc-600 dark:text-zinc-400">
            @error('upload') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>

        <div>
            <div class="flex items-center justify-between">
                <label class="block text-sm font-medium">OKF 本文（YAML frontmatter + Markdown）</label>
                @if ($selectedFile)
                    <span class="font-mono text-xs text-sky-700 dark:text-sky-400">選択中: {{ $selectedFile }}</span>
                @endif
            </div>
            <textarea wire:model="markdown" rows="14" placeholder="---&#10;okf: &quot;0.3&quot;&#10;type: knowhow&#10;..."
                      class="mt-1 w-full rounded-lg border border-zinc-300 px-3 py-2 font-mono text-xs dark:border-zinc-700 dark:bg-zinc-950"></textarea>
            @error('markdown') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>

        <div class="flex flex-wrap items-center gap-6 text-sm">
            <label class="inline-flex items-center gap-2">
                <input type="checkbox" wire:model.live="allowCreate">
                <span>ID 未指定時に新規ノウハウとして作成を許可（<code>--allow-create</code>）</span>
            </label>
            <label class="inline-flex items-center gap-2">
                <input type="checkbox" wire:model.live="force">
                <span><code>updated_at</code> の競合を上書き許可（<code>--force</code>）</span>
            </label>
        </div>

        <button type="button" wire:click="preview" wire:loading.attr="disabled" wire:target="preview"
                class="rounded-lg bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
            検証して差分を確認
        </button>
    </section>
</div>
