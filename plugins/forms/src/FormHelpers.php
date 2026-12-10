<?php

declare(strict_types=1);

namespace Lou\Plugin\Forms;

use Lou\Captcha\ProofOfWork;
use Lou\Captcha\Protection;
use Lou\LouException;
use Lou\Plugin\Context;
use Lou\Support\Html;
use Lou\View;

/**
 * $v->forms in templates:
 *
 *   <form<?= $v->forms->attrs('contact') ?>><?= $v->forms->fields('contact') ?> … <?= $v->forms->captcha('contact') ?></form>
 */
final class FormHelpers
{
    public function __construct(private readonly View $v, private readonly Context $ctx)
    {
    }

    /** Attributes for the <form> tag: method, action and data hooks for forms.js. */
    public function attrs(string $formId): string
    {
        $attrs = ' method="post" action="' . Html::escape($this->ctx->app->endpoint('submit')) . '" data-form';
        // a form with a file field (Form uploads plugin) has to send multipart
        foreach ((array) ($this->ctx->app->config['forms'][$formId]['fields'] ?? []) as $rules) {
            if (explode('|', (string) $rules)[0] === 'file') {
                $attrs .= ' enctype="multipart/form-data"';
                break;
            }
        }
        if ($this->protection()->formCaptcha($formId) === 'recaptcha') {
            $attrs .= ' data-recaptcha="' . Html::escape($this->protection()->siteKey('recaptcha')) . '"';
        }
        return $attrs;
    }

    /**
     * Hidden fields every form needs (form id, language, token slot, honeypot). Use inside <form{attrs}>.
     * The honeypot is hidden with the hidden attribute, so it needs no CSS.
     */
    public function fields(string $formId): string
    {
        if (!isset($this->ctx->app->config['forms'][$formId])) {
            throw new LouException("Template uses unknown form '$formId' (define it under 'forms' in site/config.php)");
        }
        $pow = '';
        if ($this->protection()->formCaptcha($formId) === 'builtin') {
            // the built-in spam check needs no widget: forms.js fills this in while the visitor types
            $this->v->needScript($this->ctx->app->endpoint('captcha.js'));
            $pow = '<input type="hidden" name="' . ProofOfWork::FIELD . '" value="">';
        }
        $this->v->needScript($this->ctx->app->endpoint('forms.js'));
        return '<input type="hidden" name="form" value="' . Html::escape($formId) . '">'
            . '<input type="hidden" name="lang" value="' . Html::escape($this->v->page->lang) . '">'
            . '<input type="hidden" name="_token" value="">' . $pow
            . '<div hidden><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
    }

    /**
     * Captcha widget for the form, if an outside one (Turnstile, reCAPTCHA) is set for it. Prints nothing otherwise: the
     * built-in check has no widget (fields() adds its field). Templates call it in every form, so the admin can
     * switch a form's check on Settings → Spam protection without a template change.
     */
    public function captcha(string $formId): string
    {
        $type = $this->protection()->formCaptcha($formId);
        if ($type === null || $type === 'builtin') {
            return '';
        }
        $key = $this->protection()->siteKey($type);
        if ($key === '') {
            throw new LouException("Form '$formId' uses captcha '$type' but its site key is not set (Settings → Spam protection, or captcha.$type.site_key in site/config.php)");
        }
        $this->v->needScript($this->ctx->app->endpoint('forms.js'));
        return match ($type) {
            'turnstile' => '<div class="cf-turnstile" data-sitekey="' . Html::escape($key) . '" data-language="' . Html::escape($this->v->page->lang) . '"></div>'
                . '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>',
            'recaptcha' => '<input type="hidden" name="g-recaptcha-response" value="">'
                . '<script src="https://www.google.com/recaptcha/api.js?render=' . rawurlencode($key) . '" async defer></script>',
            default     => throw new LouException("Unknown captcha '$type'"),
        };
    }

    private function protection(): Protection
    {
        return new Protection($this->ctx->app);
    }
}
