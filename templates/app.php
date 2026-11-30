<?php
/** @var array $_ */
$p = $_['p'];
?><!DOCTYPE html>
<html lang="de">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
	<meta name="theme-color" content="<?php p($p['primary']); ?>">
	<meta name="apple-mobile-web-app-capable" content="yes">
	<meta name="mobile-web-app-capable" content="yes">
	<meta name="apple-mobile-web-app-title" content="Dienstplan">
	<title>Dienstplan</title>
	<link rel="manifest" href="<?php p($p['manifestUrl']); ?>">
	<link rel="apple-touch-icon" href="<?php p($p['icon']); ?>">
	<link rel="icon" type="image/png" href="<?php p($p['icon192']); ?>">
<?php foreach ($_['themeCss'] ?? [] as $l): ?>
	<link rel="stylesheet" href="<?php p($l['href']); ?>"<?php if ($l['media']) { ?> media="<?php p($l['media']); ?>"<?php } ?>>
<?php endforeach; ?>
	<link rel="stylesheet" href="<?php p($p['css']); ?>">
</head>
<body class="dp-body"<?php if (!empty($_['themes'])) { ?> data-themes="<?php p(implode(',', $_['themes'])); ?>"<?php foreach ($_['themes'] as $t) { ?> data-theme-<?php p(preg_replace('/[^a-z0-9-]/', '', $t)); ?><?php } } ?>>
	<div id="dienstplan" class="dp-standalone" data-boot="<?php p(json_encode($p)); ?>"
		style="--dp-accent: <?php p($p['primary']); ?>; --dp-accent-text: <?php p($p['primaryText']); ?>;">
		<div class="dp-loading">Wird geladen …</div>
	</div>
	<script src="<?php p($p['js']); ?>" nonce="<?php p($_['nonce']); ?>" defer></script>
</body>
</html>
