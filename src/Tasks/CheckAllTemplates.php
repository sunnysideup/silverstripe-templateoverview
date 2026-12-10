<?php

namespace Sunnysideup\TemplateOverview\Tasks;

use Override;
use SilverStripe\Control\Director;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\ModelData;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Security\Permission;
use SilverStripe\Core\Manifest\ModuleResourceLoader;
use SilverStripe\View\SSViewer;
use Sunnysideup\TemplateOverview\Api\AllLinks;
use Sunnysideup\TemplateOverview\Api\LiveSiteComparer;
use Sunnysideup\TemplateOverview\Control\SideBySideController;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

class CheckAllTemplates extends BuildTask
{
    protected static string $commandName = 'smoketest';

    protected string $title = 'SMOKETEST: Check URLs for HTTP errors';

    protected static string $description = 'Will go through main URLs (all page types (e.g Page, MyPageTemplate), all page types in CMS (e.g. edit Page, edit HomePage, new MyPage) and all models being edited in ModelAdmin, checking for HTTP response errors (e.g. 404). Click start to run.';

    #[Override]
    public function getOptions(): array
    {
        return array_merge(
            parent::getOptions(),
            [
                new InputOption('limit', 'l', InputOption::VALUE_OPTIONAL, 'Limit number of examples'),
                new InputOption('nofrontend', 'F', InputOption::VALUE_NONE, 'Exclude frontend links'),
                new InputOption('nobackend', 'b', InputOption::VALUE_NONE, 'Exclude backend links'),
                new InputOption('htmllist', 't', InputOption::VALUE_NONE, 'Render HTML list output'),
                new InputOption('sitemaperrors', 's', InputOption::VALUE_NONE, 'Show sitemap errors'),
                new InputOption('comparelive', 'c', InputOption::VALUE_NONE, 'Command line only: also compare the public HTML / CSS / JS of every front-end page with the live site'),
                new InputOption('analyse', 'a', InputOption::VALUE_NONE, 'Command line only, with --comparelive: ask an LLM (via sake-llm-opencode) to summarise the differences'),
                new InputOption('report', 'r', InputOption::VALUE_OPTIONAL, 'Command line only: where to save the HTML report of the live comparison'),
            ]
        );
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        ini_set('max_execution_time', 3000);

        if (!Permission::check('ADMIN') && ! Director::is_cli()) {
            $output->writeForHtml('Please <a href="/Security/login?BackURL=' . urlencode(Director::absoluteBaseURL() . '/dev/tasks/smoketest') . '">log in as an administrator first.</a>', true);
            $output->writeForAnsi('Please log in as an administrator first.', true);
            return Command::FAILURE;
        }

        if (Director::is_cli() && !$input->getOption('htmllist') && !$input->getOption('sitemaperrors')) {
            // The HTML page relies on JavaScript in a browser, so it does nothing on the command line.
            return Injector::inst()->get(CheckAllTemplatesFromCli::class)->run($input, $output);
        }

        $obj = Injector::inst()->get(AllLinks::class);

        $limit = $input->getOption('limit');
        if ($limit !== null) {
            $obj->setNumberOfExamples((int) $limit);
        }

        if ($input->getOption('nofrontend')) {
            $obj->setIncludeFrontEnd(false);
        }

        if ($input->getOption('nobackend')) {
            $obj->setIncludeBackEnd(false);
        }

        $allLinks = $obj->getAllLinks();

        if ($input->getOption('htmllist')) {
            $this->htmlListOutput($allLinks, $output);
            return Command::SUCCESS;
        }

        if ($input->getOption('sitemaperrors')) {
            $this->sitemapErrorsOutput($obj, $output);
            return Command::SUCCESS;
        }

        $this->defaultOutput($allLinks, $output);

        return Command::SUCCESS;
    }

    protected function defaultOutput(array $allLinks, PolyOutput $output)
    {
        $count = 0;
        $hasSideBySide = LiveSiteComparer::singleton()->getProblem() === '';
        $sections = ['allNonCMSLinks', 'allCMSLinks'];
        $links = ArrayList::create();

        foreach ($sections as $isCMSLink => $sectionVariable) {
            foreach ($allLinks[$sectionVariable] as $link) {
                ++$count;

                $links->push(ArrayData::create([
                    'IsCMSLink' => $isCMSLink,
                    'Link' => $link,
                    'ItemCount' => $count,
                    'SideBySide' => $hasSideBySide && ! $isCMSLink ? SideBySideController::link_for((string) $link) : '',
                ]));
            }
        }

        $otherLinks = '';
        $className = '';
        foreach ($allLinks['otherLinks'] as $linkArray) {
            if ($linkArray['ClassName'] !== $className) {
                $className = $linkArray['ClassName'];
                $otherLinks .= '</ul><h2>' . $className . '</h2><ul>';
            }

            $otherLinks .= '<li><a href="' . $linkArray['Link'] . '">' . $linkArray['Link'] . '</a></li>';
        }

        // Resolved directly instead of via the Requirements API: backends such as
        // webpack_requirements_backend remove files from Requirements without outputting them.
        $loader = ModuleResourceLoader::singleton();
        $template = SSViewer::create('CheckAllTemplates');

        $output->writeForHtml(
            $template->process(
                ModelData::create(),
                [
                    'Title' => $this->title,
                    'Links' => $links,
                    'OtherLinks' => $otherLinks,
                    'CSSURL' => $loader->resolveURL('sunnysideup/templateoverview:client/css/checkalltemplates.css'),
                    'JSURL' => $loader->resolveURL('sunnysideup/templateoverview:client/javascript/checkalltemplates.js'),
                    'AbsoluteBaseURLMinusSlash' => $this->baseURL(),
                    'HasEnvironmentVariable' => ((bool) Environment::getEnv('SS_ALLOW_SMOKE_TEST')),
                    'LiveURL' => LiveSiteComparer::get_live_base_url(),
                    'MySiteURL' => LiveSiteComparer::get_my_site_base_url(),
                    'TestPlanCommand' => ReviewInventoryTask::example_command(),
                    'LiveCompareProblem' => LiveSiteComparer::singleton()->getProblem(),
                ]
            )
        );
    }

    protected function baseURL()
    {
        return rtrim(Director::absoluteBaseURL(), '/');
    }

    protected function htmlListOutput(array $allLinks, PolyOutput $output)
    {
        $base = $this->baseURL();
        $array = [];
        foreach ($allLinks as $key => $list) {
            foreach ($list as $item) {
                if ('otherLinks' === $key) {
                    $link = $base . $item['Link'];
                    $title = $base . $item['Link'];
                } else {
                    $link = $base . $item;
                    $title = $base . $item;
                }

                $array[$link] = '<a href="' . $link . '">' . $title . '</a>';
            }
        }

        if ([] !== $array) {
            ksort($array);
            $output->writeForHtml('<ol><li>' . implode('</li><li>', $array) . '</li></ol>');
        } else {
            $output->writeln('No links available');
        }
    }

    protected function sitemapErrorsOutput($obj, PolyOutput $output)
    {
        $this->baseURL();
        $array = $obj->getErrorsInGoogleSitemap();
        if (count($array) > 0) {
            foreach ($array as $error) {
                $output->writeForHtml('<li>' . $error . '</li>');
            }
        } else {
            $output->writeln('No errors found');
        }
    }
}
