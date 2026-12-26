<?php

namespace App\Services\Web;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fetches a public web page and extracts its main text (contextGraph.md §4.2, P-011).
 * Follows video_manager's WebPageClient. A GitHub repository is read as its README.
 */
class WebPageClient
{
    /** Longer text is cut; the cut is recorded on the trace. */
    public const MAX_TEXT_CHARS = 200_000;

    /** Below this the page is taken as unreadable (rendered by JavaScript, or a login wall). */
    private const MIN_TEXT_CHARS = 50;

    private const MAX_BYTES = 10 * 1024 * 1024;

    private const USER_AGENT = 'Mozilla/5.0 (compatible; ctg_1/1.0)';

    private const NOISE_TAGS = ['script', 'style', 'noscript', 'template', 'svg', 'iframe', 'nav', 'footer', 'header', 'aside', 'form', 'button'];

    private const BLOCK_TAGS = ['p', 'div', 'section', 'article', 'main', 'li', 'ul', 'ol', 'dl', 'dt', 'dd', 'tr', 'table', 'pre', 'blockquote', 'br', 'hr', 'figure', 'figcaption'];

    public function __construct(private readonly HostGuard $guard) {}

    /** @throws WebPageException */
    public function fetch(string $url): WebPage
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        if ($readme = $this->githubReadme($url)) {
            $markdown = $this->utf8Body($this->get($readme, ['Accept' => 'application/vnd.github.raw']));
            // Logos and badges are embedded as HTML tags; the Markdown itself stays.
            $markdown = (string) preg_replace('#</?(p|img|a|div|br|picture|source|h[1-6]|sup|sub|span|center)\b[^>]*>#i', '', $markdown);

            return $this->page(self::normalizeText($markdown), title: trim((string) parse_url($url, PHP_URL_PATH), '/'), siteName: 'GitHub');
        }

        $response = $this->get($url);
        $type = strtolower($response->header('Content-Type'));

        if (str_contains($type, 'text/plain') || str_contains($type, 'markdown')) {
            return $this->page(self::normalizeText($this->utf8Body($response)), title: basename((string) parse_url($url, PHP_URL_PATH)) ?: $host, siteName: $host);
        }

        if ($type !== '' && ! str_contains($type, 'html')) {
            throw new WebPageException("この形式（{$type}）は取得できません。本文を貼り付けると取り込めます。", needsPaste: true);
        }

        $document = $this->document($this->utf8Body($response));
        $xpath = new DOMXPath($document);
        $meta = fn (string $key) => $this->meta($xpath, $key);
        $title = $meta('og:title') ?? (trim((string) preg_replace('/\s+/u', ' ', (string) $xpath->query('//title')->item(0)?->textContent)) ?: $host);
        $image = $meta('og:image') ?? $meta('twitter:image');

