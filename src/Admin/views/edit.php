<?php /** @var Lou\Content\Page $page */ ?>
<div class="editor" data-page="<?= $e($page->id) ?>" data-lang="<?= $e($page->lang) ?>" data-can-slug="<?= $canSlug ? '1' : '' ?>" data-assets="<?= $e($assets) ?>" data-seo="<?= $e(json_encode($seo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
  <aside class="panel">
    <p class="panel-back"><a href="<?= $self ?>?r=pages">← <?= $t('Pages') ?></a></p>
    <?php ob_start() ?>
      <?php foreach ($site->languages() as $l): ?>
        <?php if ($site->page($page->id, $l)): ?>
          <a href="<?= $self ?>?r=edit&amp;page=<?= $e($page->id) ?>&amp;lang=<?= $e($l) ?>"<?= $l === $page->lang ? ' aria-current="page"' : '' ?>><?= $e(strtoupper($l)) ?></a>
        <?php else: ?>
          <span class="muted" title="<?= $t('No translation') ?>"><?= $e(strtoupper($l)) ?></span>
        <?php endif ?>
      <?php endforeach ?>
    <?php $langLinks = ob_get_clean() ?>
    <div class="langs"><?= $langLinks ?></div>
    <?php require __DIR__ . '/_presence.php' ?>
    <div class="draft-bar">
      <div class="row undo-row">
        <a class="bar-only bar-back" href="<?= $self ?>?r=pages" aria-label="<?= $t('Pages') ?>" title="<?= $t('Pages') ?>">←</a>
        <span class="bar-only langs"><?= $langLinks ?></span>
        <button class="btn" type="button" id="undo"<?= $history['undo'] === null ? ' disabled' : '' ?> data-label="<?= $e($history['undo'] ?? '') ?>" aria-label="<?= $t('Undo') ?>" title="<?= $t('Undo') ?>">↶</button>
        <button class="btn" type="button" id="redo"<?= $history['redo'] === null ? ' disabled' : '' ?> data-label="<?= $e($history['redo'] ?? '') ?>" aria-label="<?= $t('Redo') ?>" title="<?= $t('Redo') ?>">↷</button>
        <a class="btn btn-primary" href="<?= $self ?>?r=review" title="<?= $t('Review and submit') ?>"><?= $t('Review') ?></a>
        <button class="btn bar-only" type="button" id="panel-toggle" aria-expanded="false" aria-label="<?= $t('Page options') ?>" title="<?= $t('Page options') ?>">☰</button>
      </div>
      <p id="status" class="muted" role="status" aria-live="polite"><?= !empty($flash) ? $e($flash) : ($drafted ? $t('Your changes are saved in your draft. Nobody else sees them until you submit.') : $t('No changes yet. Edits are saved to your own draft.')) ?></p>
    </div>
    <?php if (!in_array($page->baseId(), ['home', 'not-found'], true) && $page->kind !== 'term'):
        $vis = $page->visibility; $own = Lou\Content\Visibility::of($page->data); $vid = $page->baseId(); ?>
    <details class="fold fold-panel" id="visibility-box"<?= $vis !== 'live' ? ' open' : '' ?>><summary><h2><?= $t('On the site') ?></h2>
      <?php if ($vis === 'live'): ?><span class="badge"><?= $t('Live') ?></span><?php else: require __DIR__ . '/_visibility-badge.php'; endif ?></summary>
      <?php if ($vis === 'hidden' && $own !== 'hidden'): ?>
        <p class="muted"><?= $t('This is hidden because the page above it is hidden. Show that page to bring this one back.') ?></p>
      <?php endif ?>
      <form method="post" action="<?= $self ?>?r=visibility" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="id" value="<?= $e($vid) ?>">
        <input type="hidden" name="back" value="edit"><input type="hidden" name="page" value="<?= $e($page->id) ?>"><input type="hidden" name="lang" value="<?= $e($page->lang) ?>">
        <label class="check"><input type="radio" name="visibility" value="live"<?= $own === 'live' ? ' checked' : '' ?>> <span><strong><?= $t('Live') ?></strong><br><small class="muted"><?= $t('On the site, in the menu, lists and search.') ?></small></span></label>
        <label class="check"><input type="radio" name="visibility" value="unlisted"<?= $own === 'unlisted' ? ' checked' : '' ?>> <span><strong><?= $t('Only with the link') ?></strong><br><small class="muted"><?= $t('Anyone with the address can open it, but it isn’t in the menu, lists, search or the sitemap. For landing pages and thank-you pages.') ?></small></span></label>
        <label class="check"><input type="radio" name="visibility" value="hidden"<?= $own === 'hidden' ? ' checked' : '' ?>> <span><strong><?= $t('Hidden') ?></strong><br><small class="muted"><?= $t('Not on the live site. It stays here to edit and show again; visitors who open its address go to the page above it.') ?></small></span></label>
        <?php if (count($site->languages()) > 1): ?>
        <details class="fold fold-small"><summary><?= $t('Only in some languages') ?></summary>
          <label class="check"><input type="checkbox" name="lang_only" value="1"> <?= $t('Change only the {lang} version', ['lang' => strtoupper($page->lang)]) ?></label>
          <small class="muted"><?= $t('For example, to keep a translation off the site until it’s finished. Otherwise every language changes together.') ?></small>
        </details>
        <?php endif ?>
        <button class="btn" type="submit"><?= $t('Save') ?></button>
        <p class="muted small"><?= $t('Saved to your draft like any edit: it changes on the site when your changes are published.') ?></p>
      </form>
    </details>
    <?php endif ?>
    <section class="text-box" id="text-box" hidden aria-labelledby="text-box-title">
      <h2 id="text-box-title"><?= $t('Edit text') ?></h2>
      <div id="text-box-editor"></div>
      <p class="muted small"><?= $t('The page shows your changes as you type. Esc cancels.') ?></p>
      <div class="row">
        <button class="btn btn-primary" type="button" id="text-done"><?= $t('Done') ?></button>
        <button class="btn" type="button" id="text-cancel"><?= $t('Cancel') ?></button>
      </div>
    </section>
    <?php if (!empty($formLink)): ?><p class="small"><a href="<?= $e($formLink) ?>"><?= $t('All fields in a form') ?></a></p><?php endif ?>
    <?php if (!empty($listPanel)): $lp = $listPanel; $kinds = [
        'default' => $t->plain('Default (as set for the collection)'), 'newest' => $t->plain('Newest first'), 'oldest' => $t->plain('Oldest first'),
        'az' => $t->plain('A to Z'), 'za' => $t->plain('Z to A'), 'manual' => $t->plain('Manual order'),
    ]; ?>
    <details class="fold fold-panel" id="list-box"<?= $lp['manual'] ? ' open' : '' ?>><summary><h2><?= $t('Order of the list') ?></h2></summary>
      <form method="post" action="<?= $self ?>?r=list-sort" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="page" value="<?= $e($page->id) ?>">
        <input type="hidden" name="lang" value="<?= $e($page->lang) ?>">
        <label><?= $t('How {name} are ordered on this page', ['name' => $lp['label']]) ?>
          <select name="sort">
            <?php foreach ($lp['choices'] as $value => $kind): ?><option value="<?= $e($value) ?>"<?= $value === $lp['sort'] ? ' selected' : '' ?>><?= $e($kinds[$kind]) ?></option><?php endforeach ?>
            <?php if (!array_key_exists($lp['sort'], $lp['choices'])): ?><option value="" selected><?= $t('Set by a developer: {sort}', ['sort' => $lp['sort']]) ?></option><?php endif ?>
          </select></label>
        <p class="muted small"><?= $t('New entries take their place by this order by themselves. It applies to every language.') ?></p>
        <button class="btn" type="submit"><?= $t('Save') ?></button>
      </form>
      <?php if ($lp['manual'] && $lp['entries'] !== []): $reorder = ['collection' => $lp['collection'], 'entries' => $lp['entries'], 'page' => $page->id, 'lang' => $page->lang]; ?>
        <?php require __DIR__ . '/_reorder.php' ?>
      <?php endif ?>
    </details>
    <?php endif ?>
    <details class="fold fold-panel"><summary><h2><?= $t('Page settings') ?></h2></summary>
    <form id="meta-form" class="stack">
      <label><?= $t('Title') ?> <input name="title" maxlength="200" value="<?= $e($page->title) ?>"></label>
      <label><?= $t('Menu label') ?> <input name="menu_label" maxlength="80" value="<?= $e($page->data['menu_label'] ?? '') ?>"></label>
      <label><?= $t('Description') ?> <small class="muted"><?= $t('(for search engines)') ?></small>
        <textarea name="description" maxlength="500" rows="3"><?= $e($page->description) ?></textarea></label>
      <label<?= $canSlug && !in_array($page->id, ['home', 'not-found'], true) ? '' : ' hidden' ?>><?= $t('URL slug') ?> <input name="slug" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= $e($page->slug) ?>">
        <small class="muted"><?= $role === 'admin' ? $t('Changing it creates a redirect from the old URL on publish.') : $t('The last part of the page’s address. It can be changed until the page has been on the live site.') ?></small></label>
      <?php $menuable = $page->kind === 'page' && $page->baseId() !== 'not-found'; ?>
      <label class="choice"<?= $menuable ? '' : ' hidden' ?>><input type="checkbox" name="in_menu" value="1"<?= !empty($inMenu) ? ' checked' : '' ?>>
        <span><?= $t('In the menu') ?><br><small class="muted"><?= $t('In every language, at the end of the menu or under the page above it. The order is set on the {!menu} page.', ['menu' => '<a href="' . $self . '?r=site-menu&amp;lang=' . $e($page->lang) . '">' . $t('Menu') . '</a>']) ?></small></span></label>
      <input type="hidden" name="in_menu_sent" value="<?= $menuable ? '1' : '' ?>">
      <button class="btn" type="submit"><?= $t('Save settings') ?></button>
    </form>
    </details>
    <details class="fold fold-panel" id="seo-box"><summary><h2><?= $t('Search engines') ?></h2></summary>
    <p class="muted"><?= $t('How this page may look in search results and when someone shares it.') ?></p>
    <div class="serp" aria-label="<?= $t('Search result preview') ?>">
      <span class="serp-url" id="serp-url"></span>
      <span class="serp-title" id="serp-title"></span>
      <span class="serp-desc" id="serp-desc"></span>
    </div>
    <p class="muted serp-note" id="serp-note" aria-live="polite"></p>
    <div class="share-card" id="share-card"<?= $seo['social'] ? '' : ' hidden' ?> aria-label="<?= $t('Share preview') ?>">
      <img id="share-img" alt="" hidden>
      <span class="share-domain" id="share-domain"></span>
      <strong class="share-title" id="share-title"></strong>
      <span class="share-desc" id="share-desc"></span>
    </div>
    <div class="stack">
      <label><?= $t('Search engine title') ?> <small class="muted"><?= $t('(optional)') ?></small>
        <input name="seo_title" form="meta-form" maxlength="200" value="<?= $e($seo['seo_title']) ?>">
        <small class="muted"><?= $t('Leave it empty to use the page title with the site name.') ?></small></label>
      <input type="hidden" name="noindex" value="0" form="meta-form">
      <label class="check"><input type="checkbox" name="noindex" value="1" form="meta-form"<?= $seo['noindex'] ? ' checked' : '' ?>> <?= $t('Hide this page from search engines') ?></label>
      <p class="muted"><?= $t('For pages such as a thank-you page. The page stays on the site, but it is left out of the sitemap and search engines are asked not to list it.') ?></p>
      <div id="nosearch-box"<?= $seo['site_search'] ? '' : ' hidden' ?>>
        <input type="hidden" name="nosearch" value="0" form="meta-form">
        <label class="check"><input type="checkbox" name="nosearch" value="1" form="meta-form"<?= $seo['nosearch'] ? ' checked' : '' ?>> <?= $t('Leave this page out of the site search') ?></label>
        <p class="muted"><?= $t('For long pages such as terms and conditions, which would otherwise show up for many searches. Pages hidden from search engines are always left out.') ?></p>
      </div>
      <button class="btn" type="submit" form="meta-form"><?= $t('Save settings') ?></button>
    </div>
    <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
      <dl class="seo-tech">
        <dt><?= $t('Canonical address') ?></dt><dd><code id="seo-canonical"></code></dd>
        <dt><?= $t('Robots') ?></dt><dd><code id="seo-robots"></code></dd>
        <dt><?= $t('Share image') ?></dt><dd><code id="seo-image"></code></dd>
        <dt><?= $t('Structured data') ?></dt><dd><code id="seo-structured"></code></dd>
      </dl>
      <p class="muted"><?= $t('Title pattern, share tags and structured data are set under <code>seo</code> in <code>site/config.php</code>.') ?></p>
    </details>
    </details>
    <details class="fold fold-panel" id="share-box"><summary><h2><?= $t('Share') ?></h2></summary>
    <p><button class="btn btn-link" type="button" id="share"><?= $t('Create a shareable preview link') ?></button><br>
      <button class="btn btn-link" type="button" id="share-live"><?= $t('Create a live viewer link') ?></button>
      <small class="muted"><?= $t('The client sees your changes appear as you save them. Valid for a day.') ?></small></p>
    <div id="share-result" class="field-row" hidden>
      <input class="code" id="share-url" readonly aria-label="<?= $t('Shareable link') ?>" data-select>
      <button class="btn" type="button" data-copy="share-url"><?= $t('Copy') ?></button>
    </div>
    <p id="share-note" class="muted" role="status" aria-live="polite"></p>
    </details>
    <?php if ($customCode): ?><p class="muted"><?= $t('Previews don\'t include the custom code (analytics, tracking). It only runs on the live site.') ?></p><?php endif ?>
    <details class="fold fold-panel"><summary><h2><?= $t('How to edit') ?></h2></summary>
    <p class="muted"><?= $t('Click any highlighted text in the preview to edit it, then click outside to save. Click an image to replace it or change its description.') ?></p>
    <p class="muted"><?= $t('Texts and images with a purple outline, such as the logo or the footer, are shared by every page: a change there shows up on all pages. The menu is edited on the {!menu} page.', ['menu' => '<a href="' . $self . '?r=site-menu&amp;lang=' . $e($page->lang) . '">' . $t('Menu') . '</a>']) ?></p>
    <p class="muted"><?= $t('Repeating parts (cards, columns, gallery images…) and paragraphs in longer texts show a small toolbar when you point at them: duplicate, move or delete. Duplicate an image, then click the copy to upload a new file.') ?></p>
    <details class="muted">
      <summary><?= $t('Undo, autosave and keyboard shortcuts') ?></summary>
      <p><?= $t('Every change is saved to your draft right away. Undo and Redo step through your changes on this page (Ctrl+Z, Ctrl+Shift+Z), even after a reload.') ?></p>
      <p><?= $t('While you type, the text is also kept in this browser. If the page closes before it’s saved, you’re asked whether to restore it next time.') ?></p>
      <p><?= $t('Duplicate, move and delete change every language at once, so item 3 stays the same item in each language. Each language copies its own text.') ?></p>
    </details>
    </details>
  </aside>
  <iframe class="preview" id="preview" src="<?= $e($preview) ?>" title="<?= $t('Page preview') ?>"></iframe>
