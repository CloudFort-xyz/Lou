<?php

declare(strict_types=1);

namespace Lou\Plugin\FormUploads;

/** A file that failed a check: the visitor sees the form string $key (form.error.file_*), the admin's log the reason. */
final class Refused extends \RuntimeException
{
    /** @param array<string, mixed> $params */
    public function __construct(public readonly string $key, string $reason, public readonly array $params = [])
    {
        parent::__construct($reason);
    }
}
