<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
use Lou\Admin\FoldCard;
use Lou\Build\CustomCode;
use Lou\Build\PermissionsPolicy;
use Lou\Admin\CopyField;

$options = [
    CustomCode::CSP_STRICT => [$t('Strict (recommended)'), $t('Only the site itself, the form captcha and what the custom code needs may load scripts, styles, frames and connections. This blocks most injected or unexpected code.')],
    CustomCode::CSP_REPORT => [$t('Report only (for testing)'), $t('Nothing is blocked, but browsers list in their developer console everything the strict policy would block. Useful to find which addresses a tool needs, then switch back to strict.')],
    CustomCode::CSP_OFF    => [$t('Off'), $t('No policy is sent. Any script the site loads can load anything else. Use this only if a tool can\'t work with the policy at all.')],
];
$modes = [
    'after'  => [$t('After a few wrong passwords (recommended)'), $t('Most people never see it. Once someone gets the password wrong a few times from one address or for one account, the login asks for the check too.')],
    'always' => [$t('Every time'), $t('Every login asks for the check.')],
    'off'    => [$t('Never'), $t('Only the limits below protect the login, and an account that is being guessed still asks for the check.')],
];
$providers = [
    'builtin'   => [$t('Built-in check (recommended)'), $t('Runs in the browser for a moment, nothing to click. No outside service, nothing to set up, and it works with the strict admin security policy.')],
    'turnstile' => ['Cloudflare Turnstile', $t('Usually nothing to click. Needs free keys from Cloudflare.')],
    'recaptcha' => ['Google reCAPTCHA v3', $t('Invisible, scores how human the visitor looks. Needs keys from Google, and Google sees who opens the login page.')],
];

// what each folded section shows while it is closed
$addressParts = array_filter([
    $adminSlug !== null ? $t('Secret address') : '',
    $adminHost !== '' ? $t('Only on {host}', ['host' => $adminHost]) : '',
    $cloudflare !== null ? $t('Behind Cloudflare Access') : '',
]);
$paused = $activity['ips'] || $activity['accounts'];
$checkSummary = match ($login['captcha']) {
    'always' => $t('Security check at every login'),
    'off'    => $t('No security check, only the limits'),
    default  => $t('Security check after a few wrong passwords'),
};
/** @var PermissionsPolicy $permissions */
$features = [
    'camera'      => [$t('Camera'), $t('Video calls or photo uploads in a chat or support widget.')],
    'microphone'  => [$t('Microphone'), $t('Voice messages or calls in a chat or support widget.')],
    'geolocation' => [$t('Location'), $t('“Find the nearest shop” or a map that shows where the visitor is.')],
];
$allowedNames = array_map(static fn (string $f): string => $features[$f][0], $permissions->allowed());
$cspBadge = match ($cspMode) {
    CustomCode::CSP_OFF    => [$t('Off'), 'err'],
    CustomCode::CSP_REPORT => [$t('Report only'), 'warn'],
    default                => [$t('Strict'), 'ok'],
};
?>
<div class="page-head"><h1><?= $t('Security') ?></h1><?php require __DIR__ . '/_fold-all.php' ?></div>

