<!doctype html>
<html lang="<?= $e($uiLang) ?>"<?php if (!empty($theme)): ?> data-theme="<?= $e($theme) ?>"<?php endif ?><?php if (!empty($accent)): ?> data-accent="<?= $e($accent) ?>"<?php endif ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="<?= $e(!empty($theme) ? $theme : 'light dark') ?>">
<title><?= $e($title) ?> · Lou</title>
<link rel="icon" href="<?= $e($tabIcon['href'] ?? $endpoint . '/icon.svg') ?>" type="<?= $e($tabIcon['type'] ?? 'image/svg+xml') ?>">
<link rel="stylesheet" href="<?= $e($endpoint) ?>/admin.css">
</head>
<body class="full" data-csrf="<?= $e($csrf) ?>" data-self="<?= $e($self) ?>"<?php if ($t->js()): ?> data-i18n="<?= $e(json_encode($t->js(), JSON_UNESCAPED_UNICODE)) ?>"<?php endif ?>>
<?= $content ?>
<script src="<?= $e($endpoint) ?>/admin.js" defer></script>
<?php foreach (Lou\Admin\Scripts::for($content) as $script): ?><script src="<?= $e($endpoint) ?>/<?= $e($script) ?>" defer></script>
<?php endforeach ?>
</body>
</html>
