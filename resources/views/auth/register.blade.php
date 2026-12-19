<x-layouts::app title="ユーザー登録">
    <x-auth-card title="ユーザー登録">
        <form method="POST" action="{{ route('register') }}">
            @csrf

            <x-form-field name="name" label="名前" :value="old('name')" autocomplete="name" autofocus />
            <x-form-field name="email" label="メールアドレス" type="email" :value="old('email')" autocomplete="username" />
            <x-form-field name="password" label="パスワード" type="password" autocomplete="new-password" />
            <x-form-field name="password_confirmation" label="パスワード（確認）" type="password" autocomplete="new-password" />

            <button type="submit" class="mt-2 w-full rounded-md bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">
                登録する
            </button>
        </form>

        <p class="mt-6 text-center text-sm text-zinc-600 dark:text-zinc-400">
            登録済みの方は <a href="{{ route('login') }}" class="font-medium text-zinc-900 underline dark:text-white">ログイン</a>
        </p>
    </x-auth-card>
</x-layouts::app>
