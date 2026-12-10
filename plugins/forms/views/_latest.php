<?php /** Dashboard widget: the latest submissions. @var callable $e @var list<array<string, mixed>> $latest */ ?>
  <section class="widget">
    <h2><?= $t('Latest submissions') ?></h2>
    <?php if (!$latest): ?>
      <p class="muted"><?= $t('No form submissions yet.') ?></p>
    <?php else: ?>
      <ul class="feed">
        <?php foreach ($latest as $r): $d = json_decode($r['data'], true) ?: []; ?>
          <li><a href="<?= $self ?>?r=submission&amp;id=<?= (int) $r['id'] ?>"><?= $e(($d['name'] ?? '') !== '' ? $d['name'] : ($d['email'] ?? '#' . $r['id'])) ?></a>
            <small class="muted"><?= $e($r['form']) ?> · <?= $time($r['created_at']) ?></small>
            <?php if ($r['read_at'] === null): ?><span class="badge badge-new"><?= $t('New') ?></span><?php endif ?>
            <?php if ($r['status'] !== 'ok'): ?><span class="badge badge-warn"><?= $t($r['status']) ?></span><?php endif ?></li>
        <?php endforeach ?>
      </ul>
      <p><a href="<?= $self ?>?r=submissions"><?= $t('All submissions') ?></a></p>
    <?php endif ?>
  </section>
