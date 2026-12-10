<?php

declare(strict_types=1);

namespace Sunnysideup\TemplateOverview\Api;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/**
 * Turns what a LiveSiteDifferenceCollector has collected into a report:
 * plain text for the command line and a stand-alone HTML file you can filter.
 *
 * Reading order: differences on (nearly) every page first (fix once, fixed everywhere),
 * then the differences on fewer pages, then the pages (including the ones that are the same).
 */
class LiveSiteReport
{
    use Configurable;
    use Injectable;

    /**
     * Where the HTML report is saved by the command line task, relative to the project folder.
     * Put it in a folder that is not published and not in git.
     */
    private static string $report_path = '_dev/tmp/live-comparison-report.html';

    public static function default_report_path(): string
    {
        return BASE_PATH . '/' . ltrim((string) static::config()->get('report_path'), '/');
    }

    public function __construct(
        private readonly LiveSiteDifferenceCollector $collector,
        private readonly string $mySiteUrl,
        private readonly string $liveUrl
    ) {
    }

    /**
     * @param int  $maxPerGroup how many differences to show for each group (the rest is in the HTML report)
     * @param bool $ansi        add bold / colour for terminals
     */
    public function toText(int $maxPerGroup = 8, int $width = 160, string $reportPath = '', bool $ansi = false): string
    {
        $counts = $this->collector->getStatusCounts();
        $pages = $this->collector->getPages();
        $heading = static fn (string $text): array => [
            '',
            $ansi ? "\033[1m" . $text . "\033[0m" : $text,
            str_repeat('-', max(72, mb_strlen($text))),
        ];

        $out = [];
        $out[] = $ansi ? "\033[1mComparison with the live site\033[0m" : 'Comparison with the live site';
        $out[] = '  MYSITE: ' . $this->mySiteUrl . ' · LIVE: ' . $this->liveUrl;
        $out[] = sprintf(
            '  %d page(s) · %d same · %d different · %d skipped · %d could not be compared',
            count($pages),
            $counts['same'],
            $counts['different'],
            $counts['skipped'],
            $counts['error']
        );
        if ($reportPath !== '') {
            $out[] = '  full report (open in a browser): ' . $reportPath;
        }

        $out = array_merge($out, $heading('1. Site-wide differences (on at least ' . round((float) LiveSiteDifferenceCollector::config()->get('site_wide_share') * 100) . '% of the pages)'));
        $out = array_merge($out, $this->textGroups($this->collector->getSiteWideByGroup(), $maxPerGroup, $width, false));

        $out = array_merge($out, $heading('2. Other differences (on fewer pages)'));
        $rollUp = $this->rollUp();
        if ($rollUp !== []) {
            $out[] = '  Roll-up: the same kind of tag with different values (details below and in the HTML report)';
            foreach (array_slice($rollUp, 0, 15) as $row) {
                $out[] = sprintf(
                    '      [%s] %s  %d different values, on %d page(s)',
                    LiveSiteDifferenceCollector::side_label($row['side']),
                    $this->shorten($row['shape'], 90),
                    $row['distinct'],
                    count($row['links'])
                );
            }

            if (count($rollUp) > 15) {
                $out[] = '      ... and ' . (count($rollUp) - 15) . ' more (see the HTML report)';
            }

            $out[] = '';
        }

        $out = array_merge($out, $this->textGroups($this->collector->getOtherByGroup(), $maxPerGroup, $width, true));

        $out = array_merge($out, $heading('3. Pages'));
        $out[] = sprintf('  %d page(s) the same as live (see the table above)', $counts['same']);
        foreach (['skipped', 'error'] as $status) {
            foreach ($pages as $link => $page) {
                if ($page['status'] === $status) {
                    $out[] = '  ' . strtoupper($status) . ' ' . $link . ': ' . $page['summary'];
                }
            }
        }

        $specific = [];
        foreach ($pages as $link => $page) {
            $specific[$link] = count($this->collector->getPageSpecificKeys($link));
        }

        arsort($specific);
        $top = array_filter(array_slice($specific, 0, 10, true));
        if ($top !== []) {
            $out[] = '  Most differences that are not site-wide:';
            foreach ($top as $link => $count) {
                $out[] = '    ' . $count . ' x ' . $link;
            }
        }

        $out[] = '';
        $out[] = str_repeat('-', 72);

        return implode("\n", $out);
    }

