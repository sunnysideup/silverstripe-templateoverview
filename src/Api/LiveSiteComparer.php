<?php

declare(strict_types=1);

namespace Sunnysideup\TemplateOverview\Api;

use GuzzleHttp\Client;
use GuzzleHttp\TransferStats;
use Psr\SimpleCache\CacheInterface;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use Throwable;

/**
 * Compares the public HTML, CSS and JS of this site (MYSITE) with another site (LIVE).
 *
 * Environment variables:
 *  - SS_TEMPLATE_OVERVIEW_LIVE_URL_REVIEW: base url of the site to review against (LIVE). Required.
 *  - SS_TEMPLATE_OVERVIEW_MYSITE_OVERRIDE_URL: base url of the site being reviewed (MYSITE). Defaults to the current site.
 *  - SS_TEMPLATE_OVERVIEW_REVIEW_DELAY_MS: minimum time between two requests to LIVE (default: see delay_ms).
 *
 * Only public pages are compared (no login), on both sites.
 * Requests to LIVE are spaced out (see delay_ms) and slowed down if LIVE says "too many requests".
 */
class LiveSiteComparer
{
    use Configurable;
    use Injectable;

    public const ENV_LIVE_URL = 'SS_TEMPLATE_OVERVIEW_LIVE_URL_REVIEW';

    public const ENV_SITE_URL = 'SS_TEMPLATE_OVERVIEW_MYSITE_OVERRIDE_URL';

    public const ENV_DELAY = 'SS_TEMPLATE_OVERVIEW_REVIEW_DELAY_MS';

    /**
     * Minimum milliseconds between two requests to LIVE.
     */
    private static int $delay_ms = 1500;

    private static int $timeout_seconds = 30;

    /**
     * How often we retry when LIVE answers 429 or 503, and how long we wait first
     * (a Retry-After header wins). The wait doubles each time.
     */
    private static int $max_retries = 2;

    private static int $backoff_seconds = 10;

    /**
     * Files bigger than this are not compared.
     */
    private static int $max_asset_bytes = 3000000;

    /**
     * How long the result of comparing a CSS / JS file is remembered,
     * so a file used on every page is fetched from LIVE once, not once per page.
     */
    private static int $asset_cache_seconds = 600;

    private static bool $verify_ssl = true;

    /**
     * Same idea as CheckAllTemplatesResponseController.user_agent:
     * keep "bot", "crawl", "spider", "fetch", "scrape" and "http" out of it.
     */
    private static string $user_agent = 'Mozilla/5.0 (compatible; TemplateOverview live comparison)';

    private ?Client $client = null;

    /**
     * Result of comparing assets during this run, by path.
     *
     * @var array<string, array<int, array<string, string>>>
     */
    private array $assetResults = [];

    private float $lastLiveRequest = 0.0;

    public function setClient(Client $client): static
    {
        $this->client = $client;

        return $this;
    }

    public static function get_live_base_url(): string
    {
        return rtrim((string) Environment::getEnv(self::ENV_LIVE_URL), '/');
    }

    public static function get_my_site_base_url(): string
    {
        $url = (string) Environment::getEnv(self::ENV_SITE_URL);

        return rtrim($url !== '' ? $url : Director::absoluteBaseURL(), '/');
    }

    /**
     * Returns a reason why we can not compare, or an empty string if all is good.
     */
    public function getProblem(): string
    {
        if (! Director::isDev()) {
            return 'The live comparison can only be run in dev mode.';
        }

        $live = self::get_live_base_url();
        if ($live === '') {
            return 'Set the ' . self::ENV_LIVE_URL . ' environment variable (e.g. https://www.example.com) to compare with the live site.';
        }

        foreach ([self::ENV_LIVE_URL => $live, self::ENV_SITE_URL => self::get_my_site_base_url()] as $name => $url) {
            $parts = parse_url($url);
            if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === '' || isset($parts['user'])) {
                return $name . ' must be an http(s) url without credentials, e.g. https://www.example.com';
            }
        }

