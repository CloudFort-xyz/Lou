<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var array $mcp Lou\Bridge\McpSwitch::state() */
use Lou\Admin\FoldCard;

$on = $mcp['enabled'];
$options = [
    $t('What assistants can do') => [
        'edit'    => [$t('Make changes'), $t('Edit pages, templates and styles, upload images, build previews and send changes to Review. When this is off, assistants can only read the site.')],
        'history' => [$t('Read the publish history'), $t('Who published what and when, and what changed.')],
    ],
    $t('How assistants can connect') => [
        'oauth'     => [$t('Signing in'), $t('The recommended way: the assistant sends you here to log in and approve it. No password or token to copy.')],
        'tokens'    => [$t('Tokens'), $t('For apps that can’t sign in. Tokens are made under Users → AI assistants.')],
        'key_param' => [$t('Tokens in the address'), $t('For apps that only take an address (…?key=lou_…). Less safe: addresses can end up in server logs and browser histories.')],
        'rest'      => [$t('Plain HTTP endpoints'), $t('For tools without MCP, such as some automation services (REST with an OpenAPI description).')],
    ],
];
$allowed = [];
foreach ($options as $group) {
    foreach ($group as $key => [$label]) {
        if ($mcp[$key]) {
            $allowed[] = $label;
        }
    }
}
?>
<div class="page-head"><h1><?= $t('MCP') ?></h1><?php require __DIR__ . '/_fold-all.php' ?></div>
<p class="lead"><?= $t('MCP is how AI assistants such as Claude, ChatGPT or Copilot connect to this site to change it. Keep it off while nobody works on the site with an assistant: the connection then looks as if it did not exist.') ?></p>

<div class="fold-cards">
<?= FoldCard::open('status', $t('Status'), match (true) {
    $on && (bool) $mcp['until'] => $t('Assistants can connect. It turns itself off at {!time}.', ['time' => $time($mcp['until'])]),
    $on                         => $t('Assistants can connect, until you turn it off.'),
    default                     => $t('Assistants can’t connect. Their address answers like a page that doesn’t exist.'),
}, $on ? [$t('On'), 'ok'] : [$t('Off'), 'muted'], open: true) ?>
  <?php if ($mcpLocked): ?>
    <div class="alert alert-error"><?= $t('MCP is switched off in <code>.env.php</code> (<code>\'mcp\' => false</code>). Remove that line to turn it on here.') ?></div>
  <?php elseif ($on && $mcp['kept_on']): ?>
    <div class="alert"><strong><?= $t('MCP stayed on when Lou was updated, because this site already had connected assistants.') ?></strong> <?= $t('New sites start with it off. If nobody uses an assistant on this site right now, turn it off, or turn it on for a while only.') ?></div>
  <?php elseif (!$on && $mcp['expired']): ?>
    <div class="alert"><?= $t('MCP turned itself off at {!time}, when its time was up.', ['time' => $time($mcp['expired'])]) ?></div>
  <?php endif ?>

  <div class="mcp-status<?= $on ? ' is-on' : '' ?>">
    <div>
      <strong class="big"><span class="dot" aria-hidden="true"></span><?= $on ? $t('On') : $t('Off') ?></strong><br>
      <small class="muted"><?php if ($on && $mcp['until']): ?><?= $t('Assistants can connect. It turns itself off at {!time}.', ['time' => $time($mcp['until'])]) ?>
      <?php elseif ($on): ?><?= $t('Assistants can connect, until you turn it off.') ?>
      <?php else: ?><?= $t('Assistants can’t connect. Their address answers like a page that doesn’t exist.') ?><?php endif ?></small>
      <?php if ($mcp['changed_by'] && $mcp['changed_at']): ?><br><small class="muted"><?= $t('Last changed by {name}, {!time}', ['name' => $mcp['changed_by'], 'time' => $time($mcp['changed_at'])]) ?></small><?php endif ?>
    </div>
    <?php if ($on): ?>
      <form method="post" action="<?= $self ?>?r=mcp-switch">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="mcp" value="off">
        <input type="hidden" name="back" value="r=mcp">
        <button class="btn btn-danger" type="submit"><?= $t('Turn off now') ?></button>
      </form>
    <?php endif ?>
  </div>

  <?php if (!$mcpLocked): ?>
  <form method="post" action="<?= $self ?>?r=mcp-switch" class="actions">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="mcp" value="on">
    <input type="hidden" name="back" value="r=mcp">
    <?php $durationField = 'mcp-duration'; require __DIR__ . '/_mcp-duration.php' ?>
    <button class="btn<?= $on ? '' : ' btn-primary' ?>" type="submit"><?= $on ? $t('Change') : $t('Turn on') ?></button>
  </form>
  <p class="muted"><?= $t('A time limit is the safest choice: turn it on while you work on the site with an assistant, and it switches itself off afterwards. Nothing is deleted while it is off. Connected assistants work again as soon as it is back on.') ?></p>
  <?php endif ?>
  <?php if (!$assistants): ?>
    <p class="muted"><?= $t('No assistant is connected yet.') ?> <a href="<?= $self ?>?r=assistants"><?= $t('Connect one under Users → AI assistants') ?></a></p>
  <?php else: ?>
    <p><a href="<?= $self ?>?r=assistants"><?= $t('Connected assistants') ?></a></p>
  <?php endif ?>
<?= FoldCard::close() ?>

<?= FoldCard::open('options', $t('What assistants may use'), $allowed ? implode(' · ', $allowed) : $t('Read only, and no way to connect')) ?>
  <p class="muted"><?= $t('These apply while MCP is on. Everything assistants change still waits for a person on the Review page.') ?></p>
  <form method="post" action="<?= $self ?>?r=mcp-settings" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <?php foreach ($options as $heading => $group): ?>
      <h3><?= $heading ?></h3>
      <?php foreach ($group as $key => [$label, $hint]): ?>
        <input type="hidden" name="<?= $key ?>" value="0">
        <label class="check check-top"><input type="checkbox" name="<?= $key ?>" value="1"<?= $mcp[$key] ? ' checked' : '' ?>> <span><strong><?= $label ?></strong><br><small class="muted"><?= $hint ?></small></span></label>
      <?php endforeach ?>
    <?php endforeach ?>
    <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
      <p class="muted"><?= $t('While MCP is off, <code>{mcp}</code>, <code>{oauth}</code> and the <code>/.well-known/oauth-*</code> addresses answer every request with the site’s 404 page, exactly like an address that doesn’t exist. With signing in off, only the OAuth addresses do. Tokens, sign-ins and app credentials are kept either way.', ['mcp' => parse_url($oauthUrls['mcp'], PHP_URL_PATH), 'oauth' => parse_url($oauthUrls['resource_metadata'], PHP_URL_PATH)]) ?></p>
      <p class="muted"><?= $t('Tools that are switched off are left out of the tool list, and calling one returns an error the assistant can read. Reading files, <code>describe_site</code> and <code>get_changes</code> are always available.') ?></p>
      <p class="muted"><?= $t('The time limit is checked on every request, so no cron job is needed. Turning MCP on or off, and each change here, goes to the audit log.') ?></p>
      <p class="muted"><?= $t('Stored as <code>mcp</code> in <code>var/settings.json</code>, a setting of this server: site files and assistants can\'t change it. <code>\'mcp\' => false</code> in <code>.env.php</code> keeps it off for good. Command line: <code>php lou mcp status</code>, <code>php lou mcp off</code> or e.g. <code>php lou mcp on --for=2h</code>.') ?></p>
    </details>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save') ?></button></p>
  </form>
<?= FoldCard::close() ?>
</div>
