<?php

namespace Sunnysideup\TemplateOverview\Api\Providers;

use SilverStripe\Admin\CMSMenu;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Control\Controller;
use ReflectionProperty;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use Throwable;
use SilverStripe\VersionedAdmin\ArchiveAdmin;
use Sunnysideup\TemplateOverview\Api\AllLinksProviderBase;

class AllLinksModelAdmin extends AllLinksProviderBase
{
    /**
     * List of alternative links for modeladmins
     * e.g. 'admin/archive' => 'CMSEditLinkForTestPurposesNOTINUSE'.
     *
     * @var array
     */
    private static $model_admin_alternatives = [];

    /**
     * e.g. Search => Replace.
     *
     * @var array
     */
    private static $replacers = [
        '/admin/queuedjobs/Symbiote-QueuedJobs-DataObjects-QueuedJobDescriptor/EditForm/field/Symbiote-QueuedJobs-DataObjects-QueuedJobDescriptor' =>
        '/admin/queuedjobs/Symbiote-QueuedJobs-DataObjects-QueuedJobDescriptor/EditForm/field/QueuedJobDescriptor/',
    ];

    public function getAllLinksInner(): array
    {
        $links = [];
        $modelAdmins = CMSMenu::get_cms_classes(ModelAdmin::class);
        unset($modelAdmins[array_search(ArchiveAdmin::class, $modelAdmins, true)]);
        foreach ($modelAdmins as $modelAdmin) {
            $modelAdminSingleton = Injector::inst()->get($modelAdmin);
            $modelAdminLink = '/' . $modelAdminSingleton->Link();
            $modelAdminLinkArray = explode('?', $modelAdminLink);
            $modelAdminLink = $modelAdminLinkArray[0];
            //$extraVariablesLink = $modelAdminLinkArray[1];
            $links[] = $modelAdminLink;
            $modelsToAdd = $modelAdminSingleton->getManagedModels();
            if ($modelsToAdd && count($modelsToAdd)) {
                foreach ($modelsToAdd as $key => $model) {
                    if (is_array($model) || ! is_subclass_of($model, DataObject::class)) {
                        $model = $key;
                    }

                    if (! is_subclass_of($model, DataObject::class)) {
                        continue;
                    }

                    $links = array_merge(
                        $links,
                        $this->workOutLinksForModel($modelAdminSingleton, $model, $modelAdminLink, $modelAdmin)
                    );
                }
            }
        }

        return $this->runReplacements($links);
    }

    protected function workOutLinksForModel($modelAdminSingleton, string $model, string $modelAdminLink, string $modelAdmin)
    {
        $links = [];
        $sanitizedModel = AllLinksProviderBase::sanitise_class_name($model);
        $modelLink = Controller::join_links($modelAdminLink, $sanitizedModel);
        $items = $this->getExampleItems($model, $modelAdmin);
        foreach ($items as $item) {
            $singleton = $item ?: Injector::inst()->get($model);
            $exceptionMethod = '';
            foreach ($this->Config()->get('model_admin_alternatives') as $test => $method) {
                if (! $method) {
                    $method = 'do-not-use';
                }

                if (str_contains($modelAdminLink, (string) $test)) {
                    $exceptionMethod = $method;
                }
            }

            if ($exceptionMethod) {
                if ($item && $item->hasMethod($exceptionMethod)) {
                    $links = array_merge($links, $item->{$exceptionMethod}($modelAdminLink));
                }
            } else {
                //needs to stay here for exception!
                $links[] = $modelLink;
                if ($singleton->canCreate(null)) {
                    $links[] = Controller::join_links($modelLink, 'EditForm', 'field', $sanitizedModel, 'item', 'new');
                }

                if ($item && $item->canEdit()) {
                    $links[] = Controller::join_links($modelLink, 'EditForm', 'field', $sanitizedModel, 'item', $item->ID, 'edit');
                }
            }
        }

        return $links;
    }

    /**
     * Only use records that the ModelAdmin actually lists for the model
     * (e.g. it may filter the list or only show records of the exact class),
     * as an edit link to any other record is a 404.
     */
    protected function getExampleItems(string $model, string $modelAdmin): iterable
    {
        try {
            $admin = Injector::inst()->create($modelAdmin);
            foreach (['modelClass', 'modelTab'] as $property) {
                $reflection = new ReflectionProperty(ModelAdmin::class, $property);
                $reflection->setValue($admin, $model);
            }

            $list = $admin->getList();
        } catch (Throwable) {
            $list = $model::get();
        }

        if (method_exists($list, 'shuffle')) {
            $list = $list->shuffle();
        }

        return $list->limit($this->getNumberOfExamples());
    }

    protected function runReplacements(array $links): array
    {
        foreach ($this->Config()->get('replacers') as $search => $replace) {
            foreach ($links as $key => $link) {
                $links[$key] = str_replace($search, $replace, (string) $link);
            }
        }

        return $links;
    }
}
