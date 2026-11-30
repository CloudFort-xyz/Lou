<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var Lou\Build\CustomCode $code */
$names = [
    'script-src'  => $t->plain('Scripts'),
    'connect-src' => $t->plain('Data sent to (fetch, beacons)'),
    'img-src'     => $t->plain('Images and tracking pixels'),
    'frame-src'   => $t->plain('Embedded frames'),
    'style-src'   => $t->plain('Stylesheets'),
    'font-src'    => $t->plain('Fonts'),
];
$hasFound = array_filter($found);
?>
<div class="page-head"><h1><?= $t('Custom code') ?></h1></div>

<div class="alert"><strong><?= $t('For analytics, tracking and chat tools.') ?></strong> <?= $t('Paste the code snippet your provider gives you, such as Google Analytics, a tag manager or a cookie banner. It is added to every page of the live site once it is published.') ?></div>

<?php if ($problems): ?>
  <div class="alert alert-error" role="alert"><strong><?= $t('Not saved.') ?></strong><ul><?php foreach ($problems as $p): ?><li><?= $e($p) ?></li><?php endforeach ?></ul></div>
<?php endif ?>

<form method="post" action="<?= $self ?>?r=code" class="widget settings-section stack">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <p class="muted"><?= $live ? $t('The live site has custom code.') : $t('The live site has no custom code yet.') ?></p>

  <label><?= $t('Code in the page head') ?> <small class="muted"><code>&lt;head&gt;</code></small>
    <textarea name="head" rows="8" class="snippet-input" spellcheck="false" autocapitalize="off" placeholder="&lt;script async src=&quot;https://www.example.com/tag.js&quot;&gt;&lt;/script&gt;"><?= $e($code->head) ?></textarea>
  </label>
  <p class="muted"><?= $t('Most analytics and tag manager snippets go here.') ?></p>

  <label><?= $t('Code at the end of the page') ?> <small class="muted"><code>&lt;/body&gt;</code></small>
    <textarea name="body" rows="6" class="snippet-input" spellcheck="false" autocapitalize="off"><?= $e($code->body) ?></textarea>
  </label>
  <p class="muted"><?= $t('For code the provider says to put at the end of the page, such as chat widgets.') ?></p>

  <?php if ($blocked && $cspMode === Lou\Build\CustomCode::CSP_STRICT): ?>
    <div class="alert alert-error"><strong><?= $t('Part of this code will not work.') ?></strong><ul><?php foreach ($blocked as $b): ?><li><?= $e($b) ?></li><?php endforeach ?></ul></div>
  <?php endif ?>

  <div class="alert"><strong><?= $t('Previews don\'t include this code.') ?></strong> <?= $t('The editor, the Review preview and shareable preview links never run it, so analytics don\'t count your own previews. Check the live site after publishing.') ?></div>

  <div class="alert"><strong><?= $t('Only paste code from services you trust.') ?></strong> <?= $t('It runs on every page for every visitor, with the same access as the site itself.') ?></div>

  <?php if ($cspMode === Lou\Build\CustomCode::CSP_STRICT): ?>
    <p class="muted"><?= $t('The site\'s strict security policy blocks code from other sites unless it is allowed. Lou allows what this code needs by itself (see the technical details below). If a tool still doesn\'t work, the policy can be relaxed in the security settings.') ?> <a href="<?= $self ?>?r=security"><?= $t('Security settings') ?></a></p>
  <?php elseif ($cspMode === Lou\Build\CustomCode::CSP_REPORT): ?>
    <div class="alert"><?= $t('The security policy only reports problems in the browser console right now, nothing is blocked.') ?> <a href="<?= $self ?>?r=security"><?= $t('Security settings') ?></a></div>
  <?php else: ?>
    <div class="alert alert-error"><?= $t('The security policy is off, so this code (and anything it loads) runs without restrictions.') ?> <a href="<?= $self ?>?r=security"><?= $t('Security settings') ?></a></div>
  <?php endif ?>

  <details class="fold fold-small"<?= $code->csp ? ' open' : '' ?>><summary><?= $t('Technical details: security policy (CSP)') ?></summary>
    <div class="stack">
      <p class="muted"><?= $t('The site sends a Content-Security-Policy header that blocks scripts and connections to other sites. Lou allows what it finds in the code above by itself: inline scripts and styles by their hash, and the addresses of scripts, frames, images and stylesheets.') ?></p>
      <?php if ($hasFound): ?>
        <p class="muted"><?= $t('Found in the code:') ?></p>
        <ul class="muted small">
          <?php foreach ($found as $d => $list): ?><li><strong><?= $e($names[$d] ?? $d) ?></strong>: <code><?= $e(implode(' ', $list)) ?></code></li><?php endforeach ?>
        </ul>
      <?php endif ?>
      <p class="muted"><?= $t('A script often loads more or sends data to other addresses. If the provider\'s documentation lists CSP addresses, add them here, separated by spaces or new lines, for example <code>https://*.example.com</code>.') ?></p>
      <div class="cols">
      <?php foreach ($names as $d => $label): ?>
        <label><?= $e($label) ?> <small class="muted"><code><?= $e($d) ?></code></small>
          <textarea name="csp[<?= $e($d) ?>]" rows="2" class="snippet-input" spellcheck="false" autocapitalize="off"><?= $e(implode("\n", $code->csp[$d] ?? [])) ?></textarea>
        </label>
      <?php endforeach ?>
      </div>
      <?php if ($policy !== ''): ?>
        <p class="muted"><?= $t('The policy the live site will send:') ?></p>
        <div class="snippet"><pre class="code wrap" id="csp-policy"><?= $e($policy) ?></pre><button class="btn btn-copy" type="button" data-copy="csp-policy" aria-label="<?= $t('Copy {what}', ['what' => 'CSP']) ?>"><?= $t('Copy') ?></button></div>
        <p class="muted"><?= $t('Set in the site\'s <code>.htaccess</code> on Apache. On nginx, copy it into the server configuration.') ?></p>
      <?php endif ?>
      <p class="muted"><?= $t('Stored in <code>site/code.json</code>. Changes are listed on the Review and History pages like any other change.') ?></p>
    </div>
  </details>

  <p class="muted"><?= $t('Saving puts the changes in your draft. Nothing changes on the live site until they are published on the Review page.') ?></p>
  <p><button class="btn btn-primary" type="submit"><?= $t('Save custom code') ?></button></p>
</form>
