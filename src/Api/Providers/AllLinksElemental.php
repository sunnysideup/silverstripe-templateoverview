<?php

namespace Sunnysideup\TemplateOverview\Api\Providers;

use DNADesign\Elemental\Models\BaseElement;
use DNADesign\Elemental\Models\ElementalArea;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\ClassInfo;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\TemplateOverview\Api\AllLinksProviderBase;

/**
 * Finds a (small) collection of pages that between them use every type of element
 * that is in use on the site, so that every element template gets tested.
 *
 * For every type of element (e.g. ElementContent) we look for elements of that type,
 * work out the page they are on (also if they are nested inside other elements)
 * and add that page to the list. A page that is already in the list counts for
 * all of the element types that are on it, so we end up with as few pages as possible.
 */
class AllLinksElemental extends AllLinksProviderBase
{
    /**
     * How many elements of one type we look at to find a page that can be used.
     * Elements can be on unpublished pages, in no page at all, etc...
     *
     * @var int
     */
    private static int $candidates_per_element_class = 25;

    /**
     * How deep we look for nested elements (elements inside elements).
     *
     * @var int
     */
    private static int $max_nesting_depth = 10;

    /**
     * @var array<string, array>
     */
    private array $resultsPerStage = [];

    public static function is_available(): bool
    {
        return class_exists(BaseElement::class);
    }

    /**
     * Links to pages (front-end) or to edit these pages and elements (CMS)
     * that between them cover all the element types in use.
     */
    public function getAllLinksInner(bool $inCMS): array
    {
        if (! self::is_available()) {
            return [];
        }

        $stage = $inCMS ? Versioned::DRAFT : Versioned::LIVE;
        $results = $this->getResults($stage);

        return $inCMS ? $results['cmsLinks'] : $results['links'];
    }

    /**
     * Element types that are in use, but that are not on a page we can use for testing
     * (e.g. they are only used on unpublished pages, or they are orphaned).
     *
     * @return string[]
     */
    public function getElementClassesNotCovered(bool $inCMS = false): array
    {
        if (! self::is_available()) {
            return [];
        }

        $stage = $inCMS ? Versioned::DRAFT : Versioned::LIVE;

        return $this->getResults($stage)['notCovered'];
    }

    protected function getResults(string $stage): array
    {
        if (! isset($this->resultsPerStage[$stage])) {
            $this->resultsPerStage[$stage] = Versioned::withVersionedMode(
                function () use ($stage): array {
                    Versioned::set_stage($stage);

                    return $this->findPages($stage);
                }
            );
        }

        return $this->resultsPerStage[$stage];
    }

    protected function findPages(string $stage): array
    {
        $examples = max(1, $this->getNumberOfExamples());
        $candidateLimit = (int) $this->config()->get('candidates_per_element_class') ?: 25;

        // least used first: pages with rare elements are likely to
        // contain the more common elements as well.
        $counts = [];
        foreach ($this->getElementClasses() as $class) {
            $count = Versioned::get_by_stage($class, $stage)->filter(['ClassName' => $class])->count();
            if ($count > 0) {
                $counts[$class] = $count;
            }
        }

        asort($counts);

        $covered = array_fill_keys(array_keys($counts), 0);
        $withEditLink = $covered;
        $links = [];
        $cmsLinks = [];
        $done = [];

        foreach (array_keys($counts) as $class) {
            if ($covered[$class] >= $examples) {
                continue;
            }

            $candidates = Versioned::get_by_stage($class, $stage)
                ->filter(['ClassName' => $class])
                ->shuffle()
                ->limit($candidateLimit);
            foreach ($candidates as $candidate) {
                $owner = $this->getTopOwner($candidate);
                if (! $owner instanceof DataObject) {
                    continue;
                }

                $key = $owner->ClassName . ',' . $owner->ID;
                if (isset($done[$key])) {
                    continue;
                }

                if ($owner instanceof SiteTree && ! $this->hasCompleteAncestry($owner, $stage)) {
                    continue;
                }

                $link = $this->getFrontEndLink($owner);
                if (! $link) {
                    continue;
                }

                $done[$key] = true;
                $links[] = $link;
                $cmsLinks[] = $this->getCMSLink($owner);

                $found = [];
                $this->collectElements($owner, $found);
                foreach ($found as $foundClass => $element) {
                    if (isset($covered[$foundClass])) {
                        ++$covered[$foundClass];
                        if ($withEditLink[$foundClass] < $examples) {
                            $editLink = $this->getElementCMSLink($element, $owner);
                            if ($editLink) {
                                ++$withEditLink[$foundClass];
                                $cmsLinks[] = $editLink;
                            }
                        }
                    }
                }

                if ($covered[$class] >= $examples) {
                    break;
                }
            }
        }

        return [
            'links' => array_values(array_filter($links)),
            'cmsLinks' => array_values(array_filter($cmsLinks)),
            'notCovered' => array_keys(array_filter($covered, fn ($count) => $count < 1)),
        ];
    }

    /**
     * @return string[]
     */
    protected function getElementClasses(): array
    {
        $classes = [];
        foreach (ClassInfo::subclassesFor(BaseElement::class, false) as $class) {
            if ($this->isValidClass($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * The page (or other record) that an element is ultimately on,
     * also if the element is nested inside one or more other elements.
     */
    protected function getTopOwner(BaseElement $element): ?DataObject
    {
        $owner = $element;
        $depth = 0;
        $maxDepth = $this->maxNestingDepth();
        while ($owner instanceof BaseElement && $depth < $maxDepth) {
            $owner = $owner->getPage();
            ++$depth;
        }

        return $owner instanceof DataObject && ! $owner instanceof BaseElement ? $owner : null;
    }

    /**
     * Finds the elements on a page, including the nested ones.
     * Returns the first element found for each element class.
     *
     * @param array<string, BaseElement> $found
     */
    protected function collectElements(DataObject $owner, array &$found, int $depth = 0): void
    {
        if ($depth > $this->maxNestingDepth()) {
            return;
        }

        foreach ($owner->hasOne() as $relation => $relationClass) {
            // the parent of an element is the area it is in, not an area it contains.
            if (! is_a($relationClass, ElementalArea::class, true) || ($owner instanceof BaseElement && 'Parent' === $relation)) {
                continue;
            }

            $area = $owner->getComponent($relation);
            if (! $area || ! $area->exists()) {
                continue;
            }

            foreach ($area->Elements() as $element) {
                if (! isset($found[$element->ClassName])) {
                    $found[$element->ClassName] = $element;
                }

                $this->collectElements($element, $found, $depth + 1);
            }
        }
    }

    protected function maxNestingDepth(): int
    {
        return (int) $this->config()->get('max_nesting_depth') ?: 10;
    }

    protected function getFrontEndLink(DataObject $owner): string
    {
        if (! $owner->hasMethod('Link')) {
            return '';
        }

        return (string) $owner->Link();
    }

    protected function getCMSLink(DataObject $owner): string
    {
        foreach (['CMSEditLink', 'getCMSEditLink'] as $method) {
            if ($owner->hasMethod($method)) {
                return (string) $owner->{$method}();
            }
        }

        return '';
    }

    /**
     * Only elements that are directly on a page have a (valid) link to edit them.
     * Nested elements are edited as part of the element they are in.
     */
    protected function getElementCMSLink(BaseElement $element, DataObject $owner): string
    {
        $page = $element->getPage();
        if ($owner instanceof SiteTree && $page instanceof SiteTree && $page->ID === $owner->ID) {
            return (string) $element->getCMSEditLink();
        }

        return '';
    }
}
