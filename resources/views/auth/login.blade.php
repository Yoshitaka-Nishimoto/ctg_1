<x-layouts::app title="ログイン">
    <x-auth-card title="ログイン">
        <form method="POST" action="{{ route('login') }}">
            @csrf

            <x-form-field name="email" label="メールアドレス" type="email" :value="old('email')" autocomplete="username" autofocus />
            <x-form-field name="password" label="パスワード" type="password" autocomplete="current-password" />

            <div class="mb-4 flex items-center justify-between text-sm">
                <label class="flex items-center gap-2 text-zinc-600 dark:text-zinc-400">
                    <input type="checkbox" name="remember" class="rounded border-zinc-300">
                    ログイン状態を保持する
                </label>
                <a href="{{ route('password.request') }}" class="text-zinc-600 underline dark:text-zinc-400">パスワードを忘れた方</a>
            </div>

            <button type="submit" class="w-full rounded-md bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">
                ログイン
            </button>
        </form>

        <p class="mt-6 text-center text-sm text-zinc-600 dark:text-zinc-400">
            アカウントがない方は <a href="{{ route('register') }}" class="font-medium text-zinc-900 underline dark:text-white">ユーザー登録</a>
        </p>
    </x-auth-card>
</x-layouts::app>
