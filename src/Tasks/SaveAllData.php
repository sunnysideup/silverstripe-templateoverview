<?php

namespace Sunnysideup\TemplateOverview\Tasks;

use SilverStripe\UserForms\Model\Submission\SubmittedFileField;
use Exception;
use Override;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Shortcodes\FileLink;
use SilverStripe\Control\Director;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\MFA\Model\RegisteredMethod;
use SilverStripe\ORM\DataObject;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Security\DefaultAdminService;
use SilverStripe\Security\LoginAttempt;
use SilverStripe\Security\MemberPassword;
use SilverStripe\Security\Permission;
use SilverStripe\Security\PermissionRole;
use SilverStripe\Security\PermissionRoleCode;
use SilverStripe\Security\RememberLoginHash;
use SilverStripe\UserForms\Model\EditableFormField;
use SilverStripe\Versioned\ChangeSet;
use SilverStripe\Versioned\ChangeSetItem;
use SilverStripe\Versioned\Versioned;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

/**
 * Writes, creates and deletes a FEW records of EVERY DataObject class. Dev mode only.
 *
 * Output: one compact line per class. Details (steps taken, where the error was
 * thrown, which of your files it came through) are only shown when something fails.
 * Browser: live HTML table. CLI: the same, and exits non-zero if any errors occurred.
 *
 * Safety:
 *  - only available in dev mode (browser AND cli): hidden from the task list
 *    and refuses to run anywhere else
 *  - per class: re-writes at most `limit` existing records and creates + deletes
 *    at most `limit` throwaway records (hard-capped at HARD_MAX_PER_CLASS)
 *  - only selects records whose ClassName is exactly the class being processed,
 *    so parent classes do not re-write their subclasses' records
 *  - every class is always checked; there is no run-wide cap
 *
 * Finding hangs:
 *  - terminal / browser: the step currently running is shown next to the class
 *  - piped CLI output (e.g. CI): the class is printed before it is processed
 *  - every step is written to a progress log in TEMP_PATH - `tail -f` it
 *
 * Note: onBeforeWrite / onAfterWrite hooks may still write related records;
 * those are outside the control of this task.
 */
class SaveAllData extends BuildTask
{
    /**
     * Absolute ceiling per class - config cannot raise it.
     */
    private const int HARD_MAX_PER_CLASS = 5;

    /**
     * Error messages are cut to this length on screen (the log has them in full).
     */
    private const int MAX_MESSAGE_LENGTH = 300;

    protected string $title = 'Write / create / delete a few records of every dataobject - use with extreme caution.';

    protected static string $description = 'Dev only. For testing purposes - writes, creates and deletes at most a few records per class.';

    protected static string $commandName = 'write-all-data-objects';

    private static $dont_save = [
        File::class,
        ChangeSet::class,
        ChangeSetItem::class,
        RegisteredMethod::class,
        'SilverStripe\\HybridSessions\\HybridSessionDataObject',
        RememberLoginHash::class,
        Permission::class,
        PermissionRole::class,
        PermissionRoleCode::class,
        MemberPassword::class,
        EditableFormField::class,
        LoginAttempt::class,
        FileLink::class,
        SubmittedFileField::class,
    ];

    /**
     * Per class: existing records re-written AND throwaway records created + deleted
     * (clamped to 0 .. HARD_MAX_PER_CLASS).
     */
    private static $limit = 3;

    /**
     * Progress log file name, placed in TEMP_PATH. Set to '' to disable.
     */
    private static $progress_log = 'save-all-data-progress.log';

    private static $do_save = [];

    private static $always_write = false;

    private static $always_publish = false;

    private array $totals = ['write' => 0, 'publish' => 0, 'create' => 0, 'delete' => 0];

    /** @var array<string, string[]> reason => classes */
    private array $skipped = [];

    /** @var array<string, float> class => seconds */
    private array $timeTaken = [];

    /** @var array<string, array[]> class => errors */
    private array $errorsByClass = [];

    /** @var array<int, array{0:string,1:?bool}> [label, ok] for the current class */
    private array $steps = [];

    /** @var array[] errors for the current class */
    private array $classErrors = [];

    private ?string $logFile = null;

    private string $currentClass = '';

    private string $currentPosition = '';

