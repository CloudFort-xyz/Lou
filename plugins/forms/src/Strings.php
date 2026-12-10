<?php

declare(strict_types=1);

namespace Lou\Plugin\Forms;

use Lou\App;
use Lou\Support\Fs;

/** UI strings for the endpoint, from site/content/strings/<lang>.json with Lou's own English, Hungarian and German as fallbacks. */
final class Strings
{
    /** Lou's wording, used when the site's strings don't have a key. Other languages get the English text. */
    public const DEFAULTS = [
        'en' => [
            'form.success'        => 'Thank you, your message has been sent.',
            'form.error'          => 'Please check the highlighted fields.',
            'form.error.required' => '{field} is required.',
            'form.error.email'    => '{field} must be a valid email address.',
            'form.error.max'      => '{field} must be at most {n} characters.',
            'form.error.min'      => '{field} must be at least {n} characters.',
            'form.error.accepted' => '{field} must be accepted.',
            'form.error.in'       => '{field} has an invalid value.',
            'form.error.phone'    => '{field} must be a valid phone number.',
            'form.error.url'      => '{field} must be a valid URL.',
            'form.error.captcha'  => 'The spam check failed, please try again.',
            'form.error.rate'     => 'Too many submissions, please try again later.',
            'form.error.server'   => 'Something went wrong, please try again later.',
            'form.error.file_type'      => '{field}: this type of file is not accepted. Allowed: {types}.',
            'form.error.file_size'      => '{field}: a file can be at most {mb} MB.',
            'form.error.file_count'     => '{field}: at most {n} files.',
            'form.error.file_unsafe'    => '{field}: this file can\'t be accepted (it contains active content, macros or encryption).',
            'form.error.file_failed'    => '{field}: the upload failed, please try again.',
            'form.error.uploads_paused' => 'File uploads are paused at the moment, please try again later or send the form without files.',
            'form.error.too_large'      => 'The files are too large to send together.',
            'form.back'           => 'Back',
        ],
        'hu' => [
            'form.success'        => 'Köszönjük, üzenetét elküldtük.',
            'form.error'          => 'Kérjük, ellenőrizze a megjelölt mezőket.',
            'form.error.required' => 'A(z) {field} mező kitöltése kötelező.',
            'form.error.email'    => 'A(z) {field} mezőbe érvényes e-mail-címet adjon meg.',
            'form.error.max'      => 'A(z) {field} legfeljebb {n} karakter lehet.',
            'form.error.min'      => 'A(z) {field} legalább {n} karakter legyen.',
            'form.error.accepted' => 'A(z) {field} elfogadása kötelező.',
            'form.error.in'       => 'A(z) {field} értéke érvénytelen.',
            'form.error.phone'    => 'A(z) {field} mezőbe érvényes telefonszámot adjon meg.',
            'form.error.url'      => 'A(z) {field} mezőbe érvényes webcímet adjon meg.',
            'form.error.captcha'  => 'A spamellenőrzés nem sikerült, kérjük, próbálja újra.',
            'form.error.rate'     => 'Túl sok beküldés, kérjük, próbálja újra később.',
            'form.error.server'   => 'Hiba történt, kérjük, próbálja újra később.',
            'form.error.file_type'      => '{field}: ilyen típusú fájl nem küldhető. Megengedett: {types}.',
            'form.error.file_size'      => '{field}: egy fájl legfeljebb {mb} MB lehet.',
            'form.error.file_count'     => '{field}: legfeljebb {n} fájl küldhető.',
            'form.error.file_unsafe'    => '{field}: ez a fájl nem fogadható el (aktív tartalmat, makrót vagy titkosítást tartalmaz).',
            'form.error.file_failed'    => '{field}: a feltöltés nem sikerült, kérjük, próbálja újra.',
            'form.error.uploads_paused' => 'A fájlfeltöltés jelenleg szünetel, kérjük, próbálja újra később, vagy küldje el az űrlapot fájlok nélkül.',
            'form.error.too_large'      => 'A fájlok együtt túl nagyok az elküldéshez.',
            'form.back'           => 'Vissza',
        ],
        'de' => [
            'form.success'        => 'Vielen Dank, Ihre Nachricht wurde gesendet.',
            'form.error'          => 'Bitte prüfen Sie die markierten Felder.',
            'form.error.required' => '{field} ist ein Pflichtfeld.',
            'form.error.email'    => '{field} muss eine gültige E-Mail-Adresse sein.',
            'form.error.max'      => '{field} darf höchstens {n} Zeichen lang sein.',
            'form.error.min'      => '{field} muss mindestens {n} Zeichen lang sein.',
            'form.error.accepted' => '{field} muss akzeptiert werden.',
            'form.error.in'       => '{field} hat einen ungültigen Wert.',
            'form.error.phone'    => '{field} muss eine gültige Telefonnummer sein.',
            'form.error.url'      => '{field} muss eine gültige URL sein.',
            'form.error.captcha'  => 'Die Spam-Prüfung ist fehlgeschlagen, bitte versuchen Sie es erneut.',
            'form.error.rate'     => 'Zu viele Anfragen, bitte versuchen Sie es später erneut.',
            'form.error.server'   => 'Etwas ist schiefgelaufen, bitte versuchen Sie es später erneut.',
            'form.error.file_type'      => '{field}: Dieser Dateityp wird nicht angenommen. Erlaubt: {types}.',
            'form.error.file_size'      => '{field}: Eine Datei darf höchstens {mb} MB groß sein.',
            'form.error.file_count'     => '{field}: höchstens {n} Dateien.',
            'form.error.file_unsafe'    => '{field}: Diese Datei kann nicht angenommen werden (sie enthält aktive Inhalte, Makros oder ist verschlüsselt).',
            'form.error.file_failed'    => '{field}: Der Upload ist fehlgeschlagen, bitte versuchen Sie es erneut.',
            'form.error.uploads_paused' => 'Datei-Uploads sind gerade pausiert. Bitte versuchen Sie es später erneut oder senden Sie das Formular ohne Dateien.',
            'form.error.too_large'      => 'Die Dateien sind zusammen zu groß zum Senden.',
            'form.back'           => 'Zurück',
        ],
    ];

    /** @var array<string, string> */
    private array $strings;

    public function __construct(App $app, public readonly string $lang)
    {
        $file = $app->siteDir . "/content/strings/$lang.json";
        $this->strings = (is_file($file) ? Fs::readJson($file) : []) + (self::DEFAULTS[$lang] ?? []) + self::DEFAULTS['en'];
    }

    public function get(string $key, array $replace = []): string
    {
        $s = (string) ($this->strings[$key] ?? $key);
        foreach ($replace as $k => $v) {
            $s = str_replace('{' . $k . '}', (string) $v, $s);
        }
        return $s;
    }

    public function has(string $key): bool
    {
        return isset($this->strings[$key]);
    }
}
