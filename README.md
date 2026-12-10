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

### Compare with the live site (optional)

The smoketest can also check that the public HTML, CSS and JS of this site (MYSITE) match another site (LIVE).
Update the local database and assets from live first, then run the smoketest with the comparison switched on.
It is off by default.

Set in `.env` (dev mode only):

 - `SS_TEMPLATE_OVERVIEW_LIVE_URL_REVIEW="https://www.example.com"` - the site to review against (required).
 - `SS_TEMPLATE_OVERVIEW_MYSITE_OVERRIDE_URL="https://mysite.test"` - the site being reviewed. Optional, defaults to the current site.
 - `SS_TEMPLATE_OVERVIEW_REVIEW_DELAY_MS=1500` - minimum time between two requests to LIVE. Optional, see below.

Run it:

 - Browser: tick the "compare with the live site" box on `/dev/tasks/smoketest`, then press Start. A "Matches live" column is added.
 - Command line: `vendor/bin/sake tasks:smoketest --comparelive --nobackend --limit=1` (or `tasks:smoketest-cli --comparelive`).
   Differences do not change the exit code. Every page prints one short line; the differences are reported together at the end,
   and saved as an HTML report you can filter (default `_dev/tmp/live-comparison-report.html`, or `--report=path`, or `LiveSiteReport.report_path`).
   The report is HTML: use a `.html` file name and open it in a browser.
   The bottom of the output also shows the number of pages that differ, the report, a side-by-side link and the command for the test plan (see below).
   Add `--analyse` to also get a short summary of the differences from an LLM (runs `sake-llm-opencode` with `docs/en/live-comparison-analysis-prompt.txt`;
   it takes a minute, costs a little, and sends the list of differences, which is public page content, to the LLM provider, so it is off by default).

How it works:

 - Only public front-end pages are compared (no login, on both sites). Back-end links are never compared.
 - HTML, inline scripts / styles and the linked CSS and JS files of our own sites are compared. Third party files are not.
 - Ignored: white space, HTML comments, the host names of both sites (also URL-encoded, e.g. in share links), `SecurityID` tokens, nonces, cache-busters (`?m=123`),
   the order of attributes and classes, `async` vs `async=""`, default script / style types, HTML entities and JSON / JS escaping,
   JSON-LD key order and Cloudflare changes (script type prefixes, rocket loader, `data-cf-*`, scrambled email addresses, which are decoded).
   Add more with `LiveSiteContentDiffer.ignore_patterns` (regular expressions), `ignore_attributes` (a trailing * means "starts with")
   and `ignore_tags_containing`.
 - If LIVE refuses access (HTTP 401 / 403, e.g. a firewall rule for /Security) the page is shown as skipped, not as a difference.
 - A CSS / JS file that is different is reported as one line ("File is different: N differences"), without examples, because compiled
   files differ everywhere after a rebuild. Want examples? Set `LiveSiteContentDiffer.max_differences_per_code_file`.
   A text file (JSON, XML, ...) with many differences is reported as one summary line plus a few examples (`max_differences_per_file`).
 - "Site-wide" is worked out per page type, so images, PDFs and sitemaps do not count against the share of web pages.
 - A CSS / JS file is only compared if both pages link to it. A file that only one page links to shows up as a different `<link>` / `<script>` tag.
 - Documents are cut into small pieces (HTML: tags and text, CSS: rules, JS: statements) which are compared as a set,
   so a block that has only moved is not reported.
 - A difference that is on many pages (e.g. a changed header) is listed once, with the number of pages and some examples.
   The report has three parts: site-wide differences (on at least `LiveSiteDifferenceCollector.site_wide_share` of the pages, default 90%,
   once at least `site_wide_min_pages` pages were compared), other differences, and the pages (including the ones that are the same).
   Differences are grouped by what they are, e.g. `HTML <meta>`, `HTML text`, `JS inline`, `CSS file`.
   A roll-up lists the same kind of tag with different values once (e.g. `<meta name="created" …>`: 8 different values on 40 pages).
   Differences in a CSS / JS file are reported once, not for every page that loads it.
   The pages table only counts the differences per page: every difference is listed once, in part 1 or 2, with its pages.
 - Requests to LIVE are spaced out (`LiveSiteComparer.delay_ms`, default 1500) and retried slowly
   if LIVE answers 429 or 503 (`max_retries`, `backoff_seconds`). If LIVE still refuses, increase the delay.
   CSS / JS comparison results are remembered for `asset_cache_seconds` (default 600), so after changing a file wait or flush.

