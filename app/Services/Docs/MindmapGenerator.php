<?php

namespace App\Services\Docs;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Dynamically scans routes, Livewire pages, controllers, actions, jobs, services,
 * AI agents, CLI commands, and Blade templates to regenerate docs/ctg1_mindmap.{md,html} (D-0048).
 */
class MindmapGenerator
{
    private const IGNORE_LIVEWIRE_METHODS = [
        'mount',
        'boot',
        'render',
        'updatedFilter',
        'updatedGenre',
        'updatedForce',
        'updatedAllowCreate',
        'updatedLinkQuery',
        'updatedTraceId',
        'updatedUpload',
        'clearSelection',
        'cancelEdit',
        'startEdit',
        'refreshList',
        'clear',
        'setFilter',
        'setAspect',
        'selectAssessment',
        'filterTag',
        'busy',
        'availableModels',
        'categories',
        'relationOptions',
        'selectedCandidate',
        'selectedAssessment',
        'filteredLocalFiles',
        'edgesFor',
        'format',
        'reasonTemplate',
    ];

    /** @var array<string, array{fqcn: string, short: string, file: string, line: int, layer: string, desc: string, methods: array<string, array{line: int, desc: string, calls: list<array{fqcn: string, method: ?string}>}>}> */
    private array $classIndex = [];

    /**
     * Generate both Markdown and interactive HTML mind maps.
     *
     * @return array{md: string, html: string, nodes: int}
     */
    public function generate(?string $outputDir = null, bool $writeMd = true, bool $writeHtml = true): array
    {
        $tree = $this->buildTree();
        $dir = rtrim($outputDir ?? base_path('docs'), '/\\');
        File::ensureDirectoryExists($dir);

        $mdPath = $dir.DIRECTORY_SEPARATOR.'ctg1_mindmap.md';
        $htmlPath = $dir.DIRECTORY_SEPARATOR.'ctg1_mindmap.html';

        if ($writeMd) {
            File::put($mdPath, $this->renderMarkdown($tree));
        }

        if ($writeHtml) {
            File::put($htmlPath, $this->renderHtml($tree));
        }

        return [
            'md' => $mdPath,
            'html' => $htmlPath,
            'nodes' => $this->countNodes($tree),
        ];
    }

    /** @return array<string, mixed> */
    public function buildTree(): array
    {
        $this->indexAppClasses();

        $children = [];

        foreach ($this->parseWebRoutes() as $route) {
            if ($route['type'] === 'livewire') {
                $node = $this->buildLivewirePageNode($route['uri'], $route['target']);
                if ($node !== null) {
                    $children[] = $node;
                }
            }
        }

        $controllerNodes = $this->buildControllerBranch();
        if ($controllerNodes !== null) {
            $children[] = $controllerNodes;
        }

        $cliBranch = $this->buildCliBranch();
        if ($cliBranch !== null) {
            $children[] = $cliBranch;
        }

        $bladeBranch = $this->buildSharedBladeBranch();
        if ($bladeBranch !== null) {
            $children[] = $bladeBranch;
        }

        return [
            'label' => 'ctg_1',
            'sub' => 'Laravel 13 + Livewire 4 + pgvector（自動生成）',
            'layer' => 'root',
            'file' => 'routes/web.php',
            'line' => 1,
            'desc' => 'ソースコードから自動生成された UI 層 → 下位関数 → DB マインドマップ。',
            'children' => $children,
        ];
    }

