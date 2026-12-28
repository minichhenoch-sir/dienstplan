(function () {
	'use strict'
	document.addEventListener('DOMContentLoaded', () => {
		const root = document.getElementById('dp-print')
		if (!root) return
		const q = new URLSearchParams(window.location.search)
		const btn = document.getElementById('dp-print-btn')
		if (btn) btn.addEventListener('click', () => window.print())
		const back = document.getElementById('dp-print-back')
		if (back) {
			back.addEventListener('click', () => {
				// aus der App im selben Fenster geöffnet → einfach zurück; sonst zur App/Seite
				if (q.get('ret') === '1' && window.history.length > 1) { window.history.back(); return }
				window.location.href = q.get('back') === 'app' ? root.dataset.app : root.dataset.back
			})
		}
		// zweimal untereinander: so eng setzen, dass der Plan in eine Hälfte passt – geht das nicht, nur einmal drucken
		if (root.classList.contains('is-two')) {
			const halves = [...root.querySelectorAll('.dp-half')], inner = halves.map((x) => x.firstElementChild)
			const fits = () => halves.every((x, i) => inner[i].getBoundingClientRect().bottom <= x.getBoundingClientRect().bottom - parseFloat(getComputedStyle(x).paddingBottom) - 4)
			// erst die Zeilen enger, dann die Schrift kleiner (mindestens rund 7 pt)
			let pad = 5, fs = 13.5
			const set = () => { root.style.setProperty('--cp', pad + 'px'); root.style.setProperty('--cf', fs + 'px') }
			set()
			while (!fits() && (pad > 0.5 || fs > 9.1)) { if (pad > 2 || (fs <= 11 && pad > 0.5)) pad = Math.max(0.5, pad - 1); else fs = Math.round((fs - 0.3) * 10) / 10; set() }
			if (!fits()) {
				root.style.removeProperty('--cp'); root.style.removeProperty('--cf')
				halves[1].remove()
				root.classList.remove('is-two')
				document.getElementById('dp-two-hint').hidden = false
			}
		}
		// alles auf ein Blatt: gemessen wird in der Breite des Drucks
		if (root.classList.contains('is-fit')) {
			const sheet = root.querySelector('.dp-sheet-paper'), box = sheet.querySelector('.dp-half-in')
			const m = +root.dataset.margin, mm = 96 / 25.4, a5 = root.classList.contains('paper-a5'), z = a5 ? 0.8 : 1 // A5 wird mit zoom .8 gedruckt
			box.style.width = (+root.dataset.pw - 2 * m) / z + 'mm'
			const fits = () => box.getBoundingClientRect().height <= (+root.dataset.ph - 2 * m) * mm / z - 8
			if (!fits()) {
				let pad = a5 ? 3 : 5, fs = a5 ? 10.5 : 13.5
				const min = a5 ? 9.5 : 9
				const set = () => { root.style.setProperty('--cp', pad + 'px'); root.style.setProperty('--cf', fs + 'px') }
				root.classList.add('is-small')
				set()
				while (!fits() && (pad > 0.5 || fs > min)) { if (pad > 2 || (fs <= min + 1.5 && pad > 0.5)) pad = Math.max(0.5, pad - 0.5); else fs = Math.max(min, Math.round((fs - 0.3) * 10) / 10); set() }
				if (!fits()) {
					root.classList.remove('is-small')
					document.getElementById('dp-fit-hint').hidden = false
				}
			}
			box.style.width = ''
		}
		// geänderte Überschrift gilt für beide Hälften
		const heads = [...root.querySelectorAll('.dp-cast-title')]
		heads.forEach((x) => x.addEventListener('input', () => heads.forEach((y) => { if (y !== x) y.textContent = x.textContent })))
		// Blatt „Wer dient?“: Zeitraum, Papier und Haken
		root.querySelectorAll('[data-param]').forEach((el) => el.addEventListener('change', () => {
			const u = new URL(window.location.href)
			const v = el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value
			if (!v) return
			u.searchParams.set(el.dataset.param, v)
			// bis vor von: den anderen Wert mitziehen
			if (el.type === 'date' && u.searchParams.get('from') > u.searchParams.get('to')) u.searchParams.set(el.dataset.param === 'from' ? 'to' : 'from', v)
			if (['two', 'time', 'names', 'program', 'fit'].includes(el.dataset.param)) { try { localStorage.setItem('dienstplan:cast_' + el.dataset.param, v) } catch (e) { /* egal */ } }
			if (el.dataset.store) { try { localStorage.setItem(el.dataset.store, v) } catch (e) { /* egal */ } }
			window.location.replace(u.toString())
		}))
		// Papier und Format wechseln (gemerkt)
		const pick = (id, param, key) => {
			const el = document.getElementById(id)
			if (!el) return
			el.addEventListener('change', () => {
				const u = new URL(window.location.href)
				u.searchParams.set(param, el.value)
				try { localStorage.setItem(key, el.value) } catch (e) { /* egal */ }
				window.location.replace(u.toString())
			})
		}
		// Dienste und Plätze auswählen – gekoppelt: Dienst aus → seine Plätze aus, Dienst an → alle Plätze an;
		// Platz an → Dienst an, letzter Platz aus → Dienst aus. Alle angehakt = keine Einschränkung.
		const svcBox = document.getElementById('dp-print-svcs')
		const posBox = document.getElementById('dp-print-pos')
		const svcBoxes = () => svcBox ? [...svcBox.querySelectorAll('input[type=checkbox]')] : []
		const posBoxes = () => posBox ? [...posBox.querySelectorAll('input[type=checkbox]')] : []
		const svcOn = (sid) => { const b = svcBoxes().find((x) => x.value === String(sid)); return b ? b.checked : true }
		const commit = () => {
			const sb = svcBoxes()
			const on = sb.filter((b) => b.checked).map((b) => b.value)
			const pb = posBoxes()
			const val = pb.filter((b) => b.checked && svcOn(b.dataset.sid) && !pb.filter((x) => x.dataset.sid === b.dataset.sid).every((x) => x.checked)).map((b) => b.value).join(',')
			const u = new URL(window.location.href)
			u.searchParams.delete('service')
			if (sb.length) {
				if (on.length === sb.length) u.searchParams.delete('services'); else u.searchParams.set('services', on.join(','))
				try { localStorage.setItem('dienstplan:printServices', on.length === sb.length ? '' : on.join(',')) } catch (err) { /* egal */ }
			}
			if (val) u.searchParams.set('pos', val); else u.searchParams.delete('pos')
			try { localStorage.setItem('dienstplan:printPos', val) } catch (err) { /* egal */ }
			window.location.replace(u.toString())
		}
		if (svcBox) {
			svcBox.addEventListener('change', (e) => {
				if (!svcBoxes().some((b) => b.checked)) { e.target.checked = true; return }
				for (const b of posBoxes()) if (b.dataset.sid === e.target.value) b.checked = e.target.checked
				commit()
			})
		}
		if (posBox) {
			posBox.addEventListener('change', (e) => {
				const sid = e.target.dataset.sid
				const mine = posBoxes().filter((b) => b.dataset.sid === sid)
				const sb = svcBoxes().find((b) => b.value === sid)
				if (!mine.some((b) => b.checked)) {
					// letzter Platz aus → Dienst aus (nicht, wenn es der einzige gewählte Dienst ist)
					if (!sb || !svcBoxes().some((b) => b !== sb && b.checked)) { e.target.checked = true; return }
					sb.checked = false
					for (const b of mine) b.checked = true // beim Wiedereinschalten alle Plätze
				} else if (e.target.checked && sb && !sb.checked) {
					sb.checked = true // Platz an → Dienst an (nur dieser Platz)
					for (const b of mine) b.checked = b === e.target
				}
				commit()
			})
		}
		// Eigene markieren / für jede Person (gemerkt)
		const opts = document.getElementById('dp-print-opts')
		if (opts) {
			opts.addEventListener('change', (e) => {
				const k = e.target.dataset.opt
				if (!k) return
				const u = new URL(window.location.href)
				u.searchParams.set(k, e.target.checked ? '1' : '0')
				if (k === 'each' && e.target.checked) u.searchParams.delete('mine')
				try { localStorage.setItem(k === 'mark' ? 'dienstplan:printMark' : 'dienstplan:printEach', e.target.checked ? '1' : '0') } catch (err) { /* egal */ }
				window.location.replace(u.toString())
			})
		}
		// Bildschirm: Blatt so verkleinern, dass es ganz zu sehen ist (wie eine Druckvorschau)
		// Mehrere Blätter, wenn für jede Person einzeln gedruckt wird
		const sheets = [...root.querySelectorAll('.dp-sheet-paper')]
		let saved = null
		const fit = () => {
			if (saved !== null) return
			for (const sheet of sheets) {
				sheet.style.zoom = ''
				const need = sheet.scrollWidth + (sheet.scrollWidth > sheet.clientWidth ? parseFloat(getComputedStyle(sheet).paddingRight) : 0), have = root.clientWidth - 16
				if (need > have && have > 200) sheet.style.zoom = String(Math.max(0.4, have / need))
			}
		}
		// Tabelle beim Drucken selbst in Seiten teilen: jede Seite bekommt den Kopf (Titelzeile + Spalten),
		// keine Zeile wird getrennt, Monatszeile nie allein am Seitenende – unabhängig vom Browser (Safari).
		const paginate = () => {
			if (saved !== null || !sheets.length) return
			if (!sheets.some((sh) => { const t = sh.querySelector('table.dp-grid'); return t && t.tHead })) return
			const pw = +root.dataset.pw, ph = +root.dataset.ph, m = +root.dataset.margin
			if (!pw || !ph) return
			saved = sheets.map((sh) => sh.innerHTML)
			root.style.setProperty('--dp-cw', (pw - 2 * m) + 'mm')
			root.classList.add('is-printing')
			for (const sheet of sheets) paginateSheet(sheet, ph, m)
		}
		const paginateSheet = (sheet, ph, m) => {
			const t = sheet.querySelector('table.dp-grid')
			if (!t || !t.tHead) return
			sheet.style.zoom = ''
			const H = (el) => el.getBoundingClientRect().height
			// zu breite Tabelle: Schrift verkleinern statt zoom (sonst schneidet/verkleinert der Browser die Seite)
			const cw = sheet.clientWidth
			for (let k = 0; k < 4 && t.scrollWidth > cw + 1; k++) {
				t.style.fontSize = (parseFloat(getComputedStyle(t).fontSize) * cw / t.scrollWidth * 0.99).toFixed(2) + 'px'
			}
			const pageH = (ph - 2 * m) * 96 / 25.4 * 0.97
			const avail = pageH - H(t.tHead)
			// Spaltenbreiten der ganzen Tabelle festhalten, damit alle Seiten gleich aussehen
			const ref = [...t.querySelectorAll('tr.r-ev')].sort((a, b) => b.cells.length - a.cells.length)[0]
			const tw = ref ? [...ref.cells].reduce((a, c) => a + c.getBoundingClientRect().width, 0) : 1
			const widths = ref ? [...ref.cells].map((c) => c.getBoundingClientRect().width / tw * 100) : []
			const pages = [[]]
			let used = 0
			const push = (tb, rows) => pages[pages.length - 1].push({ tb, rows })
			for (const tb of [...t.tBodies]) {
				const th = H(tb)
				if (used + th <= avail) { push(tb, [...tb.rows]); used += th; continue }
				// ganze Woche auf die nächste Seite – nur wenn dadurch keine große Lücke (> 15 %) bleibt
				if (!tb.classList.contains('wk-long') && th <= avail && avail - used < pageH * 0.15) { pages.push([]); push(tb, [...tb.rows]); used = th; continue }
				const rows = [...tb.rows]
				let cur = []
				rows.forEach((r, i) => {
					const rh = H(r)
					const need = r.classList.contains('r-month') && rows[i + 1] ? rh + H(rows[i + 1]) : rh
					if (used + need > avail && used > 0) { if (cur.length) push(tb, cur); cur = []; pages.push([]); used = 0 }
					cur.push(r); used += rh
				})
				if (cur.length) push(tb, cur)
			}
			const frag = document.createDocumentFragment()
			pages.filter((pg) => pg.length).forEach((pg, i) => {
				const nt = t.cloneNode(false)
				if (i > 0) nt.classList.add('dp-pg')
				if (widths.length) {
					nt.style.tableLayout = 'fixed'
					const cg = document.createElement('colgroup')
					for (const w of widths) { const c = document.createElement('col'); c.style.width = w.toFixed(3) + '%'; cg.append(c) }
					nt.append(cg)
				}
				nt.append(t.tHead.cloneNode(true))
				for (const { tb, rows } of pg) { const nb = tb.cloneNode(false); nb.append(...rows); nt.append(nb) }
				frag.append(nt)
			})
			t.replaceWith(frag)
		}
		const restore = () => {
			if (saved === null) return
			sheets.forEach((sh, i) => { sh.innerHTML = saved[i] })
			saved = null
			root.classList.remove('is-printing')
			fit()
		}
		window.addEventListener('resize', fit)
		window.addEventListener('beforeprint', () => { sheets.forEach((sh) => { sh.style.zoom = '' }); paginate() })
		window.addEventListener('afterprint', restore)
		const mq = window.matchMedia && window.matchMedia('print')
		if (mq && mq.addListener) mq.addListener((e) => { if (e.matches) paginate(); else restore() })
		fit()
		pick('dp-print-paper', 'paper', 'dienstplan:printPaper')
		pick('dp-print-orient', 'orient', 'dienstplan:printOrient')
		// Ansicht wechseln ohne neuen Verlaufseintrag → „Zurück“ führt zur App
		document.querySelectorAll('[data-layout]').forEach((b) => b.addEventListener('click', () => {
			const u = new URL(window.location.href)
			u.searchParams.set('layout', b.dataset.layout)
			if (b.dataset.layout === 'cast') { let p = null; try { p = localStorage.getItem('dienstplan:printCastPaper') } catch (e) { /* egal */ } u.searchParams.set('paper', p || 'A4') } else try { localStorage.setItem('dienstplan:printLayout', b.dataset.layout) } catch (e) { /* egal */ }
			window.location.replace(u.toString())
		}))
	})
})()
