<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

/**
 * Empty on purpose: the Forms pages moved into the Forms plugin (plugins/forms). PHP's opcode cache may still serve
 * the previous AdminApp.php, which uses this trait, for a moment after an update from Lou 0.10 (whose updater doesn't
 * clear the cache). Keeping the name stops that one request from failing. Remove it after 0.11 has been out a while.
 *
 * @deprecated
 */
trait SubmissionRoutes
{
}
