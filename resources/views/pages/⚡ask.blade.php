<?php

use App\Models\DecisionTrace;
use App\Models\TranscriptSegment;
use App\Services\ContextGraph\AskService;
use App\Support\Display;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('質問')] class extends Component
{
    public string $question = '';

    /** Selected answer.generate trace id, kept in the URL so Back restores the answer. */
    #[Url(as: 'trace', history: true)]
    public ?int $traceId = null;

    /** Rendered result, reconstructed from DB when navigating back via ?trace=<id>. */
    public ?array $result = null;

    public ?string $failure = null;

    public function mount(): void
    {
        if ($this->traceId !== null) {
            $this->loadTrace($this->traceId);
        }
    }

    public function updatedTraceId(): void
    {
        if ($this->traceId === null) {
            $this->result = null;

            return;
        }

        $this->loadTrace($this->traceId);
    }

    public function ask(): void
    {
        $this->validate(['question' => ['required', 'string', 'min:4', 'max:1000']], [], ['question' => '質問']);
        $this->failure = null;

        try {
            $out = app(AskService::class)->ask($this->question, auth()->user());
        } catch (Throwable $e) {
            report($e);
            $this->failure = '回答の生成に失敗しました: '.$e->getMessage();

            return;
        }

        $this->traceId = $out['trace']->id;
        $this->result = $this->formatResult($this->question, $out);
        unset($this->history);
    }

    public function selectTrace(int $id): void
    {
        $this->failure = null;
        $this->traceId = $id;
        $this->loadTrace($id);
    }

    public function reask(string $question): void
    {
        $this->question = trim($question);
        $this->ask();
    }

    /**
     * @return list<array{id: int, created_at: string, question: string, coverage: string, outcome: string, used_knowhow_ids: list<int>, used_segment_ids: list<int>, has_answer: bool}>
     */
    #[Computed]
    public function history(): array
    {
        return app(AskService::class)->history(30)->map(function (DecisionTrace $trace): array {
            $inputs = is_array($trace->inputs) ? $trace->inputs : [];
            $coverage = (string) ($inputs['coverage'] ?? ($trace->outcome === 'applied' ? 'partial' : 'none'));

            return [
                'id' => $trace->id,
                'created_at' => Display::datetime($trace->created_at),
                'question' => trim((string) ($inputs['question'] ?? '')),
                'coverage' => $coverage,
                'outcome' => $trace->outcome,
                'used_knowhow_ids' => array_values(array_map('intval', $inputs['used_knowhow_ids'] ?? [])),
                'used_segment_ids' => array_values(array_map('intval', $inputs['used_segment_ids'] ?? [])),
                'has_answer' => array_key_exists('answer_md', $inputs),
            ];
        })->all();
    }

    private function loadTrace(int $id): void
    {
        $out = app(AskService::class)->findHistory($id);

        if ($out === null) {
            $this->result = null;
            $this->traceId = null;

            return;
        }

        $question = trim((string) ($out['trace']->inputs['question'] ?? ''));
        $this->question = $question;
        $this->result = $this->formatResult($question, $out);
    }

    private function formatResult(string $question, array $out): array
    {
        $answer = $out['answer'];
        $segments = $out['segments'];
        $trace = $out['trace'];
        $hasAnswer = (bool) ($out['has_answer'] ?? true);

        return [
            'question' => $question,
            'coverage' => $answer['coverage'],
            'has_answer' => $hasAnswer,
            'html' => $hasAnswer ? Display::citations(Display::markdown($answer['answer_md'] ?? ''), $segments, $trace->id) : '',
            'cautions' => array_values($answer['cautions'] ?? []),
            'knowhows' => collect($answer['used_knowhow_ids'])
                ->map(fn ($id) => $out['knowhows']->get($id))->filter()
                ->map(fn ($k) => ['id' => $k->id, 'title' => $k->title, 'source' => $k->source?->title])->values()->all(),
            'segments' => collect($answer['used_segment_ids'])
                ->map(fn ($id) => $segments->get($id))->filter()
                ->map(fn (TranscriptSegment $s) => [
                    'id' => $s->id,
                    'source' => $s->source?->title,
                    'time' => $s->source->positionLabel($s->start_sec),
                    'url' => $s->source->linkAt($s->start_sec),
                ])->values()->all(),
            'trace_id' => $trace->id,
            'created_at' => Display::datetime($trace->created_at),
        ];
    }
};
?>

