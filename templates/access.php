<?php
/** @var array $_ */
$mode = $_['mode'];
?><!DOCTYPE html>
<html lang="de">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
	<meta name="theme-color" content="<?php p($_['primary']); ?>">
	<meta name="robots" content="noindex">
	<meta name="apple-mobile-web-app-capable" content="yes">
	<meta name="mobile-web-app-capable" content="yes">
	<meta name="apple-mobile-web-app-title" content="Dienstplan">
	<title><?php p($mode === 'invite' ? 'Dienstplan – Passwort festlegen' : 'Dienstplan – Anmelden'); ?></title>
	<link rel="manifest" href="<?php p($_['manifest']); ?>">
	<link rel="apple-touch-icon" href="<?php p($_['icon']); ?>">
	<link rel="stylesheet" href="<?php p($_['css']); ?>">
</head>
<body class="dp-body">
<div id="dienstplan" class="dp-standalone" style="--dp-accent: <?php p($_['primary']); ?>; --dp-accent-text: <?php p($_['primaryText']); ?>;">
	<main class="dp-access">
		<div class="dp-access-head">
			<img src="<?php p($_['icon']); ?>" alt="" width="56" height="56">
			<h1>Dienstplan</h1>
		</div>
<?php if ($mode === 'expired'): ?>
		<p>Dieser Einladungslink ist ungültig oder abgelaufen. Bitte frag deinen Verantwortlichen nach einem neuen Link.</p>
		<p><a class="dp-btn is-primary" href="<?php p($_['loginUrl']); ?>">Zur Anmeldung</a></p>
<?php elseif ($mode === 'invite'): ?>
		<p>Hallo <?php p($_['name']); ?>, leg hier dein Passwort für den Dienstplan fest.</p>
		<form method="post" action="<?php p($_['action']); ?>" class="dp-access-form">
			<input type="hidden" name="requesttoken" value="<?php p($_['token']); ?>">
			<label class="dp-field"><span>Benutzername</span><input type="text" value="<?php p($_['login']); ?>" readonly autocomplete="username"></label>
			<label class="dp-field"><span>Neues Passwort (mindestens 8 Zeichen)</span><input type="password" name="password" required minlength="8" autocomplete="new-password" autofocus></label>
			<label class="dp-field"><span>Passwort wiederholen</span><input type="password" name="password2" required minlength="8" autocomplete="new-password"></label>
			<label class="dp-switch"><input type="checkbox" name="remember" value="1" checked><span>Auf diesem Gerät angemeldet bleiben</span></label>
<?php if ($_['error'] !== ''): ?>
			<p class="dp-warn-text" role="alert"><?php p($_['error']); ?></p>
<?php endif; ?>
			<button type="submit" class="dp-btn is-primary">Passwort speichern und anmelden</button>
		</form>
<?php else: ?>
		<form method="post" action="<?php p($_['action']); ?>" class="dp-access-form">
			<input type="hidden" name="requesttoken" value="<?php p($_['token']); ?>">
			<label class="dp-field"><span>Benutzername</span><input type="text" name="user" value="<?php p($_['login']); ?>" required autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" autofocus></label>
			<label class="dp-field"><span>Passwort</span><input type="password" name="password" required autocomplete="current-password"></label>
			<label class="dp-switch"><input type="checkbox" name="remember" value="1" checked><span>Angemeldet bleiben</span></label>
<?php if ($_['error'] !== ''): ?>
			<p class="dp-warn-text" role="alert"><?php p($_['error']); ?></p>
<?php endif; ?>
			<button type="submit" class="dp-btn is-primary">Anmelden</button>
		</form>
		<p class="dp-hint">Den Zugang bekommst du von deinem Verantwortlichen. Passwort vergessen? Bitte ihn um einen neuen Einladungslink.</p>
		<p class="dp-hint"><a href="<?php p($_['ncLogin']); ?>">Mit Nextcloud-Konto anmelden</a></p>
<?php endif; ?>
	</main>
</div>
</body>
</html>
