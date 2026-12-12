<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var callable $time */
use Lou\Plugin\FormUploads\Names;

$quota = $settings['quota_mb'] * 1048576;
$share = $quota > 0 ? min(100, (int) round($used * 100 / $quota)) : 100;
$forever = $settings['keep_days'] === 0;
?>
<div class="page-head"><h1><?= $t('Form uploads') ?></h1></div>
<p class="lead muted"><?= $t('Files visitors attach to forms. They are kept outside the website, and editors download them on each submission’s page.') ?></p>

<div class="widget">
  <p><strong><?= $t('{used} of {quota} used', ['used' => Names::size($used), 'quota' => Names::size($quota)]) ?></strong> <small class="muted"><?= $t('{n} file|{n} files', ['n' => $count]) ?></small></p>
  <div class="job-bar"><progress max="100" value="<?= $share ?>"><?= $share ?>%</progress><span class="job-percent"><?= $share ?>%</span></div>
  <?php if ($used >= $quota): ?><p class="notice notice-warn" role="alert"><?= $t('The storage is full, so forms take no files until some are deleted or the limit is raised.') ?></p><?php endif ?>
</div>

<?php if (!$forms): ?>
  <p class="notice"><?= $t('No form has a file field yet. Ask your assistant to add one, for example: “Add a CV upload (PDF or Word, up to 5 MB) to the contact form.”') ?></p>
<?php else: ?>
<h2><?= $t('Forms that take files') ?></h2>
<table class="table list">
  <thead><tr><th><?= $t('Form') ?></th><th><?= $t('Field') ?></th><th><?= $t('File types') ?></th><th class="num"><?= $t('Size per file') ?></th><th class="num"><?= $t('Files') ?></th><th><?= $t('Kept for') ?></th></tr></thead>
  <tbody>
  <?php foreach ($forms as $f): ?>
    <tr>
      <td><?= $e($f['form']) ?></td><td><?= $e($f['field']) ?></td><td><?= $e($f['rules']->typeList()) ?></td>
      <td class="num"><?= $e(Names::size(min($f['rules']->maxBytes, (int) ($phpMb * 1048576)))) ?></td><td class="num"><?= (int) $f['rules']->count ?></td>
      <td><?= $f['keep'] === 0 ? $t('until deleted') : $t('{n} day|{n} days', ['n' => $f['keep']]) ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php endif ?>

<h2><?= $t('Limits and keeping files') ?></h2>
<form method="post" action="<?= $self ?>?r=form-uploads" class="stack">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <div class="cols">
    <label><?= $t('Storage for all files (MB)') ?> <input type="number" name="quota_mb" min="1" max="1000000" value="<?= (int) $settings['quota_mb'] ?>" required></label>
    <label><?= $t('One visitor, per day (MB)') ?> <input type="number" name="visitor_mb" min="1" max="100000" value="<?= (int) $settings['visitor_mb'] ?>" required></label>
  </div>
  <fieldset class="plain"><legend><?= $t('Keep files') ?></legend>
    <ul class="choices">
      <li><label class="choice"><input type="radio" name="keep" value="days"<?= $forever ? '' : ' checked' ?>> <span><?= $t('For this many days, then delete them') ?></span></label>
        <input type="number" name="keep_days" min="1" max="36500" value="<?= $forever ? 90 : (int) $settings['keep_days'] ?>" aria-label="<?= $t('Days') ?>"></li>
      <li><label class="choice"><input type="radio" name="keep" value="forever"<?= $forever ? ' checked' : '' ?>> <span><?= $t('Until someone deletes the submission') ?></span></label></li>
    </ul>
  </fieldset>
  <p class="muted"><small><?= $t('Files often hold personal data (CVs, photos), so deleting them after a while is the safer default. The submission’s text stays. A form can keep its files longer or shorter with <code>keep_files_days</code>.') ?></small></p>
  <p><button class="btn btn-primary" type="submit"><?= $t('Save') ?></button></p>
</form>

<form method="post" action="<?= $self ?>?r=form-uploads-cleanup" class="inline">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <button class="btn" type="submit"><?= $t('Clean up now') ?></button>
  <small class="muted"><?= $last ? $t('Last clean up: {!when}. It runs by itself once a day.', ['when' => $time(gmdate('c', $last))]) : $t('It runs by itself once a day.') ?></small>
</form>

<details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
  <ul>
    <li><?= $t('Files are kept in <code>var/plugins/form-uploads/</code>, outside the web root, under random names without an extension. Images are re-encoded (location and other metadata removed), PDFs with scripts, attachments or encryption and Office files with macros are refused.') ?></li>
    <li><?= $t('PHP on this server accepts files up to {mb} MB (<code>upload_max_filesize</code> {upload}, <code>post_max_size</code> {post}, <code>max_file_uploads</code> {count}). A form’s own limit can’t go above it.', ['mb' => $phpMb, 'upload' => $php['upload_max_filesize'], 'post' => $php['post_max_size'], 'count' => $php['max_file_uploads']]) ?></li>
    <li><?= $t('Forms with file fields need a security check (Settings → Spam protection) and JavaScript. A visitor over the daily limit gets “Too many submissions, please try again later.”') ?></li>
    <li><?= $t('Clean up from the command line: <code>php lou uploads cleanup</code>. Stored as <code>plugins.form-uploads.settings</code> in <code>var/settings.json</code>.') ?></li>
  </ul>
</details>
