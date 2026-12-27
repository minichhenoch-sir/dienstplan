<?php
/** @var array $_ – schlichtes Blatt „Wer dient?“ (Hochformat A5/A4) */
$w = $_['paper'] === 'A5' ? 148 : 210;
$m = $_['paper'] === 'A5' ? 10 : 15;
?>
<style>@page { size: <?php p($_['paper']); ?> portrait; margin: <?php p((string)$m); ?>mm; } #dp-print .dp-sheet-paper { max-width: <?php p((string)$w); ?>mm !important; }</style>
<div id="dp-print" class="paper-<?php p(strtolower($_['paper'])); ?> is-cast" data-back="<?php p($_['backUrl']); ?>" data-app="<?php p($_['appUrl']); ?>">
	<nav class="dp-print-bar">
		<button type="button" id="dp-print-back" class="dp-pb-back" aria-label="Zurück zum Dienstplan">
			<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M15.4 7.4 14 6l-6 6 6 6 1.4-1.4L10.8 12z"/></svg>
			<span>Zurück</span>
		</button>
		<div class="dp-pb-paper">
			<label><span>Von</span><input type="date" data-param="from" value="<?php p($_['from']); ?>"></label>
			<label><span>bis</span><input type="date" data-param="to" value="<?php p($_['to']); ?>"></label>
			<label><span>Papier</span><select data-param="paper" data-store="dienstplan:printCastPaper"><?php foreach (['A4', 'A5'] as $x): ?><option value="<?php p($x); ?>" <?php if ($_['paper'] === $x) { print_unescaped('selected'); } ?>><?php p($x); ?></option><?php endforeach; ?></select></label>
		</div>
		<div class="dp-pb-opts">
			<label><input type="checkbox" data-param="special" <?php if ($_['special']) { print_unescaped('checked'); } ?>> Sonderveranstaltungen</label>
			<label title="Auch regelmäßige Termine zeigen, bei denen nie jemand eingetragen ist (z. B. Proben)"><input type="checkbox" data-param="all" <?php if ($_['all']) { print_unescaped('checked'); } ?>> Alle Termine</label>
			<label title="Statt X die Dirigenten bzw. Leitung nennen"><input type="checkbox" data-param="names" <?php if ($_['names']) { print_unescaped('checked'); } ?>> Namen statt X</label>
		</div>
		<button type="button" id="dp-print-btn" class="dp-pb-print">
			<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M7 3h10v4H7V3zm-2 6h14a2 2 0 0 1 2 2v6h-4v4H7v-4H3v-6a2 2 0 0 1 2-2zm4 7v3h6v-3H9zm9-4a1 1 0 1 0 0 2 1 1 0 0 0 0-2z"/></svg>
			<span>Drucken / PDF</span>
		</button>
	</nav>
	<div class="dp-sheet-paper">
		<h1 class="dp-cast-title" contenteditable="plaintext-only" spellcheck="false" title="Antippen zum Ändern (nur für diesen Druck)"><?php p($_['title']); ?></h1>
		<?php if (!$_['rows']): ?>
			<p class="dp-print-empty">Keine Veranstaltungen in diesem Zeitraum.</p>
		<?php else: ?>
		<table class="dp-castgrid<?php p(count($_['groups']) > 9 ? ' many2' : (count($_['groups']) > 6 ? ' many1' : '')); ?>">
			<thead><tr><th class="d">Datum</th><th class="t">Veranstaltung</th><?php foreach ($_['groups'] as $g): ?><th class="g"><?php p($g); ?></th><?php endforeach; ?></tr></thead>
			<tbody>
			<?php foreach ($_['rows'] as $r): ?>
				<tr<?php if ($r['newMonth']) { print_unescaped(' class="new-month"'); } ?>>
					<td class="d"><?php p($r['day']); ?></td>
					<?php if ($r['line']): ?>
						<td class="x" colspan="<?php p((string)(1 + count($_['groups']))); ?>"><?php p($r['title'] . ($r['text'] !== '' ? ' – ' . $r['text'] : '')); ?></td>
					<?php else: ?>
						<td class="t"><?php p($r['title']); ?><?php if ($r['text'] !== '' && !$r['span']) { ?><small><?php p($r['text']); ?></small><?php } ?></td>
						<?php foreach ($r['cells'] as $c): ?><td class="g<?php p($c !== '' && $c !== 'X' ? ' nm' : ''); ?>"><?php p($c); ?></td><?php endforeach; ?>
						<?php if ($r['span']): ?><td class="x" colspan="<?php p((string)$r['span']); ?>"><?php p($r['text']); ?></td><?php endif; ?>
					<?php endif; ?>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php endif; ?>
	</div>
</div>
