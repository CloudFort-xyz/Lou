<?php

declare(strict_types=1);

namespace Lou\Plugin;

/**
 * The class every plugin's Plugin.php defines. register() runs when the plugin is enabled and does nothing but tell
 * the registry what the plugin adds; loading a plugin must have no other effect.
 */
interface Plugin
{
    public function register(Registry $r): void;
}
