<?php
/** @var callable $e */
/** @var Lou\Build\Job $job */
// A publish or rebuild in progress (Lou\Build\Job). admin.js runs the next part and moves the bar (data-job);
// without JavaScript the page reloads itself (the <noscript> refresh in the layout's head) and each load runs a part.
$pages = $job->pages();
?>
<div class="page-head"><h1><?= $e($heading) ?></h1></div>
<section class="card wide job" data-job="<?= $e($job->id) ?>" data-job-done="<?= $e($resultUrl) ?>">
  <p class="job-bar"><progress max="100" value="<?= $job->percent() ?>"><?= $job->percent() ?>%</progress> <span class="job-percent"><?= $job->percent() ?>%</span></p>
  <p class="job-step" aria-live="polite"><?= $e($label) ?></p>
  <p class="muted"><?= $t('Keep this page open until it is done. Your site stays as it is until the last step. If you leave, the work pauses, and the admin offers to continue it.') ?></p>
  <noscript><p class="muted"><?= $t('This page reloads itself until it is done.') ?></p></noscript>
  <form method="post" action="<?= $self ?>?r=job-cancel" class="inline" data-confirm="<?= $t('Stop and throw away this unfinished build? The live site stays as it is.') ?>">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="job" value="<?= $e($job->id) ?>">
    <button class="btn" type="submit"><?= $t('Cancel') ?></button>
  </form>
  <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
    <ul>
      <li><?= $t('Job <code>{id}</code>, started by {user} {!time}.', ['id' => $job->id, 'user' => $job->by(), 'time' => $time($job->started())]) ?></li>
      <li><?= $t('Pages built: {done} of {total}.', ['done' => $pages['done'], 'total' => $pages['total']]) ?></li>
      <li><?= $t('Each request works for up to {seconds} seconds, then the next one carries on. Time spent so far: {spent} s.', ['seconds' => $budget, 'spent' => $job->seconds()]) ?></li>
    </ul>
  </details>
</section>
