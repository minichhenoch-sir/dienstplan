<?php
/** @var array $_ */
\OCP\Util::addStyle('dienstplan', 'app');
\OCP\Util::addScript('dienstplan', 'app');
$p = $_['p'];
?>
<div id="dienstplan" class="dp-embedded" data-boot="<?php p(json_encode($p)); ?>"
	style="--dp-accent: var(--color-primary-element, <?php p($p['primary']); ?>); --dp-accent-text: var(--color-primary-element-text, <?php p($p['primaryText']); ?>);">
	<div class="dp-loading">Wird geladen …</div>
</div>
