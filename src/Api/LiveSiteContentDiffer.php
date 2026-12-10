<?php

declare(strict_types=1);

namespace Sunnysideup\TemplateOverview\Api;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/**
 * Works out the MEANINGFUL differences between two versions of the same
 * HTML / CSS / JS document: white space, comments, host names, CSRF tokens,
 * nonces and cache-busters are ignored.
 *
 * Both documents are cut into small chunks (HTML: one tag or text per chunk,
 * CSS / JS: one statement or rule per chunk). Chunks are compared as a set
 * (with counts), so a block that has only moved is not reported.
 * That keeps the output short and makes the same change on many pages
 * produce identical difference keys (so it can be listed once).
 */
class LiveSiteContentDiffer
{
    use Configurable;
    use Injectable;

    public const SIDE_MYSITE = 'mysite';

    public const SIDE_LIVE = 'live';

    /**
     * Regular expressions; whatever they match is removed before comparing.
     * Add your own in yml. Keep them safe for the "i" modifier.
     *
     * @var array<string>
     */
    private static array $ignore_patterns = [
        // cache busters, e.g. app.css?m=1700000000 or app.js?x=1700000000
        '#[?&](?:amp;)?(?:m|v|ver)=\d+#i',
        '#[?&](?:amp;)?[a-z_]{1,5}=\d{8,}#i',
        // Cloudflare (Rocket Loader) prefixes script types with a hash, e.g. type="4ec6...-text/javascript"
        '#(\stype=["\'])[0-9a-f]{16,}-#i',
        // CSRF token in a hidden field, name first or value first
        '#(name=["\']SecurityID["\'][^>]*?\svalue=["\'])[^"\']*#i',
        '#(\svalue=["\'])[^"\']*(["\'][^>]*?name=["\']SecurityID["\'])#i',
        // Cloudflare (Rocket Loader) wraps inline event handlers
        '#if \(!window\.__cfRLUnblockHandlers\) return false; #',
        // CSRF token in JavaScript, e.g. "X-SecurityID": "abc123..."
        '#(SecurityID["\']?\s*[:=]\s*["\'])[0-9a-f]{16,}#i',
        // CSP nonces
        '#\snonce=["\'][^"\']*["\']#i',
    ];

    /**
     * Attributes that are never compared (they change per request or are added by a proxy).
     * A * at the end means "starts with".
     *
     * @var array<string>
     */
    private static array $ignore_attributes = ['nonce', 'integrity', 'crossorigin', 'data-cf*'];

    /**
     * Tags that contain any of these strings are left out, e.g. scripts a CDN or proxy adds to the page.
     *
     * @var array<string>
     */
    private static array $ignore_tags_containing = ['/cdn-cgi/', 'static.cloudflareinsights.com'];

    /**
     * Maximum number of differences returned for the HTML of one page.
     */
    private static int $max_differences_per_page = 500;

    /**
     * Maximum number of differences returned for inline scripts / styles of one page.
     */
    private static int $max_differences_inline = 50;

    /**
     * A CSS / JS / text file with more differences than this is reported as one summary
     * ("120 differences: 60 only on MYSITE, 60 only on LIVE") plus this many examples.
     */
    private static int $max_differences_per_file = 10;

    /**
     * How many examples to show for a different CSS / JS file. 0 (default) means: only say that the file is
     * different. Compiled files differ on every character after a rebuild, so examples are noise.
     */
    private static int $max_differences_per_code_file = 0;

    /**
     * Longest piece of a difference we show (the rest is cut off).
     */
    private static int $max_difference_length = 300;

    /**
     * Compare two HTML documents. Inline scripts and styles are compared
     * as JS and CSS.
     *
     * @param array<string> $hosts host names / base urls of both sites, they are treated as the same
     *
     * @return array<int, array<string, string>>
     */
    public function diffHtml(string $mySite, string $live, array $hosts = []): array
    {
        $mySite = $this->removeHosts($this->decodeProtectedEmails($mySite), $hosts);
        $live = $this->removeHosts($this->decodeProtectedEmails($live), $hosts);

        [$mySiteHtml, $mySiteInline] = $this->splitInline($mySite);
        [$liveHtml, $liveInline] = $this->splitInline($live);

        $differences = $this->diffChunks(
            $this->htmlChunks($mySiteHtml),
            $this->htmlChunks($liveHtml),
            'html',
            'page',
            (int) static::config()->get('max_differences_per_page'),
            false
        );

        foreach (['js', 'css'] as $kind) {
            $differences = array_merge(
                $differences,
                $this->diffChunks(
                    $mySiteInline[$kind] ?? [],
                    $liveInline[$kind] ?? [],
                    $kind,
                    'inline',
                    (int) static::config()->get('max_differences_inline'),
                    false
                )
            );
        }

        return $differences;
    }

