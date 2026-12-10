Forms (the Forms plugin is enabled): define each form under 'forms' in site/config.php (fields with rules, actions such as store, email, subscribe, webhook). In a template:
<form<?= $v->forms->attrs('contact') ?>><?= $v->forms->fields('contact') ?> … <?= $v->forms->captcha('contact') ?></form>
Call $v->forms->captcha() in every form so the admin can switch its spam check without a template change. The old $v->formAttrs(), $v->formFields() and $v->captcha() still work but are deprecated: use $v->forms->… in new or changed templates.
