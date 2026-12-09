<?php

declare(strict_types=1);

namespace Sunnysideup\TemplateOverview\Api;

use DNADesign\Elemental\Models\BaseElement;
use DNADesign\Elemental\Models\ElementalArea;
use DNADesign\ElementalVirtual\Model\ElementVirtual;
use ReflectionClass;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\TemplateOverview\Api\Providers\AllLinksElemental;

/** Produces a tester checklist followed by preparation items. */
class ReviewInventory extends AllLinksElemental
{
    private static array $checks = [];

    /** Element classes whose custom holder exposes this database field as its HTML id. */
    private static array $element_anchor_fields = [];

    /** Additional controller namespaces to review when no route directly names the controller. */
    private static array $controller_namespaces = [];

    /** Extensions whose anonymous canView check is safe to execute without resolving element ownership. */
    private static array $safe_element_visibility_extensions = [];

    private string $siteBase = '';

    private string $liveBase = '';

    private array $visibilityCache = [];

    private array $pageExamples = [];

    private array $elementExamples = [];

    public function build(string $siteBase, string $liveBase = ''): array
    {
        $this->siteBase = self::validateBase($siteBase);
        $this->liveBase = $liveBase === '' ? '' : self::validateBase($liveBase);
        $this->visibilityCache = [];
        $user = Security::getCurrentUser();
        Security::setCurrentUser(null);
        try {
            return Versioned::withVersionedMode(function (): array {
                Versioned::set_stage(Versioned::LIVE);
                $rows = array_merge($this->pages(), $this->elements(), $this->checks(), $this->routes());
                $cmsRows = $this->cmsEdits();
                $rows = array_merge($rows, $cmsRows);
                // Keep all tester rows together, with unresolved developer work at the bottom.
                return array_merge(
                    array_values(array_filter($rows, static fn (array $row): bool => $row['Section'] === 'Testing')),
                    array_values(array_filter($rows, static fn (array $row): bool => $row['Section'] === 'CMS editing')),
                    array_values(array_filter($rows, static fn (array $row): bool => $row['Section'] === 'Prepare before testing'))
                );
            });
        } finally {
            Security::setCurrentUser($user);
        }
    }

    private function cmsEdits(): array
    {
        $rows = [];
        foreach (Injector::inst()->get(RecentCMSEditInventory::class)->find(new \DateTimeImmutable()) as $id => $entry) {
            $link = $entry['link'];
            // These are privileged links into the test CMS; never infer a live record from its ID.
            [$testLink] = $this->links($link);
            $path = $testLink === '' ? '' : (string) parse_url($testLink, PHP_URL_PATH);
            $basePath = (string) parse_url($this->siteBase, PHP_URL_PATH);
            $cmsPrefix = rtrim($basePath, '/') . '/admin/';
            $ready = $testLink !== '' && str_starts_with($path, $cmsPrefix)
                && parse_url($testLink, PHP_URL_QUERY) === null && parse_url($testLink, PHP_URL_FRAGMENT) === null;
            $class = $entry['class'];
            $label = class_exists($class) && is_a($class, DataObject::class, true)
                ? DataObject::singleton($class)->i18n_singular_name() : $class;
            $row = $this->row('cms', $id, 'CMS editing', $label,
                $ready ? 'Sign in with a test editor account and check the edit screen. Use disposable content for changes.'
                    : $entry['issue'], $ready ? $link : '', $ready);
            $row['Live comparison (unverified)'] = '';
            if ($ready) {
                $row['Section'] = 'CMS editing';
            }
            $rows[] = $row;
        }
        return $rows;
    }

