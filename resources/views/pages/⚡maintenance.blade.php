<?php

use App\Models\Concept;
use App\Models\GraphEdge;
use App\Models\Knowhow;
use App\Models\RelationType;
use App\Models\ResearchTheme;
use App\Models\Source;
use App\Models\Summary;
use App\Services\Ai\AiModelSettings;
use App\Services\Docs\MindmapGenerator;
use App\Services\Okf\OkfExporter;
use App\Services\Okf\OkfImporter;
use App\Services\Tunnel\LineTunnelNotifier;
use App\Services\Tunnel\TunnelManager;
use App\Services\Tunnel\TunnelUrlNotifier;
use App\Support\Display;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('メンテナンス')] class extends Component
{
    public const TABS = [
        'concepts' => '概念',
        'architecture' => '機構',
        'master' => 'マスター',
        'okf' => 'OKF',
        'settings' => '設定',
    ];

    #[Url]
    public string $tab = 'concepts';

    public string $conceptQuery = '';

    public string $conceptKind = 'all';

    public ?int $expandedConceptId = null;

    public string $mindmapVersion = '';

    public ?string $notice = null;

    public function mount(): void
    {
        $path = base_path('docs/ctg1_mindmap.html');
        $this->mindmapVersion = File::isFile($path) ? (string) File::lastModified($path) : (string) time();
    }

    public function setTab(string $tab): void
    {
        $this->tab = array_key_exists($tab, self::TABS) ? $tab : 'concepts';
    }

    public function toggleConceptEdges(int $conceptId): void
    {
        $this->expandedConceptId = $this->expandedConceptId === $conceptId ? null : $conceptId;
        unset($this->expandedConceptEdges);
    }

    public function jumpToConcept(int $conceptId): void
    {
        $concept = Concept::find($conceptId);
        if (! $concept) {
            return;
        }

        $this->conceptKind = 'all';
        $this->conceptQuery = $concept->name;
        $this->expandedConceptId = $concept->id;
        unset($this->concepts, $this->expandedConceptEdges);
    }

    public function updatedTab(string $value): void
    {
        if (! array_key_exists($value, self::TABS)) {
            $this->tab = 'concepts';
        }
    }

    public function refreshMindmap(): void
    {
        $result = app(MindmapGenerator::class)->generate();
        $this->mindmapVersion = (string) time();
        $this->notice = sprintf('マインドマップを最新コードから更新しました（%d ノード）。', $result['nodes']);
        unset($this->mindmapInfo);
    }

    public function startCloudflared(): void
    {
        $this->resetErrorBag('tunnel');
        $this->notice = null;

        try {
            $status = app(TunnelManager::class)->start();
            $this->notice = $status['url']
                ? "cloudflared を起動しました: {$status['url']}"
                : 'cloudflared を起動しました（URL 発行待ちです。数秒後に「状態を再確認」を押してください）。';
        } catch (Throwable $e) {
            $this->addError('tunnel', $e->getMessage());
        }

        unset($this->tunnelStatus);
    }

    public function stopCloudflared(): void
    {
        $this->resetErrorBag('tunnel');
        app(TunnelManager::class)->stop();
        $this->notice = 'cloudflared を停止しました。';
        unset($this->tunnelStatus);
    }

    public function refreshTunnelStatus(): void
    {
        $this->resetErrorBag('tunnel');
        unset($this->tunnelStatus, $this->mailDiagnostics, $this->lineDiagnostics);
    }

    public function sendTunnelUrlEmail(): void
    {
        $this->resetErrorBag('tunnel');
        $this->notice = null;

        try {
            $result = app(TunnelUrlNotifier::class)->send();
            $this->notice = "公開 URL をメール送信しました（宛先: {$result['to']}）。";
        } catch (Throwable $e) {
            $this->addError('tunnel', $e->getMessage());
        }
    }

    public function sendTunnelUrlLine(): void
    {
        $this->resetErrorBag('tunnel');
        $this->notice = null;

        try {
            $result = app(LineTunnelNotifier::class)->send();
            $this->notice = "公開 URL を LINE 公式アカウントからプッシュ通知しました（{$result['url']}）。";
        } catch (Throwable $e) {
            $this->addError('tunnel', $e->getMessage());
        }
    }

    #[Computed]
    public function tunnelStatus(): array
    {
        return app(TunnelManager::class)->status();
    }

    #[Computed]
    public function mailDiagnostics(): array
    {
        return app(TunnelUrlNotifier::class)->diagnoseMailConfig();
    }

    #[Computed]
    public function lineDiagnostics(): array
    {
        return app(LineTunnelNotifier::class)->diagnoseLineConfig();
    }

    #[Computed]
    public function mindmapInfo(): array
    {
        $path = base_path('docs/ctg1_mindmap.html');
        $exists = File::isFile($path);

        return [
            'exists' => $exists,
            'path' => 'docs/ctg1_mindmap.html',
            'updated_at' => $exists ? Display::datetime(Carbon::createFromTimestamp(File::lastModified($path))) : null,
        ];
    }

    #[Computed]
    public function conceptCounts(): array
    {
        $byKind = Concept::query()
            ->selectRaw('kind, count(*) as cnt')
            ->groupBy('kind')
            ->pluck('cnt', 'kind')
            ->all();

        return [
            'total' => array_sum($byKind),
            'by_kind' => $byKind,
        ];
    }

    #[Computed]
    public function concepts()
    {
        $q = trim($this->conceptQuery);

        return Concept::query()
            ->withCount([
                'outgoingEdges as outgoing_edges_count' => fn ($query) => $query->where('status', 'active'),
                'incomingEdges as incoming_edges_count' => fn ($query) => $query->where('status', 'active'),
            ])
            ->when(
                $this->conceptKind !== 'all' && in_array($this->conceptKind, Concept::KINDS, true),
                fn ($query) => $query->where('kind', $this->conceptKind),
            )
            ->when($q !== '', function ($query) use ($q) {
                $like = '%'.addcslashes($q, '%_\\').'%';
                $query->where(fn ($w) => $w->where('name', 'ilike', $like)->orWhere('description', 'ilike', $like));
            })
            ->orderByDesc('incoming_edges_count')
            ->orderByDesc('outgoing_edges_count')
            ->orderBy('name')
            ->limit(100)
            ->get();
    }

    /**
     * Active edges connected to the currently expanded concept row.
     *
     * @return list<array{
     *     id: int,
     *     arrow: string,
     *     relation_label: string,
     *     relation_key: string,
     *     target_type_label: string,
     *     target_label: string,
     *     target_url: ?string,
     *     target_concept_id: ?int
     * }>
     */
    #[Computed]
    public function expandedConceptEdges(): array
    {
        if ($this->expandedConceptId === null) {
            return [];
        }

        $cid = $this->expandedConceptId;

        $edges = GraphEdge::query()
            ->active()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('from_type', 'concept')->where('from_id', $cid))
                ->orWhere(fn ($q) => $q->where('to_type', 'concept')->where('to_id', $cid)))
            ->with(['from', 'to', 'relationType'])
            ->orderBy('id')
            ->get();

        return $edges->map(function (GraphEdge $edge) use ($cid): array {
            $outgoing = $edge->from_type === 'concept' && (int) $edge->from_id === $cid;
            $other = $outgoing ? $edge->to : $edge->from;
            $directed = (bool) ($edge->relationType?->directed ?? true);

            $targetTypeLabel = match (true) {
                $other instanceof Knowhow => 'ノウハウ',
                $other instanceof Source => '出典',
                $other instanceof Summary => '要約',
                $other instanceof Concept => '概念',
                default => $outgoing ? $edge->to_type : $edge->from_type,
            };

            $targetLabel = match (true) {
                $other instanceof Knowhow => (string) $other->title,
                $other instanceof Source => $other->label(),
                $other instanceof Summary => (string) ($other->tldr ?: "要約 #{$other->id}"),
                $other instanceof Concept => (string) $other->name,
                default => '#'.($outgoing ? $edge->to_id : $edge->from_id),
            };

            $targetUrl = match (true) {
                $other instanceof Knowhow => route('knowhows.show', $other),
                $other instanceof Source => route('sources.show', $other),
                $other instanceof Summary => route('sources.show', $other->source_id),
                default => null,
            };

            return [
                'id' => $edge->id,
                'arrow' => $directed ? ($outgoing ? '→' : '←') : '↔',
                'relation_label' => (string) ($edge->relationType?->label_ja ?? $edge->relation),
                'relation_key' => (string) $edge->relation,
                'target_type_label' => $targetTypeLabel,
                'target_label' => $targetLabel,
                'target_url' => $targetUrl,
                'target_concept_id' => $other instanceof Concept ? $other->id : null,
            ];
        })->all();
    }

    #[Computed]
    public function masterSummary(): array
    {
        $relationCounts = RelationType::query()
            ->selectRaw('status, count(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->all();

        return [
            'relations' => $relationCounts,
            'genres' => Source::GENRES,
            'theme_statuses' => ResearchTheme::STATUSES,
            'stale_days' => (array) config('ctg.quality.category_stale_days', []),
            'summary_model' => app(AiModelSettings::class)->summaryModel(),
            'prompt_version' => (string) config('ctg.prompt_version'),
        ];
    }

    #[Computed]
    public function okfSummary(): array
    {
        $dir = app(OkfExporter::class)->baseDirectory();
        $knowhowDir = $dir.DIRECTORY_SEPARATOR.'knowhows';
        $sourceDir = $dir.DIRECTORY_SEPARATOR.'sources';

        $countFiles = static fn (string $path): int => File::isDirectory($path)
            ? count(array_filter(File::files($path), static fn ($f) => str_ends_with($f->getFilename(), '.okf.md')))
            : 0;

        $diffCount = 0;
        $errorCount = 0;
        $unchangedCount = 0;
        $reembedCount = 0;
        $exportedIds = [];

        if (File::isDirectory($knowhowDir)) {
            $importer = app(OkfImporter::class);

            foreach (File::files($knowhowDir) as $file) {
                if (! str_ends_with($file->getFilename(), '.okf.md')) {
                    continue;
                }

                $res = $importer->inspectFile($file->getPathname(), 'human', false, false);
                $kid = $res->document?->knowhowId();
                if ($kid !== null) {
                    $exportedIds[$kid] = true;
                }

                if (! $res->isValid()) {
                    $errorCount++;
                } elseif ($res->status === 'unchanged') {
                    $unchangedCount++;
                } else {
                    $diffCount++;
                    if ($res->diff?->needsReembed) {
                        $reembedCount++;
                    }
                }
            }
        }

        $activeDbCount = Knowhow::query()->where('status', 'active')->count();
        $unexportedCount = max(0, $activeDbCount - count($exportedIds));

        return [
            'base_dir' => $dir,
            'knowhow_files' => $diffCount + $errorCount + $unchangedCount,
            'source_files' => $countFiles($sourceDir),
            'format_version' => (string) config('ctg.okf.format_version', '0.3'),
            'diff_count' => $diffCount,
            'error_count' => $errorCount,
            'unchanged_count' => $unchangedCount,
            'reembed_count' => $reembedCount,
            'unexported_count' => $unexportedCount,
            'badge_count' => $diffCount + $errorCount,
        ];
    }
};
?>