    /**
     * Compare two CSS or JS files.
     *
     * @param string $kind css|js
     * @param string $source file path, used to group the differences
     *
     * @return array<int, array<string, string>>
     */
    public function diffCode(string $mySite, string $live, string $kind, string $source, array $hosts = []): array
    {
        $mySite = $this->removeHosts($mySite, $hosts);
        $live = $this->removeHosts($live, $hosts);

        return $this->diffChunks(
            $this->codeChunks($mySite, $kind),
            $this->codeChunks($live, $kind),
            $kind,
            $source,
            (int) static::config()->get('max_differences_per_code_file'),
            true
        );
    }

    /**
     * Compare any other text (e.g. JSON, XML, plain text) line by line.
     *
     * @return array<int, array<string, string>>
     */
    public function diffText(string $mySite, string $live, string $source, array $hosts = []): array
    {
        $chunks = function (string $text) use ($hosts): array {
            $text = $this->applyIgnorePatterns($this->removeHosts($text, $hosts));
            $lines = [];
            foreach (preg_split('/\R/', $text) ?: [] as $line) {
                $line = $this->collapse($line);
                if ($line !== '') {
                    $lines[] = $line;
                }
            }

            return $lines;
        };

        return $this->diffChunks($chunks($mySite), $chunks($live), 'text', $source, (int) static::config()->get('max_differences_per_file'), true);
    }

    /**
     * Replaces the host names of both sites (http, https, protocol relative,
     * JSON-escaped and URL-encoded, e.g. in share links) with a placeholder so they do not show up as a difference.
     *
     * @param array<string> $hosts e.g. ['https://www.example.com', 'http://example.local']
     */
    public function removeHosts(string $content, array $hosts): string
    {
        foreach ($hosts as $host) {
            $host = (string) parse_url($host, PHP_URL_HOST) ?: trim($host, '/');
            if ($host === '') {
                continue;
            }

            $content = (string) preg_replace(
                '#(?:https?(?::|%3A))?(?:\\\\?/|%2F){2}' . preg_quote($host, '#') . '(?::\d+)?#i',
                '{BASE}',
                $content
            );
        }

        return $content;
    }

    /**
     * @param array<string> $mySite
     * @param array<string> $live
     * @param int           $max       how many differences to return
     * @param bool          $summarise for files: if there are more than $max, start with one line that sums them up
     *
     * @return array<int, array<string, string>>
     */
    protected function diffChunks(array $mySite, array $live, string $kind, string $source, int $max, bool $summarise): array
    {
        $mySiteCounts = array_count_values($mySite);
        $liveCounts = array_count_values($live);
        $found = [];
        $totals = [self::SIDE_MYSITE => 0, self::SIDE_LIVE => 0];
        foreach ($mySiteCounts as $chunk => $count) {
            if ($count > ($liveCounts[$chunk] ?? 0)) {
                $found[] = [self::SIDE_MYSITE, (string) $chunk];
                ++$totals[self::SIDE_MYSITE];
            }
        }

        foreach ($liveCounts as $chunk => $count) {
            if ($count > ($mySiteCounts[$chunk] ?? 0)) {
                $found[] = [self::SIDE_LIVE, (string) $chunk];
                ++$totals[self::SIDE_LIVE];
            }
        }

        $maxLength = (int) static::config()->get('max_difference_length');
        $differences = [];
        if ($summarise && count($found) > $max) {
            $differences[] = $this->makeDifference(
                $kind,
                $source,
                '',
                sprintf(
                    'File is different: %d differences (%d only on MYSITE, %d only on LIVE)',
                    count($found),
                    $totals[self::SIDE_MYSITE],
                    $totals[self::SIDE_LIVE]
                ) . ($max > 0 ? sprintf(', first %d shown below', $max) : ''),
                'summary'
            );
        }

        foreach ($found as [$side, $chunk]) {
            if (count($differences) >= $max + ($summarise && count($found) > $max ? 1 : 0)) {
                if (! $summarise) {
                    $differences[] = $this->makeDifference($kind, $source, $side, '… and ' . (count($found) - $max) . ' more differences', 'more');
                }

                break;
            }

            if (mb_strlen($chunk) > $maxLength) {
                $chunk = mb_substr($chunk, 0, $maxLength) . '…';
            }

            $differences[] = $this->makeDifference($kind, $source, $side, $chunk);
        }

        return $differences;
    }

