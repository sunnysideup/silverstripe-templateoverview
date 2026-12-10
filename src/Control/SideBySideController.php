<?php

declare(strict_types=1);

namespace Sunnysideup\TemplateOverview\Control;

use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Model\ArrayData;
use Sunnysideup\TemplateOverview\Api\LiveSiteComparer;

/**
 * Shows one page of this site and of the live site next to each other (two iframes).
 *
 * Some sites refuse to be shown in a frame (X-Frame-Options / frame-ancestors), then use the links above the frames.
 */
class SideBySideController extends Controller
{
    private static $url_segment = 'admin/templateoverviewsidebyside';

    private static $allowed_actions = [
        'index' => 'ADMIN',
    ];

    /**
     * Link to the side-by-side view of one page, e.g. /about-us/
     */
    public static function link_for(string $path): string
    {
        return LiveSiteComparer::get_my_site_base_url() . '/' . static::config()->get('url_segment') . '/?link=' . rawurlencode(self::clean_path($path));
    }

    /**
     * Only a path on the site is allowed (no host, no scheme, no "//"), so this can not be used to open other sites.
     */
    public static function clean_path(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || preg_match('/[\\\\\x00-\x1f\x7f]/', $path)) {
            return '/';
        }

        return $path;
    }

    public function index()
    {
        if (! Director::isDev()) {
            return $this->httpError(404);
        }

        $comparer = LiveSiteComparer::singleton();
        $path = self::clean_path((string) $this->getRequest()->getVar('link'));
        $mySite = LiveSiteComparer::get_my_site_base_url();
        $live = LiveSiteComparer::get_live_base_url();

        return $this->customise(ArrayData::create([
            'Title' => 'Side by side: ' . $path,
            'Path' => $path,
            'Problem' => $comparer->getProblem(),
            'MySiteUrl' => $mySite . $path,
            'LiveUrl' => $live . $path,
        ]))->renderWith(static::class);
    }
}
