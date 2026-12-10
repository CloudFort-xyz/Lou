<?php

declare(strict_types=1);

namespace Lou\Plugin\AdminBar;

use Lou\Admin\BarEndpoint;
use Lou\Http\Request;
use Lou\Http\Response;
use Lou\Plugin\Context;
use Lou\Plugin\Endpoint;

/** <endpoint folder>/bar.php: a page of the live site with the bar for signed-in people (Lou\Admin\BarEndpoint). */
final class Page implements Endpoint
{
    public function handle(Context $ctx, Request $req): Response
    {
        try {
            return (new BarEndpoint($ctx->app))->handle($req);
        } catch (\Throwable $e) {
            // never a blank page or an error for someone browsing the site: the home page, and the error in Site health
            $ctx->problems()->exception('plugin:admin-bar', $e);
            return Response::redirect('/');
        }
    }
}
