<?php

declare(strict_types=1);

namespace Lou\Plugin\FormUploads;

/**
 * A file field's rules, from site/config.php: 'cv' => 'file|required|types:pdf,docx|max_kb:5000|count:1'.
 * The limits Lou's code sets (ceilings) can't be raised from site/config.php, which assistants can edit.
 */
final class Rules
{
    /** extension => what it is checked as */
    public const TYPES = [
        'jpg' => 'image', 'png' => 'image', 'webp' => 'image', 'gif' => 'image',
        'pdf' => 'pdf',
        'docx' => 'ooxml', 'xlsx' => 'ooxml', 'pptx' => 'ooxml',
        'odt' => 'odf', 'ods' => 'odf', 'odp' => 'odf',
        'txt' => 'text',
    ];
    public const GROUPS = [
        'images'    => ['jpg', 'png', 'webp', 'gif'],
        'documents' => ['pdf', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'],
        'text'      => ['txt'],
    ];
    /** Never accepted, even when a field lists them: they can run code, hide macros, or can't be checked. */
    public const NEVER = ['svg', 'svgz', 'html', 'htm', 'xhtml', 'xml', 'js', 'mjs', 'php', 'phtml', 'phar', 'exe', 'msi', 'bat', 'cmd',
        'com', 'scr', 'ps1', 'sh', 'jar', 'zip', 'rar', '7z', 'gz', 'tar', 'docm', 'xlsm', 'pptm', 'dotm', 'doc', 'xls', 'ppt', 'rtf', 'hta', 'lnk', 'iso'];
    public const DEFAULT_TYPES = ['jpg', 'png', 'webp', 'gif', 'pdf'];
    public const DEFAULT_KB = 5000;
    public const MAX_KB = 20480;   // 20 MB a file
    public const MAX_COUNT = 10;

    /**
     * @param list<string> $types extensions, in the order the field lists them
     * @param list<string> $ignored what the field lists that is unknown or never accepted
     */
    private function __construct(
        public readonly bool $required,
        public readonly array $types,
        public readonly int $maxBytes,
        public readonly int $count,
        public readonly array $ignored,
    ) {
    }

    /** @param list<string> $rules the rules after "file" */
    public static function parse(array $rules): self
    {
        $required = false;
        $types = null;
        $kb = self::DEFAULT_KB;
        $count = 1;
        $ignored = [];
        foreach ($rules as $rule) {
            [$name, $arg] = array_pad(explode(':', trim($rule), 2), 2, '');
            switch ($name) {
                case 'required':
                    $required = true;
                    break;
                case 'types':
                    $types = [];
                    foreach (explode(',', strtolower($arg)) as $t) {
                        $t = trim($t, " .\t");
                        $t = $t === 'jpeg' ? 'jpg' : $t;
                        if (isset(self::GROUPS[$t])) {
                            array_push($types, ...self::GROUPS[$t]);
                        } elseif (isset(self::TYPES[$t])) {
                            $types[] = $t;
                        } elseif ($t !== '') {
                            $ignored[] = $t;
                        }
                    }
                    break;
                case 'max_kb':
                    $kb = max(1, min(self::MAX_KB, (int) $arg));
                    break;
                case 'count':
                    $count = max(1, min(self::MAX_COUNT, (int) $arg));
                    break;
                default:
                    $ignored[] = $name;
            }
        }
        $types = array_values(array_unique($types ?? self::DEFAULT_TYPES));
        return new self($required, $types, $kb * 1024, $count, $ignored);
    }

    /** "PDF, DOCX" for messages. */
    public function typeList(): string
    {
        return strtoupper(implode(', ', $this->types));
    }

    /** The input's accept attribute: ".pdf,.docx" (and .jpeg next to .jpg). */
    public function accept(): string
    {
        $out = [];
        foreach ($this->types as $t) {
            $out[] = ".$t";
            if ($t === 'jpg') {
                $out[] = '.jpeg';
            }
        }
        return implode(',', $out);
    }
}