        return $this->page(
            $this->mainText($document, $xpath), // removes nodes, so the metadata above is read first
            title: $title,
            siteName: $meta('og:site_name') ?? $host,
            description: $meta('og:description') ?? $meta('description'),
            imageUrl: $image ? $this->absoluteUrl($image, $url) : null,
            publishedAt: $this->parseDate($meta('article:published_time')),
        );
    }

    /** Trims each line, drops control characters and collapses runs of blank lines. */
    public static function normalizeText(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', mb_scrub($text, 'UTF-8'));
        $lines = array_map(
            fn (string $line) => trim((string) preg_replace('/[ \t\x{00A0}\x{3000}]+/u', ' ', $line)),
            preg_split('/\R/u', $text),
        );

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /** @throws WebPageException */
    private function page(string $text, string $title, string $siteName, ?string $description = null, ?string $imageUrl = null, ?Carbon $publishedAt = null): WebPage
    {
        if (mb_strlen($text) < self::MIN_TEXT_CHARS) {
            throw new WebPageException('ページから本文を読み取れませんでした（JavaScript で表示するページや、ログインが必要なページの可能性があります）。本文を貼り付けると取り込めます。', needsPaste: true);
        }

        return new WebPage(
            text: mb_substr($text, 0, self::MAX_TEXT_CHARS),
            truncated: mb_strlen($text) > self::MAX_TEXT_CHARS,
            title: Str::limit($title, 250, ''),
            siteName: Str::limit($siteName, 250, ''),
            description: $description,
            imageUrl: $imageUrl,
            publishedAt: $publishedAt,
        );
    }

    /**
     * @param  array<string, string>  $headers
     *
     * @throws WebPageException
     */
    private function get(string $url, array $headers = []): Response
    {
        $this->guard->assertPublic($url);

        try {
            $response = Http::timeout(20)
                ->withHeaders(['User-Agent' => self::USER_AGENT, 'Accept-Language' => 'ja,en;q=0.8', ...$headers])
                ->withOptions([
                    'force_ip_resolve' => 'v4', // HostGuard checks the IPv4 addresses
                    'allow_redirects' => [
                        'max' => 5,
                        'protocols' => ['http', 'https'],
                        'on_redirect' => fn ($request, $response, $uri) => $this->guard->assertPublic((string) $uri),
                    ],
                ])
                ->get($url);
        } catch (ConnectionException) {
            throw new WebPageException('ページに接続できませんでした。URL を確認するか、時間をおいて再取り込みしてください。', temporary: true);
        }

        $status = $response->status();

        return match (true) {
            $response->successful() && strlen($response->body()) > self::MAX_BYTES => throw new WebPageException('ページが大きすぎるため取得できません。必要な部分を貼り付けると取り込めます。', needsPaste: true),
            $response->successful() => $response,
            in_array($status, [401, 403], true) => throw new WebPageException("ページを開けませんでした（{$status}）。ログインが必要なページなどは、本文を貼り付けると取り込めます。", needsPaste: true),
            $status === 404, $status === 410 => throw new WebPageException("ページが見つかりません（{$status}）。URL を確認してください。"),
            default => throw new WebPageException("ページを取得できませんでした（{$status}）。", temporary: $status === 429 || $status >= 500),
        };
    }

    /** README (API) for a repository's top page, the raw file for a Markdown file, otherwise null. */
    private function githubReadme(string $url): ?string
    {
        if (parse_url($url, PHP_URL_HOST) !== 'github.com') {
            return null;
        }

        $segments = array_values(array_filter(explode('/', (string) parse_url($url, PHP_URL_PATH))));

        if (count($segments) === 2) {
            return "https://api.github.com/repos/{$segments[0]}/{$segments[1]}/readme";
        }

        if (count($segments) >= 5 && $segments[2] === 'blob' && preg_match('/\.(md|markdown|txt)$/i', end($segments))) {
            return "https://raw.githubusercontent.com/{$segments[0]}/{$segments[1]}/".implode('/', array_slice($segments, 3));
        }

        return null;
    }

    /** Japanese sites may still use Shift_JIS or EUC-JP. */
    private function utf8Body(Response $response): string
    {
        $body = $response->body();
        $charset = Str::match('/charset=["\']?([\w-]+)/i', $response->header('Content-Type'))
            ?: Str::match('/<meta[^>]+charset=["\']?([\w-]+)/i', substr($body, 0, 4096));

        if (mb_check_encoding($body, 'UTF-8') && in_array(strtolower($charset), ['', 'utf-8', 'utf8'], true)) {
            return $body;
        }

        try {
            return mb_convert_encoding($body, 'UTF-8', $charset ?: 'SJIS-win,EUC-JP,UTF-8');
        } catch (Throwable) {
            return mb_convert_encoding($body, 'UTF-8', 'SJIS-win,EUC-JP,UTF-8');
        }
    }

    private function document(string $html): DOMDocument
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $document;
    }

    private function meta(DOMXPath $xpath, string $key): ?string
    {
        $value = trim((string) $xpath->query("//meta[@property='{$key}' or @name='{$key}']/@content")->item(0)?->nodeValue);

        return $value === '' ? null : $value;
    }

    /** Text of the largest main/article (or body), with headings, list items and paragraphs on their own lines. */
    private function mainText(DOMDocument $document, DOMXPath $xpath): string
    {
        foreach (self::NOISE_TAGS as $tag) {
            foreach (iterator_to_array($xpath->query("//{$tag}")) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        $root = collect(iterator_to_array($xpath->query('//main | //article')))
            ->sortByDesc(fn (DOMNode $node) => mb_strlen(trim($node->textContent)))
            ->first(fn (DOMNode $node) => mb_strlen(trim($node->textContent)) >= self::MIN_TEXT_CHARS)
            ?? $xpath->query('//body')->item(0);

        if ($root === null) {
            return '';
        }

        foreach (iterator_to_array($xpath->query('.//*', $root)) as $element) {
            /** @var DOMElement $element */
            $tag = strtolower($element->tagName);

            if (preg_match('/^h([1-6])$/', $tag, $level)) {
                $element->insertBefore($document->createTextNode("\n\n".str_repeat('#', (int) $level[1]).' '), $element->firstChild);
                $element->appendChild($document->createTextNode("\n"));
            } elseif ($tag === 'li') {
                $element->insertBefore($document->createTextNode("\n- "), $element->firstChild);
            } elseif (in_array($tag, self::BLOCK_TAGS, true)) {
                $element->appendChild($document->createTextNode("\n"));
            }
        }

        return self::normalizeText($root->textContent);
    }

    private function absoluteUrl(string $url, string $base): ?string
    {
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        if (str_starts_with($url, '//')) {
            return parse_url($base, PHP_URL_SCHEME).':'.$url;
        }

        return str_starts_with($url, '/') ? parse_url($base, PHP_URL_SCHEME).'://'.parse_url($base, PHP_URL_HOST).$url : null;
    }

    private function parseDate(?string $value): ?Carbon
    {
        try {
            return $value ? Carbon::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
