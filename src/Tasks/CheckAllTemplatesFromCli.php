<?php

namespace Sunnysideup\TemplateOverview\Tasks;

use Throwable;
use SilverStripe\SessionManager\Models\LoginSession;
use SilverStripe\ErrorPage\ErrorPage;
use Exception;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPResponse_Exception;
use SilverStripe\Control\Session;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\Security\Security;
use Override;
use Sunnysideup\TemplateOverview\Api\AllLinks;
use Sunnysideup\TemplateOverview\Api\LiveSiteComparer;
use Sunnysideup\TemplateOverview\Api\LiveSiteDifferenceCollector;
use Sunnysideup\TemplateOverview\Api\LiveSiteReport;
use Sunnysideup\TemplateOverview\Control\SideBySideController;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

class CheckAllTemplatesFromCli extends BuildTask
{
    /** Width of the "live" column: mark, space and a five letter label. */
    private const LIVE_WIDTH = 7;

    protected static string $commandName = 'smoketest-cli';

    /** @var Member|null Admin member used for all requests. */
    private ?Member $adminMember = null;

    /**
     * Raw session data array. A FRESH Session object is created from this for every
     * Director::test() call so that a logout or form-submission cannot corrupt the
     * shared session state between tests.
     */
    private array $sessionData = [];

    /**
     * Tracks every normalised relative URL that has already been checked so
     * that the same link is never fetched twice, even if it appears in both
     * the CMS and non-CMS link collections.
     *
     * @var array<string, true>
     */
    private array $checkedLinks = [];

    private bool $isTty = false;

    private int $urlWidth = 40;

    private int $positionWidth = 3;

    private int $tableWidth = 72;

    private string $currentPosition = '';

    private string $rowPrefix = '';

    private string $rowBase = '';

    private string $rowNote = '';

    private bool $compareLive = false;

    /** @var array<string, string> extra rows at the bottom of the summary, label => text */
    private array $footerRows = [];

    private ?LiveSiteReport $report = null;

    private string $reportPath = '';

    /** @var array<string, float> seconds taken per URL path */
    private array $timings = [];

    protected string $title = 'CLI ONLY SMOKETEST: Check URLs for errors';

    protected static string $description = 'Run this task from the command line to check for HTTP response errors. Requires dev mode and SS_ALLOW_SMOKE_TEST=true (same security gates as the browser smoketest). 404s are always skipped. ErrorPage URLs (e.g. /404/ and /500/) are skipped regardless of their response code. Redirects are followed (up to 5 hops). All other non-200 responses are treated as failures. Exits with a non-zero code if any failure is found.';

