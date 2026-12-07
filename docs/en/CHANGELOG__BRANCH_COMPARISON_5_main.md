# Breaking changes: 5 -> main

Compared: `5` (8204989) -> `main` (282ebc6), generated 2026-12-07.

## Summary

The `main` branch targets Silverstripe CMS/framework 6 only. The smoke-test tasks were rewritten as Symfony-style commands, and several API methods, config statics and behaviours changed.

## Breaking changes

### PHP

- `AllLinks::sanitise_class_name()` was moved to `AllLinksProviderBase::sanitise_class_name()`. It is still reachable as `AllLinks::sanitise_class_name()` because `AllLinks` extends the base class. Calls through `AllLinks` keep working.
- `AllLinks::addToArrayOfLinks()` moved to `AllLinksProviderBase` (still `protected`). Subclasses still inherit it. It now reads config from the provider's own class (see Configuration).
- The `AllLinks` statics `exclude_list`, `number_of_examples`, `custom_links` and `controller_name_space_filter` were moved to `AllLinksProviderBase` and are now typed and `private static`. Config set on `AllLinks` still applies if the class is `AllLinks`. Code that reads `AllLinks::config()->...` still works through inheritance. Provider-specific config now resolves via the base class (unconfirmed).
- `CheckAllTemplates` and `CheckAllTemplatesFromCli` no longer have `run($request)`. They implement `execute(InputInterface, PolyOutput): int`. Code or scripts that call `->run($request)` will break. Call them through the new task command instead.
- `CheckAllTemplatesFromCli::output()` was removed. Subclasses that use it must switch to `PolyOutput::writeln()`.
- `CheckAllTemplatesFromCli::checkLink()` has a new required 4th parameter, `PolyOutput $output`, and now returns `?string`. Its other method return types are now typed (`fetchWithRedirects(): array`, `getErrorPageUrls(): array`, `getAdminMember(): ?Member`, and so on). Overrides with incompatible signatures will fatal.
- `CheckAllTemplates::defaultOutput()`, `htmlListOutput()` and `sitemapErrorsOutput()` take a new required `PolyOutput $output` parameter. Overrides must be updated.
- `CheckAllTemplates` and `CheckAllTemplatesFromCli` now use `protected static string $commandName`, `protected string $title` and `protected static string $description`. The old `$segment` and untyped `$description` statics were removed. Subclasses redeclaring them with the old form will break.
- `SaveAllData::run($request)` was replaced by `execute(InputInterface, PolyOutput): int`. `isEnabled()` now has a `: bool` return type. On CLI, errors no longer throw an `Exception`. The task now returns `Command::FAILURE`.
- `LoginAndRedirect` and `TemplateOverviewPageController::listofobjectsused` now throw `RuntimeException` or `InvalidArgumentException` instead of calling `user_error(E_USER_ERROR)`. Code that relied on the old error handling will behave differently.
- `ProvideTestUser::getUser()` now throws `RuntimeException` instead of calling `user_error` and returning `null`. The test username is now 16 hex chars, cached under `username`. The password is also cached and reused. Anything that relied on the old format or on the `null` return will break.
- `CheckAllTemplatesResponseController`: in CLI mode the method that builds the response now returns `json_encode($data)` (a string) instead of the array.
- `SiteTreeDetails::getClassList()` no longer uses `SiteTree::page_type_classes()`. It uses `ClassInfo::getValidSubClasses()` plus the `updateAllowedSubClasses` extension hook. The list of classes may differ.
- `AllLinksDataObjects` now skips SiteTree and BaseElement classes. In the CMS it also skips classes managed by a ModelAdmin. It now reads the PreviewLink only for published records. The returned links will differ.
- `AllLinksPages` now returns only records on the matching stage. Previously it fell back to draft. It excludes `RedirectorPage`, `VirtualPage` and (front end) `ErrorPage`. These are new config statics, `classes_to_exclude` and `classes_to_exclude_on_front_end`.
- `AllLinksModelAdmin` now takes example items from the ModelAdmin's `getList()` instead of `Model::get()`.
- `TemplateOverviewPageController`: `CMSEditLink` now comes from `getCMSEditLink()`. The plural name now uses `plural_name()`.
- `AllLinks` has new methods `ListOfElementalLinks()` and `getElementalClassesNotCovered()`, and new elemental links are added to the results. The result link lists therefore contain extra entries.
- `AllLinksProviderBase` default `custom_links` gained `web-app-manifest`. The default `exclude_list` gained `SilverStripe-Reports-ExternalLinks-Reports-BrokenExternalLinksReport`.
- `TemplateOverviewPageController` no longer imports `Sunnysideup\PrettyPhoto\PrettyPhoto`. This is not a breaking change in itself (unconfirmed).

### Templates

- `templates/CheckAllTemplates.ss` now expects the `$CSSURL` and `$JSURL` variables, supplied by the task. It no longer relies on `Requirements`. Projects that override this template, or render it with their own variables, will lose the CSS and JS unless they provide those variables.

### Configuration

- Task URL segment config (`private static $segment`) was removed from the tasks. They now use `$commandName`: `smoketest`, `smoketest-cli` and `write-all-data-objects`. Run them through the Silverstripe 6 `dev/tasks/<name>` or `sake tasks:<name>` interface.
- Task parameters previously passed as GET variables (`limit`, `nofrontend`, `nobackend`, `htmllist`, `sitemaperrors`) are now CLI options or query-string options handled by `getOptions()`. Short options are `-l`, `-F`, `-b`, `-t` and `-s`. `SaveAllData` also adds `--limit`, `--always-write` and `--always-publish`.
- `CheckAllTemplates` run from the CLI without `--htmllist` or `--sitemaperrors` now delegates to `CheckAllTemplatesFromCli`.
- `CheckAllTemplatesFromCli` now sleeps 1 second between requests, so runs are slower.
- `TemplateOverviewForElementalPageController.base_class` is now `BaseElement::class`, without the leading backslash. Code comparing the config string may differ.

### Composer

- `silverstripe/cms` constraint changed from `^4.0 || ^5.0` to `^6.0`. Silverstripe 4 and 5 are no longer supported.
- `silverstripe/framework` `^6.3.10` was added as a requirement.
- `sunnysideup/silverstripe-4-5-compatibility` was removed.
- The `suggest` entry for `sebastian/diff` was removed. The package is still required.