    public function toHtml(): string
    {
        $counts = $this->collector->getStatusCounts();
        $pages = $this->collector->getPages();
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Comparison with the live site</title>'
            . '<style>' . $this->css() . '</style></head><body>'
            . '<h1>Comparison with the live site</h1>'
            . '<p>MYSITE: <code>' . $this->e($this->mySiteUrl) . '</code> &mdash; LIVE: <code>' . $this->e($this->liveUrl) . '</code></p>'
            . '<p class="stats"><strong>' . count($pages) . '</strong> pages: '
            . '<span class="ok">' . $counts['same'] . ' same</span>, '
            . '<span class="bad">' . $counts['different'] . ' different</span>, '
            . $counts['skipped'] . ' skipped, ' . $counts['error'] . ' could not be compared.</p>'
            . '<p>Ignored: white space, comments, host names, CSRF tokens, nonces, cache-busters, attribute and class order, entity and JSON escaping, Cloudflare changes.</p>'
            . '<div class="controls"><label>Filter: <input type="search" id="filter" placeholder="type to filter all rows"></label> '
            . '<label><input type="checkbox" id="onlyPageSpecific"> hide site-wide differences</label></div>';

        $html .= '<section class="sitewide"><h2>1. Site-wide differences</h2>'
            . '<p>On at least ' . round((float) LiveSiteDifferenceCollector::config()->get('site_wide_share') * 100) . '% of the pages. Fix once, fixed everywhere.</p>'
            . $this->htmlGroups($this->collector->getSiteWideByGroup()) . '</section>';
        $html .= '<section><h2>2. Other differences</h2><p>On fewer pages. Open a row to see the pages.</p>'
            . $this->htmlRollUp()
            . $this->htmlGroups($this->collector->getOtherByGroup()) . '</section>';
        $html .= '<section><h2>3. Pages</h2>' . $this->htmlPages($pages) . '</section>';

        return $html . '<script>' . $this->js() . '</script></body></html>';
    }

