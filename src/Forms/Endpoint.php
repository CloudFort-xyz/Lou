<?php

declare(strict_types=1);

namespace Lou\Forms;

use Lou\App;
use Lou\Db\Database;
use Lou\Env;
use Lou\Http\Request;
use Lou\Http\Response;
use Lou\Integrations;

/** Entry point used by public/<endpoint_dir>/submit.php. */
final class Endpoint
{
    public static function run(string $root): void
    {
        \Lou\Problems\ErrorHandler::install($root, 'forms');
        try {
            $app = new App($root);
            $processor = new FormProcessor($app, new Database($app->databaseFile()), new Integrations($app, Env::load($app)));
            $processor->handle(Request::fromGlobals())->send();
        } catch (\Throwable $e) {
            (new \Lou\Problems\ProblemLog($root))->exception('forms', $e);
            Response::json(500, ['ok' => false, 'message' => 'Server error'])->send();
        }
    }
}