<div class="fold-cards">
<?= FoldCard::open('admin-address', $t('Admin address'),
    $addressParts ? implode(' · ', $addressParts) : $t('Anyone can find the login page.'),
    $addressParts ? [$t('Protected'), 'ok'] : [$t('Easy to guess'), 'warn']) ?>
  <p class="muted"><?= $t('Where people open the admin. A secret address hides the login page; an address of its own can put a sign-in service such as Cloudflare Access in front of it. The site, its forms, share links and the AI assistants\' connection are not affected.') ?></p>
  <?php if (!$addressParts): ?>
    <div class="alert"><strong><?= $t('The admin is at an address anyone can guess.') ?></strong> <?= $t('Anyone can open the login page and try passwords. A secret address hides it.') ?></div>
  <?php endif ?>
  <label for="admin-url"><strong><?= $t('The admin’s address') ?></strong></label>
  <?= CopyField::value('admin-url', $adminUrl, $t('The admin’s address'), $t('Copy')) ?>
  <?php if ($addressParts): ?>
    <p class="muted"><?= $t('Bookmark it, and share it only with the people who use the admin. Invites and password links already point to it.') ?></p>
  <?php endif ?>

  <h3><?= $t('Secret address') ?></h3>
  <?php if ($adminSlug !== null): ?>
    <p class="muted"><?= $t('The admin has a secret address. Only people who know it can reach the login page; every other address shows the site’s “page not found” page.') ?></p>
  <?php endif ?>
  <?php if ($adminFromEnv): ?>
    <p class="muted"><?= $t('This address is set in <code>.env.php</code> on the server, so it can only be changed there.') ?></p>
  <?php else: ?>
    <form method="post" action="<?= $self ?>?r=admin-url" class="actions">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <input type="hidden" name="action" value="new">
      <?php if ($adminSlug !== null): ?>
        <button class="btn" type="submit" data-confirm="<?= $t('The current address stops working at once, for everyone. Make a new one?') ?>"><?= $t('Make a new secret address') ?></button>
      <?php else: ?>
        <button class="btn btn-primary" type="submit" data-confirm="<?= $t('The admin moves to a new secret address straight away, and the old address stops working. You are taken there, so you can bookmark it. Continue?') ?>"><?= $t('Use a secret address') ?></button>
      <?php endif ?>
    </form>
    <details class="fold fold-small"><summary><?= $t('Choose the secret address yourself, or turn it off') ?></summary>
      <form method="post" action="<?= $self ?>?r=admin-url" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="custom">
        <label><?= $t('Your own secret part of the address') ?>
          <span class="input-prefix"><span class="muted"><?= $e($endpointUrl) ?></span><input name="admin_slug" class="code" value="<?= $e($adminSlug ?? '') ?>" minlength="12" maxlength="64" pattern="[a-z0-9][a-z0-9_\-]{11,63}" required autocomplete="off" spellcheck="false"></span></label>
        <p class="muted"><?= $t('12 to 64 lowercase letters, digits, _ or -. Make it long and hard to guess, not a word or a name.') ?></p>
        <p><button class="btn" type="submit" data-confirm="<?= $t('The current address stops working at once, for everyone. Continue?') ?>"><?= $t('Save this address') ?></button></p>
      </form>
      <?php if ($adminSlug !== null): ?>
        <form method="post" action="<?= $self ?>?r=admin-url" class="stack">
          <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
          <input type="hidden" name="action" value="off">
          <p class="muted"><?= $t('Without a secret address the admin is at {url}. Only turn it off if the server can’t serve the secret address (it needs Apache’s or LiteSpeed’s rewrite module).', ['url' => $oldAdminUrl]) ?></p>
          <p><button class="btn" type="submit" data-confirm="<?= $t('Anyone will be able to find the login page again. Turn the secret address off?') ?>"><?= $t('Turn the secret address off') ?></button></p>
        </form>
      <?php endif ?>
    </details>
  <?php endif ?>

  <details class="fold" id="admin-host"<?= $adminHost !== '' || $cloudflare !== null ? ' open' : '' ?>><summary><h3><?= $t('An address of its own, with Cloudflare Access (optional)') ?></h3> <small class="muted"><?= $adminHost !== '' ? $e($adminHost) . ($cloudflare !== null ? ' · Cloudflare Access' : '') : $t('Not used') ?></small></summary>
    <?php if ($adminHost !== ''): ?>
      <div class="alert alert-ok"><?= $t('The admin opens only at <strong>{host}</strong>. On the site address it acts as if it did not exist.', ['host' => $adminHost]) ?></div>
    <?php endif ?>
    <?php if ($cloudflare !== null): ?>
      <div class="alert alert-ok"><?= $t('Every admin page must come through Cloudflare Access (team <strong>{team}</strong>).', ['team' => $cloudflare['team']]) ?></div>
    <?php endif ?>
    <p class="muted"><?= $t('For extra protection, the admin can open only on an address of its own, such as admin.example.com, with a sign-in service like Cloudflare Access in front of it. The site, its forms, share links and the AI assistants\' connection keep using the site address.') ?> <?= $t('It works together with the secret address.') ?></p>
    <form method="post" action="<?= $self ?>?r=admin-access" class="stack">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <label><?= $t('Address of its own') ?>
        <input type="text" name="admin_host" value="<?= $e($adminHost) ?>" placeholder="admin.<?= $e($siteHost !== '' ? preg_replace('/^www\./', '', $siteHost) : 'example.com') ?>" autocomplete="off" spellcheck="false"<?= $adminHostEnv ? ' disabled' : '' ?>>
      </label>
      <?php if ($adminHostEnv): ?>
        <p class="muted"><?= $t('Set in <code>.env.php</code> (<code>admin_host</code>). Change it there.') ?></p>
      <?php else: ?>
        <p class="muted"><?= $t('Leave it empty to use the site address. To set it, first add the address in your hosting panel, open the admin there, and save it from that page: that proves the address works.') ?> <?= $t('You are on <strong>{host}</strong> now.', ['host' => $requestHost]) ?></p>
      <?php endif ?>

      <h3><?= $t('Cloudflare Access (optional)') ?></h3>
      <p class="muted"><?= $t('Turn this on when Cloudflare Access protects the admin address. Lou then refuses every admin request that did not pass Access, even one sent past Cloudflare straight to the server.') ?></p>
      <?php if ($hasAccessToken): ?>
        <p class="muted"><?= $t('This page came to you through Cloudflare Access.') ?></p>
      <?php endif ?>
      <label><?= $t('Team domain') ?>
        <input type="text" name="cf_team" value="<?= $e($cloudflare['team'] ?? '') ?>" placeholder="acme.cloudflareaccess.com" autocomplete="off" spellcheck="false"<?= $cloudflareEnv ? ' disabled' : '' ?>>
      </label>
      <label><?= $t('Application audience (AUD) tag') ?>
        <input type="text" name="cf_aud" value="<?= $e($cloudflare['aud'] ?? '') ?>" autocomplete="off" spellcheck="false"<?= $cloudflareEnv ? ' disabled' : '' ?>>
      </label>
      <?php if ($cloudflareEnv): ?>
        <p class="muted"><?= $t('Set in <code>.env.php</code> (<code>cloudflare_access</code>). Change it there.') ?></p>
      <?php else: ?>
        <p class="muted"><?= $t('Leave both empty to turn the check off. It can only be turned on from a page that came through that Access application.') ?></p>
      <?php endif ?>
      <p><button class="btn btn-primary" type="submit"><?= $t('Save admin address') ?></button></p>
    </form>
  </details>

  <details class="fold fold-small"><summary><?= $t('Technical details, and what to do when you are locked out') ?></summary>
    <p class="muted"><?= $t('<strong>Secret address:</strong> it needs Apache’s or LiteSpeed’s rewrite module, and takes effect at once, without a rebuild. Stored as <code>admin_slug</code> in <code>var/settings.json</code>.') ?></p>
    <p class="muted"><?= $t('<strong>Hosting:</strong> in cPanel, add the address as a subdomain (or as an alias, for another domain) whose document root is the site\'s own web folder, the same one the site address uses. Previews and the inline editor need the admin and the site\'s files on the same address, so a separate folder does not work.') ?></p>
    <p class="muted"><?= $t('<strong>Cloudflare:</strong> point the address at the server with the orange cloud (proxied) on, and create a self-hosted Access application for it in Zero Trust. The AUD tag is on the application\'s overview page; the team domain is in the Zero Trust settings (team name and domain). If the host\'s automatic certificate (AutoSSL) cannot renew behind Access, use a Cloudflare origin certificate.') ?></p>
    <p class="muted"><?= $t('<strong>Why the check:</strong> the address a browser asks for is just a header that anyone can write, so a separate address on its own only hides the admin. Cloudflare signs a token for every request it lets through (<code>Cf-Access-Jwt-Assertion</code>); Lou checks its signature against the team\'s public keys, its application and its expiry. Verified requests also give Lou the visitor\'s real IP address (<code>CF-Connecting-IP</code>) for the login limits.') ?></p>
    <p class="muted"><?= $t('<strong>What stays on the site address:</strong> the public pages, forms, share and live links, and the assistants\' connection (<code>mcp.php</code>, <code>oauth.php</code>): assistants cannot pass Access. When an assistant asks to connect, the person approving is sent to the admin address. On the admin address, only the admin folder is served.') ?> <?= $t('AI assistants are not affected: the MCP address and their sign-in stay the same, and their sign-in page never shows the admin’s address. Changing the address needs no rebuild.') ?></p>
    <p class="muted"><?= $t('<strong>Lost the secret address?</strong> Someone with access to the server’s files (FTP or the hosting panel’s file manager) can find it as <code>admin_slug</code> in <code>var/settings.json</code>, or run <code>php lou admin-url</code>.') ?></p>
    <p class="muted"><?= $t('<strong>Locked out?</strong> <code>.env.php</code>, above the web folder, wins over this page and takes effect at once: <code>\'admin_slug\' => \'your-secret-address\'</code> sets the secret address and <code>\'admin_slug\' => false</code> brings back the old one; <code>\'admin_host\' => \'\'</code> opens the admin on the site address again; <code>\'cloudflare_access\' => false</code> turns the Access check off. Refused Access tokens are noted on Dashboard → Site health. All of these are settings of this server, stored in <code>var/settings.json</code>: site files and assistants can\'t change them.') ?></p>
  </details>