    private string $cliPrefix = '';

    private int $classWidth = 40;

    private bool $isTty = false;

    private float $stepStart = 0.0;

    /**
     * Hides the task from /dev/tasks and blocks it from being run
     * in any environment other than dev.
     */
    #[Override]
    public function isEnabled(): bool
    {
        return Director::isDev() && parent::isEnabled();
    }

    #[Override]
    public function getOptions(): array
    {
        return [
            new InputOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Records per class to write / create / delete (default from config, never more than ' . self::HARD_MAX_PER_CLASS . ')'),
            new InputOption('always-write', 'w', InputOption::VALUE_NONE, 'Write even without permission'),
            new InputOption('always-publish', 'p', InputOption::VALUE_NONE, 'Publish when versioned'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        // Environment check FIRST - before anything (e.g. a default admin) gets created.
        // Belt and braces in case isEnabled() is bypassed.
        if (! Director::isDev()) {
            throw new Exception('This task can only run in dev mode.');
        }

        $this->isTty = $this->isCli()
            && defined('STDOUT')
            && function_exists('stream_isatty')
            && @stream_isatty(STDOUT);
        $this->startStreaming();
        $this->openLog();

        $member = Injector::inst()->get(DefaultAdminService::class)->findOrCreateDefaultAdmin();
        Environment::increaseTimeLimitTo(600);

        $dontSave      = (array) $this->config()->get('dont_save');
        $doSave        = (array) $this->config()->get('do_save');
        $limit         = max(0, min((int) ($input->getOption('limit') ?? $this->config()->get('limit')), self::HARD_MAX_PER_CLASS));
        $alwaysWrite   = (bool) $input->getOption('always-write') || (bool) $this->config()->get('always_write');
        $alwaysPublish = (bool) $input->getOption('always-publish') || (bool) $this->config()->get('always_publish');

        $classes = [];
        foreach (ClassInfo::subclassesFor(DataObject::class, false) as $class) {
            $reason = $this->skipReason($class, $dontSave, $doSave);
            if ($reason !== null) {
                $this->skipped[$reason][] = $class;
                $this->log('SKIPPED ' . $class . ' (' . $reason . ')');
                continue;
            }
            $classes[] = $class;
        }

        $total            = count($classes);
        $positionWidth    = strlen((string) $total);
        $this->classWidth = min(70, max(array_map(strlen(...), $classes ?: ['Class'])));

        $this->writeIntro($limit, $total);
        $this->writeTableHeader($positionWidth * 2 + 1);

        foreach ($classes as $i => $class) {
            $this->currentClass    = $class;
            $this->currentPosition = sprintf('%' . $positionWidth . 'd/%d', $i + 1, $total);
            $this->steps           = [];
            $this->classErrors     = [];

            // has to be reset every loop
            Config::modify()->set(DataObject::class, 'validation_enabled', false);

            $start = microtime(true);
            $this->startClassRow();
            try {
                $counts = $this->processClass($class, $member, $limit, $alwaysWrite, $alwaysPublish);
            } catch (Throwable $e) {
                // anything thrown outside a step (should be rare) - still record where it came from
                $this->recordError('processClass', $e);
                $counts = null;
            }
            $this->endClassRow($counts, round(microtime(true) - $start, 2));
        }

        $this->writeTableFooter();
        $this->writeSummary();
        $this->log('DONE - ' . count($this->errorsByClass) . ' class(es) with errors');

        // CLI: fail loudly (non-zero exit) if anything went wrong.
        if ($this->isCli() && $this->errorsByClass) {
            $output->writeln(sprintf(
                '%d class(es) with errors - see details above%s.',
                count($this->errorsByClass),
                $this->logFile ? ' and in ' . $this->logFile : ''
            ));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function skipReason(string $class, array $dontSave, array $doSave): ?string
    {
        foreach ($dontSave as $dontSaveClass) {
            if (is_a($class, $dontSaveClass, true)) {
                return 'dont_save';
            }
        }
        if ($doSave !== []) {
            foreach ($doSave as $doSaveClass) {
                if (is_a($class, $doSaveClass, true)) {
                    return null;
                }
            }
            return 'not in do_save';
        }
        return null;
    }

    /**
     * @return array{write:int,publish:int,create:?int,delete:?int}|null
     *         create / delete are null when creating is not allowed; null when the class could not be initialised
     */
    private function processClass(string $class, $member, int $limit, bool $alwaysWrite, bool $alwaysPublish): ?array
    {
        $counts = ['write' => 0, 'publish' => 0, 'create' => 0, 'delete' => 0];

        [$ok, $singleton] = $this->step('init', fn () => Injector::inst()->get($class));
        if (! $ok) {
            return null;
        }
        if ($limit === 0) {
            return $counts;
        }

        // 1. re-write a few existing records (exact class only)
        [, $canEdit] = $this->step('canEdit', fn () => $singleton->canEdit($member));
        if ($canEdit || $alwaysWrite) {
            [, $records] = $this->step(
                'load',
                fn () => $class::get()
                    ->filter(['ClassName' => $class])
                    ->sort('ID', 'DESC')
                    ->limit($limit)
                    ->toArray()
            );
            // belt and braces: never exceed the per-class cap, whatever the list returns
            foreach (array_slice((array) $records, 0, $limit) as $obj) {
                if (! $obj->ClassName || ! class_exists($obj->ClassName)) {
                    continue;
                }
                $id = $obj->ID;
                if ($obj->hasExtension(Versioned::class)) {
                    [, $wasPublished] = $this->step(
                        'check #' . $id,
                        fn () => $obj->isPublished() && ! $obj->isModifiedOnDraft() && $obj->canPublish($member)
                    );
                    [$ok] = $this->step('write #' . $id, fn () => $obj->writeToStage(Versioned::DRAFT));
                    if ($ok) {
                        $counts['write']++;
                        if ($wasPublished || $alwaysPublish) {
                            [$ok] = $this->step('publish #' . $id, fn () => $obj->publishSingle());
                            if ($ok) {
                                $counts['publish']++;
                            }
                        }
                    }
                } else {
                    [$ok] = $this->step('write #' . $id, fn () => $obj->write());
                    if ($ok) {
                        $counts['write']++;
                    }
                }
            }
        }

        // 2. create a few throwaway records, then delete them again
        [, $canCreate] = $this->step('canCreate', fn () => $singleton->canCreate($member));
        if (! $canCreate) {
            $counts['create'] = null;
            $counts['delete'] = null;
            return $counts;
        }

        $new = [];
        for ($n = 1; $n <= $limit; $n++) {
            [$ok, $obj] = $this->step('create ' . $n, function () use ($class) {
                $obj = $class::create();
                if ($obj->hasExtension(Versioned::class)) {
                    $obj->writeToStage(Versioned::DRAFT);
                } else {
                    $obj->write();
                }
                return $obj;
            });
            if (! $ok) {
                break; // if one create fails, the next will too
            }
            $new[] = $obj;
            $counts['create']++;
            if ($alwaysPublish && $obj->hasExtension(Versioned::class)) {
                $this->step('publish new #' . $obj->ID, fn () => $obj->publishSingle());
            }
        }
        // always try to clean up everything that was created
        foreach ($new as $obj) {
            $id = $obj->ID;
            if ($obj->hasExtension(Versioned::class)) {
                $this->step('unpublish #' . $id, fn () => $obj->doUnpublish());
            }
            [$ok] = $this->step('delete #' . $id, fn () => $obj->delete());
            if ($ok) {
                $counts['delete']++;
            }
        }

        return $counts;
    }

    /**
     * Announce a step, run it, record the outcome.
     *
     * @return array{0:bool,1:mixed} [success, callback result (null on failure)]
     */
    private function step(string $label, callable $callback): array
    {
        $this->stepBegin($label);
        try {
            $result = $callback();
        } catch (Throwable $throwable) {
            $this->recordError($label, $throwable);
            $this->stepEnd(false);
            return [false, null];
        }
        $this->stepEnd(true);
        return [true, $result];
    }

    private function stepBegin(string $label): void
    {
        $this->steps[]   = [$label, null];
        $this->stepStart = microtime(true);
        $this->log($this->logPrefix() . ': ' . $label . ' ...');

        if ($this->isCli()) {
            // live "current step" only on a real terminal; overwritten when the class is done
            if ($this->isTty) {
                echo "\r" . $this->cliPrefix . $this->ansi($label . '…', '2') . "\033[K";
            }
        } else {
            // hidden by CSS except for the last one, i.e. the step currently running
            echo '<span>' . htmlspecialchars($label) . '…</span>';
        }
        $this->flushOutput();
    }

    private function stepEnd(bool $ok): void
    {
        $this->steps[array_key_last($this->steps)][1] = $ok;
        if (! $ok) {
            $this->log(sprintf(
                '%s: %s FAILED after %.2fs',
                $this->logPrefix(),
                $this->steps[array_key_last($this->steps)][0],
                microtime(true) - $this->stepStart
            ));
        }
    }

    // ---------------------------------------------------------------------
    // Errors
    // ---------------------------------------------------------------------

    private function recordError(string $label, Throwable $e): void
    {
        $error = ['step' => $label] + $this->describeError($e);
        $this->classErrors[] = $error;
        $this->errorsByClass[$this->currentClass][] = $error;
        $this->log(
            sprintf('%s: %s ERROR %s: %s @ %s', $this->logPrefix(), $label, $error['type'], $error['message'], $error['at'])
            . PHP_EOL . $this->relativePaths($e->getTraceAsString())
        );
    }

    /**
     * @return array{type:string,message:string,at:string,via:?string,cause:?string}
     */
    private function describeError(Throwable $e): array
    {
        $at  = $this->relativePaths($e->getFile()) . ':' . $e->getLine();
        $via = $this->firstAppFrame($e);

        $cause    = null;
        $previous = $e->getPrevious();
        if ($previous instanceof Throwable) {
            $cause = $previous::class . ': ' . $previous->getMessage()
                . ' @ ' . $this->relativePaths($previous->getFile()) . ':' . $previous->getLine();
        }

        return [
            'type'    => $e::class,
            'message' => $e->getMessage(),
            'at'      => $at,
            'via'     => $via !== $at ? $via : null,
            'cause'   => $cause,
        ];
    }

    /**
     * First frame in your own code: outside vendor/ if possible, otherwise outside
     * vendor/silverstripe/. Frames in this task file are ignored.
     */
    private function firstAppFrame(Throwable $e): ?string
    {
        $frames = array_merge(
            [['file' => $e->getFile(), 'line' => $e->getLine()]],
            $e->getTrace()
        );
        foreach (['/vendor/', '/vendor/silverstripe/'] as $exclude) {
            foreach ($frames as $frame) {
                $file = $frame['file'] ?? null;
                if ($file === null || $file === __FILE__ || str_contains($file, $exclude)) {
                    continue;
                }
                return $this->relativePaths($file) . ':' . ($frame['line'] ?? '?');
            }
        }
        return null;
    }

    private function relativePaths(string $text): string
    {
        return defined('BASE_PATH')
            ? str_replace(rtrim(BASE_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, '', $text)
            : $text;
    }

    private function shorten(string $text, int $max = self::MAX_MESSAGE_LENGTH): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }


    // ---------------------------------------------------------------------
    // Progress log
    // ---------------------------------------------------------------------

    private function openLog(): void
    {
        $name = (string) $this->config()->get('progress_log');
        if ($name === '' || ! defined('TEMP_PATH')) {
            return;
        }
        $file = TEMP_PATH . DIRECTORY_SEPARATOR . basename($name);
        if (@file_put_contents($file, '') === false) {
            return;
        }
        $this->logFile = $file;
        $this->log('START');
    }

    private function log(string $message): void
    {
        if ($this->logFile === null) {
            return;
        }
        @file_put_contents(
            $this->logFile,
            date('Y-m-d H:i:s') . ' ' . $message . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }

    private function logPrefix(): string
    {
        return '[' . $this->currentPosition . '] ' . $this->currentClass;
    }

    // ---------------------------------------------------------------------
    // Output - general
    // ---------------------------------------------------------------------

    private function isCli(): bool
    {
        return Director::is_cli();
    }

    /**
     * Colour for terminals only.
     */
    private function ansi(string $text, string $code): string
    {
        return $this->isTty ? "\033[{$code}m{$text}\033[0m" : $text;
    }

    /**
     * Make the browser receive output as it happens rather than at the end.
     */
    private function startStreaming(): void
    {
        if ($this->isCli()) {
            return;
        }
        if (! headers_sent()) {
            header('X-Accel-Buffering: no'); // nginx
            header('Cache-Control: no-cache');
        }
        @ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0) {
            if (! @ob_end_flush()) {
                break;
            }
        }
        ob_implicit_flush(true);
    }

    private function flushOutput(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }

    /**
     * @return array{0:string,1:string} [css background colour, ansi colour code]
     */
    private function speedColours(float $timeTaken): array
    {
        return match (true) {
            $timeTaken > 0.3 => ['#f8c4c4', '31'],
            $timeTaken > 0.2 => ['#fde2b8', '33'],
            $timeTaken > 0.1 => ['#fdf6c3', '33'],
            default          => ['transparent', '0'],
        };
    }

    /**
     * @return array{write:string,publish:string,create:string,delete:string}
     */
    private function countCells(?array $counts): array
    {
        $cells = [];
        foreach (['write', 'publish', 'create', 'delete'] as $key) {
            $cells[$key] = match (true) {
                $counts === null             => '?',
                $counts[$key] === null       => '-',
                default                      => (string) $counts[$key],
            };
        }
        return $cells;
    }

    // ---------------------------------------------------------------------
    // Output - rows
    // ---------------------------------------------------------------------

    private function startClassRow(): void
    {
        $this->log($this->logPrefix() . ': START');
        if ($this->isCli()) {
            $class = $this->currentClass;
            if (strlen($class) > $this->classWidth) {
                $class = '…' . substr($class, -($this->classWidth - 1));
            }
            $this->cliPrefix = sprintf('%s  %-' . $this->classWidth . 's  ', $this->currentPosition, $class);
            echo $this->cliPrefix; // piped output: shows which class is running if it hangs
        } else {
            echo '
            <tr>
                <td class="num">' . $this->currentPosition . '</td>
                <td class="class">' . htmlspecialchars($this->currentClass) . '</td>
                <td class="status"><span class="steps">';
        }
        $this->flushOutput();
    }

    private function endClassRow(?array $counts, float $timeTaken): void
    {
        $ok = $this->classErrors === [];
        $this->timeTaken[$this->currentClass] = $timeTaken;
        foreach ($this->totals as $key => $value) {
            $this->totals[$key] = $value + (int) ($counts[$key] ?? 0);
        }
        $this->log(sprintf(
            '%s: DONE in %.2fs - %s',
            $this->logPrefix(),
            $timeTaken,
            $ok ? 'OK' : count($this->classErrors) . ' error(s)'
        ));

        $cells               = $this->countCells($counts);
        [$background, $ansi] = $this->speedColours($timeTaken);

        if ($this->isCli()) {
            echo ($this->isTty ? "\r" . $this->cliPrefix : '')
                . ($ok ? $this->ansi('✓', '32') : $this->ansi('✗', '1;31'))
                . sprintf(' %5s %5s %6s %6s  ', $cells['write'], $cells['publish'], $cells['create'], $cells['delete'])
                . $this->ansi(sprintf('%6.2fs', $timeTaken), $ansi)
                . ($this->isTty ? "\033[K" : '')
                . PHP_EOL;
            if (! $ok) {
                echo $this->cliErrorDetails();
            }
        } else {
            echo '</span><span class="mark ' . ($ok ? 'ok">✓' : 'bad">✗') . '</span></td>
                <td class="n">' . $cells['write'] . '</td>
                <td class="n">' . $cells['publish'] . '</td>
                <td class="n">' . $cells['create'] . '</td>
                <td class="n">' . $cells['delete'] . '</td>
                <td class="n" style="background-color: ' . $background . ';">' . sprintf('%.2fs', $timeTaken) . '</td>
            </tr>';
            if (! $ok) {
                echo $this->htmlErrorDetails();
            }
        }
        $this->flushOutput();
    }

    private function cliErrorDetails(): string
    {
        $indent = str_repeat(' ', strlen($this->currentPosition) + 2);
        $out    = '';
        foreach ($this->classErrors as $error) {
            $out .= $indent . $this->ansi('✗ ' . $error['step'], '1;31') . '  '
                . $error['type'] . ': ' . $this->shorten($error['message']) . PHP_EOL;
            $out .= $indent . '    at    ' . $error['at'] . PHP_EOL;
            if ($error['via']) {
                $out .= $indent . '    via   ' . $this->ansi($error['via'], '1') . PHP_EOL;
            }
            if ($error['cause']) {
                $out .= $indent . '    cause ' . $this->shorten($error['cause']) . PHP_EOL;
            }
        }
        return $out . PHP_EOL;
    }

    private function htmlErrorDetails(): string
    {
        $html = '';
        foreach ($this->classErrors as $error) {
            $html .= '<div class="err"><strong>✗ ' . htmlspecialchars($error['step']) . '</strong> '
                . '<code>' . htmlspecialchars($error['type']) . '</code>: '
                . htmlspecialchars($this->shorten($error['message']))
                . '<div class="where">at <code>' . htmlspecialchars($error['at']) . '</code>'
                . ($error['via'] ? '<br />via <code><strong>' . htmlspecialchars($error['via']) . '</strong></code>' : '')
                . ($error['cause'] ? '<br />cause ' . htmlspecialchars($this->shorten($error['cause'])) : '')
                . '</div></div>';
        }
        return '
            <tr class="details"><td></td><td colspan="7">' . $html . '</td></tr>';
    }

    // ---------------------------------------------------------------------
    // Output - header / footer / summary
    // ---------------------------------------------------------------------

    private function writeIntro(int $limit, int $total): void
    {
        $skipped = array_sum(array_map(count(...), $this->skipped));
        $facts   = sprintf('%d record(s) per class · %d classes · %d skipped', $limit, $total, $skipped);

        if ($this->isCli()) {
            echo PHP_EOL . $this->ansi('Write / create / delete a few records of every DataObject', '1') . PHP_EOL
                . '  ' . $facts . PHP_EOL
                . ($this->logFile ? '  progress log: ' . $this->logFile . PHP_EOL : '')
                . PHP_EOL;
            return;
        }
        echo '
            <h2 style="font-family: Arial, sans-serif;">Write / create / delete a few records of every DataObject</h2>
            <p style="font-family: Arial, sans-serif;">' . htmlspecialchars($facts)
            . ($this->logFile ? '<br />progress log: <code>' . htmlspecialchars($this->logFile) . '</code>' : '')
            . '</p>';
        $this->flushOutput();
    }

    private function writeTableHeader(int $positionWidth): void
    {
        if ($this->isCli()) {
            $header = sprintf(
                '%-' . $positionWidth . 's  %-' . $this->classWidth . 's    %5s %5s %6s %6s  %7s',
                '#',
                'Class',
                'write',
                'pub',
                'create',
                'delete',
                'time'
            );
            echo $this->ansi($header, '1') . PHP_EOL . str_repeat('-', strlen($header)) . PHP_EOL;
            return;
        }
        echo '
            <style>
                .table { width: 95%; margin: auto; border-collapse: collapse; font-family: Arial, sans-serif; font-size: 0.9em; }
                .table th, .table td { border-bottom: 1px solid #e4e4e4; padding: 4px 8px; text-align: left; vertical-align: top; }
                .table th { background-color: #f4f4f4; color: #333; position: sticky; top: 0; }
                .table .num, .table .n { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
                .table .num { color: #999; }
                .table .class { font-family: monospace; }
                /* while a class runs, only its current step is visible; once done, only the mark */
                .table .status .steps > span { display: none; color: #999; }
                .table .status .steps > span:last-child { display: inline; }
                .table .status:has(.mark) .steps { display: none; }
                .table .mark.ok { color: green; }
                .table .mark.bad { color: #c00; font-weight: bold; }
                .table tr.details td { background: #fff4f4; border-bottom: 2px solid #f0caca; }
                .table .err { margin: 4px 0; }
                .table .err strong { color: #c00; }
                .table .where { color: #555; font-size: 0.85em; margin-left: 1.5em; }
                .summary { width: 95%; margin: 1.5em auto; font-family: Arial, sans-serif; }
                .summary dt { font-weight: bold; float: left; width: 6em; clear: left; }
                .summary dd { margin-left: 6em; margin-bottom: 4px; }
                .summary .bad { color: #c00; }
            </style>
            <table class="table">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Class</th>
                        <th></th>
                        <th class="n">write</th>
                        <th class="n">pub</th>
                        <th class="n">create</th>
                        <th class="n">delete</th>
                        <th class="n">time</th>
                    </tr>
                </thead>
            <tbody>';
        $this->flushOutput();
    }

    private function writeTableFooter(): void
    {
        if ($this->isCli()) {
            return;
        }
        echo '
            </tbody>
            </table>';
    }

    private function writeSummary(): void
    {
        $checked    = count($this->timeTaken);
        $withErrors = count($this->errorsByClass);
        $totalTime  = array_sum($this->timeTaken);

        // the three slowest classes, only if they were actually slow (> 0.1s)
        $slowest = array_filter($this->timeTaken, fn (float $time) => $time > 0.1);
        arsort($slowest);
        $slowest = array_slice($slowest, 0, 3, true);
        $slowest = array_map(
            fn (string $class, float $time) => sprintf('%s %.2fs', $class, $time),
            array_keys($slowest),
            $slowest
        );

        $skipped = [];
        foreach ($this->skipped as $reason => $classes) {
            $skipped[] = count($classes) . ' ' . $reason;
        }

        $rows = [
            'Classes' => sprintf('%d checked · %d with errors', $checked, $withErrors),
            'Records' => sprintf(
                '%d written · %d published · %d created · %d deleted',
                $this->totals['write'],
                $this->totals['publish'],
                $this->totals['create'],
                $this->totals['delete']
            ),
            'Time'    => sprintf(
                '%.1fs total · %.2fs average',
                $totalTime,
                $checked ? $totalTime / $checked : 0
            ),
            'Slowest' => implode(' · ', $slowest),
            'Skipped' => implode(' · ', $skipped),
        ];
        $rows = array_filter($rows, fn (string $value) => $value !== '');
        if ($this->logFile) {
            $rows['Log'] = $this->logFile;
        }

        // one line per class with errors - the details are already shown above
        $errorLines = [];
        foreach ($this->errorsByClass as $class => $errors) {
            $first = $errors[0];
            $errorLines[] = [
                $class,
                $first['step'] . ': ' . $first['type'] . ': ' . $this->shorten($first['message'], 120)
                    . (count($errors) > 1 ? ' (+' . (count($errors) - 1) . ' more)' : ''),
            ];
        }

        if ($this->isCli()) {
            $rule = str_repeat('-', 72);
            echo PHP_EOL . $rule . PHP_EOL;
            foreach ($rows as $label => $value) {
                echo sprintf(' %-8s %s', $label, $value) . PHP_EOL;
            }
            if ($errorLines !== []) {
                echo PHP_EOL . ' ' . $this->ansi('Classes with errors', '1;31') . PHP_EOL;
                foreach ($errorLines as [$class, $line]) {
                    echo '  ' . $this->ansi('✗', '1;31') . ' ' . $class . PHP_EOL . '      ' . $line . PHP_EOL;
                }
            } else {
                echo PHP_EOL . ' ' . $this->ansi('✓ No errors', '1;32') . PHP_EOL;
            }
            echo $rule . PHP_EOL;
            return;
        }

        echo '<dl class="summary">';
        foreach ($rows as $label => $value) {
            echo '<dt>' . $label . '</dt><dd>' . htmlspecialchars($value) . '</dd>';
        }
        if ($this->skipped) {
            echo '<dt></dt><dd><details><summary>skipped classes</summary><ul>';
            foreach ($this->skipped as $reason => $classes) {
                foreach ($classes as $class) {
                    echo '<li><code>' . htmlspecialchars($class) . '</code> - ' . htmlspecialchars($reason) . '</li>';
                }
            }
            echo '</ul></details></dd>';
        }
        if ($errorLines !== []) {
            echo '<dt class="bad">Errors</dt><dd><ul>';
            foreach ($errorLines as [$class, $line]) {
                echo '<li class="bad"><code>' . htmlspecialchars($class) . '</code><br />' . htmlspecialchars($line) . '</li>';
            }
            echo '</ul></dd>';
        } else {
            echo '<dt></dt><dd style="color: green;"><strong>✓ No errors</strong></dd>';
        }
        echo '</dl>';
    }
}
