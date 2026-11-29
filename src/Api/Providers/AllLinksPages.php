<?php

namespace Sunnysideup\TemplateOverview\Api\Providers;

use SilverStripe\CMS\Model\RedirectorPage;
use SilverStripe\CMS\Model\VirtualPage;
use SilverStripe\Core\ClassInfo;
use SilverStripe\ErrorPage\ErrorPage;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\TemplateOverview\Api\AllLinksProviderBase;

class AllLinksPages extends AllLinksProviderBase
{
    /**
     * Page types (and their subclasses) that are never used as examples.
     * Redirector and virtual pages are not templates, they point somewhere else
     * (and are a 404 if the target is gone).
     *
     * @var array
     */
    private static array $classes_to_exclude = [
        RedirectorPage::class,
        VirtualPage::class,
    ];

    /**
     * Page types (and their subclasses) that are not used as examples on the front-end,
     * because they respond with an error code by design (e.g. a 404 page).
     *
     * @var array
     */
    private static array $classes_to_exclude_on_front_end = [
        ErrorPage::class,
    ];

    /**
     * @return array
     */
    public function getAllLinksInner(bool $inCMS)
    {
        // The front-end only shows published pages, so only use published pages
        // there, otherwise we end up with a 404. The CMS can edit any page.
        $stage = $inCMS ? Versioned::DRAFT : Versioned::LIVE;

        $classesToExclude = $this->classesToExclude($inCMS);

        $return = [];
        $siteTreeClassNames = $this->getListOfAllClasses();
        foreach ($siteTreeClassNames as $class) {
            if (in_array($class, $classesToExclude, true)) {
                continue;
            }

            $excludedClasses = array_merge(
                $this->arrayExcept($siteTreeClassNames, $class),
                $classesToExclude
            );
            // a few extra, as pages that are not available on the front-end are skipped
            $pages = Versioned::get_by_stage($class, $stage)
                ->exclude(['ClassName' => $excludedClasses])
                ->shuffle()
                ->limit($this->numberOfExamples + ($inCMS ? 0 : 25));

            $count = 0;
            foreach ($pages as $page) {
                if (! $inCMS && ! $this->hasCompleteAncestry($page, $stage)) {
                    continue;
                }

                if (++$count > $this->numberOfExamples) {
                    break;
                }

                if ($inCMS) {
                    $url = (string) $page->CMSEditLink();
                    $return[] = $url;
                    $return[] = str_replace('/edit/', '/settings/', $url);
                    $return[] = str_replace('/edit/', '/history/', $url);
                } else {
                    $return[] = $page->Link();
                }
            }
        }

        return $return;
    }

    protected function classesToExclude(bool $inCMS): array
    {
        $classes = $this->config()->get('classes_to_exclude') ?: [];
        if (! $inCMS) {
            $classes = array_merge($classes, $this->config()->get('classes_to_exclude_on_front_end') ?: []);
        }

        $all = [];
        foreach ($classes as $class) {
            if (class_exists($class)) {
                $all = array_merge($all, array_values(ClassInfo::subclassesFor($class, true)));
            }
        }

        return array_values(array_unique($all));
    }
}
