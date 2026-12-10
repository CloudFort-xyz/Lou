<?php

declare(strict_types=1);

namespace Lou\Forms;

use Lou\Plugin\Stub;

/**
 * What submit.php in the endpoint folder ran before Forms became a plugin (Lou 0.10 and earlier). An old submit.php
 * stays until the next live build after an update, so this hands it to the Forms plugin, or answers 404 when it is off.
 */
final class Endpoint
{
    public static function run(string $root): void
    {
        Stub::run($root, 'forms', 'submit');
    }
}