    /**
     * The key is the same for the same difference on any page,
     * that is what allows us to list a difference once.
     *
     * @return array<string, string>
     */
    protected function makeDifference(string $kind, string $source, string $side, string $text, string $type = 'chunk'): array
    {
        return [
            'key' => md5($kind . '|' . $source . '|' . $side . '|' . $type . '|' . $text),
            'kind' => $kind,
            'source' => $source,
            'side' => $side,
            'text' => $text,
            'group' => self::group_for($kind, $text, $type, $source),
        ];
    }

    /**
     * What sort of difference is this? Used to group them in reports, e.g. "HTML <meta>".
     */
    public static function group_for(string $kind, string $text, string $type = 'chunk', string $source = 'page'): string
    {
        $isFile = ! in_array($source, ['page', 'inline'], true);

        return match (true) {
            $kind === 'html' => $type === 'chunk' && preg_match('#^<([a-z][\w:-]*)#', $text, $m) ? 'HTML <' . $m[1] . '>' : 'HTML text',
            $kind === 'js' => $isFile ? 'JS file' : 'JS inline',
            $kind === 'css' => $isFile ? 'CSS file' : 'CSS inline',
            $kind === 'status' => 'Status / redirect / file',
            default => 'Text file',
        };
    }

    /**
     * Takes the content of inline scripts and styles out of the HTML.
     *
     * @return array{0: string, 1: array<string, array<string>>}
     */
    protected function splitInline(string $html): array
    {
        $inline = ['js' => [], 'css' => []];
        $html = (string) preg_replace('#<!--.*?-->#s', '', $html);
        $html = (string) preg_replace_callback(
            '#<(script|style)\b([^>]*)>(.*?)</\1\s*>#is',
            function (array $matches) use (&$inline): string {
                $isScript = strtolower($matches[1]) === 'script';
                $attributes = $matches[2];
                if ($isScript && preg_match('#\ssrc\s*=#i', $attributes)) {
                    return $matches[0];
                }

                $body = $this->applyIgnorePatterns($matches[3]);
                $kind = $isScript ? 'js' : 'css';
                $isJson = (bool) preg_match('#json#i', $attributes);
                $chunks = ($isJson ? $this->jsonChunks($body) : null) ?? $this->codeChunks($body, $kind, $isJson);
                $inline[$kind] = array_merge($inline[$kind], $chunks);

                return '<' . $matches[1] . $attributes . '></' . $matches[1] . '>';
            },
            $html
        );

        return [$html, $inline];
    }

    /**
     * @return array<string>
     */
    protected function htmlChunks(string $html): array
    {
        $html = $this->applyIgnorePatterns($html);
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $ignoreTags = (array) static::config()->get('ignore_tags_containing');
        $chunks = [];
        foreach ($parts as $part) {
            if (str_starts_with($part, '<')) {
                foreach ($ignoreTags as $ignore) {
                    if (str_contains($part, (string) $ignore)) {
                        continue 2;
                    }
                }

                $part = $this->normaliseTag($part);
            } else {
                $part = $this->collapse($this->decodeEntities($part));
            }

            // closing tags only repeat what the opening tags already say
            if ($part === '' || str_starts_with($part, '</')) {
                continue;
            }

            $chunks[] = $part;
        }

        return $chunks;
    }

