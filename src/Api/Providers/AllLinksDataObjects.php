<?php

namespace Sunnysideup\TemplateOverview\Api\Providers;

use DNADesign\Elemental\Models\BaseElement;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\ClassInfo;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;
use Throwable;
use Sunnysideup\TemplateOverview\Api\AllLinksProviderBase;

class AllLinksDataObjects extends AllLinksProviderBase
{
    /**
     * @return array
     */
    public function getAllLinksInner(bool $inCMS)
    {
        //first() will return null or the object
        $return = [];
        $list = ClassInfo::subclassesFor(DataObject::class);
        $exceptForArray = array_merge($this->getListOfAllClasses(), [DataObject::class]);

        // make it easier - just read live stuff.
        if ($inCMS) {
            Versioned::set_stage(Versioned::DRAFT);
        } else {
            Versioned::set_stage(Versioned::LIVE);
        }

        foreach ($list as $class) {
            if (in_array($class, $exceptForArray, true) || ! $this->isValidClass($class)) {
                continue;
            }

            // Pages are tested by AllLinksPages. Page types that are not listed there
            // (e.g. redirector pages) are not templates, so we do not test them as records.
            if (is_a($class, SiteTree::class, true)) {
                continue;
            }

            // Elements are tested by AllLinksElemental: their links only
            // work if the page they are on is published, and nested elements
            // do not have a valid CMS link of their own.
            if (class_exists(BaseElement::class) && is_a($class, BaseElement::class, true)) {
                continue;
            }

            // ModelAdmin knows best what records it shows and how to link to them
            // (see AllLinksModelAdmin), so we do not guess links for those in the CMS.
            if ($inCMS && $this->isManagedByModelAdmin($class)) {
                continue;
            }

            $objects = $class::get()
                ->filter(['ClassName' => $class])
                ->shuffle()
                ->limit($this->getNumberOfExamples());
            foreach ($objects as $obj) {
                try {
                    $return = array_merge($return, $this->getLinksForObject($obj, $inCMS));
                } catch (Throwable) {
                    // e.g. a link that needs to write a resized image to a folder we can not write to
                    // - one record that can not provide a link should not stop the whole list.
                    continue;
                }
            }
        }

        return $return;
    }

    protected function getLinksForObject(DataObject $obj, bool $inCMS): array
    {
        $return = [];
        if ($inCMS) {
            foreach (['CMSEditLink', 'getCMSEditLink', 'EditLink', 'getEditLink', 'CMSAddLink', 'CMSListLink'] as $method) {
                if ($obj->hasMethod($method)) {
                    $return[] = $obj->{$method}();
                }
            }

            // the preview of a record that has not been published is a 404.
            if ($obj->hasMethod('PreviewLink') && ! $this->isUnpublished($obj)) {
                $return[] = $obj->PreviewLink();
            }
        } elseif ($obj->hasMethod('IsPublished') && ! $obj->IsPublished()) {
            return [];
        } elseif ($obj->hasMethod('Link') && (!property_exists($obj, 'LinkID') || null === $obj->LinkID)) {
            $return[] = $obj->Link();
            $this->checkForErrorsInGoogleSitemap($obj, $obj->Link());
        } elseif ($obj->hasMethod('AbsoluteLink')) {
            $return[] = $obj->AbsoluteLink();
        } elseif ($obj->hasMethod('getLink')) {
            $return[] = $obj->getLink();
        }

        return $return;
    }

    protected function isUnpublished(DataObject $obj): bool
    {
        return $obj->hasExtension(Versioned::class) && ! $obj->isPublished();
    }
}
