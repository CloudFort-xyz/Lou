<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
?>
<div class="page-head"><h1><?= $t('Search engines') ?></h1></div>

<?php $ix = $indexNow->settings(); $sitemapUrl = rtrim($current, '/') . '/sitemap.xml'; ?>
<section class="widget settings-section" id="search-engines">
  <p class="muted"><?= $t('Search engines find the site through its sitemap. Add the site to their webmaster tools once and submit the sitemap address below. They then come back by themselves.') ?></p>
  <div class="copy-field">
    <input class="code" id="sitemap-url" readonly value="<?= $e($sitemapUrl) ?>" aria-label="<?= $t('Sitemap address') ?>" data-select>
    <button class="btn" type="button" data-copy="sitemap-url"><?= $t('Copy') ?></button>
  </div>
  <ul class="engine-links">
    <li><a href="https://search.google.com/search-console" target="_blank" rel="noopener">Google Search Console</a> <span class="muted"><?= $t('Google doesn’t use IndexNow, so add the site and the sitemap here.') ?></span></li>
    <li><a href="https://www.bing.com/webmasters" target="_blank" rel="noopener">Bing Webmaster Tools</a> <span class="muted"><?= $t('Also used by DuckDuckGo, Ecosia and Yahoo. It can import the site from Google Search Console.') ?></span></li>
    <li><a href="https://webmaster.yandex.com/" target="_blank" rel="noopener">Yandex Webmaster</a></li>
  </ul>

  <h3><?= $t('Tell search engines about changes (IndexNow)') ?></h3>
  <p class="muted"><?= $t('When this is on, every publish sends the addresses of new, changed and removed pages to Bing, Yandex and the other IndexNow search engines, so they update within minutes instead of days. It is one short message per publish, and nothing else is shared.') ?></p>
  <?php if (!$configured): ?><div class="alert alert-error"><?= $t('Set the site address first. IndexNow needs it.') ?></div><?php endif ?>
  <form method="post" action="<?= $self ?>?r=indexnow" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="enabled" value="0">
    <label class="check"><input type="checkbox" name="enabled" value="1"<?= $ix['enabled'] ? ' checked' : '' ?>> <?= $t('Send changed pages to IndexNow when publishing') ?></label>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save') ?></button></p>
  </form>
  <?php if ($ix['enabled']): ?>
    <?php if ($indexNowStatus): ?>
      <p class="<?= $indexNowStatus['ok'] ? 'muted' : 'notice notice-warn' ?>"><?= $indexNowStatus['ok']
        ? $t('Last sent {!time}: {n} addresses, accepted.', ['time' => $time($indexNowStatus['at']), 'n' => $indexNowStatus['count']])
        : $t('Last try {!time} failed: {message}', ['time' => $time($indexNowStatus['at']), 'message' => $indexNowStatus['message']]) ?></p>
    <?php else: ?>
      <p class="muted"><?= $t('Nothing sent yet. The next publish sends the pages it changes.') ?></p>
    <?php endif ?>
    <?php if ($indexNowQueued > 0): ?><p class="muted"><?= $t('{n} addresses are waiting and go with the next publish.', ['n' => $indexNowQueued]) ?></p><?php endif ?>
    <form method="post" action="<?= $self ?>?r=indexnow" class="actions">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <input type="hidden" name="action" value="send-all">
      <button class="btn" type="submit"><?= $t('Send all pages now') ?></button>
      <span class="muted"><?= $t('Useful once, right after turning it on or after a launch.') ?></span>
    </form>
    <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
      <p class="muted"><?= $t('Key file: {!link}. Addresses are sent to <code>{endpoint}</code>, which shares them with every IndexNow search engine. Failed sends stay queued in <code>var/indexnow-queue.json</code> and are retried on the next publish.', [
        'link' => '<a href="' . $e($indexNow->keyLocation()) . '" target="_blank" rel="noopener"><code>' . $e($indexNow->keyLocation()) . '</code></a>',
        'endpoint' => Lou\Build\IndexNow::ENDPOINT]) ?></p>
    </details>
  <?php endif ?>
</section>
