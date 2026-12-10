<?php

declare(strict_types=1);

namespace Lou\Plugin\AdminBar;

use Lou\Plugin\Registry;

/**
 * Admin bar: while it is enabled, live builds write <endpoint folder>/bar.php and bar.css, and the web root's
 * .htaccess sends page requests that carry the bar cookie to bar.php. Disabled, neither file exists and no request
 * reaches PHP. The bar itself (the signed cookie, the rules, the page it adds) is in Lou core (Lou\Admin\AdminBar,
 * Lou\Admin\BarEndpoint), because the admin's login sets and clears its cookie. Settings → Admin bar switches this
 * plugin on and off without a rebuild.
 */
final class Plugin implements \Lou\Plugin\Plugin
{
    public function register(Registry $r): void
    {
        $r->endpoint('bar', Page::class);
        $r->asset('bar.css');
    }
}
