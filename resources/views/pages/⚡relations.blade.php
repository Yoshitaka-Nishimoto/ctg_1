<?php

use App\Models\RelationType;
use App\Services\ContextGraph\RelationVocabulary;
use App\Services\ContextGraph\ReviewService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('関係語彙')] class extends Component
{
    /** @var array<string, string> */
    public array $reasons = [];

    /** @var array<string, string> */
    public array $labels = [];

    /** @var array<string, bool> */
    public array $directed = [];

    public ?string $notice = null;

    public function decide(string $key, bool $accept): void
    {
        $type = RelationType::findOrFail($key);

        try {
            app(RelationVocabulary::class)->decide(
                $type,
                auth()->user(),
                $accept,
                (string) ($this->reasons[$key] ?? ''),
                trim((string) ($this->labels[$key] ?? '')) ?: null,
                $this->directed[$key] ?? null,
            );
        } catch (DomainException $e) {
            $this->addError("reasons.{$key}", $e->getMessage());

            return;
        }

        unset($this->reasons[$key], $this->labels[$key], $this->directed[$key], $this->proposed, $this->vocabulary);
        $this->notice = $accept ? "関係「{$key}」を語彙に採用しました。" : "関係「{$key}」を却下しました。";
    }

    #[Computed]
    public function proposed()
    {
        return RelationType::query()->where('status', 'proposed')->with('proposedByTrace.subject')->orderBy('created_at')->get();
    }

    #[Computed]
    public function vocabulary()
    {
        return RelationType::query()->whereIn('status', ['core', 'accepted', 'rejected'])
            ->orderByRaw("case status when 'core' then 0 when 'accepted' then 1 else 2 end")->orderBy('key')->get();
    }
};
?>

<div class="space-y-8">
    <div>
        <h1 class="text-2xl font-semibold">関係語彙</h1>
        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
            AI が既存の語彙では表せない関係を見つけると、ここに「提案」として届きます。採用すると、以後のエッジとレビューで使えるようになります（理由は {{ ReviewService::MIN_REASON_CHARS }} 字以上）。
        </p>
    </div>

    @if ($notice)
        <p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">{{ $notice }}</p>
    @endif

    <section>
        <h2 class="mb-3 text-lg font-semibold">提案中（{{ $this->proposed->count() }} 件）</h2>
        @forelse ($this->proposed as $type)
            <article wire:key="pr-{{ $type->key }}" class="mb-4 rounded-xl border border-amber-200 bg-white p-5 dark:border-amber-900 dark:bg-zinc-900">
                <p class="font-mono font-semibold">{{ $type->key }}</p>
                @if ($trace = $type->proposedByTrace)
                    <p class="mt-1 text-xs text-zinc-500">提案した判断 #{{ $trace->id }}（{{ $trace->inputs['pair_summary'] ?? '' }}）</p>
                    <p class="mt-2 whitespace-pre-line text-sm text-zinc-700 dark:text-zinc-300">{{ $trace->rationale }}</p>
                @endif
                <div class="mt-4 grid gap-2 md:grid-cols-[1fr_auto]">
                    <input type="text" wire:model="labels.{{ $type->key }}" placeholder="日本語の表示名（例: 代替案である）"
                           class="rounded-lg border border-zinc-300 px-3 py-1.5 text-sm dark:border-zinc-700 dark:bg-zinc-950">
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="directed.{{ $type->key }}"> 向きがある</label>
                </div>
                <textarea wire:model="reasons.{{ $type->key }}" rows="2" placeholder="採用・却下の理由"
                          class="mt-2 w-full rounded-lg border border-zinc-300 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-950"></textarea>
                @error("reasons.{$type->key}") <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                <div class="mt-2 flex gap-2">
                    <button type="button" wire:click="decide(@js($type->key), true)" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-500">採用</button>
                    <button type="button" wire:click="decide(@js($type->key), false)" class="rounded-lg bg-red-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-500">却下</button>
                </div>
            </article>
        @empty
            <p class="rounded-xl border border-zinc-200 bg-white p-6 text-sm text-zinc-500 dark:border-zinc-800 dark:bg-zinc-900">提案中の関係はありません。</p>
        @endforelse
    </section>

    <section>
        <h2 class="mb-3 text-lg font-semibold">語彙</h2>
        <table class="w-full overflow-hidden rounded-xl border border-zinc-200 bg-white text-sm dark:border-zinc-800 dark:bg-zinc-900">
            <thead class="bg-zinc-50 text-left text-xs text-zinc-500 dark:bg-zinc-950">
                <tr><th class="px-3 py-2">キー</th><th class="px-3 py-2">表示名</th><th class="px-3 py-2">向き</th><th class="px-3 py-2">状態</th><th class="px-3 py-2 text-right">使用数</th></tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($this->vocabulary as $type)
                    <tr wire:key="v-{{ $type->key }}">
                        <td class="px-3 py-2 font-mono">{{ $type->key }}</td>
                        <td class="px-3 py-2">{{ $type->label_ja }}</td>
                        <td class="px-3 py-2">{{ $type->directed ? '有向' : '無向' }}</td>
                        <td class="px-3 py-2">{{ ['core' => '初期', 'accepted' => '採用', 'rejected' => '却下'][$type->status] ?? $type->status }}</td>
                        <td class="px-3 py-2 text-right">{{ $type->usage_count }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
</div>