<?= FoldCard::close() ?>

<?= FoldCard::open('login-protection', $t('Login protection'),
    $checkSummary . ' · ' . $t('Last 24 hours: {n} failed login.|Last 24 hours: {n} failed logins.', ['n' => $activity['failed']]),
    $activity['ips'] ? [$t('Paused right now'), 'warn'] : ($activity['accounts'] ? [$t('Being guessed'), 'warn'] : [$t('On'), 'ok'])) ?>
  <p class="muted"><?= $t('Stops people and programs from guessing passwords. After {ip} wrong attempts from one address, logins from there pause for an hour. After {account} wrong attempts for one account from anywhere, logins to it ask for the security check instead, so nobody else can keep its owner out. Browsers that logged in before are not affected. Nobody is ever locked out for good.', ['ip' => $login['ip_limit'], 'account' => $login['account_limit']]) ?></p>
  <p>
    <?= $t('Last 24 hours: {n} failed login.|Last 24 hours: {n} failed logins.', ['n' => $activity['failed']]) ?>
    <?php if ($paused): ?>
      <strong><?= $t('Right now: paused addresses: {ips}, accounts asking for the check: {accounts}.', ['ips' => $activity['ips'], 'accounts' => $activity['accounts']]) ?></strong>
    <?php endif ?>
  </p>
  <?php if ($paused): ?>
    <form method="post" action="<?= $self ?>?r=security-unblock" class="actions" data-confirm="<?= $t('Lift every login pause and check now? Anyone who was guessing can start again too.') ?>">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <button class="btn" type="submit"><?= $t('Lift the pauses') ?></button>
    </form>
  <?php endif ?>

  <form method="post" action="<?= $self ?>?r=security-login" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <h3><?= $t('Security check on the login page') ?></h3>
    <?php foreach ($modes as $value => [$label, $hint]): ?>
      <label class="check check-top"><input type="radio" name="captcha" value="<?= $e($value) ?>"<?= $login['captcha'] === $value ? ' checked' : '' ?>> <span><strong><?= $label ?></strong><br><small class="muted"><?= $hint ?></small></span></label>
    <?php endforeach ?>
    <details class="fold"<?= $login['provider'] !== 'builtin' ? ' open' : '' ?>><summary><h3><?= $t('Which check') ?></h3> <small class="muted"><?= $e($providers[$login['provider']][0]) ?></small></summary>
      <?php foreach ($providers as $value => [$label, $hint]): ?>
        <label class="check check-top"><input type="radio" name="provider" value="<?= $e($value) ?>"<?= $login['provider'] === $value ? ' checked' : '' ?><?= $value !== 'builtin' && !$keysReady[$value] ? ' disabled' : '' ?>> <span><strong><?= $e($label) ?></strong><br><small class="muted"><?= $hint ?><?php if ($value !== 'builtin' && !$keysReady[$value]): ?> <?= $t('Add its keys on the Spam protection page to use it.') ?><?php endif ?></small></span></label>
      <?php endforeach ?>
      <p><a href="<?= $self ?>?r=spam-protection#keys"><?= $t('Spam protection') ?></a></p>
    </details>

    <label class="check"><input type="hidden" name="notify" value="0"><input type="checkbox" name="notify" value="1"<?= $login['notify'] ? ' checked' : '' ?>> <?= $t('Email the account’s owner when their account is being guessed') ?></label>

    <details class="fold fold-small"><summary><?= $t('Limits and technical details') ?></summary>
      <div class="cols">
        <label><?= $t('Wrong attempts per address, per hour') ?> <input type="number" name="ip_limit" value="<?= (int) $login['ip_limit'] ?>" min="3" max="1000" required></label>
        <label><?= $t('Wrong attempts per account, per hour') ?> <input type="number" name="account_limit" value="<?= (int) $login['account_limit'] ?>" min="3" max="1000" required></label>
        <label><?= $t('Ask for the check after this many') ?> <input type="number" name="after" value="<?= (int) $login['after'] ?>" min="1" max="50" required></label>
      </div>
      <p class="muted"><?= $t('Wrong passwords and wrong two-step codes both count. The limits count the last hour, so a pause ends by itself. Only addresses are paused: an account that reaches its limit asks for the security check at every login instead (the built-in one even when the check is off), so strangers can’t keep its owner out. After a successful login the browser keeps a signed cookie for 180 days, and skips the pause and the check for that account until it gets the password wrong {ip} times itself. A new password or signing out everywhere makes those cookies worthless. Wrong two-step codes for one account pause its code step, because only someone who has the password can make them. Addresses are stored only as hashes. The “forgot password” form asks for the same check whenever the login page would.', ['ip' => $login['ip_limit']]) ?></p>
      <p class="muted"><?= $t('The built-in check is a small proof-of-work puzzle: the browser has to find a number whose SHA-256 hash matches, which takes it a moment, and each puzzle works once. It doesn’t stop a determined attacker who runs a browser, but it makes every guess slow and costly, and stops scripts that don’t run JavaScript. The limits are what really stop guessing.') ?></p>
      <p class="muted"><?= $t('Stored as <code>protection</code> in <code>var/settings.json</code>, a setting of this server: site files and assistants can’t change it. Locked out? <code>php lou protection unblock</code> lifts every pause, and <code>php lou protection login-captcha off</code> turns the check off.') ?></p>
    </details>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save login protection') ?></button></p>
  </form>
