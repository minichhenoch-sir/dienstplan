<?php
/** @var array $_ – schlichtes Blatt „Wer dient?“ (Hochformat A5/A4) */
$w = $_['paper'] === 'A5' ? 148 : 210;
$m = $_['two'] ? 9 : ($_['paper'] === 'A5' ? 10 : 15);
?>
<style>@page { size: <?php p($_['paper']); ?> portrait; margin: <?php p((string)$m); ?>mm; } #dp-print .dp-sheet-paper { max-width: <?php p((string)$w); ?>mm !important; }</style>
<div id="dp-print" class="paper-<?php p(strtolower($_['paper'])); ?> is-cast<?php p($_['two'] ? ' is-two' : ($_['fit'] ? ' is-fit' : '')); ?>" data-margin="<?php p((string)$m); ?>" data-ph="<?php p($_['paper'] === 'A5' ? '210' : '297'); ?>" data-pw="<?php p((string)$w); ?>" data-back="<?php p($_['backUrl']); ?>" data-app="<?php p($_['appUrl']); ?>">
	<nav class="dp-print-bar">
		<button type="button" id="dp-print-back" class="dp-pb-back" aria-label="Zurück zum Dienstplan">
			<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M15.4 7.4 14 6l-6 6 6 6 1.4-1.4L10.8 12z"/></svg>
			<span>Zurück</span>
		</button>
		<div class="dp-pb-paper">
			<label><span>Von</span><input type="date" data-param="from" value="<?php p($_['from']); ?>"></label>
			<label><span>bis</span><input type="date" data-param="to" value="<?php p($_['to']); ?>"></label>
			<?php if ($_['allGroups']): ?><label><span>Gruppe</span><select data-param="group"><option value="0">alle</option><?php foreach ($_['allGroups'] as $g): ?><option value="<?php p((string)$g['id']); ?>" <?php if ($_['only'] === $g['id']) { print_unescaped('selected'); } ?>><?php p($g['name']); ?></option><?php endforeach; ?></select></label><?php endif; ?>
			<label><span>Papier</span><select data-param="paper" data-store="dienstplan:printCastPaper" <?php if ($_['two']) { print_unescaped('disabled'); } ?>><?php foreach (['A4', 'A5'] as $x): ?><option value="<?php p($x); ?>" <?php if ($_['paper'] === $x) { print_unescaped('selected'); } ?>><?php p($x); ?></option><?php endforeach; ?></select></label>
		</div>
		<div class="dp-pb-opts">
			<label title="Den Plan zweimal untereinander auf ein A4-Blatt drucken – in der Mitte durchschneiden"><input type="checkbox" data-param="two" <?php if ($_['two']) { print_unescaped('checked'); } ?>> 2× auf A4</label>
			<label><input type="checkbox" data-param="time" <?php if ($_['time']) { print_unescaped('checked'); } ?>> Uhrzeit</label>
			<label title="Schrift und Zeilen so weit verkleinern, dass alles auf ein Blatt passt"><input type="checkbox" data-param="fit" <?php if ($_['fit'] || $_['two']) { print_unescaped('checked'); } ?> <?php if ($_['two']) { print_unescaped('disabled'); } ?>> Alles auf ein Blatt</label>
			<label title="Kennzeichnen, welche Gruppe an dem Termin ein Programm hat"><input type="checkbox" data-param="program" <?php if ($_['program']) { print_unescaped('checked'); } ?>> Programm</label>
			<label><input type="checkbox" data-param="special" <?php if ($_['special']) { print_unescaped('checked'); } ?>> Sonderveranstaltungen</label>
			<label title="Auch regelmäßige Termine zeigen, bei denen nie jemand eingetragen ist (z. B. Proben) oder die laut Druck-Regeln ausgeblendet sind"><input type="checkbox" data-param="all" <?php if ($_['all']) { print_unescaped('checked'); } ?>> Alle Termine</label>
			<label title="Die Dirigenten bzw. Leitung nennen"><input type="checkbox" data-param="names" <?php if ($_['names']) { print_unescaped('checked'); } ?>> <?php p($_['only'] ? 'Leitung' : 'Namen statt X'); ?></label>
		</div>
		<button type="button" id="dp-print-btn" class="dp-pb-print">
			<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M7 3h10v4H7V3zm-2 6h14a2 2 0 0 1 2 2v6h-4v4H7v-4H3v-6a2 2 0 0 1 2-2zm4 7v3h6v-3H9zm9-4a1 1 0 1 0 0 2 1 1 0 0 0 0-2z"/></svg>
			<span>Drucken / PDF</span>
		</button>
	</nav>
	<p class="dp-two-hint" id="dp-two-hint" hidden>Der Plan ist zu lang, um zweimal auf ein A4-Blatt zu passen – er wird einmal gedruckt. Wähle einen kürzeren Zeitraum, dann passt es.</p>
	<p class="dp-two-hint" id="dp-fit-hint" hidden>Der Plan ist auch mit kleinster Schrift zu lang für ein Blatt und geht über mehrere. Ein kürzerer Zeitraum hilft.</p>
	<div class="dp-sheet-paper">
	<?php for ($copy = 0; $copy < ($_['two'] ? 2 : 1); $copy++): ?>
	<div class="dp-half"><div class="dp-half-in">
		<h1 class="dp-cast-title" contenteditable="plaintext-only" spellcheck="false" title="Antippen zum Ändern (nur für diesen Druck)"><?php p($_['title']); ?></h1>
		<?php if (!$_['rows']): ?>
			<p class="dp-print-empty"><?php p($_['only'] ? 'Diese Gruppe ist im Zeitraum noch nirgends eingetragen.' : 'Keine Veranstaltungen in diesem Zeitraum.'); ?></p>
		<?php else: ?>
		<table class="dp-castgrid<?php p(count($_['groups']) > 9 ? ' many2' : (count($_['groups']) > 6 ? ' many1' : '')); ?>">
			<thead><tr><th class="d">Datum</th><th class="t">Veranstaltung</th><?php foreach ($_['groups'] as $g): ?><th class="g"><?php p($g); ?></th><?php endforeach; ?><?php if ($_['only']) { ?><th class="h">Hinweis</th><?php } ?></tr></thead>
			<tbody>
			<?php foreach ($_['rows'] as $r): ?>
				<tr<?php if ($r['newMonth']) { print_unescaped(' class="new-month"'); } ?>>
					<td class="d"><?php p($r['day']); ?><?php if ($r['time'] !== '') { ?> <span><?php p($r['time']); ?></span><?php } ?></td>
					<?php if ($r['line']): ?>
						<td class="x" colspan="<?php p((string)(1 + count($_['groups']) + ($_['only'] ? 1 : 0))); ?>"><?php p($r['title'] . ($r['text'] !== '' ? ' – ' . $r['text'] : '')); ?></td>
					<?php else: ?>
						<td class="t"><?php p($r['title']); ?><?php if ($r['text'] !== '' && !$r['span'] && !$_['only']) { ?><small><?php p($r['text']); ?></small><?php } ?></td>
						<?php foreach ($r['cells'] as $c): ?><td class="g<?php p($c !== '' && $c !== 'X' && $c !== 'X (P)' ? ' nm' : ''); ?>"><?php p($c); ?></td><?php endforeach; ?>
						<?php if ($_['only']) { ?><td class="h"><?php p($r['text']); ?></td><?php } ?>
						<?php if ($r['span']): ?><td class="x" colspan="<?php p((string)$r['span']); ?>"><?php p($r['text']); ?></td><?php endif; ?>
					<?php endif; ?>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ($_['legend']): ?><p class="dp-cast-legend">(P) = mit Programm</p><?php endif; ?>
		<?php endif; ?>
	</div></div>
	<?php endfor; ?>
	</div>
</div>