<div class="space-y-6">
    <header>
        @php $okfBadge = $this->okfSummary; @endphp
        <span class="flex flex-wrap items-center gap-2 border-b border-zinc-200 pb-3 dark:border-zinc-800">
        メンテナンス
        @foreach (self::TABS as $key => $label)
            <button type="button" wire:click="setTab('{{ $key }}')"
                    @if ($key === 'okf' && $okfBadge['badge_count'] > 0)
                        title="OKF と pgvector(DB) の差分: 変更 {{ $okfBadge['diff_count'] }} 件 / 競合・エラー {{ $okfBadge['error_count'] }} 件（要再埋め込み {{ $okfBadge['reembed_count'] }} 件）"
                    @endif
                    @class([
                        'inline-flex items-center rounded-lg px-4 py-2 text-sm font-medium transition',
                        'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' => $tab === $key,
                        'border border-zinc-300 bg-white text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800' => $tab !== $key,
                    ])>
                <span>{{ $label }}</span>
                @if ($key === 'okf' && $okfBadge['badge_count'] > 0)
                    <span @class([
                        'ml-1.5 rounded-full px-1.5 py-0.5 text-xs font-semibold leading-none text-white',
                        'bg-rose-600' => $okfBadge['error_count'] > 0,
                        'bg-amber-500' => $okfBadge['error_count'] === 0,
                    ])>{{ $okfBadge['badge_count'] }}</span>
                @endif
            </button>
        @endforeach
        </span>
              <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
            概念ノード・機構（マインドマップ）・マスター設定・OKF 同期の管理メニューです。
        </p>

          {{-- 詳細メニュータブ（概念・機構・マスター・OKF） --}}
  
      
    </header>
  
    @if ($notice)
        <p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">{{ $notice }}</p>
    @endif



    {{-- 1. 概念 --}}
    @if ($tab === 'concepts')
        <section class="space-y-4">
            @php $cc = $this->conceptCounts; @endphp
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-lg font-semibold">概念マスター（{{ $cc['total'] }} 件）</h2>
                    <p class="text-xs text-zinc-500">グラフ上の概念・ツール・人物・組織・手法ノードの一覧です。</p>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <select wire:model.live="conceptKind" class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs dark:border-zinc-700 dark:bg-zinc-900">
                        <option value="all">種別: すべて ({{ $cc['total'] }})</option>
                        @foreach (Concept::KINDS as $kind)
                            <option value="{{ $kind }}">{{ $kind }} ({{ $cc['by_kind'][$kind] ?? 0 }})</option>
                        @endforeach
                    </select>
                    <input type="text" wire:model.live.debounce.300ms="conceptQuery" placeholder="概念名・説明で検索..."
                           class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs dark:border-zinc-700 dark:bg-zinc-900" />
                </div>
            </div>

            @if ($this->concepts->isEmpty())
                <p class="rounded-xl border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-500 dark:border-zinc-700">
                    該当する概念ノードがありません。
                </p>
            @else
                <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
                    <table class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-800">
                        <thead class="bg-zinc-50 text-left text-xs text-zinc-500 dark:bg-zinc-950">
                            <tr>
                                <th class="px-3 py-2.5">名前</th>
                                <th class="px-3 py-2.5">種別</th>
                                <th class="px-3 py-2.5">説明</th>
                                <th class="px-3 py-2.5 text-right">エッジ数</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @foreach ($this->concepts as $c)
                                @php
                                    $edgeTotal = $c->incoming_edges_count + $c->outgoing_edges_count;
                                    $isExpanded = $expandedConceptId === $c->id;
                                @endphp
                                <tr wire:key="concept-row-{{ $c->id }}" @class(['bg-zinc-50/60 dark:bg-zinc-800/40' => $isExpanded])>
                                    <td class="px-3 py-2 font-medium">
                                        {{ $c->name }}
                                        <span class="block font-mono text-[11px] text-zinc-400">{{ $c->normalized_name }}</span>
                                    </td>
                                    <td class="px-3 py-2">
                                        <span class="rounded bg-zinc-100 px-2 py-0.5 text-xs text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">{{ $c->kind }}</span>
                                    </td>
                                    <td class="px-3 py-2 text-xs text-zinc-600 dark:text-zinc-400">{{ $c->description ?: '—' }}</td>
                                    <td class="px-3 py-2 text-right font-mono text-xs">
                                        @if ($edgeTotal > 0)
                                            <button type="button"
                                                    wire:click="toggleConceptEdges({{ $c->id }})"
                                                    wire:loading.attr="disabled"
                                                    wire:target="toggleConceptEdges({{ $c->id }})"
                                                    class="inline-flex items-center gap-1 rounded-md border border-zinc-200 bg-white px-2 py-0.5 font-mono text-xs font-medium text-sky-700 transition hover:border-sky-300 hover:bg-sky-50 disabled:pointer-events-none disabled:cursor-wait disabled:opacity-60 dark:border-zinc-700 dark:bg-zinc-900 dark:text-sky-400 dark:hover:border-sky-700 dark:hover:bg-sky-950/40">
                                                <span>{{ $edgeTotal }}</span>
                                                <span wire:loading.remove wire:target="toggleConceptEdges({{ $c->id }})" class="text-[10px]">{{ $isExpanded ? '▾' : '▸' }}</span>
                                                <svg wire:loading.inline-block wire:target="toggleConceptEdges({{ $c->id }})" class="h-3 w-3 animate-spin text-sky-600 dark:text-sky-400" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                                                </svg>
                                            </button>
                                        @else
                                            <span class="text-zinc-400">0</span>
                                        @endif
                                    </td>
                                </tr>
                                @if ($isExpanded)
                                    <tr wire:key="concept-edges-{{ $c->id }}" class="bg-zinc-50/80 dark:bg-zinc-950/70">
                                        <td colspan="4" class="px-4 py-3">
                                            <div class="space-y-2">
                                                <div class="flex items-center justify-between text-xs text-zinc-500">
                                                    <span>「{{ $c->name }}」のエッジ一覧（{{ count($this->expandedConceptEdges) }} 件）</span>
                                                    <button type="button" wire:click="toggleConceptEdges({{ $c->id }})" class="hover:text-zinc-900 hover:underline dark:hover:text-zinc-200">閉じる</button>
                                                </div>
                                                @if ($this->expandedConceptEdges === [])
                                                    <p class="text-xs text-zinc-400">有効なエッジがありません。</p>
                                                @else
                                                    <ul class="divide-y divide-zinc-200/70 rounded-lg border border-zinc-200 bg-white text-xs dark:divide-zinc-800 dark:border-zinc-800 dark:bg-zinc-900">
                                                        @foreach ($this->expandedConceptEdges as $edgeItem)
                                                            <li wire:key="ce-{{ $edgeItem['id'] }}" class="flex flex-wrap items-center gap-2 px-3 py-2">
                                                                <span class="rounded bg-zinc-100 px-2 py-0.5 font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                                                                    {{ $edgeItem['arrow'] }} {{ $edgeItem['relation_label'] }}
                                                                    <span class="ml-0.5 font-mono text-[10px] text-zinc-400">({{ $edgeItem['relation_key'] }})</span>
                                                                </span>
                                                                <span class="rounded border border-zinc-200 px-1.5 py-0.5 text-[10px] text-zinc-500 dark:border-zinc-700">{{ $edgeItem['target_type_label'] }}</span>
                                                                @if ($edgeItem['target_url'])
                                                                    <a href="{{ $edgeItem['target_url'] }}" wire:navigate class="font-medium text-sky-700 hover:underline dark:text-sky-400">
                                                                        {{ $edgeItem['target_label'] }}
                                                                    </a>
                                                                @elseif ($edgeItem['target_concept_id'])
                                                                    <button type="button" wire:click="jumpToConcept({{ $edgeItem['target_concept_id'] }})" class="font-medium text-sky-700 hover:underline dark:text-sky-400">
                                                                        {{ $edgeItem['target_label'] }}
                                                                    </button>
                                                                @else
                                                                    <span class="text-zinc-700 dark:text-zinc-300">{{ $edgeItem['target_label'] }}</span>
                                                                @endif
                                                            </li>
                                                        @endforeach
                                                    </ul>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif

    {{-- 2. 機構（ctg1_mindmap.html 表示＋最新コードから更新） --}}
    @if ($tab === 'architecture')
        @php
            $mm = $this->mindmapInfo;
            $mindmapUrl = route('maintenance.mindmap', ['v' => $mindmapVersion]);
        @endphp
        <section class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-lg font-semibold">機構（アーキテクチャ・マインドマップ）</h2>
                    <p class="text-xs text-zinc-500">
                        <code>{{ $mm['path'] }}</code>
                        @if ($mm['updated_at'])
                            · 最終更新: {{ $mm['updated_at'] }}
                        @endif
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <a href="{{ $mindmapUrl }}" target="_blank" rel="noopener"
                       class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800">
                        新しいタブで開く ↗
                    </a>
                    <button type="button" wire:click="refreshMindmap" wire:loading.attr="disabled"
                            class="rounded-lg bg-zinc-900 px-4 py-1.5 text-xs font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
                        <span wire:loading.remove wire:target="refreshMindmap">更新</span>
                        <span wire:loading wire:target="refreshMindmap">更新中...</span>
                    </button>
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-800">
                <iframe src="{{ $mindmapUrl }}"
                        wire:key="mindmap-frame-{{ $mindmapVersion }}"
                        title="ctg_1 機構マインドマップ"
                        class="h-[75vh] w-full border-0"></iframe>
            </div>
        </section>
    @endif

    {{-- 3. マスター --}}
    @if ($tab === 'master')
        @php $ms = $this->masterSummary; @endphp
        <section class="space-y-6">
            <div class="grid gap-4 sm:grid-cols-3">
                <a href="{{ route('relations') }}" wire:navigate class="rounded-xl border border-zinc-200 bg-white p-4 transition hover:border-zinc-400 dark:border-zinc-800 dark:bg-zinc-900">
                    <span class="text-xs text-zinc-500">語彙マスター</span>
                    <h2 class="mt-1 text-base font-semibold">関係語彙（relation_types）</h2>
                    <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-400">
                        core: {{ $ms['relations']['core'] ?? 0 }} / 採用: {{ $ms['relations']['accepted'] ?? 0 }} / 提案中: {{ $ms['relations']['proposed'] ?? 0 }}
                    </p>
                </a>
                <a href="{{ route('quality') }}" wire:navigate class="rounded-xl border border-zinc-200 bg-white p-4 transition hover:border-zinc-400 dark:border-zinc-800 dark:bg-zinc-900">
                    <span class="text-xs text-zinc-500">品質・鮮度マスター</span>
                    <h2 class="mt-1 text-base font-semibold">品質・鮮度管理</h2>
                    <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-400">
                        カテゴリ別鮮度ルール: {{ count($ms['stale_days']) }} 種設定済み
                    </p>
                </a>
                <a href="{{ route('ai-usage.index') }}" wire:navigate class="rounded-xl border border-zinc-200 bg-white p-4 transition hover:border-zinc-400 dark:border-zinc-800 dark:bg-zinc-900">
                    <span class="text-xs text-zinc-500">AI 設定マスター</span>
                    <h2 class="mt-1 text-base font-semibold">AI 使用量・モデル切替</h2>
                    <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-400">
                        現行モデル: <span class="font-mono">{{ $ms['summary_model'] }}</span> / {{ $ms['prompt_version'] }}
                    </p>
                </a>
            </div>

            <div class="grid gap-4 lg:grid-cols-2">
                <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                    <h3 class="text-sm font-semibold">ソースジャンル定義（Source::GENRES）</h3>
                    <div class="mt-2 flex flex-wrap gap-2 text-xs">
                        @foreach ($ms['genres'] as $key => $label)
                            <span class="rounded-full border border-zinc-200 px-2.5 py-1 dark:border-zinc-700">{{ $label }} <span class="font-mono text-zinc-400">({{ $key }})</span></span>
                        @endforeach
                    </div>
                </div>

                <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                    <h3 class="text-sm font-semibold">カテゴリ別鮮度期限（日数）</h3>
                    <div class="mt-2 flex flex-wrap gap-2 text-xs">
                        @foreach ($ms['stale_days'] as $cat => $days)
                            <span class="rounded-full border border-zinc-200 px-2.5 py-1 dark:border-zinc-700">{{ $cat }}: <strong class="font-mono">{{ $days }}日</strong></span>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>
    @endif

    {{-- 4. OKF --}}
    @if ($tab === 'okf')
        @php $okf = $this->okfSummary; @endphp
        <section class="space-y-4">
            <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <span class="text-xs text-zinc-500">OKF v{{ $okf['format_version'] }}</span>
                        <h2 class="mt-1 text-lg font-semibold">OKF 取り込み・出力同期</h2>
                        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
                            ローカル出力済みファイル: ノウハウ <strong class="font-mono">{{ $okf['knowhow_files'] }}</strong> 件 / 出典 <strong class="font-mono">{{ $okf['source_files'] }}</strong> 件
                        </p>
                        <p class="mt-1 font-mono text-xs text-zinc-400">{{ $okf['base_dir'] }}</p>
                    </div>
                    <a href="{{ route('okf.import') }}" wire:navigate
                       class="rounded-lg bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900">
                        OKF 取り込み画面を開く →
                    </a>
                </div>

                <div class="mt-4 grid grid-cols-2 gap-3 border-t border-zinc-200 pt-4 text-xs sm:grid-cols-4 dark:border-zinc-800">
                    <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-950">
                        <span class="text-zinc-500">差分あり（同期待ち）</span>
                        <strong class="mt-1 block font-mono text-lg text-amber-600 dark:text-amber-400">{{ $okf['diff_count'] }}</strong>
                        <span class="text-[11px] text-zinc-400">うち要再埋め込み: {{ $okf['reembed_count'] }}</span>
                    </div>
                    <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-950">
                        <span class="text-zinc-500">競合・エラー</span>
                        <strong class="mt-1 block font-mono text-lg text-rose-600 dark:text-rose-400">{{ $okf['error_count'] }}</strong>
                    </div>
                    <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-950">
                        <span class="text-zinc-500">差分なし（一致）</span>
                        <strong class="mt-1 block font-mono text-lg text-emerald-600 dark:text-emerald-400">{{ $okf['unchanged_count'] }}</strong>
                    </div>
                    <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-950">
                        <span class="text-zinc-500">DB 未出力（active）</span>
                        <strong class="mt-1 block font-mono text-lg text-zinc-700 dark:text-zinc-200">{{ $okf['unexported_count'] }}</strong>
                    </div>
                </div>
            </div>

            <div class="rounded-xl border border-zinc-200 bg-white p-5 text-xs dark:border-zinc-800 dark:bg-zinc-900">
                <h3 class="text-sm font-semibold">関連 CLI コマンド</h3>
                <ul class="mt-2 space-y-1.5 font-mono text-zinc-600 dark:text-zinc-400">
                    <li>php artisan ctg:export-okf --all</li>
                    <li>php artisan ctg:validate-okf &lt;path&gt;</li>
                    <li>php artisan ctg:import-okf &lt;path&gt; --reason="..."</li>
                </ul>
            </div>
        </section>
    @endif

    {{-- 5. 設定（Cloudflare Tunnel 起動・状態確認・URLメール送信） --}}
    @if ($tab === 'settings')
        @php $ts = $this->tunnelStatus; @endphp
        <section class="space-y-4">
            <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="space-y-1">
                        <div class="flex items-center gap-2">
                            <h2 class="text-lg font-semibold">Cloudflare Quick Tunnel（cloudflared）</h2>
                            @if ($ts['running'])
                                <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-medium text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300">
                                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>起動中
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1 rounded-full bg-zinc-100 px-2.5 py-0.5 text-xs font-medium text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400">
                                    <span class="h-1.5 w-1.5 rounded-full bg-zinc-400"></span>停止中
                                </span>
                            @endif
                        </div>
                        <p class="text-xs text-zinc-500">
                            対象: <code class="font-mono">{{ $ts['target_url'] }}</code>
                            · メトリクス: <code class="font-mono">{{ $ts['metrics_address'] }}</code>
                            @if ($ts['pid']) · PID: <code class="font-mono">{{ $ts['pid'] }}</code> @endif
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button" wire:click="refreshTunnelStatus" wire:loading.attr="disabled" wire:target="refreshTunnelStatus"
                                class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 transition hover:bg-zinc-50 disabled:opacity-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
                            状態を再確認
                        </button>

                        @if (! $ts['running'])
                            <button type="button"
                                    wire:click="startCloudflared"
                                    wire:loading.attr="disabled"
                                    wire:target="startCloudflared"
                                    class="inline-flex items-center gap-1.5 rounded-lg bg-zinc-900 px-4 py-1.5 text-xs font-medium text-white transition hover:bg-zinc-700 disabled:cursor-wait disabled:opacity-60 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">
                                <svg wire:loading.inline-block wire:target="startCloudflared" class="h-3.5 w-3.5 animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                                </svg>
                                <span wire:loading.remove wire:target="startCloudflared">cloudflared起動</span>
                                <span wire:loading wire:target="startCloudflared">起動中...</span>
                            </button>
                        @else
                            @if ($ts['url'])
                                <button type="button"
                                        wire:click="sendTunnelUrlLine"
                                        wire:loading.attr="disabled"
                                        wire:target="sendTunnelUrlLine"
                                        class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-medium text-white transition hover:bg-emerald-500 disabled:cursor-wait disabled:opacity-60">
                                    <svg wire:loading.inline-block wire:target="sendTunnelUrlLine" class="h-3.5 w-3.5 animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                                    </svg>
                                    <span wire:loading.remove wire:target="sendTunnelUrlLine">LINE送信</span>
                                    <span wire:loading wire:target="sendTunnelUrlLine">送信中...</span>
                                </button>
                                <button type="button"
                                        wire:click="sendTunnelUrlEmail"
                                        wire:loading.attr="disabled"
                                        wire:target="sendTunnelUrlEmail"
                                        class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 transition hover:bg-zinc-50 disabled:opacity-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
                                    URL をメール送信
                                </button>
                            @endif
                            @if ($ts['managed'])
                                <button type="button"
                                        wire:click="stopCloudflared"
                                        wire:loading.attr="disabled"
                                        wire:target="stopCloudflared"
                                        class="rounded-lg border border-rose-300 bg-white px-3 py-1.5 text-xs font-medium text-rose-700 transition hover:bg-rose-50 disabled:opacity-50 dark:border-rose-800 dark:bg-zinc-900 dark:text-rose-300 dark:hover:bg-rose-950/50">
                                    停止
                                </button>
                            @endif
                        @endif
                    </div>
                </div>

                @error('tunnel')
                    <p class="mt-3 rounded-lg border-l-2 border-rose-600 bg-rose-50/80 px-3 py-2 text-xs text-rose-700 dark:bg-rose-950/60 dark:text-rose-300">{{ $message }}</p>
                @enderror

                @if ($ts['url'])
                    <div class="mt-4 rounded-lg border border-zinc-200 bg-zinc-50 p-3.5 dark:border-zinc-800 dark:bg-zinc-950">
                        <span class="block text-[11px] font-medium text-zinc-500">現在の公開 URL</span>
                        <a href="{{ $ts['url'] }}" target="_blank" rel="noopener"
                           class="mt-1 inline-block break-all font-mono text-sm font-semibold text-sky-700 hover:underline dark:text-sky-400">
                            {{ $ts['url'] }} ↗
                        </a>
                    </div>
                @elseif ($ts['running'])
                    <p class="mt-3 text-xs text-zinc-500">cloudflared は起動中ですが、公開 URL の発行を待機しています。「状態を再確認」を押してください。</p>
                @else
                    <p class="mt-3 text-xs text-zinc-500">
                        現在 cloudflared は起動していません。「cloudflared起動」を押すと外部公開用の HTTPS URL を自動発行します。
                    </p>
                @endif
            </div>

            {{-- メール送信方式（A / B）の説明 ＆ 方式 A の自動エラーチェック --}}
            @php $mailDiag = $this->mailDiagnostics; @endphp
            <div class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-base font-semibold">メール送信方式（方式 A / 方式 B）と設定チェック</h2>
                    @if ($mailDiag['ready'])
                        <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-medium text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300">
                            <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>方式 A 送信可能
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1 rounded-full bg-rose-50 px-2.5 py-0.5 text-xs font-medium text-rose-700 dark:bg-rose-950/60 dark:text-rose-300">
                            <span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>方式 A 設定エラー（{{ count($mailDiag['errors']) }} 件）
                        </span>
                    @endif
                </div>

                <div class="grid gap-3 md:grid-cols-2 text-xs">
                    <div class="rounded-lg border border-zinc-200 bg-zinc-50/70 p-3.5 dark:border-zinc-800 dark:bg-zinc-950/60">
                        <p class="font-semibold text-zinc-900 dark:text-zinc-100">方式 A: Laravel SMTP（画面ボタン / Artisan / Tinker）</p>
                        <p class="mt-1 leading-relaxed text-zinc-600 dark:text-zinc-400">
                            この画面の「URL をメール送信」ボタンや <code>sail artisan ctg:send-tunnel-url</code> から直接送信します。
                            <code>.env</code> に <code>MAIL_MAILER=smtp</code> と Google の 16 桁アプリパスワード設定が必要です（変更後は <code>sail artisan config:clear</code>）。
                        </p>
                    </div>
                    <div class="rounded-lg border border-zinc-200 bg-zinc-50/70 p-3.5 dark:border-zinc-800 dark:bg-zinc-950/60">
                        <p class="font-semibold text-zinc-900 dark:text-zinc-100">方式 B: Antigravity Gmail プラグイン（チャット依頼）</p>
                        <p class="mt-1 leading-relaxed text-zinc-600 dark:text-zinc-400">
                            アプリパスワード不要。Antigravity のチャットで「トンネル URL をメールして」と送るだけで、スキル（<code>send-tunnel-url</code>）が URL を自動取得して Gmail プラグイン経由で送信します。
                        </p>
                    </div>
                </div>

                <div class="space-y-2 border-t border-zinc-100 pt-3 dark:border-zinc-800">
                    <h3 class="text-xs font-semibold text-zinc-500">方式 A（Laravel SMTP）のエラーチェック結果</h3>
                    <ul class="divide-y divide-zinc-100 rounded-lg border border-zinc-200 text-xs dark:divide-zinc-800 dark:border-zinc-800">
                        @foreach ($mailDiag['checks'] as $chk)
                            <li class="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                                <span class="font-medium text-zinc-700 dark:text-zinc-300">{{ $chk['label'] }}</span>
                                <span @class([
                                    'font-mono',
                                    'text-emerald-700 dark:text-emerald-400' => $chk['status'] === 'ok',
                                    'text-amber-700 dark:text-amber-400' => $chk['status'] === 'warn',
                                    'text-rose-700 dark:text-rose-400' => $chk['status'] === 'error',
                                ])>
                                    {{ $chk['status'] === 'ok' ? 'OK' : ($chk['status'] === 'warn' ? '注意' : 'エラー') }}: {{ $chk['detail'] }}
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>

            {{-- LINE 公式アカウント自動プッシュ通知（./scripts/tunnel.sh） --}}
            @php $lineDiag = $this->lineDiagnostics; @endphp
            <div class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-base font-semibold">LINE 公式アカウント自動プッシュ通知（<code>./scripts/tunnel.sh</code>）</h2>
                    @if ($lineDiag['ready'])
                        <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-medium text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300">
                            <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>LINE 送信可能
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1 rounded-full bg-rose-50 px-2.5 py-0.5 text-xs font-medium text-rose-700 dark:bg-rose-950/60 dark:text-rose-300">
                            <span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>LINE 設定未完了（{{ count($lineDiag['errors']) }} 件）
                        </span>
                    @endif
                </div>

                <p class="text-xs leading-relaxed text-zinc-600 dark:text-zinc-400">
                    上の <strong>「LINE送信」</strong> ボタン、または WSL2 で <code>./scripts/tunnel.sh</code> を実行すると、<code>cloudflared</code> の公開 URL を取得して LINE Messaging API から運営者スマホへ自動プッシュ通知します。
                </p>

                <ul class="divide-y divide-zinc-100 rounded-lg border border-zinc-200 text-xs dark:divide-zinc-800 dark:border-zinc-800">
                    @foreach ($lineDiag['checks'] as $chk)
                        <li class="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                            <span class="font-medium text-zinc-700 dark:text-zinc-300">{{ $chk['label'] }}</span>
                            <span @class([
                                'font-mono',
                                'text-emerald-700 dark:text-emerald-400' => $chk['status'] === 'ok',
                                'text-amber-700 dark:text-amber-400' => $chk['status'] === 'warn',
                                'text-rose-700 dark:text-rose-400' => $chk['status'] === 'error',
                            ])>
                                {{ $chk['status'] === 'ok' ? 'OK' : ($chk['status'] === 'warn' ? '注意' : 'エラー') }}: {{ $chk['detail'] }}
                            </span>
                        </li>
                    @endforeach
                </ul>

                <div class="rounded-lg bg-zinc-50 p-3 text-xs dark:bg-zinc-950">
                    <p class="font-semibold text-zinc-700 dark:text-zinc-300">WSL2 コマンド例（起動＋自動 LINE 通知）</p>
                    <pre class="mt-1.5 overflow-x-auto font-mono text-[11px] text-zinc-600 dark:text-zinc-400">./scripts/tunnel.sh
./scripts/tunnel.sh --push-only</pre>
                </div>
            </div>
        </section>
    @endif
</div>
