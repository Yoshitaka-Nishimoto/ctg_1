<x-layouts::app title="新しいパスワード">
    <x-auth-card title="新しいパスワード">
        <form method="POST" action="{{ route('password.update') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $request->route('token') }}">

            <x-form-field name="email" label="メールアドレス" type="email" :value="old('email', $request->email)" autocomplete="username" />
            <x-form-field name="password" label="新しいパスワード" type="password" autocomplete="new-password" autofocus />
            <x-form-field name="password_confirmation" label="新しいパスワード（確認）" type="password" autocomplete="new-password" />

            <button type="submit" class="w-full rounded-md bg-zinc-900 px-4 py-2 text-sm font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">
                パスワードを変更する
            </button>
        </form>
    </x-auth-card>
</x-layouts::app>
