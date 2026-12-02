<?php /** @var Lou\View $v */ $v->layout('layout') ?>
<?php // The 403, 500 and 503 pages (the 404 page is the not-found page). Fields: status, title, text, home. ?>
<section class="page-head error-head">
  <p class="error-status"><?= $v->text('status') ?></p>
  <h1><?= $v->text('title') ?></h1>
  <p class="lead"><?= $v->text('text') ?></p>
  <p><a class="error-home" href="<?= $v->url('home') ?>"><?= $v->text('home') ?></a></p>
</section>
