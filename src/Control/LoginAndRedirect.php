<?php

namespace Sunnysideup\TemplateOverview\Control;

use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Security\IdentityStore;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use Sunnysideup\Ecommerce\Model\Address\EcommerceCountry;
use Sunnysideup\TemplateOverview\Api\Providers\ProvideTestUser;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Class \Sunnysideup\TemplateOverview\Control\LoginAndRedirect
 *
 */
class LoginAndRedirect extends Controller
{
    private static $allowed_actions = [
        'index' => 'ADMIN',
        'login' => '->isDev',
    ];

    private static $allowed_ips = [
        '127.0.0.1',
    ];

    public function login($request): HTTPResponse|null
    {
        $url = (string) $request->getVar('BackURL');
        $hash = (string) $request->getVar('hash');
        $testvalue = (string) ProvideTestUser::get_user_name_from_cache();
        // only redirect to this site
        if ($url === '' || ! Director::is_site_url($url)) {
            user_error('Invalid BackURL.', E_USER_ERROR);
            return null;
        }

        if ($testvalue !== '' && $hash !== '' && hash_equals($testvalue, $hash)) {
            $member = Member::get()->filter(['Email:StartsWith' => $testvalue . '@'])->first();
            if ($member) {
                Security::setCurrentUser($member);
                Injector::inst()->get(IdentityStore::class)->logIn($member, true);
                return $this->redirect($url);
            } else {
                user_error('Could not find the test user. Please try again.', E_USER_ERROR);
                return null;
            }
        } else {
            user_error('Could not log you in while trying to access the requested page. Please try again.', E_USER_ERROR);
            return null;
        }
    }

    public function isDev()
    {
        if (Director::isDev() && Environment::getEnv('SS_ALLOW_SMOKE_TEST')) {
            $allowedIPs = Config::inst()->get(self::class, 'allowed_ips');
            $test = false;
            // the real visitor address (not the one of a proxy / CDN)
            $ip = class_exists(EcommerceCountry::class) ? EcommerceCountry::get_ip() : (string) $this->request->getIP();
            if (class_exists(IpUtils::class)) {
                $test = IpUtils::checkIP($ip, $allowedIPs);
            } else {
                $test = in_array($ip, $allowedIPs, true);
            }
            if ($test) {
                return Director::isDev();
            }

            user_error(
                'Please include your ip address in LoginAndRedirect.allowed_ips: ' .
                    $ip . '.
                    Currently set are: ' . implode(', ', $allowedIPs),
                E_USER_ERROR
            );

            return null;
        }

        user_error(
            'Please set SS_ALLOW_SMOKE_TEST in your environment variables to use this service.',
            E_USER_ERROR
        );
        return null;
    }
}
