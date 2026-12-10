<?php

declare(strict_types=1);

namespace Lou\Plugin\Forms;

use Lou\Http\Request;
use Lou\Http\Response;
use Lou\Plugin\Context;
use Lou\Plugin\Endpoint;

/** <endpoint folder>/submit: every form post and the token fetch of forms.js. */
final class SubmitEndpoint implements Endpoint
{
    public function handle(Context $ctx, Request $req): Response
    {
        return (new FormProcessor($ctx->app, $ctx->db(), $ctx->integrations()))->handle($req);
    }
}
