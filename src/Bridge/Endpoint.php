<?php

declare(strict_types=1);

namespace Lou\Bridge;

use Lou\App;
use Lou\Db\Database;
use Lou\Http\Request;
use Lou\Http\Response;

/** Entry point used by public/<endpoint_dir>/mcp.php. */
final class Endpoint
{
    public static function run(string $root): void
    {
        \Lou\Problems\ErrorHandler::install($root, 'mcp');
        try {
            $app = new App($root);
            (new McpServer($app, new Database($app->databaseFile())))->handle(Request::fromGlobals())->send();
            \Lou\Admin\Endpoint::after($app, $root);
        } catch (\Throwable $e) {
            (new \Lou\Problems\ProblemLog($root))->exception('mcp', $e);
            Response::json(500, ['error' => 'Server error, the site owner can find the details on the admin\'s Site health page'])->send();
        }
    }
}
