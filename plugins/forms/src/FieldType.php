<?php

declare(strict_types=1);

namespace Lou\Plugin\Forms;

use Lou\Http\Request;

/**
 * A field type other plugins add to forms (Registry::extend('forms.field', ['name' => 'file', 'class' => …])). A field
 * whose rules start with the name ('attachment' => 'file|types:pdf,jpg|max_kb:5000') is checked by it instead of the
 * text rules. validate() runs before anything is stored; store() runs once the submission has its id, and its return
 * value replaces the field's value in the stored data.
 */
interface FieldType
{
    /** Bytes this field may add to a post (Forms refuses bigger requests). @param list<string> $rules */
    public function maxBytes(array $rules): int;

    /**
     * @param list<string> $rules the field's rules after the type name
     * @return array{0: mixed, 1: array{0: string, 1: array<string, mixed>}|null} [value to pass to store(), error: [string key, params] or null]
     */
    public function validate(string $field, array $rules, Request $req): array;

    /** Keeps the value (e.g. moves files) and returns what the submission stores for this field. */
    public function store(FormRun $run, string $field, mixed $value): string;
}