<?= FoldCard::close() ?>

<?= FoldCard::open('two-step-policy', $t('Two-step login'),
    $require2fa ? $t('Everyone must type a code from their phone after their password.') : $t('Each person can turn it on for themselves on their Profile page.'),
    $require2fa ? [$t('Required'), 'ok'] : [$t('Optional'), 'muted']) ?>
  <p class="muted"><?= $t('With two-step login, people type a code from an app on their phone after their password. It is optional unless you require it here.') ?></p>
  <form method="post" action="<?= $self ?>?r=security-2fa" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="require_2fa" value="0">
    <label class="check"><input type="checkbox" name="require_2fa" value="1"<?= $require2fa ? ' checked' : '' ?>> <?= $t('Require two-step login for everyone') ?></label>
    <p class="muted"><?= $t('People who haven’t set it up are asked to do so the next time they open the admin, and can’t do anything else until they have. Turn it on for yourself first, on your Profile page.') ?></p>
    <p class="muted"><?= $t('Who has it turned on, and resetting it for a lost phone, are on the Users page.') ?> <a href="<?= $self ?>?r=users"><?= $t('Users') ?></a></p>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save') ?></button></p>
  </form>
<?= FoldCard::close() ?>

<?= FoldCard::open('csp', $t('Security policy for the live site'),
    $t('What the site’s pages may load and run in visitors’ browsers.'), $cspBadge) ?>
  <?php if ($cspMode === CustomCode::CSP_OFF): ?>
    <div class="alert alert-error"><strong><?= $t('The security policy is off.') ?></strong> <?= $t('Visitors\' browsers don\'t block anything the site did not mean to load.') ?></div>
  <?php elseif ($cspMode === CustomCode::CSP_REPORT): ?>
    <div class="alert"><strong><?= $t('The security policy only reports.') ?></strong> <?= $t('Nothing is blocked until it is set back to strict.') ?></div>
  <?php endif ?>
  <p class="muted"><?= $t('Browsers use this policy to decide what the site\'s pages may load and run. The strict policy stops most attacks that slip code into a page, and it is why tracking codes from other sites need to be allowed one by one.') ?></p>
  <form method="post" action="<?= $self ?>?r=security" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <?php foreach ($options as $value => [$label, $hint]): ?>
      <label class="check check-top"><input type="radio" name="csp" value="<?= $e($value) ?>"<?= $cspMode === $value ? ' checked' : '' ?>> <span><strong><?= $label ?></strong><br><small class="muted"><?= $hint ?></small></span></label>
    <?php endforeach ?>
    <p class="muted"><?= $t('Saving rebuilds the live site straight away. The admin and the previews always keep their own strict policy.') ?></p>
    <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
      <p class="muted"><?= $t('The policy is the <code>Content-Security-Policy</code> header in the <code>.htaccess</code> that every build writes to the web root. “Report only” sends it as <code>Content-Security-Policy-Report-Only</code>; “Off” leaves the header out. Addresses for the custom code are added on the Custom code page. Stored as <code>csp</code> in <code>var/settings.json</code>, a setting of this server: site files and assistants can\'t change it.') ?></p>
      <p><a href="<?= $self ?>?r=code"><?= $t('Custom code') ?></a></p>
    </details>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save security settings') ?></button></p>
  </form>
