<?php
/** @var array $_ */
$cols = $_['columns'];
$nCols = 2 + array_sum(array_map(fn ($c) => count($c['positions']), $cols));
$multi = (bool)array_filter($cols, fn ($c) => count($c['positions']) > 1 || $c['positions'][0]['label'] !== '');
$layouts = ['table' => 'Tabelle', 'weeks' => 'Wochen', 'calendar' => 'Kalender', 'people' => 'Je Person', 'cast' => 'Wer dient?'];
$names = function (array $cells): string {
    return implode(', ', array_map(fn ($c) => $c['name'] ?? 'offen', $cells));
};
?>
<?php
$land = $_['orient'] === 'landscape' || ($_['orient'] === 'auto' && (($_['wide'] && $_['layout'] === 'table') || in_array($_['layout'], ['calendar', 'weeks'], true)));
$dims = ['A3' => [297, 420], 'A4' => [210, 297], 'A5' => [148, 210]][$_['paper']];
$pw = $land ? $dims[1] : $dims[0];
$margin = ['A3' => 15, 'A4' => 12, 'A5' => 9][$_['paper']] + ($_['layout'] === 'people' ? 3 : 0);
?>
<style>@page { size: <?php p($_['paper'] . ' ' . ($land ? 'landscape' : 'portrait')); ?>; margin: <?php p((string)$margin); ?>mm; } #dp-print .dp-sheet-paper { max-width: <?php p((string)$pw); ?>mm !important; }</style>
<div id="dp-print" data-pw="<?php p((string)$pw); ?>" data-ph="<?php p((string)($land ? $dims[0] : $dims[1])); ?>" data-margin="<?php p((string)$margin); ?>" class="paper-<?php p(strtolower($_['paper'])); ?> is-<?php p($_['layout']); ?><?php p($_['wide'] && $_['layout'] === 'table' ? ' is-wide' : ''); ?>" data-back="<?php p($_['backUrl']); ?>" data-app="<?php p($_['appUrl']); ?>">
	<nav class="dp-print-bar">
		<button type="button" id="dp-print-back" class="dp-pb-back" aria-label="Zurück zum Dienstplan">
			<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M15.4 7.4 14 6l-6 6 6 6 1.4-1.4L10.8 12z"/></svg>
			<span>Zurück</span>
		</button>
		<div class="dp-pb-seg" role="tablist" aria-label="Ansicht">
			<?php foreach ($layouts as $k => $l): ?>
				<button type="button" data-layout="<?php p($k); ?>" class="<?php p($_['layout'] === $k ? 'is-active' : ''); ?>" role="tab" aria-selected="<?php p($_['layout'] === $k ? 'true' : 'false'); ?>"><?php p($l); ?></button>
			<?php endforeach; ?>
		</div>
		<div class="dp-pb-paper">
			<label><span>Papier</span><select id="dp-print-paper"><?php foreach (['A5', 'A4', 'A3'] as $x): ?><option value="<?php p($x); ?>" <?php if ($_['paper'] === $x) { print_unescaped('selected'); } ?>><?php p($x); ?></option><?php endforeach; ?></select></label>
			<label><span>Format</span><select id="dp-print-orient"><?php foreach (['auto' => 'automatisch (' . ($land ? 'quer' : 'hoch') . ')', 'portrait' => 'hoch', 'landscape' => 'quer'] as $k => $x): ?><option value="<?php p($k); ?>" <?php if ($_['orient'] === $k) { print_unescaped('selected'); } ?>><?php p($_['orient'] === 'auto' || $k !== 'auto' ? $x : 'automatisch'); ?></option><?php endforeach; ?></select></label>
		</div>
		<?php if (count($_['allServices']) > 1): ?>
		<div class="dp-pb-svcs" id="dp-print-svcs" title="Welche Dienste gedruckt werden">
			<span>Dienste</span>
			<?php foreach ($_['allServices'] as $s): $on = !$_['sel'] || in_array($s['id'], $_['sel'], true); ?>
				<label class="<?php p($on ? 'is-on' : ''); ?>" style="--svc: <?php p($s['color']); ?>"><input type="checkbox" value="<?php p((string)$s['id']); ?>" <?php if ($on) { print_unescaped('checked'); } ?>><i></i><?php p($s['name']); ?></label>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>
		<?php $multiPos = array_filter($_['allServices'], fn ($s) => count($s['positions']) > 1); if ($multiPos): ?>
		<div class="dp-pb-svcs dp-pb-pos" id="dp-print-pos" title="Nur bestimmte Plätze drucken">
			<span>Plätze</span>
			<?php foreach ($multiPos as $s): $ps = $_['posSel'][$s['id']] ?? null; $svcOn = !$_['sel'] || in_array($s['id'], $_['sel'], true); ?>
				<?php foreach ($s['positions'] as $pk): $pn = $pk['name']; $on = $svcOn && ($ps === null || in_array($pk['slots'][0], $ps, true)); ?>
					<label class="<?php p($on ? 'is-on' : ''); ?>" style="--svc: <?php p($pk['color']); ?>" title="<?php p($s['name'] . ' · ' . $pn); ?>"><input type="checkbox" value="<?php p(implode(',', array_map(fn ($q) => $s['id'] . ':' . $q, $pk['slots']))); ?>" data-sid="<?php p((string)$s['id']); ?>" <?php if ($on) { print_unescaped('checked'); } ?>><i></i><?php p($pn); ?></label>
				<?php endforeach; ?>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>
		<div class="dp-pb-opts" id="dp-print-opts">
			<label title="Eigene Dienste hervorheben"><input type="checkbox" data-opt="mark" <?php if ($_['mark']) { print_unescaped('checked'); } ?> <?php if ($_['each']) { print_unescaped('disabled'); } ?>> Eigene markieren</label>
			<label title="Den Plan für jede eingeteilte Person einzeln drucken – jeweils mit ihr markiert"><input type="checkbox" data-opt="each" <?php if ($_['each']) { print_unescaped('checked'); } ?>> Für jede Person<?php if ($_['each']) { p(' (' . count($_['copies']) . ')'); } ?></label>
		</div>
		<button type="button" id="dp-print-btn" class="dp-pb-print">
			<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M7 3h10v4H7V3zm-2 6h14a2 2 0 0 1 2 2v6h-4v4H7v-4H3v-6a2 2 0 0 1 2-2zm4 7v3h6v-3H9zm9-4a1 1 0 1 0 0 2 1 1 0 0 0 0-2z"/></svg>
			<span>Drucken / PDF</span>
		</button>
	</nav>

	<?php foreach ($_['copies'] as $copy): $me = $copy['uid']; $isMe = fn ($c) => $me !== null && ($c['uid'] ?? null) === $me; ?>
	<div class="dp-sheet-paper<?php p($_['each'] ? ' is-copy' : ''); ?>">
	<header class="dp-print-head<?php p($_['layout'] === 'table' && $_['count'] ? ' has-thead' : ''); ?>">
		<h1><?php p($_['title']); ?><?php if ($copy['label']) { p(' – ' . $copy['label']); } ?></h1>
		<div class="dp-meta"><?php p($_['period']); ?> · Stand <?php p($_['stand']); ?><?php if ($_['drafts']) { print_unescaped(' · <span class="dp-draft-note">kursiv = Entwurf</span>'); } ?></div>
	</header>

	<?php if (!$_['count']): ?>
		<p class="dp-print-empty">Keine Termine in diesem Zeitraum.</p>

	<?php elseif ($_['layout'] === 'table'): ?>
		<table class="dp-grid">
			<thead>
				<tr class="h-title"><th colspan="<?php p((string)$nCols); ?>"><span class="tt"><?php p($_['title']); ?><?php if ($copy['label']) { p(' – ' . $copy['label']); } ?> · <?php p($_['period']); ?></span><span class="ts">Stand <?php p($_['stand']); ?><?php if ($_['drafts']) { p(' · kursiv = Entwurf'); } ?></span></th></tr>
				<tr class="h-svc">
					<th class="c-day" rowspan="<?php p($multi ? '2' : '1'); ?>">Datum</th>
					<th class="c-title" rowspan="<?php p($multi ? '2' : '1'); ?>">Termin</th>
					<?php foreach ($cols as $c): ?>
						<th class="c-svc" colspan="<?php p((string)count($c['positions'])); ?>" style="--svc: <?php p($c['color']); ?>"><?php p($c['name']); ?></th>
					<?php endforeach; ?>
				</tr>
				<?php if ($multi): ?>
					<tr class="h-pos">
						<?php foreach ($cols as $c): foreach ($c['positions'] as $i => $pp): ?>
							<th class="c-pos<?php p($i === 0 ? ' first' : ''); ?>" style="--pc: <?php p($pp['color']); ?>"><?php p($pp['label']); ?></th>
						<?php endforeach; endforeach; ?>
					</tr>
				<?php endif; ?>
			</thead>
			<?php $month = ''; foreach ($_['weeks'] as $w): ?>
				<tbody class="wk<?php p(count($w['rows']) > 6 ? ' wk-long' : ''); ?>">
					<?php if ($w['month'] !== $month): $month = $w['month']; ?>
						<tr class="r-month"><th colspan="<?php p((string)$nCols); ?>"><?php p($month); ?></th></tr>
					<?php endif; ?>
					<?php foreach ($w['rows'] as $r): ?>
						<tr class="r-ev<?php p(($r['week'] ? ' is-week' : '') . ($r['cancelled'] ? ' is-cancelled' : '')); ?>">
							<td class="c-day"><div class="dc"><?php if ($r['week']): ?><span class="kw"><?php p($r['kwLabel']); ?></span><?php else: ?><strong><?php p($r['day']); ?></strong> <span class="t"><?php p($r['time']); ?></span><?php if ($r['hol']) { ?><span class="hol"><?php p($r['hol']); ?></span><?php } ?><?php endif; ?></div></td>
							<td class="c-title"><?php p($r['title']); ?><?php if ($r['cancelled']) { print_unescaped(' <em class="flag">abgesagt</em>'); } ?><?php if ($r['note']) { ?><span class="note"><?php p($r['note']); ?></span><?php } ?></td>
							<?php foreach ($cols as $c): $x = $r['svc'][$c['id']] ?? null; foreach ($c['positions'] as $i => $pp): ?>
								<?php if (!$x): ?>
									<td class="c-pos na<?php p($i === 0 ? ' first' : ''); ?>"></td>
								<?php elseif (count($pp['slots']) > 1): ?>
									<td class="c-pos many<?php p(($i === 0 ? ' first' : '') . ($x['draft'] ? ' draft' : '')); ?>"><?php foreach ($pp['slots'] as $k => $sp): $cell = $x['cells'][$sp]; if ($k) { p(', '); } ?><span class="<?php p(($isMe($cell) ? 'me' : '') . ($cell['name'] === null ? ' open' : '')); ?>"><?php p($cell['name'] ?? 'offen'); ?></span><?php endforeach; ?></td>
								<?php else: $cell = $x['cells'][$pp['slots'][0]]; ?>
									<td class="c-pos<?php p(($i === 0 ? ' first' : '') . ($x['draft'] ? ' draft' : '') . ($isMe($cell) ? ' me' : '') . ($cell['name'] === null ? ' open' : '')); ?>"><?php p($cell['name'] ?? 'offen'); ?></td>
								<?php endif; ?>
							<?php endforeach; endforeach; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			<?php endforeach; ?>
		</table>

	<?php elseif ($_['layout'] === 'weeks'): $mx = $_['matrix']; $cols = $mx['cols']; ?>
		<?php if (!$cols): ?>
			<p class="dp-print-empty">Die Ansicht „Wochen“ zeigt nur Dienste mit Einteilung je Woche (z. B. Schlüsseldienst, Ordner). Unter den gewählten Diensten ist keiner – für einzelne Termine „Tabelle“ oder „Kalender“ nutzen.</p>
		<?php endif; ?>
		<?php foreach ($cols ? $mx['chunks'] : [] as $wcols): ?>
			<section class="dp-weeks">
				<table class="dp-wgrid">
					<thead>
						<tr class="h-month"><th class="c-name"></th>
							<?php $prev = null; $span = 0; $months = []; foreach ($wcols as $wc) { if ($wc['month'] === $prev) { $months[count($months) - 1][1]++; } else { $months[] = [$wc['month'], 1]; $prev = $wc['month']; } } ?>
							<?php foreach ($months as [$mn, $n]): ?><th class="c-m" colspan="<?php p((string)$n); ?>"><?php p($mn); ?></th><?php endforeach; ?>
							<th class="c-sum"></th>
						</tr>
						<tr class="h-kw"><th class="c-name">Name</th>
							<?php foreach ($wcols as $wc): ?><th class="c-w"><b>KW <?php p((string)$wc['kw']); ?></b><span><?php p($wc['from']); ?></span></th><?php endforeach; ?>
							<th class="c-sum">Σ</th>
						</tr>
					</thead>
					<tbody>
					<?php $lastGrp = false; foreach ($mx['people'] as $pr): ?>
						<?php if (count($cols) > 1 && $pr['grp'] !== $lastGrp): $lastGrp = $pr['grp']; $gc = current(array_filter($cols, fn ($c) => $c['id'] === $pr['grp'])); ?>
							<tr class="r-grp"><th colspan="<?php p((string)(count($wcols) + 2)); ?>" style="--svc: <?php p($gc ? $gc['color'] : '#9ca3af'); ?>"><?php p($gc ? $gc['name'] : 'Sonstige'); ?></th></tr>
						<?php endif; ?>
						<tr class="<?php p($isMe($pr) ? 'is-me' : ''); ?>"><th class="c-name"><?php p($pr['name']); ?></th>
							<?php foreach ($wcols as $key => $wc): $cs = $pr['cells'][$key] ?? []; ?>
								<td class="c-w<?php p(count($cs) === 1 ? ' one' : ''); ?>" <?php if (count($cs) === 1) { $only = array_key_first($cs); print_unescaped('style="--svc: ' . \OCP\Util::sanitizeHTML($mx['slots'][$only]['color']) . '"'); } ?>>
									<?php foreach ($cs as $key => $x): $si = $mx['slots'][$key]; ?>
										<span class="mk<?php p($x['draft'] ? ' draft' : ''); ?>" style="--svc: <?php p($si['color']); ?>" title="<?php p($si['title']); ?>"><?php p($si['abbr']); ?></span>
									<?php endforeach; ?>
								</td>
							<?php endforeach; ?>
							<td class="c-sum"><?php p((string)array_sum(array_map(fn ($k) => count($pr['cells'][$k] ?? []), array_keys($wcols)))); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</section>
		<?php endforeach; ?>
		<div class="dp-cal-legend dp-w-legend"<?php if (!$cols) { print_unescaped(' hidden'); } ?>><?php foreach ($mx['slots'] as $si): ?><span class="lg" style="--svc: <?php p($si['color']); ?>"><i><?php p($si['abbr']); ?></i> <?php p($si['title']); ?></span><?php endforeach; ?><span class="lg-n">gestrichelt = Entwurf · Σ = Wochen je Person</span></div>

	<?php elseif ($_['layout'] === 'calendar'): ?>
		<?php foreach ($_['calendar'] as $m): ?>
			<section class="dp-cal-month">
				<?php
					// Wochentage ohne Termine schmal, die übrigen teilen sich den Platz
					$busy = array_fill(0, 7, false);
					foreach ($m['weeks'] as $wk) {
						foreach ($wk['days'] as $i => $d) {
							if (!$d['out'] && $d['items']) {
								$busy[$i] = true;
							}
						}
					}
					$nb = count(array_filter($busy));
					$narrow = ($nb === 0 || $nb === 7) ? 100 / 7 : 6.5;
					$wide = ($nb === 0 || $nb === 7) ? 100 / 7 : (100 - (7 - $nb) * $narrow) / $nb;
				?>
				<table class="dp-calgrid">
					<colgroup><?php foreach ($busy as $bz) { ?><col style="width: <?php p(number_format($bz ? $wide : $narrow, 2, '.', '')); ?>%"><?php } ?></colgroup>
					<thead><tr class="h-title"><th colspan="7"><h2><?php p($m['title']); ?></h2></th></tr><tr><th>Mo</th><th>Di</th><th>Mi</th><th>Do</th><th>Fr</th><th>Sa</th><th>So</th></tr></thead>
					<tbody>
					<?php foreach ($m['weeks'] as $wk): ?>
						<?php foreach ($wk['weekItems'] as $r): ?>
							<tr class="r-week"><td colspan="7"><span class="wk-t"><?php p($r['title']); ?></span>
								<?php foreach ($r['svc'] as $sid => $x): $c = current(array_filter($cols, fn ($c) => $c['id'] === $sid)); ?>
									<span class="ln<?php p($x['draft'] ? ' draft' : ''); ?>" style="--svc: <?php p($c['color']); ?>"><b><?php p($c['name']); ?>:</b> <?php $k = 0; foreach ($x['cells'] as $cell): if ($k++) { p(', '); } ?><span class="<?php p(($isMe($cell) ? 'me' : '') . ($cell['name'] === null ? ' open' : '') . (count($c['positions']) > 1 ? ' pc' : '')); ?>" style="--pc: <?php p($cell['color']); ?>"><?php p($cell['name'] ?? 'offen'); ?></span><?php endforeach; ?></span>
								<?php endforeach; ?>
							</td></tr>
						<?php endforeach; ?>
						<tr class="r-days<?php p(array_filter($wk['days'], fn ($d) => !$d['out'] && $d['items']) ? '' : ' is-empty'); ?>">
						<?php foreach ($wk['days'] as $d): ?>
							<td class="<?php p(($d['out'] ? 'out' : '') . (!$d['out'] && $d['hol'] ? ' is-hol' : '') . (!$d['out'] && $d['fer'] ? ' is-fer' : '')); ?>"><div class="n"><?php p((string)$d['n']); ?><?php if (!$d['out'] && $d['hol']) { ?> <span class="hol"><?php p($d['hol']); ?></span><?php } ?></div>
								<?php if (!$d['out']): foreach ($d['items'] as $r): ?>
									<div class="it<?php p($r['cancelled'] ? ' is-cancelled' : ''); ?>"><div class="it-h"><span class="t"><?php p($r['time']); ?></span> <?php p($r['title']); ?></div>
										<?php foreach ($r['svc'] as $sid => $x): $c = current(array_filter($cols, fn ($c) => $c['id'] === $sid)); ?>
											<div class="ln<?php p($x['draft'] ? ' draft' : ''); ?>" style="--svc: <?php p($c['color']); ?>"><?php foreach ($x['cells'] as $pos => $cell): ?><span class="<?php p(($isMe($cell) ? 'me' : '') . ($cell['name'] === null ? ' open' : '') . (count($c['positions']) > 1 ? ' pc' : '')); ?>" style="--pc: <?php p($cell['color']); ?>"><?php p($cell['name'] ?? 'offen'); ?></span><?php endforeach; ?></div>
										<?php endforeach; ?>
									</div>
								<?php endforeach; endif; ?>
							</td>
						<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<div class="dp-cal-legend"><?php if ($_['holState']) { ?><span class="lg-hol">Feiertag</span><span class="lg-fer">Ferien (<?php p($_['holState']); ?>)</span><?php } ?><?php foreach ($cols as $c): ?><span style="--svc: <?php p($c['color']); ?>"><?php p($c['name']); ?><?php if (count($c['positions']) > 1): ?> (<?php $k = 0; foreach ($c['positions'] as $pp): if ($k++) { p(', '); } ?><span class="pc" style="--pc: <?php p($pp['color']); ?>"><?php p($pp['label']); ?></span><?php endforeach; ?>)<?php endif; ?></span><?php endforeach; ?></div>
			</section>
		<?php endforeach; ?>

	<?php else: ?>
		<div class="dp-persons">
			<?php foreach ($_['perPerson'] as $who => $list): if ($_['each'] && ($_['personUid'][$who] ?? null) !== $me) { continue; } ?>
				<section class="dp-person">
					<h2><?php p($who); ?> <span class="count"><?php p((string)count($list)); ?></span></h2>
					<table>
						<?php foreach ($list as $l): ?>
							<tr class="<?php p($l['draft'] ? 'draft' : ''); ?>"><td class="d"><?php p($l['day']); ?><?php if ($l['time']) { ?> <span class="t"><?php p($l['time']); ?></span><?php } ?></td><td class="w"><span class="s" style="--svc: <?php p($l['color']); ?>"><?php p($l['slot']); ?></span> <span class="ti"><?php p($l['title']); ?></span></td></tr>
						<?php endforeach; ?>
					</table>
				</section>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
	</div>
	<?php endforeach; ?>
</div>
