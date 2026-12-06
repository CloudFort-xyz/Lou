<?php

declare(strict_types=1);

namespace Lou;

/**
 * An error to show to the person who caused it. The admin translates the message (the English text is the key in
 * src/Admin/lang/<code>.php), so keep it a plain literal: put changing parts in $vars as {name} placeholders and
 * lists of problems in $errors, never concatenate them into the message.
 */
class LouException extends \RuntimeException
{
    /**
     * @param list<string> $errors
     * @param array<string, string|int> $vars values for the message's {name} placeholders
     */
    public function __construct(public readonly string $text, public readonly array $errors = [], public readonly array $vars = [])
    {
        $message = $text;
        foreach ($vars as $k => $v) {
            $message = str_replace('{' . $k . '}', (string) $v, $message);
        }
        parent::__construct($errors ? $message . "\n  - " . implode("\n  - ", $errors) : $message);
    }
}
