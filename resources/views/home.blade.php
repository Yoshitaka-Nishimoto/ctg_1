<x-layouts::app title="ホーム">
    <div class="rounded-xl border border-zinc-200 bg-white p-8 dark:border-zinc-800 dark:bg-zinc-900">
        <h1 class="mb-2 text-xl font-semibold">ようこそ、{{ auth()->user()->name }} さん</h1>
        <p class="text-sm text-zinc-600 dark:text-zinc-400">
            ユーザー登録とログインが完了しました。YouTube の URL 入力と取り込み一覧は、このページに追加される予定です（CLAUDE.md Phase 7）。
        </p>
    </div>
</x-layouts::app>
