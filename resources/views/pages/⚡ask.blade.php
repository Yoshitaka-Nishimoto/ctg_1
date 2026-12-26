<?php

use App\Models\TranscriptSegment;
use App\Services\ContextGraph\AskService;
use App\Support\Display;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('質問')] class extends Component
{
    public string $question = '';

    /** Rendered result, kept as plain data between requests. */
    public ?array $result = null;

    public ?string $failure = null;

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

        $answer = $out['answer'];
        $segments = $out['segments'];

        $this->result = [
            'question' => $this->question,
            'coverage' => $answer['coverage'],
            'html' => Display::citations(Display::markdown($answer['answer_md'] ?? ''), $segments),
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
            'trace_id' => $out['trace']->id,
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
            <span wire:loading.remove wire:target="ask">質問する</span>
            <span wire:loading wire:target="ask">回答を作成中…</span>
        </button>
    </form>

    @if ($failure)
        <p class="text-sm text-red-600">{{ $failure }}</p>
    @endif

    @if ($result)
        <section class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
            <p class="mb-3 text-sm text-zinc-500">Q. {{ $result['question'] }}</p>
            @if ($result['coverage'] === 'partial')
                <p class="mb-3 rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-800 dark:bg-sky-950 dark:text-sky-300">出典で直接述べられていない部分があります。関連するノウハウから組み立てた回答です。</p>
            @elseif ($result['coverage'] === 'none')
                <p class="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950 dark:text-amber-300">保存済みのノウハウには、この質問に関係する根拠がありませんでした。</p>
            @endif
            <div class="md-body text-sm">{!! $result['html'] !!}</div>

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
                            <li><a href="{{ route('knowhows.show', $k['id']) }}" wire:navigate class="hover:underline"><span class="font-mono text-sky-700 dark:text-sky-400">[K{{ $k['id'] }}]</span> {{ $k['title'] }}</a></li>
                        @empty
                            <li class="text-zinc-500">なし</li>
                        @endforelse
                    </ul>
                </div>
                <div>
                    <p class="mb-1 font-medium">根拠の字幕・本文</p>
                    <ul class="space-y-1">
                        @forelse ($result['segments'] as $s)
                            <li><a href="{{ $s['url'] }}" target="_blank" rel="noopener" class="hover:underline"><span class="font-mono text-rose-700 dark:text-rose-400">{{ $s['time'] }}</span> {{ $s['source'] }}</a></li>
                        @empty
                            <li class="text-zinc-500">なし</li>
                        @endforelse
                    </ul>
                </div>
            </div>
            <p class="mt-3 text-xs text-zinc-400">判断の記録 #{{ $result['trace_id'] }}（answer.generate）</p>
        </section>
    @endif
</div>