    public function save(string $path): bool
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }

        return file_put_contents($path, $this->toHtml()) !== false;
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $groups
     *
     * @return array<string>
     */
    private function textGroups(array $groups, int $maxPerGroup, int $width, bool $showPages): array
    {
        if ($groups === []) {
            return ['  None.'];
        }

        $out = [];
        foreach ($groups as $group => $differences) {
            $out[] = '  ' . $group . ' (' . count($differences) . ')';
            $shown = 0;
            foreach ($differences as $difference) {
                if (++$shown > $maxPerGroup) {
                    $out[] = '      ... and ' . (count($differences) - $maxPerGroup) . ' more (see the HTML report)';

                    break;
                }

                $text = $this->shorten($difference['text'], $width);
                $side = LiveSiteDifferenceCollector::side_label($difference['side']);
                $source = $difference['source'] !== 'page' ? $difference['source'] . ': ' : '';
                $line = '      ' . ($side !== '' ? '[' . $side . '] ' : '') . $source . $text;
                if ($showPages) {
                    $links = $difference['links'];
                    $line .= '  (' . count($links) . ' page' . (count($links) === 1 ? '' : 's') . ': ' . implode(', ', array_slice($links, 0, 2)) . (count($links) > 2 ? ', ...' : '') . ')';
                }

                $out[] = $line;
            }
        }

        return $out;
    }

    /**
     * Differences on the same kind of tag that only differ in their values (e.g. a different
     * <meta name="created"> on every page) are rolled up into one line.
     *
     * @return array<int, array{shape: string, side: string, distinct: int, links: array<string>}>
     */
    private function rollUp(): array
    {
        $rows = [];
        foreach ($this->collector->getGrouped() as $key => $difference) {
            if ($this->collector->isSiteWide($key) || ! str_starts_with($difference['group'], 'HTML <')) {
                continue;
            }

            $shape = $this->shape($difference['text']);
            $id = $shape . '|' . $difference['side'];
            $rows[$id] ??= ['shape' => $shape, 'side' => $difference['side'], 'distinct' => 0, 'links' => []];
            ++$rows[$id]['distinct'];
            $rows[$id]['links'] = array_values(array_unique(array_merge($rows[$id]['links'], $difference['links'])));
        }

        $rows = array_filter($rows, static fn (array $row): bool => $row['distinct'] >= 2);
        usort($rows, static fn (array $a, array $b): int => $b['distinct'] <=> $a['distinct']);

        return $rows;
    }

    /**
     * The tag without its values, e.g. <meta name="created" content="20260804"> becomes <meta name="created" …>
     */
    private function shape(string $text): string
    {
        if (! preg_match('#^<([a-z][\w:-]*)\b(.*)>$#is', $text, $m)) {
            return $text;
        }

        $shape = '<' . $m[1];
        foreach (['name', 'property', 'rel', 'http-equiv', 'itemprop', 'type', 'class'] as $attribute) {
            if (preg_match('#\s' . $attribute . '="([^"]*)"#', $m[2], $value)) {
                $shape .= ' ' . $attribute . '="' . $value[1] . '"';
            }
        }

        return $shape . ' …>';
    }

    private function htmlRollUp(): string
    {
        $rows = $this->rollUp();
        if ($rows === []) {
            return '';
        }

        $html = '<details class="group" open><summary>Roll-up: same kind of tag, different values <span class="count">' . count($rows) . '</span></summary>'
            . '<table><thead><tr><th>Different values</th><th>Pages</th><th>Where</th><th>Tag</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr class="diff ' . $this->e($row['side']) . '"><td class="num">' . $row['distinct'] . '</td><td class="num">' . count($row['links']) . '</td>'
                . '<td>' . $this->e(LiveSiteDifferenceCollector::side_label($row['side'])) . '</td><td><code>' . $this->e($row['shape']) . '</code>'
                . '<details><summary>pages</summary>' . $this->linkList($row['links']) . '</details></td></tr>';
        }

        return $html . '</tbody></table></details>';
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $groups
     */
    private function htmlGroups(array $groups): string
    {
        if ($groups === []) {
            return '<p><em>None.</em></p>';
        }

        $html = '';
        foreach ($groups as $group => $differences) {
            $html .= '<details class="group" open><summary>' . $this->e($group) . ' <span class="count">' . count($differences) . '</span></summary>'
                . '<table><thead><tr><th>Pages</th><th>Where</th><th>Difference</th></tr></thead><tbody>';
            foreach ($differences as $difference) {
                $links = $difference['links'];
                $side = LiveSiteDifferenceCollector::side_label($difference['side']);
                $html .= '<tr class="diff ' . $this->e($difference['side']) . '"><td class="num">' . count($links) . '</td>'
                    . '<td>' . $this->e(($side !== '' ? $side : 'differs') . ($difference['source'] !== 'page' ? ' (' . $difference['source'] . ')' : '')) . '</td>'
                    . '<td><code>' . $this->e($difference['text']) . '</code>'
                    . '<details><summary>' . count($links) . ' page' . (count($links) === 1 ? '' : 's') . '</summary>' . $this->linkList($links) . '</details></td></tr>';
            }

            $html .= '</tbody></table></details>';
        }

        return $html;
    }

    /**
     * @param array<string, array{status: string, summary: string, keys: array<string>}> $pages
     */
    private function htmlPages(array $pages): string
    {
        $order = ['different' => 0, 'error' => 1, 'skipped' => 2, 'same' => 3];
        uksort($pages, fn (string $a, string $b): int => [$order[$pages[$a]['status']] ?? 9, -count($this->collector->getPageSpecificKeys($a)), $a]
            <=> [$order[$pages[$b]['status']] ?? 9, -count($this->collector->getPageSpecificKeys($b)), $b]);
        $grouped = $this->collector->getGrouped();
        $html = '<table class="pages"><thead><tr><th>Page</th><th>Result</th><th>All differences</th><th>Not site-wide</th></tr></thead><tbody>';
        foreach ($pages as $link => $page) {
            $specific = $this->collector->getPageSpecificKeys($link);
            $detail = '';
            foreach ($specific as $key) {
                $side = LiveSiteDifferenceCollector::side_label($grouped[$key]['side']);
                $detail .= '<li><em>' . $this->e($grouped[$key]['group']) . '</em> ' . ($side !== '' ? '[' . $this->e($side) . '] ' : '') . '<code>' . $this->e($grouped[$key]['text']) . '</code></li>';
            }

            $html .= '<tr class="page ' . $this->e($page['status']) . '"><td>' . $this->pageLinks($link) . '</td>'
                . '<td>' . $this->e($page['status'] === 'same' ? 'same' : $page['summary']) . '</td>'
                . '<td class="num">' . count($page['keys']) . '</td>'
                . '<td>' . ($specific === [] ? '<span class="num">0</span>' : '<details><summary>' . count($specific) . '</summary><ul>' . $detail . '</ul></details>') . '</td></tr>';
        }

        return $html . '</tbody></table>';
    }

    /**
     * @param array<string> $links
     */
    private function linkList(array $links): string
    {
        return '<ul>' . implode('', array_map(fn (string $link): string => '<li>' . $this->pageLinks($link) . '</li>', $links)) . '</ul>';
    }

    private function pageLinks(string $link): string
    {
        $path = '/' . ltrim($link, '/');

        return '<a href="' . $this->e($this->mySiteUrl . $path) . '" target="_blank" rel="noopener">' . $this->e($path) . '</a>'
            . ' <a class="livelink" href="' . $this->e($this->liveUrl . $path) . '" target="_blank" rel="noopener">(live)</a>';
    }

    private function shorten(string $text, int $width): string
    {
        return mb_strlen($text) > $width ? mb_substr($text, 0, $width) . '…' : $text;
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function css(): string
    {
        return 'body{font-family:sans-serif;margin:1.5rem;color:#222}code{word-break:break-all;font-size:.85em}'
            . 'table{border-collapse:collapse;width:100%;margin:.5rem 0 1rem}th,td{border:1px solid #ddd;padding:.3rem .5rem;text-align:left;vertical-align:top}'
            . 'th{background:#343a40;color:#fff}.num{text-align:right;white-space:nowrap}.ok{color:#155724}.bad{color:#721c24;font-weight:bold}'
            . 'tr.mysite td:nth-child(2){background:#fff3cd}tr.live td:nth-child(2){background:#d1ecf1}'
            . 'tr.page.same td{background:#d4edda}tr.page.different td:nth-child(2){background:#f8d7da}tr.page.skipped td,tr.page.error td{background:#eee}'
            . '.group>summary{font-size:1.1rem;font-weight:bold;cursor:pointer;margin:.5rem 0}.count{background:#efefb2;padding:0 .4rem;border-radius:.5rem}'
            . '.controls{position:sticky;top:0;background:#fff;padding:.5rem 0;border-bottom:1px solid #ddd}.livelink{font-size:.8em}'
            . '.hidden{display:none}';
    }

    private function js(): string
    {
        return "var f=document.getElementById('filter'),o=document.getElementById('onlyPageSpecific');"
            . "function run(){var q=f.value.toLowerCase();"
            . "document.querySelectorAll('tr.diff,tr.page').forEach(function(r){r.classList.toggle('hidden',q!==''&&r.textContent.toLowerCase().indexOf(q)<0)});"
            . "document.querySelector('.sitewide').classList.toggle('hidden',o.checked)}"
            . "f.addEventListener('input',run);o.addEventListener('change',run);";
    }
}
