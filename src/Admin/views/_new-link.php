<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
use Lou\Admin\CopyField;

// A fresh invite or password link, shown once after it is made.
if (!empty($newLink)): ?>
  <div class="alert alert-ok" role="status">
    <strong><?= $newLink['emailed'] !== null
        ? ($newLink['purpose'] === 'invite' ? $t('Invite sent to {email}.', ['email' => $newLink['emailed']]) : $t('Password link sent to {email}.', ['email' => $newLink['emailed']]))
        : $t('Send this link to {name} yourself.', ['name' => $newLink['name']]) ?></strong>
    <?= $newLink['emailed'] !== null ? $t('If it doesn’t arrive, you can send this link another way. It is shown only once.')
        : $t('No email was sent: the user has no email address, or email isn’t set up under Settings. The link is shown only once.') ?>
    <?= CopyField::value('new-link', $newLink['url'], $t('Link'), $t('Copy link'), true) ?>
  </div>
<?php endif;
