<?php /** @var Lou\View $v */ $v->layout('layout') ?>
<?php // The page visitors see while maintenance mode is on (status 503). Fields: title, text. ?>
<section class="page-head">
  <h1><?= $v->text('title') ?></h1>
  <p class="lead"><?= $v->text('text') ?></p>
</section>