### Side by side with live

`/admin/templateoverviewsidebyside/?link=/some/page` (admins, dev mode only) shows the page on this site and on the live site in two frames.
Every page in the HTML report, and every front-end row of the browser smoketest (when the live comparison is available), has a small &#8646; link to it.
If the live site stays blank it refuses to be framed (`X-Frame-Options` / `frame-ancestors`): use the "open" links above the frames.

### Other useful links

 - /admin/templates - list of all page types with examples
 - .admin/templates-elemental - elementals

### Review spreadsheet (test plan)

The smoketest page and the bottom of the command line output remind you of this task and show the command, filled in with the site and live urls.

Run the CLI-only task on a test environment to create a new CSV:

```sh
vendor/bin/sake tasks:review-inventory --output=_dev/tmp/review.csv --site-base=https://test.example.org --live-base=https://www.example.org
```

Create the output directory first. The task will not overwrite a file. Import the UTF-8 CSV into a shared spreadsheet. The **Testing** rows have example URLs, short instructions, status and notes; **Prepare before testing** rows at the bottom need a developer to provide examples, safe URLs or test data before giving them to the tester. Stable IDs help reconcile later exports manually; exports do not retain review progress.

The **CMS editing** section includes one example per concrete DataObject class with a draft-stage record last edited within the preceding three calendar months, including created or automatically changed records. It scans all installed record types, including sensitive and technical records. It checks the single latest record for a page or standard ModelAdmin link; classes with no straightforward link, unknown classes and record families that could not be scanned are listed in preparation. Dynamic or filtered ModelAdmins, nested editing and subsite links need manual review. CMS links are test-environment candidates, not proof of permission or editability; use a test account with appropriate access and disposable content. No live CMS link is guessed from record IDs. Do not copy or share sensitive record content; restrict access to the exported spreadsheet.

Page and element examples use the published version and anonymous permissions. Element links use a stable HTML anchor when known; otherwise the instructions identify the heading, block position and available content. Nested and shared elements are considered. The optional live links are unverified candidates: element anchors are deliberately removed as IDs can differ. The task never contacts live. Examples on subsites and absolute links outside the test base are omitted. Check the selected pages and anchors in the actual test environment before handover. Element ownership traversal uses `AllLinksElemental.max_nesting_depth`; areas without a resolvable owner are flagged as missing. To prevent Elemental's owner-resolution fallback from writing during an export, element classes with custom `canView` logic or unrecognised visibility extensions are flagged for preparation. An extension whose public anonymous visibility check has been verified as read-only can be explicitly listed in `safe_element_visibility_extensions`.

Add site-specific scenarios in `Sunnysideup\TemplateOverview\Api\ReviewInventory.checks`, keyed by a stable identifier. Each entry needs `item` and `instruction`, and can specify `category`, relative `link`, `page_type` or `element_type`. Set `prepare: true` when a developer must set up test data, accounts or safe integrations. `covers_routes` lists exact Director route patterns covered by a check; parameterised patterns still get one preparation row for remaining actions. Other configured routes are grouped into preparation rows; optional `controller_namespaces` adds unresolved project controllers. The task does not assume a controller action is safe to open. Configure `element_anchor_fields` for classes whose custom holder exposes a specific database field as its HTML id; custom holders otherwise use a heading or position instead. Review all candidate URLs and the preparation section; use a safe test environment for submissions and side effects.

For checks requiring a login, `restricted_page_type` finds a published page of that exact class without assuming anonymous access. The link is a candidate for an authorised test account, and no live comparison is generated. `page_suffix` optionally appends simple path segments to a page link; configure only actions reviewed as safe for testers. If the page is missing, the check is placed in preparation. The export does not verify access, test data or the action. Set `test_only: true` to omit the live comparison for other checks as well.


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
