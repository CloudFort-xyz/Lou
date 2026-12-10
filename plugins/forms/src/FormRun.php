<?php

declare(strict_types=1);

namespace Lou\Plugin\Forms;

use Lou\App;
use Lou\Db\Database;
use Lou\Integrations;

/** One stored submission, as actions and field types see it (after it got its id). */
final class FormRun
{
    /** @param array<string, string> $data the cleaned values, as stored */
    public function __construct(
        public readonly App $app,
        public readonly Database $db,
        public readonly Integrations $integrations,
        public readonly int $id,
        public readonly string $form,
        public readonly string $lang,
        public readonly array $data,
        public readonly int $time,
    ) {
    }
}
