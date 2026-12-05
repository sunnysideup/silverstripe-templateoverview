# Silverstripe templateoverview module
[![Build Status](https://travis-ci.org/sunnysideup/silverstripe-templateoverview.svg?branch=master)](https://travis-ci.org/sunnysideup/silverstripe-templateoverview)
[![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/sunnysideup/silverstripe-templateoverview/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/sunnysideup/silverstripe-templateoverview/?branch=master)
[![codecov.io](https://codecov.io/github/sunnysideup/silverstripe-templateoverview/coverage.svg?branch=master)](https://codecov.io/github/sunnysideup/silverstripe-templateoverview?branch=master)

[![Latest Stable Version](https://poser.pugx.org/sunnysideup/templateoverview/version)](https://packagist.org/packages/sunnysideup/templateoverview)
[![License](https://poser.pugx.org/sunnysideup/templateoverview/license)](https://packagist.org/packages/sunnysideup/templateoverview)
[![Monthly Downloads](https://poser.pugx.org/sunnysideup/templateoverview/d/monthly)](https://packagist.org/packages/sunnysideup/templateoverview)


## TL;DR

Provides the developer with a bunch of tools to
review the page types used on a website.

Make sure to check out the
`/dev/tasks/smoketest`
task as this will provide you with a very useful
implementation of the poorman's template checker.


### Which links does the smoketest use?

For every page type, record type, ModelAdmin model, etc... a few
random examples are picked (see `AllLinksProviderBase.number_of_examples`).
To avoid links that are a 404 for a reason other than a real problem:

 - front-end pages are only used if they are published AND all their parents are published.
 - redirector pages, virtual pages (and error pages on the front-end) are not used as examples
   (see `AllLinksPages.classes_to_exclude` and `AllLinksPages.classes_to_exclude_on_front_end`).
 - models that are managed by a ModelAdmin are linked to through that ModelAdmin only,
   and only records that the ModelAdmin actually lists are used (e.g. the blocks admin
   only lists records of the exact class, the search engine admin only lists records that are not completed).
 - previews of unpublished records are not used.

### Elemental

If Elemental is installed, the smoketest also makes sure that every type of
element that is in use is tested (see `AllLinksElemental`).
For each element type, we find elements of that type, work out which published page they are on
(also if they are nested inside other elements, e.g. an accordion) and add that page to the list.
A page that is already in the list counts for all element types that are on it,
so the list of pages is kept as short as possible. Rare element types are looked at first.
In the CMS, we also test the page edit link and the edit link of one element for each element type.

The number of pages per element type is the same as the number of examples
(`AllLinksProviderBase.number_of_examples`, or the `limit` option of the task).

Element types that are in use, but are not on any published page (e.g. orphaned elements)
can not be tested on a page. They are listed at the end of the `smoketest-cli` task.

### Other useful links

 - /admin/templates - list of all page types with examples
 - .admin/templates-elemental - elementals


### Developer

Nicolaas Francken [at] sunnysideup.co.nz


### Requirements

see composer.json
HIGHLY RECOMMENDED:
prettyphoto:
* http://sunny.svnrepository.com/svn/sunny-side-up-general/prettyPhoto OR
* https://github.com/sunnysideup/silverstripe-prettyphoto


### Documentation

Please contact author for more details.

Any bug reports and/or feature requests will be
looked at in detail

We are also very happy to provide personalised support
for this module in exchange for a small donation.

This module allows you to review all your classes
(templates) used on a website.

It has a page type that lists all templates used on the website.

You can also include a footer on every page with information about the template being used.

When logged-in as admin, the TemplateDevelopment template include allows you to
visit the front-end of the website and:

1. upload and view designs
2. link through to edit page in the CMS
3. review stats (last changed, etc... for the template).


### Installation Instructions

1. Find out how to add modules to SS and add module as per usual.

2. Review configs and add entries to app/_config/config.yml (or similar) as necessary.
	In the /_config/ folder of this module you can usually find
	some examples of config options (if any).

3. to any page template, add the following function
	To provide help instructions.

			function getHowToMakeThisTemplateWorkArray() {
				$a = [];
				//OR $a = parent::getHowToMakeThisTemplateWorkArray();
				$a[] = "Select header and three items for section one";
				$a[] = "Select header and three items for section two";
				return $a;
			}


4. [OPTIONAL] add to the bottom of your Page.ss file:

		<% include TemplateOverviewPageDevelopmentFooter %>


### Isses with smoketest

If you try to run Smoketest, and all of your links are resulting in an HTTP
Response of 500 and a Response of
`unexpected response: Internal Server Error500|Internal Server Error`, you
probably need to add your IP address to the `allowed_ips` config for the module.
Check your logs and you should see a message like:

```
Got error 'PHP message: PHP Fatal error:  Please include your ip address in LoginAndRedirect.allowed_ips: 192.168.247.5.
Currently set are: 127.0.0.1 in /var/www/html/vendor/sunnysideup/templateoverview/src/Control/LoginAndRedirect.php on line 52'
```

Create a new YAML config file in `/app/_config` named `templateoverview.yml`, and add the follow content, replacing the IP address with the one mentioned in your error message:

```
---
Name: templateoverview_app
---
Sunnysideup\TemplateOverview\Control\LoginAndRedirect:
  allowed_ips:
    - 192.168.247.5
```


## Requirements



See [composer.json](composer.json) for details


### Suggested Modules



See [composer.json](composer.json) for details


## Installation


```
composer require sunnysideup/templateoverview
```

### Configuration



In the `_config` folder you will find the `templateoverview.yml.example`
file that shows options for the configuration of this module.

We recommend that you:

  1. copy these `templateoverview.yml.example` files into your
`app/_config` folder (where available - otherwise search for `private static $` in the module to see what can be configured)
  2. remove the .example extension,
  3. delete the lines you do not care about, and
  4. adjust the configurations that you would like to use.


## Contributing



We welcome any contributions. See [CONTRIBUTING.md](CONTRIBUTING.md) for more details.

## Paid assistance



You can pay us to create an improved / adapted version of this module for your own projects.  Please contact us if you like to find out more: [www.sunnysideup.co.nz](http://www.sunnysideup.co.nz).  For exmaple, we can write tests for this module.  

## Author



Sunny Side Up Ltd.


## Care to see more modules?

To find other modules, please visit [ssmods.com](http://ssmods.com/).
