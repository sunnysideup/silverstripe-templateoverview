<?php

declare(strict_types=1);

namespace Sunnysideup\TemplateOverview\Api;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/**
 * Collects the result for every page and groups identical differences,
 * so that a difference that is on every page (e.g. a changed header)
 * is listed once, with the number of pages it was found on.
 */
class LiveSiteDifferenceCollector
{
    use Configurable;
    use Injectable;

    /**
     * A difference found on at least this share of the pages (0 - 1) is called "site-wide".
     */
    private static float $site_wide_share = 0.9;

    /**
     * Site-wide only means something if we looked at at least this many pages.
     */
    private static int $site_wide_min_pages = 3;

    /**
     * @var array<string, array{kind: string, source: string, side: string, text: string, group: string, links: array<string>}>
     */
    private array $grouped = [];

    /**
     * @var array<string, array{status: string, summary: string, keys: array<string>, type: string}>
     */
    private array $pages = [];

    /**
     * @param array{status: string, summary: string, differences: array<int, array<string, string>>} $result from LiveSiteComparer::compareLink()
     */
    public function add(string $link, array $result): void
    {
        $keys = [];
        foreach ($result['differences'] as $difference) {
            $key = $difference['key'];
            $keys[] = $key;
            if (! isset($this->grouped[$key])) {
                $this->grouped[$key] = [
                    'kind' => $difference['kind'],
                    'source' => $difference['source'],
                    'side' => $difference['side'],
                    'text' => $difference['text'],
                    'group' => $difference['group'] ?? $difference['kind'],
                    'links' => [],
                ];
            }

            $this->grouped[$key]['links'][] = $link;
        }

        $this->pages[$link] = ['status' => $result['status'], 'summary' => $result['summary'], 'keys' => $keys, 'type' => $result['pageType'] ?? 'other'];
    }

    /**
     * @return array<string, array{status: string, summary: string, keys: array<string>, type: string}>
     */
    public function getPages(): array
    {
        return $this->pages;
    }

    /**
     * Pages that were actually compared (not skipped, no error).
     */
    public function getPagesCompared(): int
    {
        return count($this->getComparedPages());
    }

    public function getPagesDifferent(): int
    {
        return count(array_filter($this->getComparedPages(), static fn (array $page): bool => $page['keys'] !== []));
    }

    public function getFirstDifferentPage(): string
    {
        foreach ($this->pages as $link => $page) {
            if ($page['status'] === 'different') {
                return $link;
            }
        }

        return '';
    }

    /**
     * @return array<string, int> status => number of pages
     */
    public function getStatusCounts(): array
    {
        $counts = ['same' => 0, 'different' => 0, 'skipped' => 0, 'error' => 0];
        foreach ($this->pages as $page) {
            $counts[$page['status']] = ($counts[$page['status']] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Most common differences first.
     *
     * @return array<string, array{kind: string, source: string, side: string, text: string, group: string, links: array<string>}> by key
     */
    public function getGrouped(): array
    {
        $grouped = $this->grouped;
        uasort($grouped, static fn (array $a, array $b): int => count($b['links']) <=> count($a['links']));

        return $grouped;
    }

    /**
     * A difference is compared with the pages of the same type (e.g. HTML pages),
     * so images, PDFs and sitemaps do not stop a difference on every web page from being site-wide.
     */
    public function isSiteWide(string $key): bool
    {
        if (! isset($this->grouped[$key])) {
            return false;
        }

        $type = $this->pages[$this->grouped[$key]['links'][0]]['type'] ?? 'other';
        $compared = count(array_filter($this->getComparedPages(), static fn (array $page): bool => $page['type'] === $type));
        if ($compared < (int) static::config()->get('site_wide_min_pages')) {
            return false;
        }

        return count($this->grouped[$key]['links']) / $compared >= (float) static::config()->get('site_wide_share');
    }

    /**
     * Differences on (nearly) every page, by group, e.g. 'HTML <meta>' => [key => difference].
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function getSiteWideByGroup(): array
    {
        return $this->byGroup(true);
    }

    /**
     * All other differences, by group.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function getOtherByGroup(): array
    {
        return $this->byGroup(false);
    }

    /**
     * Differences that are NOT site-wide for one page.
     *
     * @return array<int, string> keys
     */
    public function getPageSpecificKeys(string $link): array
    {
        return array_values(array_filter(
            $this->pages[$link]['keys'] ?? [],
            fn (string $key): bool => ! $this->isSiteWide($key)
        ));
    }

    public static function side_label(string $side): string
    {
        return match ($side) {
            LiveSiteContentDiffer::SIDE_MYSITE => 'only on MYSITE',
            LiveSiteContentDiffer::SIDE_LIVE => 'only on LIVE',
            default => '',
        };
    }

    /**
     * @return array<string, array{status: string, summary: string, keys: array<string>, type: string}>
     */
    private function getComparedPages(): array
    {
        return array_filter($this->pages, static fn (array $page): bool => in_array($page['status'], ['same', 'different'], true));
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function byGroup(bool $siteWide): array
    {
        $groups = [];
        foreach ($this->getGrouped() as $key => $difference) {
            if ($this->isSiteWide($key) === $siteWide) {
                $groups[$difference['group']][$key] = $difference;
            }
        }

        // biggest groups first
        uasort($groups, static fn (array $a, array $b): int => count($b) <=> count($a));

        return $groups;
    }
}