    private function indexAppClasses(): void
    {
        $this->classIndex = [];
        $base = base_path('app');

        if (! File::isDirectory($base)) {
            return;
        }

        foreach (File::allFiles($base) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $rel = $this->relativePath($file->getPathname());
            $src = (string) file_get_contents($file->getPathname());

            if (! preg_match('/^namespace\s+([^;]+);/m', $src, $nsMatch)) {
                continue;
            }
            if (! preg_match('/^(?:final\s+|readonly\s+|abstract\s+)?class\s+(\w+)/m', $src, $clsMatch, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $namespace = trim($nsMatch[1]);
            $short = $clsMatch[1][0];
            $fqcn = $namespace.'\\'.$short;
            $classLine = substr_count(substr($src, 0, $clsMatch[0][1]), "\n") + 1;
            $uses = $this->extractImports($src, $namespace);
            $methods = $this->extractMethods($src, $uses, $fqcn);

            $this->classIndex[$fqcn] = [
                'fqcn' => $fqcn,
                'short' => $short,
                'file' => $rel,
                'line' => $classLine,
                'layer' => $this->layerForFqcn($fqcn),
                'desc' => $this->extractLeadingDocSummary($src, $clsMatch[0][1]),
                'methods' => $methods,
            ];
        }
    }

    /** @return list<array{type: 'livewire'|'controller', uri: string, target: string, method?: string}> */
    private function parseWebRoutes(): array
    {
        $path = base_path('routes/web.php');
        if (! File::isFile($path)) {
            return [];
        }

        $src = (string) file_get_contents($path);
        $routes = [];

        if (preg_match_all("/Route::livewire\(\s*'([^']+)'\s*,\s*'([^']+)'\s*\)/", $src, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $routes[] = ['type' => 'livewire', 'uri' => $m[1], 'target' => $m[2]];
            }
        }

        return $routes;
    }

    /** @return array<string, mixed>|null */
    private function buildLivewirePageNode(string $uri, string $target): ?array
    {
        $pagePath = $this->resolveLivewirePagePath($target);
        if ($pagePath === null) {
            return null;
        }

        $rel = $this->relativePath($pagePath);
        $src = (string) file_get_contents($pagePath);
        $title = preg_match("/#\[Title\('([^']+)'\)\]/", $src, $tm) ? $tm[1] : $target;
        $uses = $this->extractImports($src, '');
        $methods = $this->extractMethods($src, $uses, null);

        $children = [];
        foreach ($methods as $name => $info) {
            if (in_array($name, self::IGNORE_LIVEWIRE_METHODS, true)) {
                continue;
            }

            $downstream = $this->expandCalls($info['calls'], depth: 0, visited: []);
            $children[] = [
                'label' => "{$name}()",
                'sub' => $info['desc'] !== '' ? Str::limit($info['desc'], 38) : 'Livewire アクション',
                'layer' => 'livewire',
                'file' => $rel,
                'line' => $info['line'],
                'desc' => $info['desc'] !== '' ? $info['desc'] : "{$title} 画面のメソッド {$name}()。",
                'children' => $downstream,
            ];
        }

        $bladeRefs = $this->extractBladeRefs($src);
        if ($bladeRefs !== []) {
            $children[] = [
                'label' => '関連 Blade 部品',
                'sub' => count($bladeRefs).' ファイル',
                'layer' => 'blade',
                'file' => $bladeRefs[0]['file'],
                'line' => 1,
                'desc' => "{$title} 画面から読み込まれる Blade コンポーネント・パーシャル。",
                'children' => $bladeRefs,
            ];
        }

        $dbTables = $this->collectDbTables($children);
        if ($dbTables !== []) {
            $children[] = [
                'label' => '関連 DB テーブル',
                'sub' => count($dbTables).' テーブル',
                'layer' => 'db',
                'file' => $dbTables[0]['file'],
                'line' => 1,
                'desc' => "{$title} 画面および下位ジョブ・サービスが参照／更新する PostgreSQL テーブル一覧。",
                'children' => $dbTables,
            ];
        }

        return [
            'label' => "{$uri} {$title}",
            'sub' => $target,
            'layer' => 'ui',
            'file' => $rel,
            'line' => 1,
            'desc' => "Livewire ページ（{$target}）。ルート: {$uri}",
            'children' => $children,
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildControllerBranch(): ?array
    {
        $children = [];

        foreach ($this->classIndex as $fqcn => $meta) {
            if (! str_starts_with($fqcn, 'App\\Http\\Controllers\\') || $meta['short'] === 'Controller') {
                continue;
            }

            foreach ($meta['methods'] as $methodName => $info) {
                $children[] = [
                    'label' => "{$meta['short']}::{$methodName}()",
                    'sub' => $info['desc'] !== '' ? Str::limit($info['desc'], 38) : 'Controller エンドポイント',
                    'layer' => 'action',
                    'file' => $meta['file'],
                    'line' => $info['line'],
                    'desc' => $info['desc'] !== '' ? $info['desc'] : ($meta['desc'] ?: "{$meta['short']}::{$methodName}()"),
                    'children' => $this->expandCalls($info['calls'], depth: 0, visited: [$fqcn]),
                ];
            }
        }

        if ($children === []) {
            return null;
        }

        return [
            'label' => 'ファイル配信 Controller',
            'sub' => 'app/Http/Controllers/*',
            'layer' => 'ui',
            'file' => 'routes/web.php',
            'line' => 1,
            'desc' => 'OKF ダウンロード・図解画像配信などのコントローラ。',
            'children' => $children,
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildCliBranch(): ?array
    {
        $children = [];

        foreach ($this->classIndex as $fqcn => $meta) {
            if (! str_starts_with($fqcn, 'App\\Console\\Commands\\')) {
                continue;
            }

            $src = (string) file_get_contents(base_path($meta['file']));
            $sig = preg_match("/#\[Signature\('([^\s']+)/", $src, $sm) ? $sm[1] : $meta['short'];
            $handle = $meta['methods']['handle'] ?? null;
            $line = $handle['line'] ?? $meta['line'];
            $calls = $handle['calls'] ?? [];

            $children[] = [
                'label' => "{$sig} → {$meta['short']}::handle()",
                'sub' => $meta['desc'] !== '' ? Str::limit($meta['desc'], 38) : 'Artisan コマンド',
                'layer' => 'cli',
                'file' => $meta['file'],
                'line' => $line,
                'desc' => $meta['desc'] !== '' ? $meta['desc'] : "Artisan コマンド {$sig}",
                'children' => $this->expandCalls($calls, depth: 1, visited: [$fqcn]),
            ];
        }

        if ($children === []) {
            return null;
        }

        usort($children, static fn (array $a, array $b): int => strcmp($a['label'], $b['label']));

        return [
            'label' => sprintf('Artisan CLI（%d コマンド）', count($children)),
            'sub' => 'app/Console/Commands/*',
            'layer' => 'cli',
            'file' => $children[0]['file'],
            'line' => 1,
            'desc' => 'CLI・自動処理から呼び出す Artisan コマンド一覧。',
            'children' => $children,
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildSharedBladeBranch(): ?array
    {
        $dirs = ['layouts', 'auth', 'components', 'partials'];
        $children = [];

        foreach ($dirs as $subDir) {
            $fullDir = base_path("resources/views/{$subDir}");
            if (! File::isDirectory($fullDir)) {
                continue;
            }

            $files = File::files($fullDir);
            usort($files, static fn ($a, $b): int => strcmp($a->getFilename(), $b->getFilename()));

            foreach ($files as $file) {
                if (! str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }

                $rel = $this->relativePath($file->getPathname());
                $children[] = [
                    'label' => "{$subDir}/{$file->getFilename()}",
                    'sub' => match ($subDir) {
                        'layouts' => '共通レイアウト',
                        'auth' => '認証画面（Fortify）',
                        'components' => 'Blade コンポーネント',
                        default => 'Blade パーシャル',
                    },
                    'layer' => 'blade',
                    'file' => $rel,
                    'line' => 1,
                    'desc' => "共通 Blade テンプレート（{$rel}）。",
                    'children' => [],
                ];
            }
        }

        if ($children === []) {
            return null;
        }

        return [
            'label' => '共通レイアウト・認証・Blade 部品',
            'sub' => 'layouts / auth / components / partials',
            'layer' => 'blade',
            'file' => 'resources/views/layouts/app.blade.php',
            'line' => 1,
            'desc' => '全画面共通のレイアウト、Fortify 認証画面、共通 Blade 部品。',
            'children' => $children,
        ];
    }

    /**
     * @param  list<array{fqcn: string, method: ?string}>  $calls
     * @param  list<string>  $visited
     * @return list<array<string, mixed>>
     */
    private function expandCalls(array $calls, int $depth, array $visited): array
    {
        if ($depth >= 4) {
            return [];
        }

        $nodes = [];
        $seen = [];

        foreach ($calls as $call) {
            $fqcn = $call['fqcn'];
            $method = $call['method'];
            if (! isset($this->classIndex[$fqcn]) || in_array($fqcn, $visited, true)) {
                continue;
            }

            $meta = $this->classIndex[$fqcn];
            $resolvedMethod = $this->pickMethod($meta, $method);
            $key = $fqcn.'::'.($resolvedMethod ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $methodInfo = $resolvedMethod !== null ? ($meta['methods'][$resolvedMethod] ?? null) : null;
            $line = $methodInfo['line'] ?? $meta['line'];
            if ($meta['layer'] === 'db') {
                $tableName = Str::snake(Str::pluralStudly($meta['short']));
                $label = "{$tableName} ({$meta['short']})";
                $sub = 'DB テーブル / Model';
            } else {
                $label = $resolvedMethod !== null ? "{$meta['short']}::{$resolvedMethod}()" : $meta['short'];
                $sub = (($methodInfo['desc'] ?? '') !== '' ? $methodInfo['desc'] : $meta['desc']);
                $sub = $sub !== '' ? Str::limit($sub, 38) : $meta['file'];
            }
            $desc = ($methodInfo['desc'] ?? '') !== '' ? $methodInfo['desc'] : $meta['desc'];

            $childNodes = ($methodInfo !== null && $meta['layer'] !== 'db')
                ? $this->expandCalls($methodInfo['calls'], $depth + 1, [...$visited, $fqcn])
                : [];

            $nodes[] = [
                'label' => $label,
                'sub' => $sub,
                'layer' => $meta['layer'],
                'file' => $meta['file'],
                'line' => $line,
                'desc' => $desc !== '' ? $desc : "{$label}（{$meta['file']}）",
                'children' => $childNodes,
            ];
        }

        return $nodes;
    }

    /**
     * Collect unique DB table nodes referenced anywhere inside a page's subtree.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private function collectDbTables(array $nodes): array
    {
        $byLabel = [];
        $walk = function (array $list) use (&$walk, &$byLabel): void {
            foreach ($list as $node) {
                if (($node['layer'] ?? '') === 'db') {
                    $byLabel[$node['label']] ??= [
                        'label' => $node['label'],
                        'sub' => 'DB テーブル / Model',
                        'layer' => 'db',
                        'file' => $node['file'],
                        'line' => $node['line'],
                        'desc' => $node['desc'],
                        'children' => [],
                    ];
                }
                if (! empty($node['children'])) {
                    $walk($node['children']);
                }
            }
        };

        $walk($nodes);
        ksort($byLabel);

        return array_values($byLabel);
    }

    /** @param  array<string, mixed>  $meta */
    private function pickMethod(array $meta, ?string $hint): ?string
    {
        if ($meta['layer'] === 'db') {
            return null;
        }

        if ($hint !== null && isset($meta['methods'][$hint])) {
            return $hint;
        }

        foreach (['__invoke', 'handle', 'ask', 'run', 'schema', 'validate', 'record', 'dispatch'] as $preferred) {
            if (isset($meta['methods'][$preferred])) {
                return $preferred;
            }
        }

        $first = array_key_first($meta['methods']);

        return is_string($first) ? $first : null;
    }

    /** @return array<string, string> short name => FQCN */
    private function extractImports(string $src, string $currentNamespace): array
    {
        $imports = [];

        if (preg_match_all('/^use\s+(App\\\\[^;\s]+)(?:\s+as\s+(\w+))?;/m', $src, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $fqcn = $m[1];
                $alias = $m[2] ?? class_basename($fqcn);
                $imports[$alias] = $fqcn;
            }
        }

        // Same-namespace classes are also resolvable without an explicit use statement.
        if ($currentNamespace !== '') {
            foreach ($this->classIndex as $fqcn => $meta) {
                if (Str::beforeLast($fqcn, '\\') === $currentNamespace && ! isset($imports[$meta['short']])) {
                    $imports[$meta['short']] = $fqcn;
                }
            }
        }

        return $imports;
    }

    /**
     * @param  array<string, string>  $uses
     * @return array<string, array{line: int, desc: string, calls: list<array{fqcn: string, method: ?string}>}>
     */
    private function extractMethods(string $src, array $uses, ?string $selfFqcn): array
    {
        $methods = [];
        $pattern = '/^\s*public\s+(?:static\s+)?function\s+(\w+)\s*\(([^)]*)\)/m';

        if (! preg_match_all($pattern, $src, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        // Constructor property-promoted dependencies map ($this->prop => FQCN)
        $propTypes = [];
        if (preg_match('/function\s+__construct\s*\(([^)]*)\)/s', $src, $cm)) {
            if (preg_match_all('/(\w+)\s+\$(\w+)/', $cm[1], $pm, PREG_SET_ORDER)) {
                foreach ($pm as $p) {
                    if (isset($uses[$p[1]])) {
                        $propTypes[$p[2]] = $uses[$p[1]];
                    }
                }
            }
        }

        $count = count($matches[0]);
        for ($i = 0; $i < $count; $i++) {
            $name = $matches[1][$i][0];
            if ($name === '__construct') {
                continue;
            }

            $offset = $matches[0][$i][1];
            $nextOffset = ($i + 1 < $count) ? $matches[0][$i + 1][1] : strlen($src);
            $body = substr($src, $offset, $nextOffset - $offset);
            $line = substr_count(substr($src, 0, $offset), "\n") + 1;
            $desc = $this->extractLeadingDocSummary($src, $offset);

            $calls = $this->extractCallsFromBody($body, $matches[2][$i][0], $uses, $propTypes, $selfFqcn);

            $methods[$name] = [
                'line' => $line,
                'desc' => $desc,
                'calls' => $calls,
            ];
        }

        return $methods;
    }

    /**
     * @param  array<string, string>  $uses
     * @param  array<string, string>  $propTypes
     * @return list<array{fqcn: string, method: ?string}>
     */
    private function extractCallsFromBody(string $body, string $params, array $uses, array $propTypes, ?string $selfFqcn): array
    {
        $calls = [];
        $localTypes = [];

        // 1. Parameter type hints (e.g. handle(DecisionRecorder $recorder))
        if (preg_match_all('/(\w+)\s+\$(\w+)/', $params, $pm, PREG_SET_ORDER)) {
            foreach ($pm as $p) {
                if (isset($uses[$p[1]])) {
                    $localTypes[$p[2]] = $uses[$p[1]];
                    $calls[] = ['fqcn' => $uses[$p[1]], 'method' => null];
                }
            }
        }

        // 2. app(Foo::class)->bar() or app(Foo::class)(...)
        if (preg_match_all('/app\((\w+)::class\)(?:->(\w+)\s*\()?/', $body, $am, PREG_SET_ORDER)) {
            foreach ($am as $a) {
                if (isset($uses[$a[1]])) {
                    $calls[] = ['fqcn' => $uses[$a[1]], 'method' => $a[2] ?? null];
                }
            }
        }

        // 3. new Foo(...)
        if (preg_match_all('/new\s+(\w+)\b/', $body, $nm, PREG_SET_ORDER)) {
            foreach ($nm as $n) {
                if (isset($uses[$n[1]])) {
                    $calls[] = ['fqcn' => $uses[$n[1]], 'method' => null];
                }
            }
        }

        // 4. $this->prop->method()
        if (preg_match_all('/\$this->(\w+)->(\w+)\s*\(/', $body, $tm, PREG_SET_ORDER)) {
            foreach ($tm as $t) {
                if (isset($propTypes[$t[1]])) {
                    $calls[] = ['fqcn' => $propTypes[$t[1]], 'method' => $t[2]];
                }
            }
        }

        // 5. $param->method()
        if (preg_match_all('/\$(\w+)->(\w+)\s*\(/', $body, $lm, PREG_SET_ORDER)) {
            foreach ($lm as $l) {
                if (isset($localTypes[$l[1]])) {
                    $calls[] = ['fqcn' => $localTypes[$l[1]], 'method' => $l[2]];
                }
            }
        }

        // 6. Foo::method()
        if (preg_match_all('/\b(\w+)::(\w+)\s*\(/', $body, $sm, PREG_SET_ORDER)) {
            foreach ($sm as $s) {
                if (isset($uses[$s[1]])) {
                    $calls[] = ['fqcn' => $uses[$s[1]], 'method' => $s[2]];
                }
            }
        }

        return array_values(array_filter(
            $calls,
            static fn (array $c): bool => $c['fqcn'] !== $selfFqcn
        ));
    }

    /** @return list<array<string, mixed>> */
    private function extractBladeRefs(string $src): array
    {
        $refs = [];
        $seen = [];

        if (preg_match_all('/<x-([a-z0-9.-]+)/', $src, $cm)) {
            foreach (array_unique($cm[1]) as $name) {
                $rel = 'resources/views/components/'.str_replace('.', '/', $name).'.blade.php';
                if (File::isFile(base_path($rel)) && ! isset($seen[$rel])) {
                    $seen[$rel] = true;
                    $refs[] = [
                        'label' => "components/{$name}.blade.php",
                        'sub' => 'Blade コンポーネント',
                        'layer' => 'blade',
                        'file' => $rel,
                        'line' => 1,
                        'desc' => "<x-{$name}> コンポーネント。",
                        'children' => [],
                    ];
                }
            }
        }

        if (preg_match_all("/@include\(\s*'([^']+)'/", $src, $im)) {
            foreach (array_unique($im[1]) as $name) {
                $rel = 'resources/views/'.str_replace('.', '/', $name).'.blade.php';
                if (File::isFile(base_path($rel)) && ! isset($seen[$rel])) {
                    $seen[$rel] = true;
                    $refs[] = [
                        'label' => str_replace('.', '/', $name).'.blade.php',
                        'sub' => 'Blade パーシャル',
                        'layer' => 'blade',
                        'file' => $rel,
                        'line' => 1,
                        'desc' => "@include('{$name}') パーシャル。",
                        'children' => [],
                    ];
                }
            }
        }

        return $refs;
    }

    private function resolveLivewirePagePath(string $target): ?string
    {
        if (! str_starts_with($target, 'pages::')) {
            return null;
        }

        $rel = str_replace('.', '/', substr($target, strlen('pages::')));
        $dir = dirname($rel);
        $name = basename($rel);
        $prefix = $dir === '.' ? 'resources/views/pages/' : "resources/views/pages/{$dir}/";

        foreach (["{$prefix}⚡{$name}.blade.php", "{$prefix}{$name}.blade.php"] as $candidate) {
            if (File::isFile(base_path($candidate))) {
                return base_path($candidate);
            }
        }

        return null;
    }

    private function layerForFqcn(string $fqcn): string
    {
        return match (true) {
            str_starts_with($fqcn, 'App\\Actions\\'),
            str_starts_with($fqcn, 'App\\Jobs\\'),
            str_starts_with($fqcn, 'App\\Http\\Controllers\\') => 'action',
            str_starts_with($fqcn, 'App\\Models\\') => 'db',
            str_starts_with($fqcn, 'App\\Console\\Commands\\') => 'cli',
            default => 'service',
        };
    }

    private function extractLeadingDocSummary(string $src, int $offset): string
    {
        $before = rtrim(substr($src, max(0, $offset - 600), min($offset, 600)));

        if (! preg_match('/\/\*\*((?:(?!\*\/)[\s\S])*)\*\/(?:\s*#\[[^\]]+\])*\s*$/', $before, $m)) {
            return '';
        }

        foreach (preg_split('/\R/', $m[1]) ?: [] as $line) {
            $clean = trim(preg_replace('/^\s*\*\s?/', '', $line) ?? '');
            if ($clean !== '' && ! str_starts_with($clean, '@')) {
                return $clean;
            }
        }

        return '';
    }

    private function relativePath(string $fullPath): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/').'/';
        $norm = str_replace('\\', '/', $fullPath);

        return str_starts_with($norm, $base) ? substr($norm, strlen($base)) : $norm;
    }

    /** @param  array<string, mixed>  $tree */
    private function countNodes(array $tree): int
    {
        $count = 1;
        foreach ($tree['children'] ?? [] as $child) {
            $count += $this->countNodes($child);
        }

        return $count;
    }

    /** @param  array<string, mixed>  $tree */
    private function renderMarkdown(array $tree): string
    {
        $lines = [
            '# ctg_1 アーキテクチャ・マインドマップ（UI 層 → 下位関数 → DB）',
            '',
            '> **自動生成ファイル**: `./vendor/bin/sail artisan ctg:generate-mindmap` でソースコードから最新の行番号・リンクを再生成できます。',
            '> - **Antigravity IDE 内**: 各リンクを `Ctrl + クリック`（または右クリック →「横に開く」）で該当ファイルの行へ直接ジャンプできます。',
            '> - **ブラウザで開閉・検索**: [ctg1_mindmap.html](ctg1_mindmap.html) を開くと、検索自動フォーカス・開閉・`antigravity://` 別窓ジャンプ付きで閲覧できます。',
            '',
        ];

        foreach ($tree['children'] ?? [] as $idx => $branch) {
            $num = $idx + 1;
            $lines[] = '---';
            $lines[] = '';
            $lines[] = sprintf('## %d. %s', $num, $branch['label']);
            if (! empty($branch['file'])) {
                $lines[] = sprintf('- ファイル: [%s](../%s#L%d)', basename($branch['file']), $branch['file'], $branch['line'] ?? 1);
            }
            foreach ($branch['children'] ?? [] as $child) {
                $this->appendMarkdownNode($lines, $child, 0);
            }
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<string>  $lines
     * @param  array<string, mixed>  $node
     */
    private function appendMarkdownNode(array &$lines, array $node, int $indent): void
    {
        $pad = str_repeat('  ', $indent);
        $label = $node['label'];
        $link = ! empty($node['file'])
            ? sprintf('[%s](../%s#L%d)', $label, $node['file'], $node['line'] ?? 1)
            : $label;
        $sub = isset($node['sub']) && $node['sub'] !== '' && $node['sub'] !== ($node['file'] ?? '')
            ? ' — '.$node['sub']
            : '';

        $lines[] = "{$pad}- {$link}{$sub}";

        foreach ($node['children'] ?? [] as $child) {
            $this->appendMarkdownNode($lines, $child, $indent + 1);
        }
    }

    /** @param  array<string, mixed>  $tree */
    private function renderHtml(array $tree): string
    {
        $json = json_encode($tree, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $templatePath = base_path('docs/ctg1_mindmap.html');

        if (File::isFile($templatePath)) {
            $existing = (string) file_get_contents($templatePath);
            $replaced = preg_replace_callback(
                '/const DATA = \{[\s\S]*?\n\};/',
                static fn (): string => 'const DATA = '.$json.';',
                $existing,
                1,
                $count
            );

            if ($replaced !== null && $count === 1) {
                return $replaced;
            }
        }

        // Fallback minimal viewer if docs/ctg1_mindmap.html does not exist yet.
        return "<!DOCTYPE html><html lang=\"ja\"><head><meta charset=\"utf-8\"><title>ctg_1 Mindmap</title></head><body><pre>{$json}</pre></body></html>";
    }
}
