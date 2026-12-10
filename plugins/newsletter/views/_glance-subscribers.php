<?php /** Dashboard → At a glance (inside an <li>). @var int $subscribers */ ?>
<a href="<?= $self ?>?r=subscribers"><?= $t('<strong>{n}</strong> newsletter subscriber|<strong>{n}</strong> newsletter subscribers', ['n' => $subscribers]) ?></a>