        if (strcasecmp(self::get_live_base_url(), self::get_my_site_base_url()) === 0) {
            return 'The live site and this site are the same (' . $live . '), there is nothing to compare.';
        }

        return '';
    }

    /**
     * Compare one page.
     *
     * @param string $link relative link, e.g. /about-us/
     *
     * @return array{status: string, summary: string, differences: array<int, array<string, string>>}
     *                                                                                                  status is one of: same, different, skipped, error
     */
    public function compareLink(string $link): array
    {
        $problem = $this->getProblem();
        if ($problem !== '') {
            return $this->result('error', $problem);
        }

        $path = $this->toPath($link);
        $mySiteBase = self::get_my_site_base_url();
        $liveBase = self::get_live_base_url();
        $hosts = [$mySiteBase, $liveBase];

        $mySite = $this->fetch($mySiteBase . $path, false);
        $live = $this->fetch($liveBase . $path, true);

        if ($live['error'] !== '' || $mySite['error'] !== '') {
            return $this->result('error', 'Could not fetch: ' . trim($live['error'] . ' ' . $mySite['error']));
        }

        // The live server (or a firewall in front of it) refuses us. That says nothing about the site itself.
        if (in_array($live['status'], [401, 403], true) && $mySite['status'] !== $live['status']) {
            return $this->result('skipped', 'LIVE refused access (HTTP ' . $live['status'] . '), not compared');
        }

        $differences = [];
        if ($mySite['status'] !== $live['status']) {
            $differences[] = $this->statusDifference('HTTP status: MYSITE ' . $mySite['status'] . ', LIVE ' . $live['status']);
        } elseif ($mySite['path'] !== $live['path']) {
            $differences[] = $this->statusDifference('Redirects to a different place: MYSITE ' . $mySite['path'] . ', LIVE ' . $live['path']);
        }

        if ($mySite['status'] === 200 && $live['status'] === 200) {
            $differences = array_merge($differences, $this->diffBodies($mySite, $live, $hosts, $path));
        }

        $result = $this->resultFromDifferences($differences);
        // "html" pages are compared with each other when we work out what is site-wide
        $result['pageType'] = str_contains(strtolower((string) $mySite['type']), 'html') ? 'html' : 'other';

        return $result;
    }

    /**
     * @param array<string, mixed> $mySite
     * @param array<string, mixed> $live
     * @param array<string>        $hosts
     *
     * @return array<int, array<string, string>>
     */
    protected function diffBodies(array $mySite, array $live, array $hosts, string $path): array
    {
        $differ = LiveSiteContentDiffer::singleton();
        $type = strtolower((string) $mySite['type'] . ' ' . (string) $live['type']);
        if (str_contains($type, 'html')) {
            $differences = $differ->diffHtml($mySite['body'], $live['body'], $hosts);
            // A file only one page links to is already reported as a different <link> / <script> tag.
            $mySiteAssets = $this->findAssets($mySite['body'], $hosts);
            $liveAssets = $this->findAssets($live['body'], $hosts);
            foreach (array_intersect_key($mySiteAssets, $liveAssets) as $assetPath => $kind) {
                $differences = array_merge($differences, $this->compareAsset($assetPath, $kind, $hosts));
            }

            return $differences;
        }

        if (preg_match('#text|json|xml|javascript#', $type)) {
            return $differ->diffText($mySite['body'], $live['body'], $path, $hosts);
        }

        if (md5((string) $mySite['body']) !== md5((string) $live['body'])) {
            return [$this->statusDifference('File content is different: ' . $path)];
        }

        return [];
    }

    /**
     * Stylesheets and scripts on our own sites (either of them).
     *
     * @param array<string> $hosts
     *
     * @return array<string, string> path => css|js
     */
    protected function findAssets(string $html, array $hosts): array
    {
        $found = [];
        $hostNames = array_map(static fn (string $h): string => strtolower((string) parse_url($h, PHP_URL_HOST)), $hosts);
        $html = (string) preg_replace('#<!--.*?-->#s', '', $html);
        preg_match_all('#<(link|script)\b[^>]*>#i', $html, $tags);
        foreach ($tags[0] as $tag) {
            $isScript = stripos($tag, '<script') === 0;
            if ($isScript) {
                $attribute = 'src';
            } elseif (preg_match('#\srel=["\']?stylesheet#i', $tag)) {
                $attribute = 'href';
            } else {
                continue;
            }

            if (! preg_match('#\s' . $attribute . '=(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', $tag, $m)) {
                continue;
            }

            $url = html_entity_decode($m[1] !== '' ? $m[1] : ($m[2] ?? '') . ($m[3] ?? ''));
            $parts = parse_url(str_starts_with($url, '//') ? 'https:' . $url : $url);
            if (! is_array($parts) || ($parts['path'] ?? '') === '') {
                continue;
            }

            if (isset($parts['host']) && ! in_array(strtolower($parts['host']), $hostNames, true)) {
                continue; // third party
            }

            $found['/' . ltrim($parts['path'], '/')] = $isScript ? 'js' : 'css';
        }

        ksort($found);

        return $found;
    }

    /**
     * @param array<string> $hosts
     *
     * @return array<int, array<string, string>>
     */
    protected function compareAsset(string $path, string $kind, array $hosts): array
    {
        if (isset($this->assetResults[$path])) {
            return $this->assetResults[$path];
        }

        $cache = $this->getCache();
        $cacheKey = 'liveassets_' . md5(self::get_my_site_base_url() . '|' . self::get_live_base_url() . '|' . $path);
        $cached = $cache?->get($cacheKey);
        if (is_array($cached)) {
            return $this->assetResults[$path] = $cached;
        }

        $mySite = $this->fetch(self::get_my_site_base_url() . $path, false);
        $live = $this->fetch(self::get_live_base_url() . $path, true);
        $differences = [];
        if ($mySite['error'] !== '' || $live['error'] !== '') {
            // not cached: could be a one off
            return [$this->statusDifference('Could not fetch ' . $path . ': ' . trim($mySite['error'] . ' ' . $live['error']), $kind, $path)];
        }

        if ($mySite['status'] !== $live['status']) {
            $differences[] = $this->statusDifference($path . ' HTTP status: MYSITE ' . $mySite['status'] . ', LIVE ' . $live['status'], $kind, $path);
        } elseif ($mySite['status'] === 200) {
            $max = (int) static::config()->get('max_asset_bytes');
            if (strlen((string) $mySite['body']) > $max || strlen((string) $live['body']) > $max) {
                $differences[] = $this->statusDifference($path . ' is too big to compare', $kind, $path);
            } elseif ($mySite['body'] !== $live['body']) {
                $differences = LiveSiteContentDiffer::singleton()->diffCode($mySite['body'], $live['body'], $kind, $path, $hosts);
            }
        }

        $this->assetResults[$path] = $differences;
        $cache?->set($cacheKey, $differences, (int) static::config()->get('asset_cache_seconds'));

        return $differences;
    }

    /**
     * @return array{status: int, type: string, body: string, path: string, error: string}
     */
    protected function fetch(string $url, bool $isLive): array
    {
        $result = ['status' => 0, 'type' => '', 'body' => '', 'path' => '', 'error' => ''];
        $maxRetries = (int) static::config()->get('max_retries');
        $wait = (int) static::config()->get('backoff_seconds');
        for ($attempt = 0; $attempt <= $maxRetries; ++$attempt) {
            if ($isLive) {
                $this->throttle();
            }

            $effectiveUri = $url;
            try {
                $response = $this->getClient()->request('GET', $url, [
                    'http_errors' => false,
                    'on_stats' => static function (TransferStats $stats) use (&$effectiveUri): void {
                        $effectiveUri = (string) $stats->getEffectiveUri();
                    },
                ]);
            } catch (Throwable $throwable) {
                $result['error'] = ($isLive ? 'LIVE' : 'MYSITE') . ' ' . $url . ' (' . $throwable->getMessage() . ')';

                return $result;
            } finally {
                if ($isLive) {
                    $this->markLiveRequest();
                }
            }

            $status = $response->getStatusCode();
            if ($isLive && in_array($status, [429, 503], true) && $attempt < $maxRetries) {
                $retryAfter = (int) $response->getHeaderLine('Retry-After');
                sleep(min(120, $retryAfter > 0 ? $retryAfter : $wait));
                $wait *= 2;

                continue;
            }

            if ($isLive && in_array($status, [429, 503], true)) {
                $result['error'] = 'LIVE answered HTTP ' . $status . ' (too many requests?) for ' . $url . '. Increase ' . self::ENV_DELAY . ' and try again.';

                return $result;
            }

            $result['status'] = $status;
            $result['type'] = $response->getHeaderLine('Content-Type');
            $result['body'] = (string) $response->getBody();
            $result['path'] = $this->toPath((string) parse_url($effectiveUri, PHP_URL_PATH));

            return $result;
        }

        return $result;
    }

    /**
     * Makes sure there is at least delay_ms between two requests to LIVE,
     * also when every page is tested in a separate PHP request (browser smoketest).
     */
    protected function throttle(): void
    {
        $delay = Environment::getEnv(self::ENV_DELAY);
        $delay = (int) ($delay !== false && $delay !== '' ? $delay : static::config()->get('delay_ms'));
        $cache = $this->getCache();
        $last = max($this->lastLiveRequest, (float) $cache?->get('lastliverequest'));
        $wait = $last + ($delay / 1000) - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1000000));
        }

    }

    protected function markLiveRequest(): void
    {
        $this->lastLiveRequest = microtime(true);
        $this->getCache()?->set('lastliverequest', $this->lastLiveRequest, 3600);
    }

    protected function getClient(): Client
    {
        if (! $this->client instanceof Client) {
            $this->client = new Client([
                'timeout' => (int) static::config()->get('timeout_seconds'),
                'allow_redirects' => ['max' => 5],
                'verify' => (bool) static::config()->get('verify_ssl'),
                'headers' => ['User-Agent' => (string) static::config()->get('user_agent')],
            ]);
        }

        return $this->client;
    }

    protected function getCache(): ?CacheInterface
    {
        try {
            return Injector::inst()->get(CacheInterface::class . '.templateoverview');
        } catch (Throwable) {
            return null;
        }
    }

    protected function toPath(string $link): string
    {
        $hash = strpos($link, '#');
        if ($hash !== false) {
            $link = substr($link, 0, $hash);
        }

        // a link can be absolute (e.g. http://mysite/about/), make sure we only ever use the path and query
        $parts = parse_url($link);
        if (is_array($parts) && isset($parts['host'])) {
            $link = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        }

        return '/' . ltrim($link, '/');
    }

    /**
     * @return array<string, string>
     */
    protected function statusDifference(string $text, string $kind = 'status', string $source = 'page'): array
    {
        return [
            'key' => md5($kind . '|' . $source . '|' . $text),
            'kind' => $kind,
            'source' => $source,
            'side' => '',
            'text' => $text,
            'group' => LiveSiteContentDiffer::group_for($kind, $text, 'chunk', $source),
        ];
    }

    /**
     * @param array<int, array<string, string>> $differences
     */
    protected function resultFromDifferences(array $differences): array
    {
        if ($differences === []) {
            return $this->result('same', 'Same as live');
        }

        return $this->result(
            'different',
            count($differences) . ' difference' . (count($differences) === 1 ? '' : 's'),
            $differences
        );
    }

    protected function result(string $status, string $summary, array $differences = []): array
    {
        return ['status' => $status, 'summary' => $summary, 'differences' => $differences];
    }
}
