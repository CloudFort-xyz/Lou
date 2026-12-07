<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
// Friendly names for the usual keys; anything else shows its key in plain words.
$names = [
    'company'       => $t->plain('Company name'),
    'tagline'       => $t->plain('Tagline'),
    'address'       => $t->plain('Address'),
    'email'         => $t->plain('Email address'),
    'careers_email' => $t->plain('Careers email address'),
    'phone'         => $t->plain('Phone number'),
    'phone_link'    => $t->plain('Phone number for dialling (digits only)'),
    'footer'        => $t->plain('Footer text'),
    'logo'          => $t->plain('Logo'),
];
$label = static fn (string $key): string => $names[$key] ?? ucfirst(str_replace(['_', '.'], [' ', ' › '], $key));
$technical = static fn (string $key): bool => (bool) preg_match('/(_url|_link|^social\.)/', $key);
$field = static function (string $group, string $key, string $value) use ($e, $label, $names): string {
    $name = $e($group) . '[' . $e($key) . ']';
    $input = mb_strlen($value) > 80
        ? '<textarea name="' . $name . '" rows="3">' . $e($value) . '</textarea>'
        : '<input name="' . $name . '" value="' . $e($value) . '">';
    // keys without a friendly name show the key too, so people (and assistants) can tell which text it is
    $hint = isset($names[$key]) ? '' : ' <small class="muted"><code>' . $e($key) . '</code></small>';
    return '<label>' . $e($label($key)) . $hint . $input . '</label>';
};
$main = array_filter($details, fn ($k) => !$technical($k), ARRAY_FILTER_USE_KEY);
$links = array_diff_key($details, $main);
?>
<div class="page-head"><h1><?= $t('Site details') ?></h1></div>

<div class="alert"><strong><?= $t('These texts appear on every page.') ?></strong> <?= $t('They are shared parts of the site, such as the header, the footer and the contact details. A change here shows up on all pages at once after it is published.') ?></div>

<?php if (count($languages) > 1): ?>
<nav class="lang-switch" aria-label="<?= $t('Language') ?>">
  <?php foreach ($languages as $l): ?>
    <a href="<?= $self ?>?r=site-details&amp;lang=<?= $e($l) ?>"<?= $l === $lang ? ' aria-current="page"' : '' ?>><?= $e(strtoupper($l)) ?></a>
  <?php endforeach ?>
</nav>
<?php endif ?>

<form method="post" action="<?= $self ?>?r=site-details" class="widget settings-section stack">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="lang" value="<?= $e($lang) ?>">
  <h2><?= $t('Contact details and footer') ?></h2>
  <?php foreach ($main as $k => $v): ?><?= $field('details', $k, $v) ?><?php endforeach ?>
  <?php if ($links): ?>
  <details class="fold fold-small"><summary><?= $t('Links and technical values') ?></summary>
    <div class="stack">
    <?php foreach ($links as $k => $v): ?><?= $field('details', $k, $v) ?><?php endforeach ?>
    </div>
  </details>
  <?php endif ?>
  <?php if ($strings): ?>
  <details class="fold fold-small"><summary><?= $t('Labels and buttons') ?> <small class="muted"><?= $t('menu, buttons, form labels and messages') ?></small></summary>
    <div class="stack">
    <?php foreach ($strings as $k => $v): ?><?= $field('strings', $k, $v) ?><?php endforeach ?>
    </div>
  </details>
  <?php endif ?>
  <p class="muted"><?= $t('Saving puts the changes in your draft. Nothing changes on the live site until they are published on the Review page.') ?></p>
  <p><button class="btn btn-primary" type="submit"><?= $t('Save site details') ?></button></p>
</form>

<?php if ($images): ?>
<section class="widget settings-section stack" id="images">
  <h2><?= $t('Images') ?></h2>
  <p class="muted"><?= $t('Logos and other images of the header and footer. A new file replaces the image in every language; the description is for this language.') ?></p>
  <?php foreach ($images as $k => $img): ?>
  <?php $imgUrl = (str_starts_with((string) $img['src'], '/') ? $assets : '') . $img['src'] ?>
  <form method="post" action="<?= $self ?>?r=site-image" enctype="multipart/form-data" class="site-image" data-image-slot
    data-current-src="<?= $e($img['src']) ?>" data-current-url="<?= $e($imgUrl) ?>"<?= isset($img['width'], $img['height']) ? ' data-current-w="' . (int) $img['width'] . '" data-current-h="' . (int) $img['height'] . '"' : '' ?>>
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="lang" value="<?= $e($lang) ?>">
    <input type="hidden" name="key" value="<?= $e($k) ?>">
    <img class="thumb" id="site-thumb-<?= $e($k) ?>" src="<?= $e($imgUrl) ?>" alt="" data-slot-preview>
    <div class="stack">
      <strong><?= $e($label($k)) ?><?= isset($names[$k]) ? '' : ' <small class="muted"><code>' . $e($k) . '</code></small>' ?></strong>
      <label><?= $t('Replace with') ?> <input type="file" name="file" accept="image/jpeg,image/png,image/webp,image/gif"></label>
      <input type="hidden" name="media" id="site-media-<?= $e($k) ?>" data-slot-media>
      <input type="hidden" name="crop" data-slot-crop>
      <p class="row"><button class="btn" type="button" data-media-pick="image" data-media-target="site-media-<?= $e($k) ?>" data-media-preview="site-thumb-<?= $e($k) ?>" data-media-label="site-picked-<?= $e($k) ?>" hidden><?= $t('Choose from Media') ?></button> <span class="muted" id="site-picked-<?= $e($k) ?>"></span></p>
      <label><?= $t('Description (alt text)') ?> <input name="alt" maxlength="300" value="<?= $e((string) ($img['alt'] ?? '')) ?>"></label>
      <p><button class="btn" type="submit"><?= $t('Save image') ?></button></p>
    </div>
  </form>
  <?php endforeach ?>
  <p class="muted"><?= $t('Images are resized and converted to WebP automatically.') ?></p>
</section>
<?php endif ?>

<p class="muted"><?= $t('Header and footer texts and images can usually be clicked in the page editor too. The menu has its own page: {!menu}.', ['menu' => '<a href="' . $self . '?r=site-menu&amp;lang=' . $e($lang) . '">' . $t('Menu') . '</a>']) ?></p>
