<?php

declare(strict_types=1);

namespace Sunnysideup\TemplateOverview\Api;

use DateTimeImmutable;
use DateInterval;
use ReflectionClass;
use SilverStripe\Admin\CMSMenu;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\CMS\Controllers\CMSMain;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;
use SilverStripe\VersionedAdmin\ArchiveAdmin;
use Throwable;

/** Finds recently changed record types and conservative CMS edit-link candidates. */
class RecentCMSEditInventory
{
    use Injectable;

    /** @return array<string, array{class: string, link: string, issue: string}> */
    public function find(DateTimeImmutable $now): array
    {
        return Versioned::withVersionedMode(function () use ($now): array {
            Versioned::set_stage(Versioned::DRAFT);
            return Config::withConfig(fn (): array => $this->findInDraft(self::cutoff($now)->format('Y-m-d H:i:s')));
        });
    }

    public static function cutoff(DateTimeImmutable $now): DateTimeImmutable
    {
        $day = (int) $now->format('j');
        $first = $now->modify('first day of this month')->sub(new DateInterval('P3M'));
        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min($day, (int) $first->format('t')));
    }

    private function findInDraft(string $cutoff): array
    {
        $schema = DataObject::getSchema();
        $tables = array_change_key_case(DB::table_list(), CASE_LOWER);
        $roots = [];
        foreach (ClassInfo::subclassesFor(DataObject::class, false) as $class) {
            $root = $schema->baseDataClass($class);
            $table = $schema->tableName($root);
            if ($table && isset($tables[strtolower($table)])) {
                $roots[$root] = $root;
            }
        }

        $classes = [];
        $results = [];
        foreach ($roots as $root) {
            try {
                // One distinct query per root avoids loading every recently changed record.
                $list = DataObject::get($root)->setDataQueryParam('Subsite.filter', false)
                    ->filter('LastEdited:GreaterThanOrEqual', $cutoff)->sort(null);
                $names = $list->columnUnique('ClassName');
                foreach ($names as $class) {
                    if (is_string($class) && class_exists($class) && is_a($class, $root, true)
                        && !(new ReflectionClass($class))->isAbstract()) {
                        $classes[$class] = $class;
                    } else {
                        $id = 'unresolved-class:' . hash('sha256', (string) $class);
                        $results[$id] = ['class' => $root, 'link' => '', 'issue' => 'An unknown stored class was found in this record family; investigate its records.'];
                    }
                }
            } catch (Throwable) {
                $results['unresolved-root:' . $root] = ['class' => $root, 'link' => '', 'issue' => 'Could not inspect this record family; check its schema and permissions.'];
            }
        }

        $admins = $this->modelAdmins();
        $classes = array_values($classes);
        sort($classes);
        foreach ($classes as $class) {
            $link = '';
            try {
                $hasAdmin = $this->hasModelAdmin($class, $admins);
                if (is_a($class, SiteTree::class, true) || $hasAdmin) {
                    // Query the base table only; hydration of subclass tables is unnecessary for the URL.
                    $root = $schema->baseDataClass($class);
                    $records = DataObject::get($root)->setDataQueryParam('Subsite.filter', false)
                        ->filter(['ClassName' => $class, 'LastEdited:GreaterThanOrEqual' => $cutoff])
                        ->sort(['LastEdited' => 'DESC', 'ID' => 'ASC'])->limit(1)->column('ID');
                    if ($records !== []) {
                        $link = $this->cmsLink($class, (int) $records[0], $admins);
                    }
                }
                $issue = 'No straightforward CMS edit link is available for the latest record; identify a suitable editing screen.';
            } catch (Throwable) {
                $issue = 'Could not inspect recently edited records; check this class and its CMS configuration.';
            }
            $results[$class] = ['class' => $class, 'link' => $link, 'issue' => $issue];
        }
        return $results;
    }

    private function hasModelAdmin(string $class, array $admins): bool
    {
        foreach ($admins as $entry) {
            if (is_a($class, $entry['model'], true)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<array{admin: ModelAdmin, model: string, tab: string}> */
    private function modelAdmins(): array
    {
        $admins = [];
        foreach (CMSMenu::get_cms_classes(ModelAdmin::class) as $class) {
            if (is_a($class, ArchiveAdmin::class, true)) {
                continue;
            }
            try {
                $admin = Injector::inst()->create($class);
                // Dynamic ModelAdmin subclasses can run expensive or filtered queries; flag those classes for review.
                if ((new \ReflectionMethod($admin, 'getManagedModels'))->getDeclaringClass()->getName() !== ModelAdmin::class
                    || (new \ReflectionMethod($admin, 'getList'))->getDeclaringClass()->getName() !== ModelAdmin::class
                    || (new \ReflectionMethod($admin, 'getCMSEditLinkForManagedDataObject'))->getDeclaringClass()->getName() !== ModelAdmin::class) {
                    continue;
                }
                foreach ($admin->getExtensionInstances() as $extension) {
                    if (method_exists($extension, 'updateList') || method_exists($extension, 'updateEditLinkForDataObject')) {
                        continue 2;
                    }
                }
                foreach ($admin->getManagedModels() as $tab => $options) {
                    $model = is_array($options) ? ($options['dataClass'] ?? $tab) : $options;
                    if (is_string($model) && is_a($model, DataObject::class, true) && is_string($tab)) {
                        $admins[] = ['admin' => $admin, 'model' => $model, 'tab' => $tab];
                    }
                }
            } catch (Throwable) {
                // Classes without a verified route remain visible as preparation items.
            }
        }
        return $admins;
    }

    private function cmsLink(string $class, int $id, array $admins): string
    {
        if (is_a($class, SiteTree::class, true)) {
            $record = DataObject::get(SiteTree::class)->setDataQueryParam('Subsite.filter', false)->byID($id);
            if (!$record || (int) $record->getField('SubsiteID') !== 0) {
                return '';
            }
            return (string) Injector::inst()->get(CMSMain::class)->getCMSEditLinkForManagedDataObject($record);
        }
        foreach ($admins as $entry) {
            if (!is_a($class, $entry['model'], true)) {
                continue;
            }
            try {
                $admin = $entry['admin'];
                $tab = str_replace('\\', '-', $entry['tab']);
                return Controller::join_links($admin->Link($tab), 'EditForm/field', $tab, 'item', (string) $id);
            } catch (Throwable) {
                continue;
            }
        }
        return '';
    }
}
