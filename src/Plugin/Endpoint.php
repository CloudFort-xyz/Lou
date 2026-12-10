<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\Http\Request;
use Lou\Http\Response;

/**
 * A public endpoint a plugin adds (Registry::endpoint()): the build writes <endpoint folder>/<name>.php, a stub that
 * runs Stub::run(), which hands the request to this class only while the plugin is enabled.
 */
interface Endpoint
{
    public function handle(Context $ctx, Request $req): Response;
}