    /**
     * Same tag, same result: tag and attribute names in lower case, attributes sorted,
     * classes sorted, entities decoded, "async" the same as async="", no "/" at the end.
     */
    protected function normaliseTag(string $tag): string
    {
        if (! preg_match('#^<\s*([a-zA-Z][\w:-]*)(.*?)/?>$#s', $tag, $m)) {
            return $this->collapse($tag);
        }

        $ignore = array_map('strtolower', (array) static::config()->get('ignore_attributes'));
        $isIgnored = static function (string $name) use ($ignore): bool {
            foreach ($ignore as $item) {
                if ($item === $name || (str_ends_with($item, '*') && str_starts_with($name, substr($item, 0, -1)))) {
                    return true;
                }
            }

            return false;
        };
        $attributes = [];
        preg_match_all('#([^\s=/"\'<>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?#', $m[2], $found, PREG_SET_ORDER);
        foreach ($found as $attribute) {
            $name = strtolower($attribute[1]);
            // the first one wins, like in a browser
            if (isset($attributes[$name]) || $isIgnored($name)) {
                continue;
            }

            $value = $this->collapse($this->decodeEntities($attribute[2] ?? '' ?: ($attribute[3] ?? '') ?: ($attribute[4] ?? '')));
            if ($name === 'class') {
                $classes = array_unique(array_filter(explode(' ', $value)));
                sort($classes);
                $value = implode(' ', $classes);
            }

            $attributes[$name] = $value;
        }

        // the defaults, so <script> and <script type="text/javascript"> are the same
        $tagName = strtolower($m[1]);
        $type = strtolower($attributes['type'] ?? '');
        if (($tagName === 'script' && in_array($type, ['text/javascript', 'application/javascript'], true))
            || (in_array($tagName, ['link', 'style'], true) && $type === 'text/css')) {
            unset($attributes['type']);
        }

        ksort($attributes);
        $out = '<' . $tagName;
        foreach ($attributes as $name => $value) {
            $out .= $value === '' ? ' ' . $name : ' ' . $name . '="' . $value . '"';
        }

        return $out . '>';
    }

    /**
     * Cloudflare can hide email addresses ("[email protected]"). The address is in the page,
     * scrambled with a simple XOR, so we put the real address back to be able to compare it.
     */
    protected function decodeProtectedEmails(string $html): string
    {
        $html = (string) preg_replace_callback(
            '#<(a|span)\b[^>]*\sdata-cfemail=["\']([0-9a-f]+)["\'][^>]*>.*?</\1>#is',
            fn (array $m): string => $this->decodeCloudflareEmail($m[2]),
            $html
        );

        return (string) preg_replace_callback(
            '#href=(["\'])/cdn-cgi/l/email-protection\#([0-9a-f]+)\1#i',
            fn (array $m): string => 'href=' . $m[1] . 'mailto:' . $this->decodeCloudflareEmail($m[2]) . $m[1],
            $html
        );
    }

    protected function decodeCloudflareEmail(string $hex): string
    {
        $key = hexdec(substr($hex, 0, 2));
        $out = '';
        for ($i = 2; $i + 1 < strlen($hex); $i += 2) {
            $out .= chr(hexdec(substr($hex, $i, 2)) ^ $key);
        }

        return $out;
    }

    protected function decodeEntities(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * JSON (e.g. JSON-LD) is compared by value: escaping and the order of keys do not matter.
     *
     * @return array<string>|null null if it is not valid JSON
     */
    protected function jsonChunks(string $json): ?array
    {
        $data = json_decode(trim($json), true);
        if (! is_array($data)) {
            return null;
        }

        $chunks = [];
        $flatten = function (mixed $value, string $path) use (&$flatten, &$chunks): void {
            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    $flatten($item, $path . '/' . $key);
                }

                return;
            }

            $chunks[] = $this->collapse($path . ' = ' . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        };
        $flatten($data, '');

        return $chunks;
    }

    /**
     * @return array<string>
     */
    protected function codeChunks(string $code, string $kind, bool $splitOnCommas = false): array
    {
        $code = $this->applyIgnorePatterns(ltrim($code, "\xEF\xBB\xBF"));
        if ($kind === 'js') {
            // "\u0026" is "&" in a JS string
            $code = str_ireplace(['\\u0026', '\\u003c', '\\u003e'], ['&', '<', '>'], $code);
        }

        $code = (string) preg_replace('#/\*.*?\*/#s', '', $code);
        $code = (string) preg_replace('~^\s*//[#@]\s*sourceMappingURL=.*$~m', '', $code);
        // CSS: one rule per chunk, so we can see which selector changed
        $splitOn = match (true) {
            $kind === 'css' => '/(?<=\})/',
            $splitOnCommas => '/(?<=[;{},])/',
            default => '/(?<=[;{}])/',
        };
        $chunks = [];
        foreach (preg_split($splitOn, $code) ?: [] as $chunk) {
            $chunk = $this->collapse($chunk);
            if ($chunk !== '') {
                $chunks[] = $chunk;
            }
        }

        return $chunks;
    }

    protected function applyIgnorePatterns(string $content): string
    {
        foreach ((array) static::config()->get('ignore_patterns') as $pattern) {
            // keep the group that surrounds the volatile value (e.g. the token), so only the value goes
            $content = (string) preg_replace_callback(
                (string) $pattern,
                fn (array $m): string => ($m[1] ?? '') . ($m[2] ?? ''),
                $content
            );
        }

        return $content;
    }

    protected function collapse(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }
}
