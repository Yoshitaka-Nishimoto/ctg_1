@props(['title' => null])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ isset($title) ? $title.' | ' : '' }}{{ config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Noto+Sans+JP:wght@400;500;600;700&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script type="module" data-navigate-once>
        if (!window.__ctgMermaidBooted) {
            window.__ctgMermaidBooted = true;

            let mermaidPromise = null;
            let renderSeq = 0;

            function decodeBase64Utf8(b64) {
                const bytes = Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
                return new TextDecoder().decode(bytes);
            }

            function getMermaid() {
                if (!mermaidPromise) {
                    mermaidPromise = import('https://cdn.jsdelivr.net/npm/mermaid@11/dist/mermaid.esm.min.mjs')
                        .then(({ default: mermaid }) => {
                            const dark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
                            mermaid.initialize({
                                startOnLoad: false,
                                securityLevel: 'strict',
                                theme: 'base',
                                themeVariables: dark ? {
                                    fontFamily: '"Noto Sans JP", "Hiragino Kaku Gothic ProN", sans-serif',
                                    background: '#09090B',
                                    primaryColor: '#27272A',
                                    primaryBorderColor: '#52525B',
                                    primaryTextColor: '#F4F4F5',
                                    secondaryColor: '#18181B',
                                    tertiaryColor: '#09090B',
                                    lineColor: '#A1A1AA',
                                    textColor: '#F4F4F5',
                                    edgeLabelBackground: '#18181B',
                                } : {
                                    fontFamily: '"Noto Sans JP", "Hiragino Kaku Gothic ProN", sans-serif',
                                    background: '#FAFAFA',
                                    primaryColor: '#F4F4F5',
                                    primaryBorderColor: '#A1A1AA',
                                    primaryTextColor: '#18181B',
                                    secondaryColor: '#FFFFFF',
                                    tertiaryColor: '#FAFAFA',
                                    lineColor: '#71717A',
                                    textColor: '#18181B',
                                    edgeLabelBackground: '#FFFFFF',
                                },
                            });
                            return mermaid;
                        });
                }
                return mermaidPromise;
            }

            async function renderMermaidDiagrams() {
                const codeBlocks = Array.from(document.querySelectorAll('.md-body pre > code.language-mermaid'));
                for (const codeEl of codeBlocks) {
                    const pre = codeEl.parentElement;
                    if (!pre || pre.dataset.mermaidConverted === '1') {
                        continue;
                    }
                    const wrapper = document.createElement('div');
                    wrapper.className = 'js-mermaid my-3 overflow-x-auto rounded-lg border border-zinc-200 bg-zinc-50/70 p-4 dark:border-zinc-800 dark:bg-zinc-950/60';
                    wrapper.dataset.mermaid = btoa(String.fromCharCode(...new TextEncoder().encode(codeEl.textContent || '')));
                    wrapper.innerHTML = `<pre class="overflow-x-auto text-xs text-zinc-500"><code></code></pre>`;
                    wrapper.querySelector('code').textContent = codeEl.textContent || '';
                    pre.dataset.mermaidConverted = '1';
                    pre.replaceWith(wrapper);
                }

                const targets = Array.from(document.querySelectorAll('.js-mermaid')).filter(
                    (el) => !el.querySelector('svg') && el.dataset.rendering !== '1'
                );
                if (targets.length === 0) {
                    return;
                }

                let mermaid;
                try {
                    mermaid = await getMermaid();
                } catch (e) {
                    console.warn('Mermaid load failed:', e);
                    return;
                }

                for (const el of targets) {
                    if (el.querySelector('svg') || el.dataset.rendering === '1') {
                        continue;
                    }
                    const b64 = el.dataset.mermaid;
                    if (!b64) {
                        continue;
                    }
                    el.dataset.rendering = '1';
                    try {
                        const source = decodeBase64Utf8(b64);
                        const id = `ctg-mermaid-${++renderSeq}`;
                        const { svg } = await mermaid.render(id, source);
                        el.innerHTML = svg;
                    } catch (e) {
                        console.warn('Mermaid render failed:', e);
                    } finally {
                        delete el.dataset.rendering;
                    }
                }
            }

            const scheduleRender = () => requestAnimationFrame(() => renderMermaidDiagrams());
            window.__ctgRenderMermaid = scheduleRender;

            const attachLivewireHook = () => {
                if (window.Livewire && typeof window.Livewire.hook === 'function' && !window.__ctgMermaidHooked) {
                    window.__ctgMermaidHooked = true;
                    window.Livewire.hook('commit', ({ succeed }) => {
                        succeed(() => scheduleRender());
                    });
                }
            };

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', scheduleRender);
            } else {
                scheduleRender();
            }

            document.addEventListener('livewire:navigated', scheduleRender);
            document.addEventListener('livewire:init', attachLivewireHook);
            attachLivewireHook();
        }
    </script>
</head>
<body class="min-h-screen bg-zinc-50 font-sans text-zinc-900 antialiased dark:bg-zinc-950 dark:text-zinc-100">
    @auth
        @php
            $navGroups = [
                [
                    'label' => '収集・検索',
                    'items' => [
                        'home' => '取り込み',
                        'knowhows.index' => 'ノウハウ',
                        'ask' => '質問',
                    ],
                ],
                [
                    'label' => '意思決定・市場',
                    'items' => [
                        'research' => '市場調査',
                        'review' => 'レビュー',
                        'learning' => '学習・実績',
                    ],
                ],
                [
                    'label' => '管理',
                    'items' => [
                        'quality' => '品質・鮮度',
                        'relations' => '関係語彙',
                        'ai-usage.index' => 'AI使用量',
                        'maintenance' => 'メンテ',
                    ],
                ],
            ];
            $mobileBottomItems = [
                'home' => '取り込み',
                'research' => '市場調査',
                'ask' => '質問',
                'maintenance' => 'メンテ',
            ];
            $pendingReviews = app(\App\Services\ContextGraph\ReviewService::class)->pending()->count();
            $staleKnowhows = app(\App\Services\Okf\KnowledgeQualityService::class)->staleCount();
            $isRouteActive = static fn (string $route): bool => request()->routeIs($route)
                || ($route === 'maintenance' && request()->routeIs('okf.import'))
                || ($route === 'knowhows.index' && request()->routeIs('knowhows.*'))
                || ($route === 'home' && request()->routeIs('sources.*'));
        @endphp

        <div x-data="{ mobileNavOpen: false }" class="min-h-screen lg:flex">
            {{-- PC 左固定サイドバー --}}
            <aside class="hidden lg:fixed lg:inset-y-0 lg:left-0 lg:z-30 lg:flex lg:w-56 lg:flex-col lg:border-r lg:border-zinc-200 lg:bg-white dark:lg:border-zinc-800 dark:lg:bg-zinc-900">
                <div class="flex h-14 items-center justify-between border-b border-zinc-200 px-4 dark:border-zinc-800">
                    <a href="{{ url('/') }}" wire:navigate class="text-base font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">{{ config('app.name') }}</a>
                    <span class="rounded bg-zinc-100 px-1.5 py-0.5 font-mono text-[10px] text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400">{{ config('ctg.prompt_version') }}</span>
                </div>

                <nav class="flex-1 space-y-5 overflow-y-auto px-3 py-4 text-sm">
                    @foreach ($navGroups as $group)
                        <div>
                            <p class="px-2.5 text-[11px] font-medium tracking-wide text-zinc-400 dark:text-zinc-500">{{ $group['label'] }}</p>
                            <ul class="mt-1.5 space-y-0.5">
                                @foreach ($group['items'] as $route => $label)
                                    @php $active = $isRouteActive($route); @endphp
                                    <li>
                                        <a href="{{ route($route) }}" wire:navigate
                                           @class([
                                               'flex items-center justify-between rounded-lg px-2.5 py-1.5 transition',
                                               'bg-zinc-100 font-semibold text-zinc-900 dark:bg-zinc-800 dark:text-white' => $active,
                                               'text-zinc-600 hover:bg-zinc-50 hover:text-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800/60 dark:hover:text-white' => ! $active,
                                           ])>
                                            <span>{{ $label }}</span>
                                            @if ($route === 'review' && $pendingReviews > 0)
                                                <span class="rounded-full bg-amber-500 px-1.5 py-0.5 font-mono text-[11px] font-semibold leading-none text-white">{{ $pendingReviews }}</span>
                                            @elseif ($route === 'quality' && $staleKnowhows > 0)
                                                <span class="rounded-full bg-rose-600 px-1.5 py-0.5 font-mono text-[11px] font-semibold leading-none text-white">{{ $staleKnowhows }}</span>
                                            @endif
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                </nav>

                <div class="border-t border-zinc-200 p-3 dark:border-zinc-800">
                    <div class="flex items-center justify-between gap-2 px-1.5 text-xs">
                        <span class="truncate font-medium text-zinc-700 dark:text-zinc-300">{{ auth()->user()->name }}</span>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white">ログアウト</button>
                        </form>
                    </div>
                </div>
            </aside>

            {{-- スマホ 上部コンパクトバー --}}
            <header class="sticky top-0 z-30 flex h-13 items-center justify-between border-b border-zinc-200 bg-white/95 px-4 backdrop-blur lg:hidden dark:border-zinc-800 dark:bg-zinc-900/95">
                <a href="{{ url('/') }}" wire:navigate class="font-semibold tracking-tight">{{ config('app.name') }}</a>
                <button type="button" x-on:click="mobileNavOpen = true"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200">
                    <span>メニュー</span>
                    @if ($pendingReviews + $staleKnowhows > 0)
                        <span class="h-2 w-2 rounded-full bg-amber-500"></span>
                    @endif
                </button>
            </header>

            {{-- スマホ ドロワーナビゲーション --}}
            <div x-show="mobileNavOpen" x-cloak class="fixed inset-0 z-40 lg:hidden" role="dialog" aria-modal="true">
                <div x-on:click="mobileNavOpen = false" class="fixed inset-0 bg-zinc-950/40 backdrop-blur-[1px]"></div>
                <div class="fixed inset-y-0 left-0 flex w-72 max-w-[85vw] flex-col border-r border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
                    <div class="flex h-13 items-center justify-between border-b border-zinc-200 px-4 dark:border-zinc-800">
                        <span class="font-semibold tracking-tight">{{ config('app.name') }}</span>
                        <button type="button" x-on:click="mobileNavOpen = false"
                                class="rounded-lg px-2 py-1 text-xs text-zinc-500 hover:bg-zinc-100 dark:hover:bg-zinc-800">閉じる</button>
                    </div>
                    <nav class="flex-1 space-y-5 overflow-y-auto px-3 py-4 text-sm">
                        @foreach ($navGroups as $group)
                            <div>
                                <p class="px-2.5 text-[11px] font-medium text-zinc-400 dark:text-zinc-500">{{ $group['label'] }}</p>
                                <ul class="mt-1.5 space-y-0.5">
                                    @foreach ($group['items'] as $route => $label)
                                        @php $active = $isRouteActive($route); @endphp
                                        <li>
                                            <a href="{{ route($route) }}" wire:navigate x-on:click="mobileNavOpen = false"
                                               @class([
                                                   'flex items-center justify-between rounded-lg px-2.5 py-2 transition',
                                                   'bg-zinc-100 font-semibold text-zinc-900 dark:bg-zinc-800 dark:text-white' => $active,
                                                   'text-zinc-600 hover:bg-zinc-50 dark:text-zinc-300 dark:hover:bg-zinc-800/60' => ! $active,
                                               ])>
                                                <span>{{ $label }}</span>
                                                @if ($route === 'review' && $pendingReviews > 0)
                                                    <span class="rounded-full bg-amber-500 px-1.5 py-0.5 font-mono text-[11px] font-semibold leading-none text-white">{{ $pendingReviews }}</span>
                                                @elseif ($route === 'quality' && $staleKnowhows > 0)
                                                    <span class="rounded-full bg-rose-600 px-1.5 py-0.5 font-mono text-[11px] font-semibold leading-none text-white">{{ $staleKnowhows }}</span>
                                                @endif
                                            </a>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </nav>
                    <div class="border-t border-zinc-200 p-4 dark:border-zinc-800">
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-medium text-zinc-700 dark:text-zinc-300">{{ auth()->user()->name }}</span>
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white">ログアウト</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>

            {{-- メインコンテンツ領域 --}}
            <div class="min-w-0 flex-1 lg:pl-56">
                <main class="mx-auto max-w-6xl px-4 py-6 pb-24 sm:px-6 lg:px-8 lg:py-8 lg:pb-12">
                    {{ $slot }}
                </main>
            </div>

            {{-- スマホ 下部固定バー（主要 4 画面） --}}
            <nav aria-label="モバイル下部メニュー" class="fixed inset-x-0 bottom-0 z-30 border-t border-zinc-200 bg-white/95 backdrop-blur lg:hidden dark:border-zinc-800 dark:bg-zinc-900/95">
                <div class="grid grid-cols-4 text-center text-xs">
                    @foreach ($mobileBottomItems as $route => $label)
                        @php $active = $isRouteActive($route); @endphp
                        <a href="{{ route($route) }}" wire:navigate
                           @class([
                               'flex flex-col items-center justify-center py-3 transition',
                               'font-semibold text-zinc-900 dark:text-white' => $active,
                               'text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white' => ! $active,
                           ])>
                            <span @class([
                                'mb-1 h-1 w-5 rounded-full',
                                'bg-zinc-900 dark:bg-white' => $active,
                                'bg-transparent' => ! $active,
                            ])></span>
                            <span>{{ $label }}</span>
                        </a>
                    @endforeach
                </div>
            </nav>
        </div>
    @else
        <header class="border-b border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
            <div class="mx-auto flex max-w-5xl items-center justify-between px-4 py-3">
                <a href="{{ url('/') }}" class="font-semibold tracking-tight">{{ config('app.name') }}</a>
                <nav class="flex items-center gap-4 text-sm">
                    <a href="{{ route('login') }}" class="text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white">ログイン</a>
                    <a href="{{ route('register') }}" class="text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white">ユーザー登録</a>
                </nav>
            </div>
        </header>

        <main class="mx-auto max-w-5xl px-4 py-10">
            {{ $slot }}
        </main>
    @endauth
</body>
</html>