    public static function validateBase(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || preg_match('/[\s\x00-\x1f\\\\]/', $url)
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException('Base URLs must be HTTP(S) URLs without credentials, query or fragment.');
        }
        return rtrim($url, '/');
    }

    private function pages(): array
    {
        $this->pageExamples = [];
        $rows = [];
        foreach ($this->concreteClasses(SiteTree::class) as $class) {
            $example = null;
            foreach (Versioned::get_by_stage($class, Versioned::LIVE)->filter('ClassName', $class)->sort('ID') as $page) {
                if ($this->usablePage($page) && $this->links((string) $page->Link())[0] !== '') {
                    $example = $page;
                    break;
                }
            }
            $name = DataObject::singleton($class)->i18n_singular_name();
            $link = $example ? (string) $example->Link() : '';
            $this->pageExamples[$class] = $link;
            $rows[] = $this->row('page', $class, 'Page', $name,
                $example ? 'Check the expected response, content, links and interactions.' : 'Find or create a suitable published example: ' . $class,
                $link, $example !== null);
        }
        return $rows;
    }

    private function elements(): array
    {
        $this->elementExamples = [];
        if (!class_exists(BaseElement::class)) {
            return [];
        }
        $classes = $this->concreteClasses(BaseElement::class);
        foreach ($classes as $class) {
            foreach (Versioned::get_by_stage($class, Versioned::LIVE)->filter('ClassName', $class)->sort('ID') as $element) {
                $example = $this->elementExample($element);
                if ($example !== null) {
                    $this->elementExamples[$class] = $example;
                    break;
                }
            }
        }
        if (class_exists(ElementVirtual::class)) {
            foreach (Versioned::get_by_stage(ElementVirtual::class, Versioned::LIVE)->sort('ID') as $virtual) {
                $linked = $virtual->LinkedElement();
                if (!$linked || !$linked->exists() || !$this->hasDefaultVisibility($linked)
                    || isset($this->elementExamples[$linked->ClassName])) {
                    continue;
                }
                $example = $this->elementExample($virtual, $linked);
                if ($example !== null) {
                    $this->elementExamples[$linked->ClassName] = $example;
                }
            }
        }
        $rows = [];
        foreach ($classes as $class) {
            $example = $this->elementExamples[$class] ?? null;
            $name = (string) DataObject::singleton($class)->getType();
            $instruction = $example ? $example['description'] . ' Check its content and interactions.'
                : 'Find or create a suitable published example: ' . $class;
            $rows[] = $this->row('element', $class, 'Page element', $name, $instruction,
                $example['link'] ?? '', $example !== null);
        }
        return $rows;
    }

    /** Resolve ownership without ElementalArea::getOwnerPage(), which can write to the database. */
    private function elementExample(BaseElement $element, ?BaseElement $linked = null): ?array
    {
        $current = $element;
        $positions = [];
        $seen = [];
        for ($depth = 0; $depth <= $this->maxNestingDepth(); ++$depth) {
            if (isset($seen[$current->ID])) {
                return null;
            }
            $seen[$current->ID] = true;
            $area = Versioned::get_by_stage(ElementalArea::class, Versioned::LIVE)->byID($current->ParentID);
            if (!$area || !$area->exists()) {
                return null;
            }
                $owner = $this->areaOwner($area);
            if (!$owner) {
                return null;
            }
            // Only default Elemental visibility can be evaluated without its potentially writing owner lookup.
            // Custom element or extension permission logic requires manual review.
            if (!$this->hasDefaultVisibility($current)) {
                return null;
            }
            $position = 0;
            $found = false;
            // Validate candidates in the path used by Elements() without its visibility callback.
            foreach ($area->Elements() as $candidate) {
                if (!$this->hasDefaultVisibility($candidate)) {
                    return null;
                }
                ++$position;
                if ((int) $candidate->ID === (int) $current->ID) {
                    array_unshift($positions, $position);
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return null;
            }
            if ($owner instanceof SiteTree) {
                if (!$this->usablePage($owner) || $this->links((string) $owner->Link())[0] === '') {
                    return null;
                }
                if ($linked === null && class_exists(ElementVirtual::class) && $element instanceof ElementVirtual) {
                    $candidate = $element->LinkedElement();
                    if (!$candidate || !$candidate->exists() || !$this->hasDefaultVisibility($candidate)) {
                        return null;
                    }
                    $linked = $candidate;
                }
                $displayed = $linked ?? $element;
                $anchor = $this->elementAnchor($element, $linked);
                $link = (string) $owner->Link() . ($anchor === '' ? '' : '#' . rawurlencode($anchor));
                $title = trim((string) $displayed->getField('Title'));
                $description = $title !== '' && $displayed->getField('ShowTitle')
                    ? 'Look for the heading “' . $title . '”.'
                    : 'Look for content block ' . implode(' → ', $positions) . ' on this page (counting from the top).';
                if ($anchor !== '') {
                    $description = 'The link takes you to the block. ' . $description;
                }
                $content = $this->contentHint($displayed);
                if ($content !== '') {
                    $description .= ' Text begins: “' . $content . '”.';
                }
                if ($linked) {
                    $description .= ' This is a shared block.';
                }
                return ['link' => $link, 'description' => $description];
            }
            if (!$owner instanceof BaseElement) {
                return null;
            }
            $current = $owner;
        }
        return null;
    }

    private function hasDefaultVisibility(BaseElement $element): bool
    {
        $key = $element->ClassName . ':' . $element->ID;
        if (isset($this->visibilityCache[$key])) {
            return $this->visibilityCache[$key];
        }
        if ((new \ReflectionMethod($element, 'canView'))->getDeclaringClass()->getName() !== BaseElement::class) {
            return $this->visibilityCache[$key] = false;
        }
        foreach ($element->getExtensionInstances() as $extension) {
            if ($extension instanceof Versioned) {
                if (!$element->canViewVersioned(null)) {
                    return $this->visibilityCache[$key] = false;
                }
                continue;
            }
            if (method_exists($extension, 'canView')) {
                if (!in_array($extension::class, $this->config()->get('safe_element_visibility_extensions') ?: [], true)
                    || !(new \ReflectionMethod($extension, 'canView'))->isPublic()
                    || $extension->canView(null) === false) {
                    return $this->visibilityCache[$key] = false;
                }
            }
        }
        return $this->visibilityCache[$key] = true;
    }

    private function contentHint(BaseElement $element): string
    {
        foreach (['HTML', 'Content', 'LeftColumn', 'RightColumn'] as $field) {
            if (!$element->hasField($field)) {
                continue;
            }
            $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $element->getField($field)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            if ($text !== '') {
                return mb_strimwidth($text, 0, 100, '…');
            }
        }
        return '';
    }

    private function areaOwner(ElementalArea $area): ?DataObject
    {
        $class = (string) $area->getField('OwnerClassName');
        if ($class === '' || !class_exists($class) || !is_a($class, DataObject::class, true)) {
            return null;
        }
        $singleton = Injector::inst()->get($class);
        if (!$singleton->hasMethod('getElementalRelations')) {
            return null;
        }
        foreach ($singleton->getElementalRelations() as $relation) {
            $owner = Versioned::get_by_stage($class, Versioned::LIVE)
                ->filter([$relation . 'ID' => $area->ID, 'ClassName' => $class])->first();
            if ($owner) {
                return $owner;
            }
        }
        return null;
    }

    private function elementAnchor(BaseElement $element, ?BaseElement $linked): string
    {
        if ($linked === null && class_exists(ElementVirtual::class) && $element instanceof ElementVirtual) {
            $candidate = $element->LinkedElement();
            if (!$candidate || !$candidate->exists() || !$this->hasDefaultVisibility($candidate)) {
                return '';
            }
            $linked = $candidate;
        }
        $displayed = $linked ?? $element;
        if ($linked) {
            return $this->stableAnchor($displayed);
        }
        foreach ($this->config()->get('element_anchor_fields') ?: [] as $class => $field) {
            if (is_a($element, $class) && is_string($field)) {
                return trim((string) $element->getField($field));
            }
        }
        // Custom holders need project-specific configuration; do not invent an anchor.
        return $element->config()->get('controller_template') === 'ElementHolder'
            ? $this->stableAnchor($element) : '';
    }

    private function stableAnchor(BaseElement $element): string
    {
        // Pretty anchors depend on other blocks' rendering order, so only use the stable ID form.
        if (!$element->config()->get('disable_pretty_anchor_name')
            && ($element->hasMethod('getAnchorTitle') || $element->config()->get('enable_title_in_template'))) {
            return '';
        }
        return 'e' . $element->ID;
    }

    private function usablePage(SiteTree $page): bool
    {
        return !(int) $page->getField('SubsiteID')
            && $this->hasCompleteAncestry($page, Versioned::LIVE) && $page->canView();
    }

    private function concreteClasses(string $base): array
    {
        $classes = array_values(ClassInfo::subclassesFor($base));
        $classes = array_filter($classes, static fn (string $class): bool => !(new ReflectionClass($class))->isAbstract());
        sort($classes);
        return $classes;
    }

    private function checks(): array
    {
        $rows = [];
        foreach ($this->config()->get('checks') ?: [] as $id => $check) {
            if (!is_string($id) || !is_array($check) || !isset($check['item'], $check['instruction'])) {
                throw new \InvalidArgumentException('Each configured check needs an ID, item and instruction.');
            }
            $link = (string) ($check['link'] ?? '');
            if (isset($check['element_type'])) {
                $link = $this->elementExamples[$check['element_type']]['link'] ?? '';
            } elseif (isset($check['page_type'])) {
                $link = $this->pageExamples[$check['page_type']] ?? '';
            } elseif (isset($check['restricted_page_type'])) {
                $link = $this->restrictedPageLink((string) $check['restricted_page_type']);
            }
            if ($link !== '' && isset($check['page_suffix'])) {
                $suffix = (string) $check['page_suffix'];
                if (!preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*/?$~D', $suffix)) {
                    throw new \InvalidArgumentException('Page suffix must contain only simple path segments.');
                }
                $link = rtrim($link, '/') . '/' . $suffix;
            }
            $ready = ($check['prepare'] ?? false) !== true && $this->links($link)[0] !== '';
            $instruction = (string) $check['instruction'];
            if (isset($check['element_type'], $this->elementExamples[$check['element_type']])) {
                $instruction = $this->elementExamples[$check['element_type']]['description'] . ' ' . $instruction;
            }
            if ($link === '' && isset($check['element_type'])) {
                $instruction = 'Find a suitable ' . $check['element_type'] . ' example. ' . $instruction;
            } elseif ($link === '' && isset($check['page_type'])) {
                $instruction = 'Find a suitable ' . $check['page_type'] . ' example. ' . $instruction;
            } elseif ($link === '' && isset($check['restricted_page_type'])) {
                $instruction = 'Find a published ' . $check['restricted_page_type'] . ' page. ' . $instruction;
            }
            $row = $this->row('check', $id, (string) ($check['category'] ?? 'Functionality'),
                (string) $check['item'], $instruction, $link, $ready);
            if (isset($check['restricted_page_type']) || ($check['test_only'] ?? false) === true) {
                $row['Live comparison (unverified)'] = '';
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** A restricted link is a candidate for an authorised tester, not a permission check. */
    private function restrictedPageLink(string $class): string
    {
        if (!class_exists($class) || !is_a($class, SiteTree::class, true)) {
            throw new \InvalidArgumentException('Restricted page type must be a SiteTree class.');
        }
        foreach (Versioned::get_by_stage($class, Versioned::LIVE)->filter('ClassName', $class)->sort('ID') as $page) {
            if (!(int) $page->getField('SubsiteID') && $this->hasCompleteAncestry($page, Versioned::LIVE)
                && $this->links((string) $page->Link())[0] !== '') {
                return (string) $page->Link();
            }
        }
        return '';
    }

    private function routes(): array
    {
        $rows = [];
        $covered = [];
        foreach ($this->config()->get('checks') ?: [] as $check) {
            foreach ($check['covers_routes'] ?? [] as $route) {
                $covered[$route] = true;
            }
        }
        $routed = [];
        foreach (Director::config()->get('rules') ?: [] as $pattern => $controller) {
            if (!is_string($pattern) || !is_string($controller)) {
                continue;
            }
            $routed[$controller] = true;
            if (isset($covered[$pattern]) && !str_contains($pattern, '$')) {
                continue;
            }
            // Only literal routes are navigable without guessing action methods or parameters.
            $link = $pattern !== '' && preg_match('~^[a-zA-Z0-9._/-]+$~D', $pattern) ? $pattern : '';
            $instructions = 'Determine safe URLs and test steps for ' . $pattern . ' (' . $controller . ').';
            if (isset($covered[$pattern])) {
                $instructions = 'Review remaining actions and parameters. ' . $instructions;
            }
            $rows[] = $this->row('route', $pattern, 'Route', $pattern, $instructions, $link, false);
        }
        foreach ($this->concreteClasses(Controller::class) as $class) {
            if (isset($routed[$class])) {
                continue;
            }
            $matches = false;
            foreach ($this->config()->get('controller_namespaces') ?: [] as $namespace) {
                $matches = $matches || str_starts_with($class, $namespace);
            }
            if (!$matches) {
                continue;
            }
            $actions = Config::inst()->get($class, 'allowed_actions', Config::UNINHERITED) ?: [];
            $names = [];
            foreach ($actions as $key => $value) {
                $name = is_int($key) ? $value : $key;
                if (is_string($name)) {
                    $names[] = $name;
                }
            }
            if ($names !== []) {
                $rows[] = $this->row('controller', $class, 'Controller', $class,
                    'Identify reachable actions and test URLs: ' . implode(', ', array_unique($names)), '', false);
            }
        }
        return $rows;
    }

    private function row(string $kind, string $id, string $category, string $item, string $instruction, string $link, bool $ready): array
    {
        [$testLink, $liveLink] = $this->links($link);
        if ($kind === 'element') {
            // Element IDs and anchors can differ across environments.
            $liveLink = explode('#', $liveLink, 2)[0];
        }
        return [
            'Section' => $ready ? 'Testing' : 'Prepare before testing',
            'Category' => $category,
            'Item' => $item,
            'What to check' => $instruction,
            'Test link' => $testLink,
            'Live comparison (unverified)' => $liveLink,
            'Status' => $ready ? 'Not started' : 'Needs preparation',
            'Notes' => '',
            'ID' => $kind . ':' . $id,
        ];
    }

    private function links(string $link): array
    {
        if ($link === '' || preg_match('/[\x00-\x20\\\\]/', $link)) {
            return ['', ''];
        }
        $path = parse_url($link, PHP_URL_PATH);
        if (is_string($path) && preg_match('~(?:^|/)(?:\.{1,2}|%2e(?:%2e|\.)?|\.%2e)(?:/|$)~i', $path)) {
            return ['', ''];
        }
        if (preg_match('~^https?://~i', $link)) {
            $parts = parse_url($link);
            if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])
                || !filter_var($link, FILTER_VALIDATE_URL)) {
                return ['', ''];
            }
            if ($link === $this->siteBase || str_starts_with($link, $this->siteBase . '/')) {
                $relative = ltrim(substr($link, strlen($this->siteBase)), '/');
                return [$link, $this->liveBase === '' ? '' : $this->liveBase . '/' . $relative];
            }
            return ['', ''];
        }
        if (str_starts_with($link, '//') || preg_match('~^[a-z][a-z0-9+.-]*:~i', $link)) {
            return ['', ''];
        }
        $basePath = '/' . trim(Director::baseURL(), '/');
        if ($basePath !== '/' && ($link === $basePath || str_starts_with($link, $basePath . '/'))) {
            $link = substr($link, strlen($basePath));
        }
        $relative = ltrim($link, '/');
        return [$this->siteBase . '/' . $relative, $this->liveBase === '' ? '' : $this->liveBase . '/' . $relative];
    }
}