</div>
<dialog id="image-dialog">
  <form id="image-form" method="dialog" class="stack" data-image-slot>
    <h2><?= $t('Image') ?></h2>
    <p class="alert" id="image-site-note" hidden><?= $t('This image is on every page. A new file replaces it in every language; the description is for this language.') ?></p>
    <img id="image-current" alt="" class="thumb" data-slot-preview>
    <label><?= $t('Replace with') ?> <input type="file" name="file" accept="image/jpeg,image/png,image/webp,image/gif"></label>
    <input type="hidden" name="media" id="image-media" data-slot-media>
    <input type="hidden" name="crop" data-slot-crop>
    <p class="row"><button class="btn" type="button" data-media-pick="image" data-media-target="image-media" data-media-preview="image-current" data-media-label="image-picked" hidden><?= $t('Choose from Media') ?></button> <span class="muted" id="image-picked"></span></p>
    <label><?= $t('Description (alt text)') ?> <input name="alt" maxlength="300"></label>
    <p class="muted"><?= $t('Images are resized and converted to WebP automatically.') ?></p>
    <div class="row">
      <button class="btn btn-primary" type="submit" value="save"><?= $t('Save') ?></button>
      <button class="btn btn-link" type="button" id="image-cancel"><?= $t('Cancel') ?></button>
    </div>
  </form>
</dialog>