<div class="space-y-6">
    <div>
        <h1 class="text-2xl font-semibold">質問</h1>
        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">保存済みのノウハウと、動画の字幕・Web ページやチャットの本文だけを根拠に答えます。根拠がなければ「答えられない」と返します。</p>
    </div>

    <form wire:submit="ask" class="space-y-2">
        <textarea wire:model="question" rows="3" placeholder="例: AI エージェントの判断理由を残すには、何を記録すればよい？"
                  class="w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"></textarea>
        @error('question') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
        <button type="submit" wire:loading.attr="disabled" class="rounded-lg bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
            <span wire:loading.remove wire:target="ask,reask">質問する</span>
            <span wire:loading wire:target="ask,reask">回答を作成中…</span>
        </button>
    </form>

    @if ($failure)
        <p class="text-sm text-red-600">{{ $failure }}</p>
    @endif

    @if ($result)
        <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
            <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                <p class="text-sm text-zinc-500">Q. {{ $result['question'] }}</p>
                <span class="text-xs text-zinc-400">{{ $result['created_at'] }}</span>
            </div>
            @if ($result['coverage'] === 'partial')
                <p class="mb-3 rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-800 dark:bg-sky-950 dark:text-sky-300">出典で直接述べられていない部分があります。関連するノウハウから組み立てた回答です。</p>
            @elseif ($result['coverage'] === 'none')
                <p class="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950 dark:text-amber-300">保存済みのノウハウには、この質問に関係する根拠がありませんでした。</p>
            @endif

            @if ($result['has_answer'])
                <div class="md-body text-sm">{!! $result['html'] !!}</div>
            @else
                <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-4 text-sm text-zinc-600 dark:border-zinc-700 dark:bg-zinc-950 dark:text-zinc-400">
                    <p>この履歴は回答本文の保存機能より前に記録されたため、質問と根拠 ID のみ残っています。</p>
                    <button type="button" wire:click="reask(@js($result['question']))" wire:loading.attr="disabled"
                            class="mt-2 rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs font-medium text-zinc-800 hover:bg-zinc-100 disabled:opacity-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
                        この質問で再回答する
                    </button>
                </div>
            @endif

            @if ($result['cautions'])
                <div class="mt-4 rounded-lg bg-violet-50 p-3 text-sm dark:bg-violet-950">
                    <p class="mb-1 font-medium text-violet-900 dark:text-violet-200">注意事項</p>
                    <ul class="list-disc space-y-1 pl-5 text-violet-900 dark:text-violet-200">
                        @foreach ($result['cautions'] as $caution) <li>{{ $caution }}</li> @endforeach
                    </ul>
                </div>
            @endif

            <div class="mt-4 grid gap-4 border-t border-zinc-100 pt-4 text-sm md:grid-cols-2 dark:border-zinc-800">
                <div>
                    <p class="mb-1 font-medium">根拠のノウハウ</p>
                    <ul class="space-y-1">
                        @forelse ($result['knowhows'] as $k)
                            <li><a href="{{ route('knowhows.show', ['knowhow' => $k['id'], 'from_ask' => $result['trace_id']]) }}" wire:navigate class="hover:underline"><span class="font-mono text-sky-700 dark:text-sky-400">[K{{ $k['id'] }}]</span> {{ $k['title'] }}</a></li>
                        @empty
                            <li class="text-zinc-500">なし</li>
                        @endforelse
                    </ul>
                </div>
                <div>
                    <p class="mb-1 font-medium">根拠の字幕・本文</p>
                    <ul class="space-y-1">
                        @forelse ($result['segments'] as $s)
                            <li><a href="{{ $s['url'] }}" target="_blank" rel="noopener" class="hover:underline"><span class="font-mono text-rose-700 dark:text-rose-400">[S{{ $s['id'] }} {{ $s['time'] }}]</span> {{ $s['source'] }}</a></li>
                        @empty
                            <li class="text-zinc-500">なし</li>
                        @endforelse
                    </ul>
                </div>
            </div>
            <p class="mt-3 text-xs text-zinc-400">判断の記録 #{{ $result['trace_id'] }}（answer.generate）</p>
        </section>
    @endif

    <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
        <div class="mb-3 flex items-baseline justify-between">
            <h2 class="text-base font-semibold">過去の質問履歴</h2>
            <span class="text-xs text-zinc-400">最新 {{ count($this->history) }} 件</span>
        </div>

        @if ($this->history === [])
            <p class="text-sm text-zinc-500">まだ質問の履歴はありません。</p>
        @else
            <ul class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($this->history as $item)
                    @php
                        $isSelected = $traceId === $item['id'];
                        $coverageLabel = match ($item['coverage']) {
                            'full' => '直接根拠あり',
                            'partial' => '一部根拠',
                            default => '根拠なし',
                        };
                        $coverageClass = match ($item['coverage']) {
                            'full' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300',
                            'partial' => 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300',
                            default => 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300',
                        };
                    @endphp
                    <li class="py-3 first:pt-0 last:pb-0 {{ $isSelected ? '-mx-3 rounded-lg bg-sky-50/70 px-3 dark:bg-sky-950/40' : '' }}">
                        <div class="flex flex-wrap items-center gap-2 text-xs text-zinc-500">
                            <span class="font-mono">#{{ $item['id'] }}</span>
                            <span>{{ $item['created_at'] }}</span>
                            <span class="rounded px-1.5 py-0.5 font-medium {{ $coverageClass }}">{{ $coverageLabel }}</span>
                            @if ($item['has_answer'])
                                <span class="rounded bg-zinc-100 px-1.5 py-0.5 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">回答保存あり</span>
                            @else
                                <span class="rounded bg-zinc-100 px-1.5 py-0.5 text-zinc-400 dark:bg-zinc-800 dark:text-zinc-500">根拠のみ</span>
                            @endif
                        </div>

                        <button type="button" wire:click="selectTrace({{ $item['id'] }})"
                                class="mt-1 block text-left text-sm font-medium text-zinc-900 hover:text-sky-700 hover:underline dark:text-zinc-100 dark:hover:text-sky-400">
                            {{ $item['question'] !== '' ? $item['question'] : '（質問文なし）' }}
                        </button>

                        @if ($item['used_knowhow_ids'] !== [] || $item['used_segment_ids'] !== [])
                            <div class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
                                @foreach ($item['used_knowhow_ids'] as $kid)
                                    <a href="{{ route('knowhows.show', ['knowhow' => $kid, 'from_ask' => $item['id']]) }}" wire:navigate
                                       class="rounded bg-sky-50 px-1.5 py-0.5 font-mono text-sky-700 hover:underline dark:bg-sky-950 dark:text-sky-400">K{{ $kid }}</a>
                                @endforeach
                                @foreach ($item['used_segment_ids'] as $sid)
                                    <span class="rounded bg-rose-50 px-1.5 py-0.5 font-mono text-rose-700 dark:bg-rose-950 dark:text-rose-400">S{{ $sid }}</span>
                                @endforeach
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
