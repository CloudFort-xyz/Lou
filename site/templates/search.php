<?php /** @var Lou\View $v */ $v->layout('layout') ?>
<?php // The results page: left out of the search index; search.js lists every result for ?q= here. ?>
<section class="page-head">
  <h1<?= $v->editable('hero.title') ?>><?= $v->text('hero.title') ?></h1>
</section>
<?= $v->searchResults() ?>
