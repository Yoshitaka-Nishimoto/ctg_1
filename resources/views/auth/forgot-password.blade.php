<x-layouts::app title="パスワードの再設定">
    <x-auth-card title="パスワードの再設定">
        <p class="mb-4 text-sm text-zinc-600 dark:text-zinc-400">
            登録したメールアドレスに、パスワード再設定用のリンクを送ります。
        </p>

        <form method="POST" action="{{ route('password.email') }}">
            @csrf

            <x-form-field name="email" label="メールアドレス" type="email" :value="old('email')" autocomplete="username" autofocus />

            <button type="submit" class="w-full rounded-md bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">
                再設定リンクを送る
            </button>
        </form>

        <p class="mt-6 text-center text-sm">
            <a href="{{ route('login') }}" class="text-zinc-600 underline dark:text-zinc-400">ログインに戻る</a>
        </p>
    </x-auth-card>
</x-layouts::app>
