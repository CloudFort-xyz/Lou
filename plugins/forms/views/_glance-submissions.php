<?php /** Dashboard → At a glance (inside an <li>). @var int $submissions @var int $recentCount */ ?>
<a href="<?= $self ?>?r=submissions"><?= $t('<strong>{n}</strong> form submission|<strong>{n}</strong> form submissions', ['n' => $submissions]) ?></a>
        <small class="muted"><?= $t('{n} in the last 7 days', ['n' => $recentCount]) ?></small>