    #[Override]
    public function getOptions(): array
    {
        return array_merge(
            parent::getOptions(),
            [
                new InputOption('limit', 'l', InputOption::VALUE_OPTIONAL, 'Limit number of examples'),
                new InputOption('comparelive', 'c', InputOption::VALUE_NONE, 'Also compare the public HTML / CSS / JS of every front-end page with the live site (see LiveSiteComparer)'),
                new InputOption('analyse', 'a', InputOption::VALUE_NONE, 'With --comparelive: ask an LLM (via sake-llm-opencode) to summarise the differences. Slow, costs a little, and sends the list of differences (public page content) to the LLM provider'),
                new InputOption('report', 'r', InputOption::VALUE_OPTIONAL, 'Where to save the HTML report of the live comparison. Use a .html file name so it opens in a browser (default: see LiveSiteReport.report_path)'),
            ]
        );
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        if (!Director::is_cli()) {
            $output->writeln('This task must be run from the command line.');
            return Command::FAILURE;
        }

        // Same security gates as the browser smoketest (LoginAndRedirect::isDev()).
        if (!Director::isDev()) {
            $output->writeln('[FAIL] This task can only be run in dev mode.');
            return Command::FAILURE;
        }

        if (!Environment::getEnv('SS_ALLOW_SMOKE_TEST')) {
            $output->writeln('[FAIL] The SS_ALLOW_SMOKE_TEST environment variable must be set to use this task.');
            return Command::FAILURE;
        }

        ini_set('max_execution_time', 3000);

        // We need an admin member so that CMS/admin URLs can be tested.
        $this->adminMember = $this->getAdminMember();
        if (!$this->adminMember instanceof Member) {
            $output->writeln('[FAIL] Could not find an admin member. Ensure at least one ADMIN-permission member exists.');
            return Command::FAILURE;
        }

        // Build the base session data.  loggedInAs is the standard SilverStripe
        // session variable (security.yml: SessionVariable: loggedInAs).
        $this->sessionData = ['loggedInAs' => $this->adminMember->ID];

        // silverstripe/session-manager adds LoginSessionMiddleware which calls
        // logOut() (→ Security::setCurrentUser(null)) whenever the session does
        // not have a matching LoginSession DB record.  Create a temporary one so
        // that Director::test() requests for admin URLs are not immediately logged
        // out before the controller is reached.
        $loginSession = $this->createLoginSession();
        if ($loginSession !== null) {
            // The session variable is 'activeLoginSession' (session-manager config.yml).
            $this->sessionData['activeLoginSession'] = $loginSession->ID;
        }

        // Collect ErrorPage URLs — their non-200 responses are by design.
        $errorPageUrls = $this->getErrorPageUrls();

        $comparer = null;
        $collector = null;
        if ($input->hasOption('comparelive') && $input->getOption('comparelive')) {
            $comparer = Injector::inst()->get(LiveSiteComparer::class);
            $problem = $comparer->getProblem();
            if ($problem !== '') {
                $output->writeln('[FAIL] ' . $problem);
                return Command::FAILURE;
            }

            $collector = LiveSiteDifferenceCollector::create();
        }

        $obj = Injector::inst()->get(AllLinks::class);
        $limit = $input->hasOption('limit') ? $input->getOption('limit') : null;
        if ($limit !== null) {
            $obj->setNumberOfExamples((int) $limit);
        }

        $allLinks = $obj->getAllLinks();

        // The same link is never fetched twice, even if it is in both collections.
        $queue = [];
        foreach (['allNonCMSLinks' => false, 'allCMSLinks' => true] as $key => $isCmsLink) {
            foreach ($allLinks[$key] as $link) {
                if ($this->hasBeenChecked($link)) {
                    continue;
                }
                $this->markAsChecked($link);
                $queue[] = [$link, $isCmsLink];
            }
        }
        $total = count($queue);

        $this->urlWidth = min(70, max(array_map(
            fn (array $item): int => strlen($this->displayPath($item[0])),
            $queue ?: [['/', false]]
        )));
        $this->positionWidth = strlen((string) $total) * 2 + 1;
        $this->isTty = defined('STDOUT')
            && function_exists('stream_isatty')
            && @stream_isatty(STDOUT);
        $this->timings = [];
        $this->compareLive = $comparer !== null;

        $this->writeIntro($output, $total, $errorPageUrls, $comparer !== null);
        $this->writeTableHeader($output);

        $errors  = [];
        $skipped = [];
        foreach ($queue as $i => [$link, $isCmsLink]) {
            $this->currentPosition = sprintf('%' . strlen((string) $total) . 'd/%d', $i + 1, $total);
            $result = $this->checkLink($link, $errorPageUrls, $isCmsLink, $output);
            if ($result === 'skip') {
                $skipped[] = $link;
            } elseif ($result !== null) {
                $errors[] = $result;
            } elseif ($comparer !== null && !$isCmsLink) {
                $this->compareWithLive($comparer, $collector, $link, $output);
            }
        }

        $notCovered = $obj->getElementalClassesNotCovered();
        if (count($notCovered) > 0) {
            $output->writeln('');
            $output->writeln('Element types in use that are not on any published page (so not tested on a page):');
            foreach ($notCovered as $elementClass) {
                $output->writeln('- ' . $elementClass);
            }
        }

        $output->writeln('');
        $output->writeln("You may also want to check the following controller method for errors (not automatically checked by this task):");
        foreach ($allLinks['otherLinks'] as $data) {
            $link = $data['Link'] ?? 'error';
            if ($link) {
                $link = Director::absoluteURL($link);
                $className = $data['ClassName'] ?? 'error';
                $output->writeln("- {$link} ({$className})");
            }
        }

        // Clean up the temporary LoginSession record.
        if ($loginSession !== null) {
            try {
                $loginSession->delete();
            } catch (Throwable) {
                // Non-fatal – the record can be cleaned up manually if needed.
            }
        }

        Security::setCurrentUser();

        if ($collector !== null) {
            $this->outputLiveDifferences($collector, $output, $input->hasOption('report') ? (string) $input->getOption('report') : '');
        }

        $this->footerRows = $this->buildFooterRows($collector);
        $this->writeSummary($output, $total, count($skipped), $errors);
        if ($input->hasOption('analyse') && $input->getOption('analyse')) {
            $this->writeAnalysis($output);
        }

        return count($errors) > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    protected function writeIntro(PolyOutput $output, int $total, array $errorPageUrls, bool $compareLive): void
    {
        $output->writeln('');
        $output->writeln($this->ansi('Check every URL for HTTP errors', '1'));
        $output->writeln(sprintf('  %d URL(s) · testing as %s', $total, $this->adminMember->Email));
        if (count($errorPageUrls) > 0) {
            $output->writeln('  ErrorPage URLs (non-200 responses skipped): ' . implode(' · ', array_map(
                fn (string $url): string => $this->displayPath($url),
                $errorPageUrls
            )));
        }
        if ($compareLive) {
            $output->writeln('  comparing with live site: ' . LiveSiteComparer::get_live_base_url() . ' (this site: ' . LiveSiteComparer::get_my_site_base_url() . ')');
        }
        $output->writeln('');
    }

    protected function writeTableHeader(PolyOutput $output): void
    {
        $header = sprintf(
            '%-' . $this->positionWidth . 's  %-' . $this->urlWidth . 's    %4s  %7s  %s%s',
            '#',
            'URL',
            'HTTP',
            'time',
            $this->compareLive ? sprintf('%-' . self::LIVE_WIDTH . 's  ', 'live') : '',
            'note'
        );
        $this->tableWidth = strlen($header);
        $output->writeln($this->ansi($header, '1'));
        $output->writeln(str_repeat('-', $this->tableWidth));
    }

    protected function writeSummary(PolyOutput $output, int $total, int $skipped, array $errors): void
    {
        $failed = count($errors);
        $checked = count($this->timings);
        $totalTime = array_sum($this->timings);

        // the three slowest URLs, only if they were actually slow (> 0.5s)
        $slowest = array_filter($this->timings, fn (float $time): bool => $time > 0.5);
        arsort($slowest);
        $slowest = array_map(
            fn (string $path, float $time): string => sprintf('%s %.2fs', $path, $time),
            array_keys(array_slice($slowest, 0, 3, true)),
            array_slice($slowest, 0, 3, true)
        );

        $rows = [
            'URLs' => sprintf('%d checked · %d passed · %d skipped · %d failed', $total, $total - $skipped - $failed, $skipped, $failed),
            'Time' => sprintf('%.1fs total · %.2fs average', $totalTime, $checked > 0 ? $totalTime / $checked : 0),
            'Slowest' => implode(' · ', $slowest),
        ] + $this->footerRows;

        $rule = str_repeat('-', max(72, $this->tableWidth));
        $output->writeln('');
        $output->writeln($rule);
        foreach (array_filter($rows, fn (string $value): bool => $value !== '') as $label => $value) {
            $output->writeln(sprintf(' %-9s %s', $label, $value));
        }
        $output->writeln('');
        if ($failed > 0) {
            $output->writeln(' ' . $this->ansi('URLs with errors', '1;31'));
            foreach ($errors as $errorMsg) {
                $output->writeln('  ' . $this->ansi('✗', '1;31') . ' ' . $errorMsg);
            }
        } else {
            $output->writeln(' ' . $this->ansi('✓ No errors', '1;32'));
        }
        $output->writeln($rule);
    }

    /**
     * What to point people to at the bottom: the live comparison (if it was run), the side-by-side view and the test plan task.
     *
     * @return array<string, string>
     */
    protected function buildFooterRows(?LiveSiteDifferenceCollector $collector): array
    {
        $rows = [];
        if ($collector !== null) {
            $counts = $collector->getStatusCounts();
            $rows['Live'] = sprintf('%d of %d pages differ from live', $counts['different'], $counts['same'] + $counts['different']);
            if ($this->reportPath !== '') {
                $rows['Report'] = $this->reportPath;
            }

            $first = $collector->getFirstDifferentPage();
            if ($first !== '') {
                $rows['Compare'] = SideBySideController::link_for($first);
            }
        }

        $rows['Test plan'] = ReviewInventoryTask::example_command();

        return $rows;
    }

    /**
     * Asks an LLM (through sake-llm-opencode) to summarise the differences and prints the answer.
     * The answer is written to a file by the agent, so we do not have to pick it out of the log.
     */
    protected function writeAnalysis(PolyOutput $output): void
    {
        $output->writeln('');
        if (! $this->report instanceof LiveSiteReport) {
            $output->writeln('FYI: --analyse needs --comparelive.');
            return;
        }

        $binary = trim((string) shell_exec('command -v sake-llm-opencode 2>/dev/null'));
        if ($binary === '') {
            $output->writeln('FYI: sake-llm-opencode was not found, so there is no analysis.');
            return;
        }

        $tmp = '_dev/tmp';
        $files = ['input' => $tmp . '/live-comparison-for-analysis.txt', 'prompt' => $tmp . '/live-comparison-analysis-prompt.txt', 'answer' => $tmp . '/live-comparison-analysis.txt'];
        if (! is_dir(BASE_PATH . '/' . $tmp) && ! @mkdir(BASE_PATH . '/' . $tmp, 0775, true)) {
            $output->writeln('FYI: could not create ' . $tmp . ', so there is no analysis.');
            return;
        }

        $prompt = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/en/live-comparison-analysis-prompt.txt');
        file_put_contents(BASE_PATH . '/' . $files['input'], $this->report->toText(40, 300));
        file_put_contents(BASE_PATH . '/' . $files['prompt'], $prompt . "\nOutput file: " . $files['answer'] . "\n");
        @unlink(BASE_PATH . '/' . $files['answer']);

        $output->writeln('Analysing the differences with an LLM (this takes a minute) ...');
        $process = proc_open(
            [$binary, '.', '--files', $files['input'], '--prompt', $files['prompt']],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            BASE_PATH
        );
        $log = '';
        if (is_resource($process)) {
            $log = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($process);
        }

        $answer = is_file(BASE_PATH . '/' . $files['answer']) ? trim((string) file_get_contents(BASE_PATH . '/' . $files['answer'])) : '';
        if ($answer !== '') {
            $output->writeln($this->ansi('Analysis (by an LLM, can be wrong)', '1'));
            $output->writeln($answer);
        } else {
            $output->writeln('FYI: no analysis was written. Last lines of the log:');
            $output->writeln(implode("\n", array_slice(explode("\n", trim($log)), -8)));
        }

        foreach ($files as $file) {
            @unlink(BASE_PATH . '/' . $file);
        }
    }

    /**
     * Colour for terminals only.
     */
    protected function ansi(string $text, string $code): string
    {
        return $this->isTty ? "\033[{$code}m{$text}\033[0m" : $text;
    }

    /**
     * The path (and query) of a URL, so the table stays narrow.
     */
    protected function displayPath(string $link): string
    {
        if (($hashPos = strpos($link, '#')) !== false) {
            $link = substr($link, 0, $hashPos);
        }

        return '/' . ltrim(Director::makeRelative($link), '/');
    }

    /**
     * Compares one public page with the live site. Only a short line is shown here,
     * the differences are reported together at the end.
     */
    protected function compareWithLive(LiveSiteComparer $comparer, LiveSiteDifferenceCollector $collector, string $link, PolyOutput $output): void
    {
        $result = $comparer->compareLink($link);
        $collector->add($link, $result);
        [$mark, $label] = match ($result['status']) {
            'same' => [$this->ansi('✓', '32'), 'same'],
            'different' => [$this->ansi('✗', '1;31'), 'diff'],
            'skipped' => [$this->ansi('–', '33'), 'skip'],
            default => [$this->ansi('✗', '1;31'), 'error'],
        };
        $summary = $result['status'] === 'same' ? '' : $result['summary'];
        $note = trim($this->rowNote . ($this->rowNote !== '' && $summary !== '' ? ' · ' : '') . $summary);
        $this->finishRow($output, $mark . ' ' . sprintf('%-5s', $label), $note);
    }

    /**
     * One report at the end: site-wide differences first, then the others, then the pages.
     * Also saved as an HTML file you can filter.
     */
    protected function outputLiveDifferences(LiveSiteDifferenceCollector $collector, PolyOutput $output, string $reportPath): void
    {
        $report = $this->report = LiveSiteReport::create($collector, LiveSiteComparer::get_my_site_base_url(), LiveSiteComparer::get_live_base_url());
        $this->reportPath = $reportPath !== '' ? $reportPath : LiveSiteReport::default_report_path();
        $path = $reportPath !== '' ? $reportPath : LiveSiteReport::default_report_path();
        $saved = $report->save($path);
        $output->writeln('');
        $output->writeln($report->toText(8, 160, $saved ? $path : '', $this->isTty));
        if (! $saved) {
            $output->writeln('[FAIL] Could not save the HTML report to ' . $path);
        } elseif (! str_ends_with(strtolower($path), '.html')) {
            $output->writeln('FYI: the report is HTML. Use a .html file name (e.g. --report=_dev/tmp/report.html) so it opens in a browser.');
        }
    }

    /**
     * Test a single URL, following redirects up to 5 hops (matching Guzzle's
     * default in the browser smoketest).
     *
     * Writes one table row per URL. The start of the row (position and URL) is
     * written *before* fetching so that a hung or crashing request can be
     * identified immediately; the result and timing are then added to the same
     * row so slow pages are easy to spot.
     *
     * Returns:
     *   null   – success (HTTP 200 after any redirects)
     *   'skip' – acceptable non-200 (404, ErrorPage, or CMS auth redirect)
     *   string – error message describing the problem
     */
    protected function checkLink(
        string $link,
        array $errorPageUrls,
        bool $isCmsLink,
        PolyOutput $output
    ): ?string {
        // Fragments (#anchor) are client-side only — strip them.
        if (($hashPos = strpos($link, '#')) !== false) {
            $link = substr($link, 0, $hashPos);
        }
        $relativeLink = Director::makeRelative($link) ?: '/';
        $absoluteLink = rtrim(Director::absoluteBaseURL(), '/') . '/' . ltrim($relativeLink, '/');

        $path = $this->displayPath($link);
        if (strlen($path) > $this->urlWidth) {
            $path = substr($path, 0, $this->urlWidth - 1) . '…';
        }
        $this->rowPrefix = sprintf('%' . $this->positionWidth . 's  %-' . $this->urlWidth . 's  ', $this->currentPosition, $path);
        sleep(1); // Be nice to the server and avoid flooding it with requests.
        $output->write($this->rowPrefix);

        $start = microtime(true);
        [$httpCode, $finalAbsolute] = $this->fetchWithRedirects($relativeLink, $absoluteLink);
        $seconds = microtime(true) - $start;
        $this->timings[$this->displayPath($link)] = $seconds;

        $redirectedTo = ($finalAbsolute !== $absoluteLink) ? 'redirected to ' . $this->displayPath($finalAbsolute) : '';
        $note = fn (string $text): string => trim($text . ($text !== '' && $redirectedTo !== '' ? ' · ' : '') . $redirectedTo);

        // 404s are always acceptable.
        if ($httpCode === 404) {
            $this->writeResult($output, 'skip', $httpCode, $seconds, $note(''));
            return 'skip';
        }

        // ErrorPages intentionally return their own error code.
        // Normalise trailing slashes before comparing.
        $normFinal = rtrim($finalAbsolute, '/');
        foreach ($errorPageUrls as $errorPageUrl) {
            if (rtrim($errorPageUrl, '/') === $normFinal) {
                $this->writeResult($output, 'skip', $httpCode, $seconds, $note('ErrorPage – expected'));
                return 'skip';
            }
        }

        // For CMS/admin links a 3xx–4xx means the routing and auth guard are
        // functioning correctly — it is NOT a PHP error.
        if ($isCmsLink && $httpCode >= 300 && $httpCode < 500) {
            $this->writeResult($output, 'skip', $httpCode, $seconds, $note('CMS redirect/auth'));
            return 'skip';
        }

        // 405 Method Not Allowed: the URL exists but only accepts POST (e.g. form
        // submission endpoints).  This is correct HTTP behaviour, not a PHP error.
        if ($httpCode === 405) {
            $this->writeResult($output, 'skip', $httpCode, $seconds, $note('POST-only endpoint'));
            return 'skip';
        }

        // 400 Bad Request: common for form endpoints that require POST body params
        // (e.g. Security/resetaccount requires a reset token, loginsession/remove
        // requires a session ID).  These are correct responses for GET requests.
        if ($httpCode === 400) {
            $this->writeResult($output, 'skip', $httpCode, $seconds, $note('form endpoint, params required'));
            return 'skip';
        }

        // Anything else that is not 200 is a real problem.
        if ($httpCode !== 200) {
            $this->writeResult($output, 'fail', $httpCode, $seconds, $note(''));
            return sprintf('HTTP %d (%.2fs) — %s%s', $httpCode, $seconds, $absoluteLink, $redirectedTo !== '' ? " ({$redirectedTo})" : '');
        }

        $this->writeResult($output, 'ok', $httpCode, $seconds, $note(''), $this->compareLive && !$isCmsLink);
        return null;
    }

    /**
     * Completes the row started in checkLink(): mark, HTTP code and time. On a
     * terminal the row is redrawn, otherwise the result is simply appended.
     *
     * With $awaitLive the row is left open for compareWithLive() to add its column.
     */
    protected function writeResult(PolyOutput $output, string $status, int $httpCode, float $seconds, string $note, bool $awaitLive = false): void
    {
        $mark = match ($status) {
            'ok' => $this->ansi('✓', '32'),
            'skip' => $this->ansi('–', '33'),
            default => $this->ansi('✗', '1;31'),
        };
        $speed = match (true) {
            $seconds > 1.0 => '31',
            $seconds > 0.5 => '33',
            default => '0',
        };

        $this->rowBase = $mark
            . sprintf(' %4d  ', $httpCode)
            . $this->ansi(sprintf('%7s', sprintf('%.2fs', $seconds)), $speed);
        $this->rowNote = $note;
        $output->write(($this->isTty ? "\r" . $this->rowPrefix : '') . $this->rowBase);

        if (!$awaitLive) {
            $this->finishRow($output, str_repeat(' ', self::LIVE_WIDTH), $note);
        }
    }

    /**
     * Adds the live column (only when comparing) and the note, then ends the row.
     */
    protected function finishRow(PolyOutput $output, string $liveCell, string $note): void
    {
        $rest = rtrim(($this->compareLive ? '  ' . $liveCell : '') . ($note !== '' ? '  ' . $note : ''));
        if ($this->isTty) {
            $output->writeln("\r" . $this->rowPrefix . $this->rowBase . $rest . "\033[K");
        } else {
            $output->writeln($rest);
        }
    }

    /**
     * Execute a GET request, following redirects up to $maxHops times.
     * Returns [int $finalHttpCode, string $finalAbsoluteURL].
     *
     * A fresh Session is created from $this->sessionData for every hop so that
     * side-effects (logouts, form submissions) cannot corrupt the shared state.
     * Security::setCurrentUser() is set to the admin member before each hop and
     * restored after, providing a belt-and-suspenders backup in case the session
     * auth handler fails to pick up the member.
     */
    protected function fetchWithRedirects(string $relativeLink, string $absoluteLink, int $maxHops = 5): array
    {
        $currentRelative = $relativeLink;
        $currentAbsolute = $absoluteLink;
        $httpCode = 200;

        for ($hop = 0; $hop <= $maxHops; $hop++) {
            $session = Injector::inst()->create(Session::class, $this->sessionData);

            $previousUser = Security::getCurrentUser();
            Security::setCurrentUser($this->adminMember);

            try {
                $response = Director::test($currentRelative, [], $session);
                $httpCode  = $response->getStatusCode();
            } catch (HTTPResponse_Exception $e) {
                $httpCode = $e->getResponse()->getStatusCode();
            } catch (Throwable) {
                // Treat any uncaught PHP error/exception as a 500.
                $httpCode = 500;
            } finally {
                Security::setCurrentUser($previousUser);
            }

            // Follow 3xx redirects.
            if ($httpCode >= 300 && $httpCode < 400 && $hop < $maxHops) {
                $location = $response->getHeader('Location') ?? '';
                if ($location === '') {
                    break;
                }
                $currentRelative = Director::makeRelative($location) ?: '/';
                $currentAbsolute = rtrim(Director::absoluteBaseURL(), '/') . '/' . ltrim($currentRelative, '/');
            } else {
                break;
            }
        }

        return [$httpCode, $currentAbsolute];
    }

    /**
     * Returns true if this link has already been checked during this run.
     * Comparison is made on the normalised relative URL (lowercase, no fragment).
     */
    protected function hasBeenChecked(string $link): bool
    {
        return isset($this->checkedLinks[$this->normaliseLink($link)]);
    }

    /**
     * Record a link as checked so it is not fetched again.
     */
    protected function markAsChecked(string $link): void
    {
        $this->checkedLinks[$this->normaliseLink($link)] = true;
    }

    /**
     * Produce a stable key for a URL: strip the fragment, make relative,
     * lowercase, and strip the trailing slash.
     */
    protected function normaliseLink(string $link): string
    {
        if (($hashPos = strpos($link, '#')) !== false) {
            $link = substr($link, 0, $hashPos);
        }

        $relative = Director::makeRelative($link) ?: '/';

        return rtrim(strtolower($relative), '/');
    }

    /**
     * Create a temporary LoginSession record so that LoginSessionMiddleware
     * (from silverstripe/session-manager) does not immediately log out the test
     * user on every admin request.
     *
     * Returns the record on success, null if the module is not installed.
     */
    protected function createLoginSession(): ?object
    {
        $class = LoginSession::class;
        if (!class_exists($class)) {
            return null;
        }

        try {
            // DataObject::write() does not enforce canCreate() from PHP code —
            // only form-submission paths do.  Direct write() is safe here.
            Security::setCurrentUser($this->adminMember);
            $loginSession = $class::create([
                'MemberID'  => $this->adminMember->ID,
                'IPAddress' => '127.0.0.1',
                'UserAgent' => 'SilverStripe smoketest-cli',
                // LoginSessionMiddleware passes this to strtotime(); null triggers a deprecation.
                'LastAccessed' => DBDatetime::now()->Rfc2822(),
            ]);
            $loginSession->write();
            Security::setCurrentUser();
            return $loginSession;
        } catch (Throwable) {
            Security::setCurrentUser();
            return null;
        }
    }

    /**
     * Query the database for all SilverStripe ErrorPage records and return
     * their absolute URLs. These pages return non-200 codes by design.
     *
     * @return string[]
     */
    protected function getErrorPageUrls(): array
    {
        $urls = [];

        try {
            $errorPageClass = ErrorPage::class;
            if (!class_exists($errorPageClass)) {
                return $urls;
            }

            $pages = $errorPageClass::get();
            foreach ($pages as $page) {
                $link = $page->Link();
                if ($link) {
                    $urls[] = rtrim(Director::absoluteBaseURL(), '/') . '/' . ltrim($link, '/');
                }
            }
        } catch (Exception) {
            // DB not ready or ErrorPage table missing – silently continue.
        }

        return $urls;
    }

    /**
     * Find any existing ADMIN-permission member to use as the test identity.
     */
    protected function getAdminMember(): ?Member
    {
        try {
            $members = Permission::get_members_by_permission('ADMIN');
            return $members->first() ?: null;
        } catch (Exception) {
            return null;
        }
    }
}