<?= FoldCard::close() ?>

<?= FoldCard::open('permissions', $t('Browser features'),
    $allowedNames ? $t('Allowed: {features}', ['features' => implode(', ', $allowedNames)]) : $t('Camera, microphone and location are off for the live site.'),
    $allowedNames ? [$t('{n} allowed', ['n' => count($allowedNames)]), 'muted'] : [$t('All off'), 'ok']) ?>
  <p class="muted"><?= $t('Browsers ask visitors before a site may use their camera, microphone or location. Here you decide whether the site may ask at all. Leave a feature off unless something on the site needs it, such as a chat widget with video calls or a map that finds the visitor.') ?></p>
  <form method="post" action="<?= $self ?>?r=security-permissions" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <?php foreach ($features as $f => [$label, $example]): $mode = $permissions->mode($f) ?>
      <fieldset class="stack plain perm-feature">
        <legend><strong><?= $label ?></strong> <small class="muted"><?= $example ?></small></legend>
        <label class="check"><input type="radio" name="mode[<?= $e($f) ?>]" value="off"<?= $mode === PermissionsPolicy::OFF ? ' checked' : '' ?>> <?= $t('Off (recommended)') ?></label>
        <label class="check"><input type="radio" name="mode[<?= $e($f) ?>]" value="self"<?= $mode === PermissionsPolicy::SELF ? ' checked' : '' ?>> <?= $t('This site only') ?></label>
        <label class="check check-top"><input type="radio" name="mode[<?= $e($f) ?>]" value="origins"<?= $mode === PermissionsPolicy::ORIGINS ? ' checked' : '' ?>> <span><?= $t('This site and these addresses') ?><br><small class="muted perm-origins"><?= $t('For a widget or map that the site shows in a frame from another address. One address per line.') ?></small></span></label>
        <textarea name="origins[<?= $e($f) ?>]" rows="2" class="code perm-origins" placeholder="https://chat.example.com" spellcheck="false" aria-label="<?= $t('Addresses allowed to use: {feature}', ['feature' => $label]) ?>"><?= $e(implode("\n", $permissions->origins($f))) ?></textarea>
      </fieldset>
    <?php endforeach ?>
    <p class="muted"><?= $t('Saving rebuilds the live site straight away. Visitors\' browsers still ask them before anything is used.') ?></p>
    <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
      <p class="muted"><?= $t('This is the <code>Permissions-Policy</code> header in the <code>.htaccess</code> that every build writes to the web root. “Off” sends <code>camera=()</code>, “This site only” sends <code>camera=(self)</code>, and addresses are added as <code>camera=(self &quot;https://chat.example.com&quot;)</code>.') ?></p>
      <p class="muted"><?= $t('A widget whose script runs in the page itself counts as this site, so “This site only” is enough for it. A widget or map in an <code>&lt;iframe&gt;</code> from another address needs that address here, and the frame needs an <code>allow</code> attribute too, such as <code>allow=&quot;camera; microphone&quot;</code>; most widgets\' embed codes already have one. Addresses listed here are also allowed as frames in the security policy (<code>frame-src</code>).') ?></p>
      <p class="muted"><?= $t('Other features, such as full screen for videos and payments, keep the browser\'s own defaults. Stored as <code>permissions</code> in <code>var/settings.json</code>, a setting of this server: site files and assistants can\'t change it. The admin and the previews always keep everything off.') ?></p>
    </details>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save browser features') ?></button></p>
  </form>
<?= FoldCard::close() ?>
</div>
