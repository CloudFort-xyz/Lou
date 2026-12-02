<?php

// Copy to .env.php (next to site/, outside the web root) and fill in. Never commit .env.php.
return [
    // 'app_key' => '…64 random hex chars…',   // optional: otherwise generated into var/app.key

    'smtp' => [
        'host'   => 'mail.example.com',
        'port'   => 587,
        'user'   => 'web@example.com',
        'pass'   => '',
        'secure' => 'tls',                    // 'tls' (STARTTLS, port 587), 'ssl' (port 465) or ''
    ],

    // 'turnstile_secret' => '',
    // 'recaptcha_secret' => '',
    // 'mailchimp_key'    => '…-us21',
    // 'mailerlite_key'   => '',

    // Named webhook URLs, referenced from site/config.php actions: ['webhook', 'webhook' => 'zapier_contact']
    'webhooks' => [
        // 'zapier_contact'         => 'https://hooks.zapier.com/…',
        // 'integrately_newsletter' => 'https://webhooks.integrately.com/…',
    ],
    // 'webhook_secret' => '',                // optional: adds X-Lou-Signature: sha256=<hmac of body>

    // 'allow_unsigned_updates' => true,      // let admins install update zips that aren't signed with Lou's release key
                                              // (test builds), after a security warning. Off by default: lives here so it
                                              // needs FTP/SSH access, not just an admin login.
    // 'update_channel' => 'main',            // follow pre-release builds of the main branch instead of releases
                                              // (Admin → Updates, php lou update). Signed like releases, less tested.
                                              // Remove it to go back: the next release then shows up as the update.

    // The admin's own address and Cloudflare Access (normally set in Admin → Security). A key here wins over that page,
    // which is also the way back in after a lock-out: it takes effect at once, no rebuild needed.
    // 'admin_host'        => '',              // '' = the admin answers on the site address again; or 'admin.example.com'
    // 'cloudflare_access' => false,           // false = no Access token check; or ['team' => 'acme.cloudflareaccess.com', 'aud' => '…64 hex…']
];
