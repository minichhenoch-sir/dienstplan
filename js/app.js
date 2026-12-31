/* Dienstplan – Oberfläche (Nextcloud-Seite und installierte App) */
(function () {
	'use strict'

	const root = document.getElementById('dienstplan')
	if (!root || root.dataset.started) return
	root.dataset.started = '1'
	const P = JSON.parse(root.dataset.boot || '{}')
	const STORE_KEY = 'dienstplan:bundle:' + (P.uid || 'x')
	const UI_KEY = 'dienstplan:ui'

	// Auf der Nextcloud-Seite hängt Nextcloud sein eigenes Manifest an (minimal-ui, Start = Nextcloud-Seite).
	// Damit installiert Chrome eine App MIT Browserleiste → durch unser Manifest ersetzen.
	if (!P.standalone && P.manifestUrl) {
		document.querySelectorAll('link[rel="manifest"]').forEach((l) => l.remove())
		const ml = document.createElement('link')
		ml.rel = 'manifest'
		ml.href = P.manifestUrl
		document.head.appendChild(ml)
	}

	// installierte App (auch ältere Installation mit Leiste), aber über die Nextcloud-Seite geöffnet → eigene Seite nutzen
	if (!P.standalone && window.matchMedia && ['standalone', 'minimal-ui', 'fullscreen'].some((m) => window.matchMedia('(display-mode: ' + m + ')').matches)) {
		window.location.replace(P.appUrl)
		return
	}

	// ------------------------------------------------------------ Grundlagen
	const WD = ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So']
	const WDL = ['', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag']
	const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember']
	const NTH = { 1: '1.', 2: '2.', 3: '3.', 4: '4.', 5: '5.', '-1': 'letzten' }
	const SERIES_COLORS = ['#2563eb', '#16a34a', '#db2777', '#d97706', '#0891b2', '#7c3aed', '#dc2626', '#4d7c0f']
	const STATUS = { open: 'offen', done: 'erledigt', declined: 'abgelehnt', cancelled: 'zurückgezogen', void: 'hinfällig' }
	const REMINDERS = [[30, '30 Minuten'], [60, '1 Stunde'], [120, '2 Stunden'], [180, '3 Stunden'], [720, '12 Stunden'], [1440, '1 Tag'], [2880, '2 Tage'], [10080, '1 Woche']]

	let B = null // Datenpaket vom Server (offline gespeichert)
	let online = navigator.onLine
	let authProblem = false
	const ui = Object.assign({ tab: 'cal', month: null, sel: null, listFilter: 'all', moreTab: 'plan', mine: false, svcs: [], svcEdit: null, foldAll: true, nameFull: false }, load(UI_KEY) || {})
	ui.calView = 'month' // Kalender öffnet immer in der Monatsansicht
	// alte Einstellung (ein Dienst) übernehmen
	if (!Array.isArray(ui.svcs)) ui.svcs = []
	if (ui.svc !== undefined) { if (ui.svc !== 'all' && !ui.svcs.length) ui.svcs = [+ui.svc]; delete ui.svc }
	const extraEvents = {} // nachgeladene Monate außerhalb des Offline-Zeitraums
	let installPrompt = null
	const INSTALL_KEY = 'dienstplan:install'
	const isStandalone = () => (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true
	const installState = () => load(INSTALL_KEY) || {}

	function load(k) { try { return JSON.parse(localStorage.getItem(k)) } catch (e) { return null } }
	function save(k, v) { try { localStorage.setItem(k, JSON.stringify(v)) } catch (e) { /* voll / gesperrt */ } }
	const saveUi = () => save(UI_KEY, { tab: ui.tab, listFilter: ui.listFilter, moreTab: ui.moreTab, mine: ui.mine, svcs: ui.svcs, svcEdit: ui.svcEdit, foldAll: ui.foldAll, nameFull: ui.nameFull, hideOff: ui.hideOff })

	// replaceChildren ohne „null“-Text
	const KEEP = (x) => x !== null && x !== undefined && x !== false
	if (!Element.prototype.dpFill) Element.prototype.dpFill = function (...kids) { this.replaceChildren(...kids.flat(Infinity).filter(KEEP)) }

	function h(tag, attrs, ...kids) {
		const el = document.createElement(tag)
		for (const [k, v] of Object.entries(attrs || {})) {
			if (v === undefined || v === null || v === false) continue
			if (k.startsWith('on')) el.addEventListener(k.slice(2), v)
			else if (k === 'class') el.className = v
			else if (k === 'value') el.value = v
			else if (k === 'checked') el.checked = !!v
			else if (k === 'style' && typeof v === 'object') { for (const [sk, sv] of Object.entries(v)) { if (sk.startsWith('--')) el.style.setProperty(sk, sv); else el.style[sk] = sv } }
			else el.setAttribute(k, v === true ? '' : v)
		}
		for (const kid of kids.flat(Infinity)) {
			if (kid === null || kid === undefined || kid === false) continue
			el.append(kid instanceof Node ? kid : document.createTextNode(String(kid)))
		}
		return el
	}
	const svg = (d, size = 22) => {
		const s = document.createElementNS('http://www.w3.org/2000/svg', 'svg')
		s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('width', size); s.setAttribute('height', size); s.setAttribute('aria-hidden', 'true')
		const p = document.createElementNS('http://www.w3.org/2000/svg', 'path'); p.setAttribute('d', d); p.setAttribute('fill', 'currentColor')
		s.append(p); return s
	}
	const ICON = {
		cal: 'M7 2v2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2h-2V2h-2v2H9V2H7zm-2 8h14v10H5V10zm2 2v2h2v-2H7zm4 0v2h2v-2h-2zm4 0v2h2v-2h-2zm-8 4v2h2v-2H7zm4 0v2h2v-2h-2z',
		logo: 'M7 2h2v2h6V2h2v2h2a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2V2zM5 9v10h14V9H5zm5.6 8.2-3.3-3.3 1.4-1.4 1.9 1.9 4.6-4.6 1.4 1.4-6 6z',
		list: 'M3 5h2v2H3V5zm4 0h14v2H7V5zM3 11h2v2H3v-2zm4 0h14v2H7v-2zm-4 6h2v2H3v-2zm4 0h14v2H7v-2z',
		me: 'M12 12a5 5 0 1 0 0-10 5 5 0 0 0 0 10zm0 2c-4.4 0-9 2.2-9 5v3h18v-3c0-2.8-4.6-5-9-5z',
		req: 'M7 7h10l-3-3 1.4-1.4L21.8 9l-6.4 6.4L14 14l3-3H7V7zm10 10H7l3 3-1.4 1.4L2.2 15l6.4-6.4L10 10l-3 3h10v4z',
		more: 'M4 6h16v2H4V6zm0 5h16v2H4v-2zm0 5h16v2H4v-2z',
		left: 'M15.4 7.4 14 6l-6 6 6 6 1.4-1.4L10.8 12z',
		right: 'M8.6 16.6 10 18l6-6-6-6-1.4 1.4 4.6 4.6z',
		sync: 'M12 4V1L8 5l4 4V6a6 6 0 0 1 6 6 6 6 0 0 1-.7 2.8l1.5 1.5A8 8 0 0 0 20 12a8 8 0 0 0-8-8zm-6 8a6 6 0 0 1 .7-2.8L5.2 7.7A8 8 0 0 0 4 12a8 8 0 0 0 8 8v3l4-4-4-4v3a6 6 0 0 1-6-6z',
		close: 'M18.3 5.7 16.9 4.3 12 9.2 7.1 4.3 5.7 5.7 10.6 10.6 5.7 15.5l1.4 1.4 4.9-4.9 4.9 4.9 1.4-1.4-4.9-4.9z',
		install: 'M12 3a1 1 0 0 1 1 1v8.6l2.3-2.3 1.4 1.4L12 16.4l-4.7-4.7 1.4-1.4 2.3 2.3V4a1 1 0 0 1 1-1zM5 18h14v2H5z',
		offline: 'M23.6 7A16.7 16.7 0 0 0 12 3a16 16 0 0 0-4.6.7l2 2A13 13 0 0 1 21 9.6zM3.3 2 2 3.3l2.6 2.6A16.6 16.6 0 0 0 .4 7L12 21.5l3.9-4.9 4.7 4.7 1.3-1.3z',
	}

	// ------------------------------------------------------------ Zeit & Format
	const tz = () => (B && B.state.timezone) || 'Europe/Berlin'
	const parts = (ts) => {
		const f = new Intl.DateTimeFormat('en-CA', { timeZone: tz(), year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false, weekday: 'short' })
		const o = {}; for (const p of f.formatToParts(new Date(ts * 1000))) o[p.type] = p.value
		const wd = { Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6, Sun: 7 }[o.weekday]
		return { iso: `${o.year}-${o.month}-${o.day}`, y: +o.year, m: +o.month, d: +o.day, time: `${o.hour === '24' ? '00' : o.hour}:${o.minute}`, wd }
	}
	const todayIso = () => parts(Date.now() / 1000).iso
	const fmtDay = (ts) => { const p = parts(ts); return `${WD[p.wd]}. ${String(p.d).padStart(2, '0')}.${String(p.m).padStart(2, '0')}.` }
	const fmtDayLong = (ts) => { const p = parts(ts); return `${WDL[p.wd]}, ${p.d}. ${MONTHS[p.m - 1]} ${p.y}` }
	const fmtTime = (ts) => parts(ts).time
	const fmtIso = (iso) => iso ? iso.split('-').reverse().join('.') : ''
	const isoAdd = (iso, days) => { const d = new Date(iso + 'T12:00:00Z'); d.setUTCDate(d.getUTCDate() + days); return d.toISOString().slice(0, 10) }
	const isoAddMonths = (iso, n) => { const d = new Date(iso + 'T12:00:00Z'); d.setUTCMonth(d.getUTCMonth() + n); return d.toISOString().slice(0, 10) }
	/** „Woche Mo. 09.11.–So. 15.11.“ */
	const fmtWeek = (ev) => `Woche ${fmtDay(ev.start)}–${fmtDay(ev.end - 3600)}`
	const fmtWhen = (ev, withDay = true) => ev.allweek ? fmtWeek(ev) : (withDay ? fmtDay(ev.start) + ' ' : '') + `${fmtTime(ev.start)}–${fmtTime(ev.end)}`
	function relDays(ts) {
		const a = new Date(todayIso() + 'T12:00:00Z'), b = new Date(parts(ts).iso + 'T12:00:00Z')
		const n = Math.round((b - a) / 86400000)
		if (n === 0) return 'heute'
		if (n === 1) return 'morgen'
		if (n === 2) return 'übermorgen'
		return n > 0 ? `in ${n} Tagen` : `vor ${-n} Tagen`
	}

	// ------------------------------------------------------------ Daten
	const S = () => B.state
	const isManager = () => !!(B && B.state.isManager)
	const isLead = () => !!(B && B.state.isLead)
	const me = () => P.uid
	const services = () => (B ? B.state.services : [])
	const svcById = (id) => services().find((s) => s.id === +id)
	const canSvc = (id) => !!(svcById(id) || {}).canManage
	const managedSvcs = () => services().filter((s) => s.canManage)
	/** Kleine Zeile unter der Einteilung: gilt für die ganze Woche, jemand ist eingesprungen */
	const partHint = (ev, p) => {
		const off = (p.turnOff || []).filter(Boolean)
		const t = [p.week ? 'Ganze Woche: gleiche Besetzung bei allen Terminen der Woche' : '', off.length ? `Ersatz – laut Reihenfolge ${off.length > 1 ? 'wären' : 'wäre'} ${off.map(nameOf).join(' und ')} dran` : ''].filter(Boolean)
		return t.length ? h('p', { class: 'dp-week-hint' }, t.join(' · ')) : null
	}
	const isWeekSvc = (id) => (svcById(id) || {}).period === 'week'
	const svcColor = (id) => (svcById(id) || {}).color || SERIES_COLORS[(+id - 1 + SERIES_COLORS.length * 10) % SERIES_COLORS.length]
	/** Farbe eines Platzes: eigene Farbe oder aus der Dienstfarbe abgeleitet (wie TeamService::slotColor) */
	const HUE_STEPS = [0, 40, -40, 80, -80, 120, -120, 180]
	function shiftHue(hex, deg) {
		const r = parseInt(hex.slice(1, 3), 16) / 255, g = parseInt(hex.slice(3, 5), 16) / 255, b = parseInt(hex.slice(5, 7), 16) / 255
		const mx = Math.max(r, g, b), mn = Math.min(r, g, b), l = (mx + mn) / 2, d = mx - mn
		let hh = 0, sa = 0
		if (d > 0) {
			sa = d / (1 - Math.abs(2 * l - 1))
			hh = (mx === r ? (((g - b) / d) % 6 + 6) % 6 : mx === g ? (b - r) / d + 2 : (r - g) / d + 4) * 60
		}
		if (sa < 0.15) sa = 0.35
		hh = ((hh + deg) % 360 + 360) % 360
		const c = (1 - Math.abs(2 * l - 1)) * sa, x = c * (1 - Math.abs((hh / 60) % 2 - 1)), m = l - c / 2
		const [r1, g1, b1] = hh < 60 ? [c, x, 0] : hh < 120 ? [x, c, 0] : hh < 180 ? [0, c, x] : hh < 240 ? [0, x, c] : hh < 300 ? [x, 0, c] : [c, 0, x]
		return '#' + [r1, g1, b1].map((v) => Math.round((v + m) * 255).toString(16).padStart(2, '0')).join('')
	}
	const autoSlotColor = (base, p) => (p <= 1 || !/^#[0-9a-f]{6}$/i.test(base) ? base : shiftHue(base, HUE_STEPS[Math.min(7, p - 1)]))
	/** Aufgaben eines Dienstes; mehrere Personen auf demselben Platz (z. B. 3 Ordner) sind zusammengefasst: [{name, slots: [2, 3, 4]}] */
	function kindsOf(s) {
		const out = []
		;((s || {}).positions || []).forEach((name, i) => { const l = out[out.length - 1]; if (l && l.name === name) l.slots.push(i + 1); else out.push({ name, slots: [i + 1] }) })
		return out
	}
	const slotColor = (sid, p) => { const s = svcById(sid); return (s && (s.posColors || [])[p - 1]) || autoSlotColor(svcColor(sid), 1 + Math.max(0, kindsOf(s).findIndex((k) => k.slots.includes(p)))) }
	/** „3× Ordner“ bzw. nur „Mischpult“ */
	const kindLabel = (k) => (k.slots.length > 1 ? `${k.slots.length}× ${k.name}` : k.name)
	/** Auswahl „welche Plätze tauschen?“ – Plätze mit derselben Aufgabe untereinander zu tauschen ändert nichts. → [a, b] oder null */
	async function chooseSwap(s, a) {
		const ks = kindsOf(s), opts = []
		const lab = (k, p) => k.name + (k.slots.length > 1 ? ` (${a[p] ? nameOf(a[p]) : 'offen'})` : '')
		ks.forEach((x, i) => ks.slice(i + 1).forEach((y) => x.slots.forEach((p) => y.slots.forEach((q) => { if (a[p] || a[q]) opts.push([`${p}-${q}`, `${lab(x, p)} ↔ ${lab(y, q)}`]) }))))
		if (opts.length === 1) return opts[0][0].split('-').map(Number)
		const v = opts.length ? await choose('Plätze tauschen', `${s.name} – welche Plätze?`, opts) : null
		return v ? v.split('-').map(Number) : null
	}
	const posName = (sid, p) => { const s = svcById(sid); return s ? (s.positions[p - 1] || 'Platz ' + p) : 'Platz ' + p }
	/** „Technik · Ton“ bzw. nur „Klavier“, wenn der Dienst nur einen gleichnamigen Platz hat */
	function slotLabel(sid, p) {
		const s = svcById(sid)
		if (!s) return 'Dienst'
		const n = posName(sid, p)
		return kindsOf(s).length === 1 && n.toLowerCase() === s.name.toLowerCase() ? s.name : `${s.name} · ${n}`
	}
	const nameOf = (uid) => (B && B.state.people && B.state.people[uid]) || uid
	/**
	 * Kurzform eines Namens für die zugeklappte Liste: Initialen („Johann Wiebe“ → „JW“).
	 * Haben zwei Personen dieselben Initialen, wird es länger („JoW“, dann „Johann W.“).
	 */
	let shortCache = { src: null, map: {} }
	function shortName(uid) {
		const people = (B && B.state.people) || {}
		if (shortCache.src !== people) {
			const words = (n) => String(n).replace(/\(.*?\)/g, ' ').trim().split(/\s+/).filter(Boolean)
			const forms = (n) => {
				const w = words(n)
				if (!w.length) return [String(n)]
				if (w.length === 1) return [w[0].slice(0, 2), w[0]]
				const f = w[0], l = w[w.length - 1]
				return [(f[0] + l[0]).toUpperCase(), f.slice(0, 2) + l[0].toUpperCase(), `${f} ${l[0]}.`, w.join(' ')]
			}
			const all = Object.entries(people).map(([u, n]) => ({ u, f: forms(n) }))
			const map = {}
			// wie oft kommt jede Kurzform je Stufe vor? (zählen statt jeden mit jedem vergleichen)
			const seen = [0, 1, 2, 3].map((k) => {
				const n = new Map()
				all.forEach((y) => { const v = y.f[Math.min(k, y.f.length - 1)]; n.set(v, (n.get(v) || 0) + 1) })
				return n
			})
			for (const x of all) {
				let k = 0
				while (k < x.f.length - 1 && seen[k].get(x.f[k]) > 1) k++
				map[x.u] = x.f[k]
			}
			shortCache = { src: people, map }
		}
		return shortCache.map[uid] || nameOf(uid)
	}
	/** Kürzel für Dienst und Platz, z. B. „To“ und „Mi“ (Mischpult) – eindeutig innerhalb des Dienstes */
	const svcAbbr = (id) => ((svcById(id) || {}).name || '?').replace(/[^\p{L}\p{N}]/gu, '').slice(0, 2)
	function posAbbrs(id) {
		const names = ((svcById(id) || {}).positions || []).map((n) => String(n).replace(/[^\p{L}\p{N}]/gu, '') || '?')
		return names.map((n, i) => {
			for (let k = 2; k <= n.length; k++) {
				const a = n.slice(0, k)
				if (!names.some((o) => o !== n && o.slice(0, k) === a)) return a[0].toUpperCase() + a.slice(1)
			}
			return n + (i + 1)
		})
	}
	/** „To Mi“ – bei Diensten mit nur einem Platz nur „To“ */
	const slotAbbr = (id, pos) => { const s = svcById(id) || { positions: [] }; return kindsOf(s).length > 1 ? svcAbbr(id) + ' ' + posAbbrs(id)[pos - 1] : svcAbbr(id) }

	// zugeklappte Dienste in Liste und Tagesliste: ui.foldAll = Grundzustand, foldEx = einzeln umgeschaltete Blöcke
	const foldEx = new Set()
	const isFolded = (key) => (ui.foldAll !== false) !== foldEx.has(key)
	const setFold = (key, folded) => { if (folded === (ui.foldAll !== false)) foldEx.delete(key); else foldEx.add(key); renderView() }
	function seriesColor(ev) {
		if (ev.color) return ev.color
		const s = ev.series !== null && ev.series !== undefined && B && (B.series || []).find((x) => x.id === ev.series)
		if (s && s.color) return s.color
		if (ev.parts && ev.parts.length === 1) return svcColor(ev.parts[0].service)
		return ev.series === null || ev.series === undefined ? '#64748b' : SERIES_COLORS[(ev.series - 1 + SERIES_COLORS.length * 10) % SERIES_COLORS.length]
	}
	const PICK_COLORS = ['#2563eb', '#0891b2', '#16a34a', '#65a30d', '#d97706', '#ea580c', '#dc2626', '#db2777', '#9333ea', '#7c3aed', '#475569', '#78350f']

	/** Farbwahl: feste Vorschläge + eigene Farbe. get() liefert '#rrggbb' oder null (= automatisch). */
	function colorPicker(current, autoColor, allowAuto = true) {
		let value = current || (allowAuto ? null : autoColor)
		// Knöpfe einmal bauen und nur die Markierung umschalten – ein Neuaufbau schloss den Farbwähler des Browsers
		const custom = h('input', { type: 'color', value: current || autoColor, 'aria-label': 'Eigene Farbe' })
		const auto = allowAuto ? h('button', { type: 'button', class: 'dp-swatch dp-swatch-auto', title: 'Automatisch', style: { '--sw': autoColor }, onclick: () => set(null) }, 'A') : null
		const sw = PICK_COLORS.map((c) => ({ c, el: h('button', { type: 'button', class: 'dp-swatch', title: c, style: { '--sw': c }, 'aria-label': 'Farbe ' + c, onclick: () => { custom.value = c; set(c) } }) }))
		const own = h('label', { class: 'dp-swatch dp-swatch-custom', title: 'Eigene Farbe wählen' }, custom, h('span', { class: 'dp-swatch-plus' }, '+'))
		const label = h('span', { class: 'dp-color-label' })
		const wrap = h('div', { class: 'dp-colors' }, auto, ...sw.map((x) => x.el), own, label)
		const mark = () => {
			if (auto) { auto.classList.toggle('is-sel', !value); auto.setAttribute('aria-pressed', String(!value)) }
			for (const x of sw) { x.el.classList.toggle('is-sel', value === x.c); x.el.setAttribute('aria-pressed', String(value === x.c)) }
			const isOwn = !!value && !PICK_COLORS.includes(value)
			own.classList.toggle('is-sel', isOwn)
			own.style.setProperty('--sw', isOwn ? value : 'transparent')
			label.dpFill(h('i', { class: 'dp-color-prev', style: { background: value || autoColor } }), value ? (isOwn ? 'Eigene Farbe' : 'Gewählt') : 'Automatisch')
		}
		const set = (v) => { value = v; mark() }
		custom.addEventListener('input', () => set(custom.value.toLowerCase()))
		custom.addEventListener('change', () => set(custom.value.toLowerCase()))
		mark()
		return { el: wrap, get: () => value }
	}

	/** Ende automatisch eine Stunde nach dem Beginn setzen. */
	function linkTimes(st, en) {
		st.addEventListener('change', () => {
			if (!/^\d\d:\d\d$/.test(st.value)) return
			const [hh, mm] = st.value.split(':').map(Number)
			const t = (hh * 60 + mm + 60) % 1440
			en.value = String(Math.floor(t / 60)).padStart(2, '0') + ':' + String(t % 60).padStart(2, '0')
		})
	}

	/** Auswahl mehrerer Dienste (Häkchen-Chips). get() liefert die IDs. */
	function servicePicker(selected, list = services(), onChange = null) {
		const boxes = list.map((s) => ({ s, el: h('input', { type: 'checkbox', checked: selected.includes(s.id) }) }))
		if (onChange) for (const b of boxes) b.el.addEventListener('change', () => onChange(b.s.id, b.el.checked, b.el))
		return {
			el: h('div', { class: 'dp-chips' }, ...boxes.map(({ s, el }) => h('label', { class: 'dp-chipbtn' }, el, h('i', { class: 'dp-dot', style: { background: svcColor(s.id) } }), s.name))),
			get: () => boxes.filter((b) => b.el.checked).map((b) => b.s.id),
			set: (id, on) => { const b = boxes.find((x) => x.s.id === id); if (b) b.el.checked = on },
		}
	}

	const assignOf = (part) => part.assign || {}
	/** Dienst-Filter: leer = alle Dienste, sonst die gewählten */
	const svcAll = () => !ui.svcs.length
	const svcOn = (id) => svcAll() || ui.svcs.includes(+id)
	const svcOne = () => (ui.svcs.length === 1 ? ui.svcs[0] : null)
	const partsOf = (ev) => (ev.parts || []).filter((p) => svcOn(p.service))
	// „mein Dienst“ bezogen auf die gerade gefilterten Dienste
	const isMine = (ev) => partsOf(ev).some((p) => Object.values(assignOf(p)).includes(me()))
	const isDraft = (ev) => !(ev.parts || []).length || (ev.parts || []).some((p) => !p.published)
	const slotKey = (evId, sid, p) => `${evId}:${sid}:${p}`
	const openKeys = () => new Set([...B.swaps.openSlots, ...B.swaps.outgoing, ...B.swaps.all]
		.filter((s) => s.kind === 'open' && s.status === 'open').map((s) => slotKey(s.eventId, s.serviceId, s.position)))
	const pendingKeys = () => new Set([...B.swaps.incoming, ...B.swaps.outgoing, ...B.swaps.all]
		.filter((s) => s.kind !== 'open' && s.status === 'open').map((s) => slotKey(s.eventId, s.serviceId, s.position)))
	const hasKey = (ev, set) => (ev.parts || []).some((p) => { const s = svcById(p.service); return s && s.positions.some((_, i) => set.has(slotKey(ev.id, p.service, i + 1))) })
	// Feiertage und Ferien (aus dem Datenpaket, je nach Bundesland der Person)
	let holCache = null
	function holMaps() {
		const hd = (B && B.holidays) || { feiertage: [], ferien: [] }
		if (holCache && holCache.src === hd) return holCache
		const fei = {}
		for (const f of hd.feiertage || []) fei[f.date] = f.name
		holCache = { src: hd, fei, fer: hd.ferien || [] }
		return holCache
	}
	const feiertag = (iso) => holMaps().fei[iso] || null
	const ferienOf = (iso) => { for (const f of holMaps().fer) if (iso >= f.from && iso <= f.to) return f.name; return null }
	const hasHolidays = () => !!(holMaps().fer.length || Object.keys(holMaps().fei).length)

	/** @param {boolean} forCast auch Termine, die man nur zum Eintragen von „Wer dient?“ sieht */
	function allEvents(forCast = false) {
		const seen = new Set(), out = []
		for (const e of [...(B.events || []), ...Object.values(extraEvents).flat()]) {
			if (!seen.has(e.id) && (forCast || !e.castOnly)) { seen.add(e.id); out.push(e) }
		}
		return out.filter((e) => forCast || svcAll() || partsOf(e).length).sort((a, b) => a.start - b.start)
	}

	function token() { return (window.OC && window.OC.requestToken) || P.token }
	async function api(method, path, body) {
		if (!online && method !== 'GET') throw new Error('Offline – Ändern geht erst wieder mit Verbindung.')
		let r
		try {
			r = await fetch(P.base + '/api' + path, {
				method, credentials: 'same-origin',
				headers: Object.assign({ requesttoken: token(), Accept: 'application/json' }, body !== undefined ? { 'Content-Type': 'application/json' } : {}),
				body: body !== undefined ? JSON.stringify(body) : undefined,
			})
		} catch (e) {
			setOnline(false)
			throw new Error('Keine Verbindung zum Server.')
		}
		setOnline(true)
		if (r.status === 401 || r.status === 412 || (r.redirected && r.url.includes('/login'))) {
			authProblem = true
			renderTop()
			throw new Error('Bitte neu anmelden.')
		}
		let data = {}
		try { data = await r.json() } catch (e) { /* leer */ }
		if (!r.ok) throw Object.assign(new Error(data.error || ('Fehler ' + r.status)), { status: r.status })
		return data
	}

	/** „noch etwa 2 Minuten“ – grob gerundet, damit die Angabe nicht springt */
	function restText(ms) {
		const sec = ms / 1000
		if (sec < 8) return 'gleich fertig'
		if (sec < 50) return `noch etwa ${Math.ceil(sec / 10) * 10} Sekunden`
		const min = Math.max(1, Math.round(sec / 60))
		return `noch etwa ${min} ${min === 1 ? 'Minute' : 'Minuten'}`
	}
	/** Fortschritts-Fenster für den Vorschlag: Balken, Wochen, Restzeit und „Stoppen“ */
	function progressCard() {
		let done = 0, all = 0, stopped = false, t0 = 0, stepAt = 0, stepEnd = 0, shown = 0
		const bar = h('i'), pct = h('b', {}, ''), line = h('p', {}, 'Termine werden vorbereitet …'), rest = h('p', { class: 'dp-hint' }, 'Bitte die Seite geöffnet lassen.')
		const track = h('div', { class: 'dp-prog-bar is-wait', role: 'progressbar', 'aria-label': 'Vorschlag wird berechnet', 'aria-valuemin': '0', 'aria-valuemax': '100' }, bar)
		const stop = h('button', { class: 'dp-btn is-small', onclick: () => { stopped = true; stop.disabled = true; stop.textContent = 'Wird gestoppt …' } }, 'Stoppen')
		progEl.dpFill(h('div', { class: 'dp-prog-card' }, h('div', { class: 'dp-prog-head' }, h('h3', {}, 'Vorschlag wird berechnet'), pct), track, line, h('div', { class: 'dp-prog-foot' }, rest, stop)))
		const show = setTimeout(() => { progEl.hidden = false }, 400) // kurze Pläne sind schneller fertig – dann nichts aufblitzen lassen
		const leave = (e) => { e.preventDefault(); e.returnValue = '' } // Schließen der Seite würde die Berechnung abbrechen
		window.addEventListener('beforeunload', leave)
		const paint = () => {
			if (!all) return
			// innerhalb eines Schritts nach der bisherigen Geschwindigkeit weiterlaufen, aber nie über ihn hinaus und nie zurück
			const now = Date.now(), perWeek = done ? (stepAt - t0) / done : 0
			const inStep = perWeek ? Math.min((stepEnd - done) * 0.9, (now - stepAt) / perWeek) : 0
			shown = Math.max(shown, (done + inStep) / all)
			const p = Math.min(done >= all ? 100 : 99, Math.floor(shown * 100))
			bar.style.width = shown * 100 + '%'
			pct.textContent = p + ' %'
			track.setAttribute('aria-valuenow', p)
			if (done && now - t0 > 3000) rest.textContent = restText(Math.max(0, perWeek * (all - done) - (now - stepAt)))
		}
		const timer = setInterval(paint, 500)
		return {
			start(n) { all = n; t0 = stepAt = Date.now(); track.classList.remove('is-wait') },
			step(i, next) { done = i; stepAt = Date.now(); stepEnd = Math.min(all, next); line.textContent = `Woche ${Math.min(i + 1, all)} von ${all}`; paint() },
			note(t) { line.textContent = t },
			finish(t) { done = stepEnd = all; paint(); stop.hidden = true; line.textContent = t; rest.textContent = '' },
			get stopped() { return stopped },
			close() { clearTimeout(show); clearInterval(timer); window.removeEventListener('beforeunload', leave); progEl.hidden = true; progEl.dpFill() },
		}
	}

	/**
	 * Vorschlag in Schritten berechnen (je einige Wochen): So bricht auch ein ganzes Jahr nicht an der Zeitgrenze des Servers ab.
	 * Jeder Schritt soll wenige Sekunden dauern – langsame Server bekommen kleinere Schritte.
	 */
	async function proposeSteps(from, to, services, keepManual, includePublished, order = '') {
		const card = progressCard()
		try {
			return await runSteps(card, from, to, services, keepManual, includePublished, order)
		} finally {
			card.close()
		}
	}
	async function runSteps(card, from, to, services, keepManual, includePublished, order) {
		const total = { planned: 0, kept: 0, incomplete: 0, manualKept: 0, unpublished: 0 }
		const { weeks } = await api('POST', '/plan/prepare', { from, to, services })
		let size = 2, tries = 0, i = 0
		const wait = (ms) => new Promise((ok) => setTimeout(ok, ms))
		card.start(weeks.length)
		while (i < weeks.length) {
			if (card.stopped) {
				// Fertige Wochen bleiben gespeichert, für die übrigen gilt weiter der bisherige Plan
				if (total.unpublished) await api('POST', '/plan/finish').catch(() => {})
				if (i) refresh(true)
				throw new Error(i ? `Gestoppt: ${i} von ${weeks.length} Wochen sind neu eingeteilt, der Rest ist unverändert.` : 'Gestoppt – es wurde nichts geändert.')
			}
			card.step(i, i + size)
			const t = Date.now()
			try {
				const r = await api('POST', '/plan/propose', { from, to, services, keepManual, includePublished, order, events: weeks.slice(i, i + size).flat(), later: weeks.slice(i + size).flat() })
				for (const k of Object.keys(total)) total[k] += r[k] || 0
				i += size
				tries = 0
				const ms = Date.now() - t
				size = ms > 8000 ? Math.max(1, Math.floor(size / 2)) : ms < 3000 ? Math.min(12, size * 2) : size
			} catch (e) {
				// Zeitgrenze des Servers: kurz warten und mit weniger Wochen noch einmal
				if (![408, 500, 502, 503, 504, 524].includes(e.status) || ++tries > 3) {
					if (i) refresh(true)
					throw new Error(i ? `Nur ${i} von ${weeks.length} Wochen berechnet (${e.message}). Bitte „Vorschlag erstellen“ noch einmal.` : e.message)
				}
				size = Math.max(1, Math.floor(size / 2))
				card.note('Der Server braucht länger – neuer Versuch mit kleineren Schritten …')
				await wait(2000 * tries)
			}
		}
		card.note('Überschneidungen werden geprüft …')
		// Wer dran wäre, aber zur selben Zeit anderswo steht, tauscht mit dem Nächsten – die Liste zeigt danach die Übersicht
		try { total.cases = (await api('POST', '/plan/resolve', { from, to, services })).cases } catch (e) { toast('Überschneidungen konnten nicht geprüft werden: ' + e.message, true) }
		card.finish(total.unpublished ? 'Kalender werden abgeglichen …' : 'Fertig')
		if (total.unpublished) await api('POST', '/plan/finish').catch(() => {}) // sonst holt es der regelmäßige Kalenderabgleich nach
		return total
	}

	async function refresh(quiet) {
		try {
			const b = await api('GET', '/bundle')
			// Neue App-Version auf dem Server → Seite einmal neu laden (installierte App hält sonst die alte Fassung im Speicher)
			if (b.version && P.version && b.version !== P.version) {
				let tried = null
				try { tried = sessionStorage.getItem('dienstplan:reloaded') } catch (e) { /* egal */ }
				if (tried !== b.version) {
					try { sessionStorage.setItem('dienstplan:reloaded', b.version) } catch (e) { /* egal */ }
					save(STORE_KEY, b)
					if (navigator.serviceWorker && navigator.serviceWorker.controller) navigator.serviceWorker.controller.postMessage('warm')
					toast('Neue Version ' + b.version + ' – wird geladen …')
					setTimeout(() => window.location.reload(), 600)
					return
				}
			}
			B = b
			save(STORE_KEY, b)
			authProblem = false
			ui.svcs = ui.svcs.filter((id) => svcById(id))
			if (!quiet) toast('Aktualisiert')
		} catch (e) {
			if (!B) throw e
			if (!quiet) toast(e.message, true)
		}
		render()
	}

	function setOnline(v) {
		if (online === v) return
		online = v
		renderTop()
		renderView()
	}
	window.addEventListener('online', () => { online = true; refresh(true) })
	window.addEventListener('offline', () => setOnline(false))

	// ------------------------------------------------------------ Gerüst
	let topEl, bannerEl, viewEl, draftEl, navEl, toastEl, sheetEl, busyEl, progEl
	function shell() {
		topEl = h('header', { class: 'dp-top' })
		bannerEl = h('div', { class: 'dp-banner-slot' })
		viewEl = h('main', { class: 'dp-view' })
		draftEl = h('div', { class: 'dp-draftbar-slot' })
		navEl = h('nav', { class: 'dp-nav', 'aria-label': 'Bereiche' })
		toastEl = h('div', { class: 'dp-toast', role: 'status', 'aria-live': 'polite' })
		sheetEl = h('div', { class: 'dp-sheet-wrap', hidden: true })
		progEl = h('div', { class: 'dp-prog', hidden: true })
		busyEl = h('div', { class: 'dp-busy', role: 'status' }, 'Bitte warten …')
		root.dpFill(h('div', { class: 'dp-app' }, topEl, bannerEl, viewEl, draftEl, navEl), sheetEl, toastEl, progEl, busyEl)
		// Höhe der Kopfzeile merken – darunter bleiben Dienst-Auswahl und Kalenderkopf beim Scrollen stehen
		const setTopH = () => root.style.setProperty('--dp-top-h', topEl.offsetHeight + 'px')
		if (window.ResizeObserver) new ResizeObserver(setTopH).observe(topEl)
		setTopH()
	}

	const TABS = [['cal', 'Kalender', ICON.cal], ['list', 'Liste', ICON.list], ['me', 'Meine', ICON.me], ['req', 'Anfragen', ICON.req], ['more', 'Mehr', ICON.more]]
	function reqCount() { return B ? B.swaps.incoming.length + B.swaps.all.filter((s) => s.kind === 'open' && s.status === 'open' && s.to && s.to !== me() && !s.toCanAnswer).length + B.swaps.openSlots.filter((s) => !(s.problems || []).length).length : 0 }

	function renderTop() {
		if (!topEl) return
		const stand = B ? new Date(B.saved * 1000).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : ''
		const status = authProblem
			? h('a', { class: 'dp-pill dp-pill-warn', href: P.loginUrl }, 'Bitte neu anmelden')
			: (!online ? h('span', { class: 'dp-pill dp-pill-off', title: 'Gespeicherte Daten' }, svg(ICON.offline, 14), ' Offline · Stand ' + stand) : null)
		topEl.dpFill(
			h('div', { class: 'dp-brand' }, h('span', { class: 'dp-logo' }, svg(ICON.logo, 18)), h('span', {}, 'Dienstplan')),
			h('div', { class: 'dp-tabs' }, ...TABS.map(([id, label]) => h('button', {
				class: 'dp-tab' + (ui.tab === id ? ' is-active' : ''), onclick: () => go(id),
			}, label, id === 'req' && reqCount() ? h('span', { class: 'dp-badge' }, reqCount()) : null))),
			h('div', { class: 'dp-top-right' }, status,
				showInstall() ? h('button', { class: 'dp-btn is-small is-primary dp-install-btn', onclick: install, title: 'Den Dienstplan als App auf diesem Gerät installieren' },
					svg(ICON.install, 18), h('span', { class: 'dp-install-long' }, 'Als App installieren'), h('span', { class: 'dp-install-short' }, 'App')) : null,
				h('button', { class: 'dp-icon-btn', title: 'Aktualisieren', 'aria-label': 'Aktualisieren', onclick: () => refresh(false) }, svg(ICON.sync, 20))))
		renderBanner()
		navEl.dpFill(...TABS.map(([id, label, icon]) => h('button', {
			class: 'dp-nav-btn' + (ui.tab === id ? ' is-active' : ''), onclick: () => go(id), 'aria-current': ui.tab === id ? 'page' : null,
		}, h('span', { class: 'dp-nav-ic' }, svg(icon, 22), id === 'req' && reqCount() ? h('span', { class: 'dp-badge' }, reqCount()) : null), h('span', {}, label))))
	}

	function go(tab) { ui.tab = tab; ui.moreOpen = false; saveUi(); closeSheet(); render(); viewEl.scrollTop = 0; window.scrollTo(0, 0) }
	function render() { renderTop(); renderView() }
	function renderView() {
		if (!B || !viewEl) return
		const fn = { cal: viewCalendar, list: viewList, me: viewMe, req: viewRequests, more: viewMore }[ui.tab] || viewCalendar
		viewEl.dpFill(...[fn()].flat(Infinity).filter((x) => x !== null && x !== undefined && x !== false))
		const draftScroll = ui.draftScroll
		renderDraftBar()
		if (!draftScroll) calScroll()
		const st = viewEl.querySelector('.dp-sticky')
		root.style.setProperty('--dp-sticky-h', st ? st.offsetHeight + 'px' : '0px')
		if (st && window.ResizeObserver) new ResizeObserver(() => root.style.setProperty('--dp-sticky-h', st.offsetHeight + 'px')).observe(st)
	}

	/**
	 * Tag/Woche öffnen: direkt zum (ersten) Termin springen statt oben bei 7 Uhr zu stehen.
	 * Nur einmal je geöffnetem Tag bzw. geöffneter Woche – ein Neuaufbau (z. B. Aktualisieren) springt nicht erneut.
	 */
	let calScrollKey = null
	function calScroll() {
		const view = ui.calView
		if (ui.tab !== 'cal' || (view !== 'day' && view !== 'week')) { calScrollKey = null; return }
		const key = view + ':' + (view === 'day' ? ui.sel : mondayOf(ui.sel))
		if (key === calScrollKey) return
		calScrollKey = key
		requestAnimationFrame(() => {
			const panel = viewEl.querySelectorAll('.dp-cal-track > *')[1]
			if (!panel) return
			const evs = [...panel.querySelectorAll('.dp-tg-ev')]
			let target = panel.querySelector('.dp-tg-ev.is-focus') || evs.sort((x, y) => parseFloat(x.style.top) - parseFloat(y.style.top))[0] || panel.querySelector('.dp-tg-now')
			if (!target) return
			scrollUnderSticky(target, panel.querySelector('.dp-tg-top'))
		})
	}
	/** Element knapp unter die stehenbleibenden Kopfzeilen scrollen */
	function scrollUnderSticky(el, extraTop) {
		let sc = el.parentElement
		while (sc && sc !== document.body && !(sc.scrollHeight > sc.clientHeight + 1 && /(auto|scroll)/.test(getComputedStyle(sc).overflowY))) sc = sc.parentElement
		if (!sc || sc === document.body) sc = document.scrollingElement || document.documentElement
		const px = (v) => parseFloat(getComputedStyle(root).getPropertyValue(v)) || 0
		const scTop = sc === document.scrollingElement || sc === document.documentElement ? 0 : sc.getBoundingClientRect().top
		const cover = scTop + px('--dp-top-h') + px('--dp-sticky-h') + (extraTop ? extraTop.offsetHeight : 0)
		const delta = el.getBoundingClientRect().top - cover - 16
		if (Math.abs(delta) > 4) sc.scrollTop = Math.max(0, sc.scrollTop + delta)
	}

	let toastTimer
	function toast(msg, err) {
		toastEl.textContent = msg
		toastEl.className = 'dp-toast is-shown' + (err ? ' is-error' : '')
		clearTimeout(toastTimer)
		toastTimer = setTimeout(() => { toastEl.className = 'dp-toast' }, err ? 5000 : 2200)
	}
	let busyCount = 0, busyTimer
	function busy(on) {
		busyCount = Math.max(0, busyCount + (on ? 1 : -1))
		clearTimeout(busyTimer)
		const app = root.querySelector('.dp-app')
		if (busyCount) {
			if (app) app.classList.add('is-busy')
			busyTimer = setTimeout(() => busyEl && busyEl.classList.add('is-shown'), 350)
		} else {
			if (app) app.classList.remove('is-busy')
			if (busyEl) { busyEl.classList.remove('is-shown'); busyEl.textContent = 'Bitte warten …' }
		}
	}
	async function act(fn, ok) {
		if (!online) { toast('Offline – Ändern geht erst wieder mit Verbindung.', true); return null }
		busy(true)
		try {
			const r = await fn()
			if (ok) toast(ok)
			await refresh(true)
			return r
		} catch (e) { toast(e.message, true); return null } finally { busy(false) }
	}
	const btn = (label, onclick, cls = '', extra = {}) => h('button', Object.assign({ class: 'dp-btn ' + cls, onclick, disabled: !online && !extra.offlineOk }, extra), label)

	// ------------------------------------------------------------ Sheet (Dialog)
	function openSheet(title, ...content) {
		sheetEl.hidden = false
		const panel = h('div', { class: 'dp-sheet', role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
			h('div', { class: 'dp-sheet-head' }, h('h3', {}, title), h('button', { class: 'dp-icon-btn', 'aria-label': 'Schließen', onclick: () => dismissSheet() }, svg(ICON.close, 20))),
			h('div', { class: 'dp-sheet-body' }, ...content))
		sheetEl.dpBack = null // eigener Rückweg (z. B. zur Plan-Übersicht) – setzt sheetBack()
		sheetEl.dpFill(h('div', { class: 'dp-sheet-bg', onclick: () => dismissSheet() }), panel)
		// Zurück-Taste des Browsers/Handys: schließt den Dialog bzw. geht eine Ebene zurück
		// Läuft noch das „Zurück“ des vorigen Dialogs (Dialog → Dialog), erst danach eintragen – sonst nimmt es diesen Eintrag weg
		if (!sheetHist) { sheetHist = true; if (ignorePop) rePush = true; else try { history.pushState({ dpSheet: true }, '') } catch (e) { /* egal */ } }
		// Schutz: ein schneller zweiter Klick (z. B. „Einteilen“ doppelt) darf nicht im neuen Dialog landen
		sheetEl.dpGuard = Date.now() + 600
		if (!sheetEl.dpGuardOn) {
			sheetEl.dpGuardOn = true
			const block = (e) => { if (Date.now() < (sheetEl.dpGuard || 0)) { e.stopPropagation(); e.preventDefault() } }
			sheetEl.addEventListener('click', block, true)
			sheetEl.addEventListener('dblclick', block, true)
		}
		requestAnimationFrame(() => sheetEl.classList.add('is-open'))
		return panel
	}
	let sheetHist = false, ignorePop = false, rePush = false
	/** @param {boolean} keepHistory true: Verlaufseintrag stehen lassen (vor einem Seitenwechsel) */
	function closeSheet(keepHistory = false) {
		sheetEl.classList.remove('is-open'); sheetEl.hidden = true; sheetEl.dpFill(); sheetEl.dpBack = null
		if (sheetHist) {
			sheetHist = false
			if (rePush) rePush = false // Eintrag dieses Dialogs gab es noch nicht – kein weiteres „Zurück“
			else if (keepHistory !== true) { ignorePop = true; try { history.back() } catch (e) { ignorePop = false } }
		}
	}
	/** Rückweg für den gerade offenen Dialog: Esc, ✕, Hintergrund und Zurück-Taste führen dorthin statt zu schließen */
	function sheetBack(fn) {
		sheetEl.dpBack = fn
		const x = sheetEl.querySelector('.dp-sheet-head .dp-icon-btn')
		if (x) x.onclick = () => dismissSheet()
	}
	function dismissSheet() { const f = sheetEl.dpBack; if (f) f(); else closeSheet() }
	document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !sheetEl.hidden) { e.preventDefault(); dismissSheet() } })
	window.addEventListener('popstate', () => {
		if (ignorePop) {
			ignorePop = false
			if (rePush) { rePush = false; if (sheetHist && !sheetEl.hidden) try { history.pushState({ dpSheet: true }, '') } catch (e) { /* egal */ } }
			return
		}
		if (sheetEl.hidden || !sheetHist) return
		const f = sheetEl.dpBack
		if (f) { try { history.pushState({ dpSheet: true }, '') } catch (e) { /* egal */ } f() } else { sheetHist = false; closeSheet(true) }
	})
	function ask(title, text, okLabel = 'OK', danger = false) {
		return new Promise((resolve) => {
			openSheet(title, h('p', { class: 'dp-text' }, text), h('div', { class: 'dp-row-end' },
				h('button', { class: 'dp-btn', onclick: () => { closeSheet(); resolve(false) } }, 'Abbrechen'),
				h('button', { class: 'dp-btn ' + (danger ? 'is-danger' : 'is-primary'), onclick: () => { closeSheet(); resolve(true) } }, okLabel)))
		})
	}
	/** Auswahl mit mehreren Knöpfen. options: [[wert, beschriftung, klasse]] → Promise<wert|''> */
	function choose(title, text, options) {
		return new Promise((resolve) => {
			openSheet(title, h('p', { class: 'dp-text' }, text), h('div', { class: 'dp-row-end dp-choose' },
				...options.map(([v, l, c]) => h('button', { class: 'dp-btn ' + (c || ''), onclick: () => { closeSheet(); resolve(v) } }, l))))
		})
	}
	const field = (label, input, cls = '') => h('label', { class: 'dp-field ' + cls }, h('span', {}, label), input)

	/** Konto suchen (für Mitglieder und Verantwortliche). onPick({uid,name}) */
	function userSearch(onPick, placeholder = 'Name suchen …', withExt = false, allowNew = false) {
		const input = h('input', { type: 'search', placeholder })
		const results = h('div', { class: 'dp-chips' })
		// Person ohne Konto gleich hier anlegen
		const newBtn = (name) => h('button', { type: 'button', class: 'dp-chipbtn', onclick: async () => {
			try { const r = await api('POST', '/persons', { name }); input.value = ''; results.dpFill(); onPick({ uid: r.uid, name: r.name, external: true }) } catch (e) { toast(e.message, true) }
		} }, `+ „${name}“ neu anlegen (ohne Konto)`)
		let timer
		input.addEventListener('input', () => {
			clearTimeout(timer)
			timer = setTimeout(async () => {
				if (input.value.trim().length < 2) { results.dpFill(); return }
				try {
					const { users } = await api('GET', '/users?search=' + encodeURIComponent(input.value.trim()) + (withExt ? '&ext=1' : ''))
					results.dpFill(...users.map((u) => h('button', { type: 'button', class: 'dp-chipbtn', onclick: () => { input.value = ''; results.dpFill(); onPick(u) } }, '+ ' + u.name + (u.external ? ' (ohne Konto)' : ''))),
						allowNew && input.value.trim().length > 2 ? newBtn(input.value.trim()) : null,
						users.length || allowNew ? null : h('span', { class: 'dp-hint' }, 'Niemand gefunden.'))
				} catch (e) { /* ignorieren */ }
			}, 250)
		})
		return h('div', { class: 'dp-usersearch' }, input, results)
	}

	/** Vorschlag für den Benutzernamen: „vorname.nachname“ ohne Umlaute */
	const loginFor = (name) => name.trim().toLowerCase().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss')
		.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, '.').replace(/[^a-z0-9._@-]/g, '').replace(/^[._@-]+/, '').slice(0, 64)

	/** Dienstplan-Zugang einer Person ohne Konto (im Bearbeiten-Dialog) */
	function accessPart(p) {
		const login = h('input', { type: 'text', value: p.login || loginFor(p.name), maxlength: 64, autocomplete: 'off', autocapitalize: 'none', spellcheck: 'false' })
		const status = h('p', { class: 'dp-hint' })
		const linkOut = h('div', {})
		let cur = Object.assign({}, p)
		const fmtD = (ts) => new Date(ts * 1000).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' })
		const drawStatus = () => {
			status.textContent = !cur.login ? 'Noch kein Zugang.'
				: cur.loginOff ? 'Zugang gesperrt.'
					: cur.hasPassword ? 'Zugang aktiv' + (cur.lastLogin ? ` · zuletzt angemeldet ${fmtD(cur.lastLogin)}` : ' · noch nie angemeldet') + (cur.invited ? ' · neuer Einladungslink offen' : '') + '.'
						: cur.invited ? 'Eingeladen – Passwort noch nicht festgelegt.' : 'Benutzername vergeben, noch nicht eingeladen.'
			offBtn.hidden = !cur.login || cur.loginOff
			onBtn.hidden = !cur.loginOff
		}
		const run = async (action, ok) => {
			const r = await act(() => api('POST', '/persons/access', { uid: p.uid, action, login: login.value }), ok)
			if (!r) return
			cur = Object.assign(cur, r.person || {})
			login.value = cur.login || login.value
			drawStatus()
			if (r.link) {
				const inp = h('input', { type: 'text', value: r.link, readonly: true })
				const how = action === 'invite' ? (r.mail || r.sms ? `Einladung gesendet${r.mail ? ' per E-Mail' : ''}${r.mail && r.sms ? ' und' : ''}${r.sms ? ' per SMS' : ''}. ` : 'Keine E-Mail-Adresse bzw. Handynummer – bitte den Link selbst weitergeben. ') : ''
				linkOut.dpFill(h('p', { class: 'dp-hint' }, how + `Benutzername „${r.login}“. Der Link gilt 14 Tage und nur einmal:`), inp,
					h('div', { class: 'dp-row-start' }, btn('Link kopieren', async () => { try { await navigator.clipboard.writeText(r.link); toast('Link kopiert') } catch (e) { inp.select() } }, 'is-small')))
			}
		}
		const offBtn = btn('Zugang sperren', () => run('off', 'Zugang gesperrt'), 'is-small is-ghost')
		const onBtn = btn('Entsperren', () => run('on', 'Zugang entsperrt'), 'is-small is-ghost')
		drawStatus()
		const canSend = p.email || (p.phone && S().smsEnabled)
		return h('div', { class: 'dp-access-part' },
			h('div', { class: 'dp-sub' }, 'Dienstplan-Zugang'),
			h('div', { class: 'dp-form' }, field('Benutzername', login, 'is-wide')), status,
			h('p', { class: 'dp-hint' }, 'Die Person legt ihr Passwort über den Einladungslink selbst fest und meldet sich dann hier an: ', h('a', { href: P.base + '/zugang', target: '_blank', class: 'dp-break' }, location.origin + P.base + '/zugang'),
				'. Sie kommt nur in den Dienstplan, nicht in die Nextcloud. Passwort vergessen → neuen Link schicken.'),
			h('div', { class: 'dp-row-start' },
				canSend ? btn(cur.hasPassword ? 'Neuen Link senden' : 'Einladung senden', () => run('invite'), 'is-small is-primary') : null,
				btn(canSend ? 'Nur Link anzeigen' : 'Einladungslink erzeugen', () => run('link'), 'is-small'),
				offBtn, onBtn),
			linkOut)
	}

	/** Person ohne Nextcloud-Konto anlegen (p = null; mit serviceId gleich Mitglied) bzw. Name/E-Mail ändern */
	function personSheet(p, serviceId) {
		const name = h('input', { type: 'text', value: p ? p.name : '', placeholder: 'Vor- und Nachname', maxlength: 100 })
		const mail = h('input', { type: 'email', value: p ? (p.email || '') : '', placeholder: 'name@beispiel.de' })
		const phone = h('input', { type: 'tel', value: p ? (p.phone || '') : '', placeholder: '0171 1234567', maxlength: 32 })
		const withSms = S().smsEnabled || (p && p.phone)
		openSheet(p ? 'Person ohne Konto bearbeiten' : 'Person ohne Konto hinzufügen',
			h('p', { class: 'dp-hint' }, 'Für Personen ohne Nextcloud-Konto. Sie werden ganz normal eingeteilt. Mit einem Dienstplan-Zugang (Benutzername und Passwort, unten) '
				+ 'schauen sie selbst in den Dienstplan, tauschen und stellen ihre Erinnerungen ein – sonst tragen Verantwortliche das für sie ein. Mit E-Mail-Adresse bekommen sie Änderungen und Erinnerungen per Mail.'),
			h('div', { class: 'dp-form' }, field('Name', name, 'is-wide'), field('E-Mail (freiwillig)', mail, 'is-wide'),
				withSms ? field('Handy für SMS-Erinnerung (freiwillig)', phone, 'is-wide') : null),
			withSms ? h('p', { class: 'dp-hint' }, 'Mit Handynummer kommt 1 Tag vor jedem Dienst eine SMS (nachts erst um 8 Uhr). Nur mit Einverständnis der Person eintragen.') : null,
			p ? accessPart(p) : h('p', { class: 'dp-hint' }, 'Den Dienstplan-Zugang richtest du nach dem Hinzufügen über „Bearbeiten“ ein.'),
			h('div', { class: 'dp-row-end' }, btn('Abbrechen', () => closeSheet()), btn(p ? 'Speichern' : 'Hinzufügen', async () => {
				if (!name.value.trim()) { toast('Bitte einen Namen angeben.', true); name.focus(); return }
				const r = await act(() => api('POST', '/persons', { uid: p ? p.uid : '', name: name.value, email: mail.value, phone: phone.value, serviceId: p ? 0 : serviceId }),
					p ? 'Gespeichert' : name.value.trim() + ' hinzugefügt')
				if (r) closeSheet()
				if (r && !p && serviceId && svcById(serviceId)) joined(svcById(serviceId), { uid: r.uid, name: r.name })
			}, 'is-primary')))
		setTimeout(() => name.focus(), 50)
	}

	// ------------------------------------------------------------ Dienst-Filter
	function serviceFilter() {
		const list = services()
		if (list.length < 2) return null
		// Bedienung: „Alle Dienste“ = alles markiert. Antippen eines Dienstes schaltet ihn an/aus.
		// Gedrückt halten (oder Doppelklick) = nur dieser Dienst. Letzten abgewählt → wieder alle.
		const ids = list.map((x) => x.id)
		const set = (arr) => { ui.svcs = arr.length && arr.length < ids.length ? arr : []; saveUi(); renderView() }
		const toggle = (id) => {
			if (id === 'all') return set([])
			const cur = svcAll() ? ids.slice() : ui.svcs.slice()
			set(cur.includes(id) ? cur.filter((x) => x !== id) : [...cur, id])
		}
		const only = (id) => { set([id]); toast(`Nur „${(svcById(id) || {}).name}“ – antippen fügt weitere hinzu`) }
		const chip = (id, label, color) => {
			const on = id === 'all' ? svcAll() : svcOn(id)
			let timer = null, longDone = false
			const el = h('button', {
				class: 'dp-fchip' + (on ? ' is-active' : ''), style: color ? { '--dp-svc': color } : null, 'aria-pressed': on ? 'true' : 'false',
				title: id === 'all' ? 'Alle Dienste zeigen' : 'Antippen: an/aus · Gedrückt halten oder Doppelklick: nur dieser Dienst',
				onclick: () => { if (longDone) { longDone = false; return } toggle(id) },
			}, color ? h('i', { class: 'dp-dot' + (on ? ' is-on' : ''), style: { background: color } }) : null, label)
			if (id !== 'all') {
				const cancel = () => { clearTimeout(timer); timer = null }
				el.addEventListener('pointerdown', () => { longDone = false; cancel(); timer = setTimeout(() => { longDone = true; if (navigator.vibrate) navigator.vibrate(15); only(id) }, 500) })
				el.addEventListener('pointerup', cancel); el.addEventListener('pointerleave', cancel); el.addEventListener('pointercancel', cancel)
				el.addEventListener('contextmenu', (e) => e.preventDefault())
				el.addEventListener('dblclick', (e) => { e.preventDefault(); only(id) })
			}
			return el
		}
		return h('div', { class: 'dp-filter', role: 'toolbar', 'aria-label': 'Dienste filtern' },
			chip('all', 'Alle Dienste'), ...list.map((s) => chip(s.id, s.name, svcColor(s.id))),
			h('span', { class: 'dp-filter-hint' }, 'Gedrückt halten = nur dieser'))
	}

	// ------------------------------------------------------------ Änderungen mitteilen
	/** Freigeben: gleich benachrichtigen oder nicht. → 'send' | 'quiet' | '' */
	const askPublish = (text) => choose('Plan freigeben', text, [['send', 'Freigeben und benachrichtigen', 'is-primary'], ['quiet', 'Nur freigeben – später benachrichtigen'], ['', 'Abbrechen', 'is-ghost']])
	const publishedMsg = (r) => (!r.parts ? 'Es gab nichts freizugeben' : `${r.parts} Einteilung(en) freigegeben` + (r.told ? ` – ${r.told} Person(en) benachrichtigt` : '') + mailFailed(r))
	const mailFailed = (r) => ((r.failed || []).length ? `. ⚠ E-Mail fehlgeschlagen bei: ${r.failed.join(', ')} – Mailserver prüfen.` : '')
	const pendingList = () => (B && B.pending) || []
	const peopleCount = (n) => (n === 1 ? '1 Person' : n + ' Personen')

	/** Leiste oben: Änderungen, von denen die Eingeteilten noch nichts wissen */
	function pendingBar() {
		const l = pendingList()
		if (!l.length) return null
		const urgent = l.some((x) => x.urgent)
		return h('div', { class: 'dp-pending' + (urgent ? ' is-urgent' : ''), role: 'status' },
			h('div', { class: 'dp-grow' }, h('strong', {}, `${peopleCount(l.length)} ${l.length === 1 ? 'weiß' : 'wissen'} noch nichts von Änderungen am Plan.`),
				urgent ? h('div', {}, 'Mindestens ein Dienst beginnt in den nächsten 24 Stunden.') : null),
			btn('Ansehen und senden', () => pendingSheet(), 'is-small is-primary'))
	}

	function pendingSheet() {
		const list = pendingList()
		if (!list.length) { closeSheet(); return }
		const rows = list.map((x) => ({ x, box: h('input', { type: 'checkbox', checked: true, 'aria-label': x.name }) }))
		const chosen = () => rows.filter((r) => r.box.checked).map((r) => r.x.uid)
		const msg = h('input', { type: 'text', maxlength: 500, placeholder: 'optional, z. B. „Bitte schon um 9:30 Uhr da sein“' })
		const run = async (send) => {
			const uids = chosen()
			if (!uids.length) { toast('Bitte mindestens eine Person wählen.', true); return }
			if (!send && !await ask('Nicht benachrichtigen?', `${peopleCount(uids.length)} ${uids.length === 1 ? 'bekommt' : 'bekommen'} keine Nachricht über diese Änderungen. Im Plan stehen sie trotzdem.`, 'Ohne Nachricht erledigen', true)) { pendingSheet(); return }
			const r = await act(() => api('POST', '/changes', { send, uids, message: msg.value }))
			if (r) { closeSheet(); toast(send ? `${peopleCount(r.people)} benachrichtigt` + mailFailed(r) : 'Erledigt – niemand wurde benachrichtigt', !!(r.failed || []).length) }
		}
		const go = btn('', () => run(true), 'is-primary')
		const label = () => { go.textContent = `Senden an ${peopleCount(chosen().length)}` }
		rows.forEach((r) => r.box.addEventListener('change', label)); label()
		openSheet('Änderungen mitteilen',
			h('p', { class: 'dp-hint' }, 'Jede Person bekommt eine einzige Nachricht mit dem aktuellen Stand – per Nextcloud, E-Mail und Push, wie sie es eingestellt hat.'),
			h('ul', { class: 'dp-list dp-pendlist' }, ...rows.map(({ x, box }) => h('li', {}, h('label', {}, box, h('span', { class: 'dp-grow' },
				h('strong', {}, x.name), x.urgent ? h('span', { class: 'dp-tag dp-tag-open' }, 'bald') : null,
				!x.reachable ? h('span', { class: 'dp-tag dp-tag-off', title: 'Kein Konto und keine E-Mail-Adresse – bitte selbst Bescheid sagen' }, 'nicht erreichbar') : null,
				...x.lines.slice(0, 4).map((l) => h('div', { class: 'dp-hint' }, l.text)),
				x.lines.length > 4 ? h('details', {}, h('summary', {}, `${x.lines.length - 4} weitere`), ...x.lines.slice(4).map((l) => h('div', { class: 'dp-hint' }, l.text))) : null))))),
			h('div', { class: 'dp-form' }, field('Nachricht dazu', msg, 'is-wide')),
			h('div', { class: 'dp-row-end' }, btn('Nicht benachrichtigen', () => run(false), 'is-ghost'), go))
	}

	// ------------------------------------------------------------ Wer dient?
	const castGroups = () => (B && S().castGroups) || []
	/** Wer darf eintragen? 'all' alle Gruppen, 'own' nur die eigenen, '' niemand */
	const castMode = () => (B && S().castEdit && S().castEdit.mode) || ''
	const canCastGroup = (id) => castMode() === 'all' || (castMode() === 'own' && S().castEdit.groups.includes(id))
	const castColor = (id) => { const l = castGroups(), i = l.findIndex((g) => g.id === id); return (l[i] || {}).color || SERIES_COLORS[(i + 5 + SERIES_COLORS.length) % SERIES_COLORS.length] }
	const remember = (u) => { if (S().people && !S().people[u.uid]) S().people = Object.assign({}, S().people, { [u.uid]: u.name }) }

	/** „Es dienen: Kinderchor (Anna Berger)“ */
	function castLine(ev) {
		const cast = ev.cast || []
		if (!cast.length) return null
		return h('div', { class: 'dp-cast' }, h('span', { class: 'dp-hint' }, 'Es dienen:'), ...cast.map((c) => {
			const names = c.uids.map((u) => (u === me() ? 'du' : nameOf(u))).join(', ')
			return h('span', { class: 'dp-svc-tag', style: { '--dp-svc': c.group ? castColor(c.group) : '#64748b' } }, c.group ? c.name + (names ? ` (${names})` : '') + (c.program ? ' · Programm' : '') : names)
		}))
	}

	/** Personen als Chips mit ✕ und Suche */
	function peopleField(uids, onChange, placeholder) {
		const chips = h('div', { class: 'dp-chips' })
		const draw = () => chips.dpFill(...uids.map((u, i) => h('span', { class: 'dp-chipbtn is-on' }, nameOf(u),
			h('button', { type: 'button', class: 'dp-chip-x2', 'aria-label': nameOf(u) + ' entfernen', onclick: () => { uids.splice(i, 1); draw(); if (onChange) onChange() } }, '✕'))))
		draw()
		return h('div', {}, chips, userSearch((u) => { remember(u); if (!uids.includes(u.uid)) { uids.push(u.uid); draw(); if (onChange) onChange() } }, placeholder, true, true))
	}

	/**
	 * Antippen, wer an einem Termin dient: Gruppen an/aus, bei mehreren Dirigenten wahlweise nur einer, dazu einzelne Personen.
	 * get() → { groups: [{id, uids}], people: [uid] }
	 */
	function castPicker(ev, onChange) {
		const on = new Map(), people = [], prog = new Set()
		for (const c of ev.cast || []) { if (c.group && c.program) prog.add(c.group); if (c.group) on.set(c.group, c.fixed ? c.uids.slice() : []); else people.push(...c.uids) }
		const el = h('div', { class: 'dp-castpick' })
		let adding = false
		const changed = () => { draw(); if (onChange) onChange(get()) }
		const full = castMode() === 'all'
		const get = () => ({ groups: [...on].map(([id, uids]) => ({ id, uids, program: prog.has(id) })), people: people.slice() })
		const draw = () => {
			const groups = castGroups()
			el.dpFill(
				h('div', { class: 'dp-chips' }, ...groups.map((g) => h('button', { type: 'button', class: 'dp-chipbtn' + (on.has(g.id) ? ' is-on' : ''), style: { '--dp-svc': castColor(g.id) }, 'aria-pressed': on.has(g.id) ? 'true' : 'false', disabled: !canCastGroup(g.id),
					onclick: () => { if (on.has(g.id)) on.delete(g.id); else on.set(g.id, []); changed() } }, h('i', { class: 'dp-dot', style: { background: castColor(g.id) } }), g.name)),
				...people.map((u, i) => h('span', { class: 'dp-chipbtn is-on' }, nameOf(u), !full ? null : h('button', { type: 'button', class: 'dp-chip-x2', 'aria-label': nameOf(u) + ' entfernen', onclick: () => { people.splice(i, 1); changed() } }, '✕'))),
				full && isManager() ? h('button', { type: 'button', class: 'dp-chipbtn dp-addperson', onclick: () => { adding = !adding; draw() } }, '+ Person') : null),
				...groups.filter((g) => on.has(g.id) && canCastGroup(g.id) && g.leaders.length > 1).map((g) => {
					const cur = on.get(g.id)
					const opt = (label, uids, sel) => h('button', { type: 'button', class: sel ? 'is-active' : '', onclick: () => { on.set(g.id, uids); changed() } }, label)
					return h('div', { class: 'dp-castlead' }, h('span', { class: 'dp-hint' }, g.name + ' leitet:'),
						h('div', { class: 'dp-seg' }, opt('alle', [], !cur.length), ...g.leaders.map((u) => opt(nameOf(u), [u], cur.length === 1 && cur[0] === u))))
				}),
				// hat die Gruppe an diesem Termin ein Programm?
				on.size ? h('div', { class: 'dp-castlead' }, h('span', { class: 'dp-hint' }, 'mit Programm:'), ...groups.filter((g) => on.has(g.id)).map((g) => {
					const cb = h('input', { type: 'checkbox', checked: prog.has(g.id), disabled: !canCastGroup(g.id) })
					cb.addEventListener('change', () => { if (cb.checked) prog.add(g.id); else prog.delete(g.id); changed() })
					return h('label', { class: 'dp-mini-switch' }, cb, h('span', {}, g.name))
				})) : null,
				adding ? userSearch((u) => { remember(u); adding = false; if (!people.includes(u.uid)) people.push(u.uid); changed() }, 'Einzelne Person suchen …', true, true) : null)
		}
		draw()
		return { el, get }
	}

	/** Durch „Wer dient?“ doppelt Eingeteilte: Ersatz suchen lassen oder selbst ändern */
	async function castConflicts(eventId, conflicts) {
		if (!conflicts || !conflicts.length) return
		if (!conflicts.some((x) => canSvc(x.service))) { toast(castInformed(conflicts)); return }
		const c = await choose('Schon anderweitig eingeteilt', conflicts.map((x) => `${x.name} (${x.label}) – ${x.why}`).join('; ') + '. Soll die App Ersatz einteilen?',
			[['fix', 'Automatisch ersetzen', 'is-primary'], ['', 'Selbst ändern', 'is-ghost']])
		if (c) await castFix(eventId)
	}
	const castInformed = (l) => `Gespeichert. ${l.map((x) => `${x.name} (${x.label})`).join(', ')} braucht Ersatz – die Verantwortlichen wissen Bescheid.`
	async function castFix(eventId) {
		const r = await act(() => api('POST', '/cast/fix', { eventId }))
		if (!r) return
		if (r.open.length) toast(`Kein Ersatz gefunden für: ${r.open.map((x) => `${x.name} (${x.label})`).join(', ')} – bitte selbst ändern.`, true)
		else toast(r.replaced.map((x) => `${x.label}: ${x.new} statt ${x.old}`).join(' · '))
	}
	function castSheet(ev) {
		const pick = castPicker(ev)
		openSheet(`Wer dient? – ${ev.title}, ${fmtWhen(ev)}`,
			castGroups().length ? null : h('p', { class: 'dp-hint' }, 'Noch keine Gruppen – anlegen unter Mehr → Wer dient?'),
			pick.el, h('p', { class: 'dp-hint' }, 'Wer hier dient, wird zur selben Zeit für keinen anderen Dienst eingeteilt.'),
			h('div', { class: 'dp-row-end' }, btn('Speichern', async () => {
				const r = await act(() => api('POST', '/cast', Object.assign({ eventId: ev.id }, pick.get())), 'Gespeichert')
				if (r) { closeSheet(); castConflicts(ev.id, r.conflicts) }
			}, 'is-primary')))
	}

	/** Mehr → Wer dient?: alle kommenden Termine untereinander, Gruppe antippen genügt */
	const castQueue = {} // je Termin: Speichern der Reihe nach
	let castTimer = null
	const ICON_EDIT = 'M3 17.2V21h3.8L17.8 10 14 6.2 3 17.2zM20.7 7a1 1 0 0 0 0-1.4l-2.3-2.3a1 1 0 0 0-1.4 0L15.2 5 19 8.8 20.7 7z'
	const ICON_TRASH = 'M6 19a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z'
	/** Neu laden, aber nicht mitten in einer Eingabe */
	const softRefresh = () => { const el = document.activeElement; if (el && el.closest && el.closest('.dp-castnote, .dp-castpick') && el.tagName === 'INPUT') { clearTimeout(castTimer); castTimer = setTimeout(softRefresh, 1500) } else refresh(true) }
	/** Text zu einem Termin, z. B. „Samaritergruppe zu Besuch“ – antippen, schreiben, fertig */
	function noteLine(ev) {
		const box = h('div', { class: 'dp-castnote' })
		const draw = (edit) => {
			if (!edit) { box.dpFill(h('button', { type: 'button', class: 'dp-link', disabled: !online, onclick: () => draw(true) }, ev.note ? '„' + ev.note + '“' : '+ Text')); return }
			const inp = h('input', { type: 'text', maxlength: 500, value: ev.note || '', placeholder: 'z. B. Samaritergruppe zu Besuch' })
			let done = false
			const save = async () => {
				if (done) return
				done = true
				const v = inp.value.trim(), old = ev.note || ''
				ev.note = v; draw(false)
				if (v === old) return
				try { await api('POST', '/events', { id: ev.id, note: v }); softRefresh() } catch (e) { ev.note = old; draw(false); toast(e.message, true) }
			}
			inp.addEventListener('blur', save)
			inp.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); save() } else if (e.key === 'Escape') { done = true; draw(false) } })
			box.dpFill(inp); inp.focus()
		}
		draw(false)
		return box
	}
	function moreCast() {
		const groups = castGroups()
		const now = Date.now() / 1000
		const all = allEvents(true).filter((e) => !e.cancelled && !e.allweek && e.end > now)
		const std = all.filter((e) => !e.special), extra = all.filter((e) => e.special)
		const titles = [...new Set(std.map((e) => e.title))]
		if (ui.castTitle === undefined) ui.castTitle = titles.find((t) => /gottesdienst/i.test(t)) || ''
		if (ui.castTitle && !titles.includes(ui.castTitle)) ui.castTitle = ''
		const evs = std.filter((e) => !ui.castTitle || e.title === ui.castTitle)
		const n = ui.castMore || 12
		const saveCast = (ev, val) => {
			// Anzeige sofort anpassen, im Hintergrund speichern
			ev.cast = [...val.groups.map((g) => { const x = groups.find((y) => y.id === g.id); return { group: g.id, name: x.name, color: x.color, uids: g.uids.length ? g.uids : x.leaders, fixed: !!g.uids.length, program: !!g.program } }),
				...(val.people.length ? [{ group: 0, name: '', color: null, uids: val.people, fixed: true }] : [])]
			clearTimeout(castTimer)
			castQueue[ev.id] = (castQueue[ev.id] || Promise.resolve()).then(() => api('POST', '/cast', Object.assign({ eventId: ev.id }, val))).then((r) => {
				if (r.conflicts.length && !r.conflicts.some((x) => canSvc(x.service))) toast(castInformed(r.conflicts))
				clearTimeout(castTimer); castTimer = setTimeout(softRefresh, 900)
			}).catch((e) => { toast(e.message, true); refresh(true) })
		}
		const row = (ev, withTitle) => {
			const pick = castPicker(ev, (val) => saveCast(ev, val))
			const freed = (ev.parts || []).flatMap((p) => (p.warnings || []).filter((w) => / – bitte ersetzen\.$/.test(w)))
			return h('li', { class: 'dp-castrow' }, h('div', { class: 'dp-castwhen' }, h('strong', {}, fmtDay(ev.start)), ' ', fmtTime(ev.start), withTitle ? h('div', { class: 'dp-casttitle' }, ev.title) : null),
				h('div', { class: 'dp-grow' }, ev.line ? h('div', { class: 'dp-hint' }, 'Hinweiszeile') : pick.el, isLead() ? noteLine(ev) : ev.note ? h('div', { class: 'dp-hint' }, ev.note) : null,
					freed.length ? h('div', { class: 'dp-castwarn' }, h('span', { class: 'dp-grow' }, '⚠ ' + freed.join(' ')), btn('Automatisch ersetzen', () => castFix(ev.id), 'is-small')) : null),
				isLead() ? h('span', { class: 'dp-castact' }, h('button', { class: 'dp-icon-btn', title: 'Veranstaltung bearbeiten', 'aria-label': `${ev.title}, ${fmtDay(ev.start)} bearbeiten`, disabled: !online, onclick: () => eventSheet(ev) }, svg(ICON_EDIT, 17)),
					h('button', { class: 'dp-icon-btn', title: 'Veranstaltung löschen', 'aria-label': `${ev.title}, ${fmtDay(ev.start)} löschen`, disabled: !online, onclick: () => removeEvent(ev) }, svg(ICON_TRASH, 17))) : null)
		}
		const suggest = ['Chor', 'Kinderchor', 'Posaunen', 'Kinderstunde'].filter((x) => !groups.find((g) => g.name.toLowerCase() === x.toLowerCase()))
		return [
			h('section', { class: 'dp-card' }, h('div', { class: 'dp-card-head' }, h('h3', {}, 'Wer dient?'), h('span', { class: 'dp-row' }, btn('Drucken', () => printCast(todayIso(), isoAddMonths(todayIso(), 3)), 'is-small is-ghost', { offlineOk: false }),
				isLead() ? btn('+ Veranstaltung', () => eventSheet(null), 'is-small') : null)),
				h('p', { class: 'dp-hint' }, castMode() === 'own' ? 'Trage hier ein, wann deine Gruppe dient – antippen genügt, wird sofort gespeichert.' : groups.length ? 'Gruppe antippen – wird sofort gespeichert. Dirigenten (und auf Wunsch die Mitglieder) werden zu dieser Zeit für nichts anderes eingeteilt.' : 'Lege zuerst unten die Gruppen an, z. B. Chor oder Kinderchor. Danach tippst du sie hier bei jedem Termin nur noch an.'),
				titles.length > 1 ? h('div', { class: 'dp-chips dp-casttitles' }, ...['', ...titles].slice(0, 9).map((t) => h('button', { type: 'button', class: 'dp-chipbtn' + (ui.castTitle === t ? ' is-on' : ''), onclick: () => { ui.castTitle = t; renderView() } }, t || 'Alle Termine'))) : null,
				evs.length ? h('ul', { class: 'dp-list dp-castlist' }, ...evs.slice(0, n).map((e) => row(e, !ui.castTitle))) : h('p', { class: 'dp-hint' }, 'Keine kommenden Standardveranstaltungen.'),
				evs.length > n ? h('div', { class: 'dp-row-start' }, btn(`${Math.min(12, evs.length - n)} weitere zeigen`, () => { ui.castMore = n + 12; renderView() }, 'is-small')) : null),
			extra.length ? h('details', { class: 'dp-card dp-castextra', open: !!ui.castExtra, ontoggle: (e) => { ui.castExtra = e.currentTarget.open } }, h('summary', {}, `Sonderveranstaltungen (${extra.length})`),
				h('ul', { class: 'dp-list dp-castlist' }, ...extra.map((e) => row(e, true)))) : null,
			!isLead() ? null : h('section', { class: 'dp-card' }, h('div', { class: 'dp-card-head' }, h('h3', {}, 'Gruppen'), btn('+ Neue Gruppe', () => groupSheet(null), 'is-small is-primary')),
				groups.length ? h('ul', { class: 'dp-list' }, ...groups.map((g) => h('li', {}, h('i', { class: 'dp-dot', style: { background: castColor(g.id) } }),
					h('span', { class: 'dp-grow' }, h('strong', {}, g.name), h('div', { class: 'dp-hint' }, (g.leaders.length ? 'Leitung: ' + g.leaders.map(nameOf).join(', ') : 'Noch niemand als Leitung eingetragen')
						+ (g.musician ? ' · Druck: Spalte „Musikanten“' : '')
						+ (g.freeMembers ? ` · Mitglieder auch befreit (${(g.members || []).length}${g.gid ? ' + Nextcloud-Gruppe' : ''})` : ''))),
					btn('Ändern', () => groupSheet(g), 'is-small')))) : null,
				suggest.length ? h('div', { class: 'dp-chips' }, ...suggest.map((x) => h('button', { type: 'button', class: 'dp-chipbtn', onclick: () => groupSheet(null, x) }, '+ ' + x))) : null),
			isLead() ? castPrintCard(all) : null,
			isLead() ? castEditorsCard() : null]
	}
	/** Druck-Regeln: welche regelmäßigen Termine auf dem Blatt „Wer dient?“ stehen */
	function castPrintCard(all) {
		const rules = Object.assign({}, S().castPrint || {})
		const titles = [...new Set([...(B.series || []).filter((s) => s.kind !== 'week' && !s.special).map((s) => s.title), ...Object.keys(rules)])]
		if (!titles.length) return null
		const listId = 'dp-print-except'
		const save = () => act(() => api('POST', '/cast/print', { rules: Object.entries(rules).map(([title, r]) => Object.assign({ title }, r)) }), 'Gespeichert')
		return h('section', { class: 'dp-card' }, h('h3', {}, 'Was steht auf dem Druckblatt?'),
			h('p', { class: 'dp-hint' }, 'Für jede regelmäßige Veranstaltung. Die Termine selbst bleiben, sie werden nur nicht gedruckt. Einzelne Termine: Bearbeiten → Weitere Optionen → „Auf dem Druckblatt“.'),
			h('datalist', { id: listId }, ...[...new Set(all.map((e) => e.title))].map((t) => h('option', { value: t }))),
			...titles.map((t) => {
				const r = rules[t] || { mode: '', except: '' }
				const mode = h('select', {}, h('option', { value: '' }, 'drucken'), h('option', { value: 'cast' }, 'nur drucken, wenn jemand dient oder ein Text dasteht'), h('option', { value: 'never' }, 'nicht drucken'))
				mode.value = r.mode
				const except = h('input', { type: 'text', maxlength: 100, value: r.except, placeholder: 'z. B. Jugend', list: listId })
				const fEx = field('aber nicht an Tagen mit (Teil des Titels genügt)', except, 'is-wide')
				const sync = () => { fEx.style.display = mode.value === 'never' ? 'none' : '' }
				const change = () => { rules[t] = { mode: mode.value, except: except.value.trim() }; sync(); save() }
				mode.addEventListener('change', change); except.addEventListener('change', change); sync()
				const state = { '': 'wird gedruckt', cast: 'nur, wenn jemand dient', never: 'wird nicht gedruckt' }[r.mode] + (r.except && r.mode !== 'never' ? `, nicht an Tagen mit „${r.except}“` : '')
				return h('details', { class: 'dp-printrule', open: ui.printRule === t, ontoggle: (e) => { if (e.currentTarget.open) ui.printRule = t; else if (ui.printRule === t) ui.printRule = null } },
					h('summary', {}, h('strong', {}, t), h('span', { class: 'dp-hint' }, ' ' + state)), h('div', { class: 'dp-form' }, field('Auf dem Druckblatt', mode, 'is-wide'), fEx))
			}))
	}
	/** Wer darf eintragen, wer dient? */
	function castEditorsCard() {
		const e = S().castEditors || { managers: false, leaders: false, people: [] }
		const people = e.people.slice()
		const box = (on) => h('input', { type: 'checkbox', checked: on })
		const lead = box(e.leaders), man = box(e.managers)
		const save = async () => { if (await act(() => api('POST', '/cast/editors', { managers: man.checked, leaders: lead.checked, people }), 'Gespeichert')) renderView() }
		lead.addEventListener('change', save); man.addEventListener('change', save)
		return h('section', { class: 'dp-card' }, h('h3', {}, 'Wer darf das eintragen?'),
			h('p', { class: 'dp-hint' }, 'Gesamtverantwortliche immer. Zusätzlich:'),
			h('label', { class: 'dp-switch' }, lead, h('span', {}, 'Dirigenten bzw. Leitung – nur für ihre eigene Gruppe')),
			h('label', { class: 'dp-switch' }, man, h('span', {}, 'Verantwortliche der Dienste – für alle Gruppen')),
			h('div', { class: 'dp-sub' }, 'Einzelne Personen – für alle Gruppen'), peopleField(people, save, 'Person suchen …'))
	}
	function groupSheet(g, preset = '') {
		const name = h('input', { type: 'text', maxlength: 100, value: g ? g.name : preset, placeholder: 'z. B. Kinderchor' })
		const leaders = g ? g.leaders.slice() : [], members = g ? (g.members || []).slice() : []
		const col = colorPicker(g ? g.color : null, g ? castColor(g.id) : SERIES_COLORS[(castGroups().length + 5) % SERIES_COLORS.length])
		const free = h('input', { type: 'checkbox', checked: !!(g && g.freeMembers) })
		const mus = h('input', { type: 'checkbox', checked: g ? !!g.musician : /gitarre|streicher|posaun|flöte|orchester|musik/i.test(preset) })
		const gid = h('select', {}, h('option', { value: '' }, '– keine –'), ...(S().groups || []).map((x) => h('option', { value: x.id }, x.name)))
		gid.value = (g && g.gid) || ''
		const memBox = h('div', {}, h('div', { class: 'dp-sub' }, 'Mitglieder'), peopleField(members, null, 'Mitglied suchen …'), h('div', { class: 'dp-form' }, field('und alle aus der Nextcloud-Gruppe', gid, 'is-wide')))
		const sync = () => { memBox.hidden = !free.checked }
		free.addEventListener('change', sync); sync()
		openSheet(g ? 'Gruppe ändern' : 'Neue Gruppe',
			h('div', { class: 'dp-form' }, field('Name', name, 'is-wide')),
			h('div', { class: 'dp-sub' }, 'Dirigenten bzw. Leitung (immer befreit)'), peopleField(leaders, null, 'Person suchen …'),
			h('label', { class: 'dp-switch' }, free, h('span', {}, 'Auch die Mitglieder von anderen Diensten befreien')), memBox,
			h('label', { class: 'dp-switch' }, mus, h('span', {}, 'Im Druck in der gemeinsamen Spalte „Musikanten“ (z. B. Gitarre, Streicher)')),
			h('details', { class: 'dp-more-opts' }, h('summary', {}, 'Farbe'), col.el),
			h('div', { class: 'dp-row-end' },
				g ? btn('Löschen', async () => { if (await ask('Gruppe löschen?', `„${g.name}“ löschen? Sie verschwindet auch aus allen Terminen.`, 'Löschen', true)) act(() => api('DELETE', '/groups/' + g.id), 'Gelöscht') }, 'is-danger') : null,
				btn('Speichern', async () => {
					const r = await act(() => api('POST', '/groups', { id: g ? g.id : 0, name: name.value, color: col.get(), leaders, members, gid: gid.value, freeMembers: free.checked, musician: mus.checked }), 'Gespeichert')
					if (r) closeSheet()
				}, 'is-primary')))
	}

	// ------------------------------------------------------------ Termin-Karte
	let slotDrag = null
	function eventCard(ev, opts = {}) {
		const open = openKeys(), pend = pendingKeys()
		const classes = ['dp-ev']
		if (isMine(ev)) classes.push('is-mine')
		if (ev.cancelled) classes.push('is-cancelled')
		if (isDraft(ev)) classes.push('is-draft')
		if (ev.id === ui.draft) classes.push('is-focus')
		const badges = []
		if (ev.cancelled) badges.push(h('span', { class: 'dp-tag dp-tag-off' }, 'abgesagt'))
		if (hasKey(ev, open)) badges.push(h('span', { class: 'dp-tag dp-tag-open' }, 'Ersatz gesucht'))
		if (hasKey(ev, pend)) badges.push(h('span', { class: 'dp-tag dp-tag-req' }, 'Tauschanfrage'))
		if (!ev.allweek && feiertag(parts(ev.start).iso)) badges.push(h('span', { class: 'dp-tag dp-tag-fei' }, feiertag(parts(ev.start).iso)))
		const future = ev.end * 1000 > Date.now()
		const blocks = (opts.all ? (ev.parts || []) : partsOf(ev)).map((part) => {
			const s = svcById(part.service)
			if (!s) return null
			const a = assignOf(part)
			const kinds = kindsOf(s), multi = kinds.length > 1
			// mehrere Personen auf einem Platz: alle Namen in einer Zeile, jeder einzeln antippbar
			const manyRow = (k) => {
				const mineP = k.slots.find((p) => a[p] === me())
				const canEdit = s.canManage && future && !ev.cancelled
				const acts = []
				if (!ev.cancelled && future) {
					if (mineP && part.published) acts.push(btn('Tauschen …', () => swapSheet(ev, s.id, mineP), 'is-small'))
					const so = !mineP && B.swaps.openSlots.find((x) => x.eventId === ev.id && x.serviceId === s.id && k.slots.includes(x.position) && !(x.problems || []).length)
					if (so) acts.push(btn('Übernehmen', () => act(() => api('POST', `/swaps/${so.id}/take`, {}), 'Dienst übernommen'), 'is-small is-primary'))
				}
				return h('div', { class: 'dp-slot is-many' + (mineP ? ' is-me' : '') + (k.slots.some((p) => !a[p]) ? ' is-empty' : '') },
					h('span', { class: 'dp-pos', style: { '--dp-svc': slotColor(s.id, k.slots[0]) } }, k.name),
					h('span', { class: 'dp-names' }, ...k.slots.map((p) => {
						const uid = a[p]
						const txt = uid ? (uid === me() ? nameOf(uid) + ' (du)' : nameOf(uid)) : (open.has(slotKey(ev.id, s.id, p)) ? 'Ersatz gesucht' : 'offen')
						const cls = 'dp-nm' + (uid ? '' : ' is-open') + (uid === me() ? ' is-me' : '')
						return canEdit ? h('button', { class: cls, title: uid ? 'Antippen: andere Person wählen' : 'Antippen: Person wählen', disabled: !online, onclick: () => candidateSheet(ev, s.id, p, uid) }, txt) : h('span', { class: cls }, txt)
					})),
					h('span', { class: 'dp-slot-act' }, ...acts))
			}
			const slots = kinds.flatMap((k) => (k.slots.length > 1 ? [manyRow(k)] : k.slots.map((p) => {
				const pname = k.name
				const uid = a[p]
				const searching = !uid && open.has(slotKey(ev.id, s.id, p))
				const mineSlot = uid === me()
				const actions = []
				if (!ev.cancelled && future) {
					if (mineSlot && part.published) actions.push(btn('Tauschen …', () => swapSheet(ev, s.id, p), 'is-small'))
					const slotOpen = B.swaps.openSlots.find((x) => x.eventId === ev.id && x.serviceId === s.id && x.position === p && !(x.problems || []).length)
					if (slotOpen) actions.push(btn('Übernehmen', () => act(() => api('POST', `/swaps/${slotOpen.id}/take`, {}), 'Dienst übernommen'), 'is-small is-primary'))
					if (s.canManage) actions.push(btn(uid ? 'Ändern' : 'Besetzen', () => candidateSheet(ev, s.id, p, uid), 'is-small is-ghost'))
				}
				const row = h('div', { class: 'dp-slot' + (mineSlot ? ' is-me' : '') + (!uid ? ' is-empty' : '') + (searching ? ' is-searching' : '') },
					h('span', { class: 'dp-pos', style: { '--dp-svc': slotColor(s.id, p) } }, multi ? pname : s.name),
					h('span', { class: 'dp-slot-name' }, uid ? nameOf(uid) : (searching ? 'Ersatz gesucht' : 'offen'), mineSlot ? h('span', { class: 'dp-you' }, 'du') : null),
					h('span', { class: 'dp-slot-act' }, ...actions))
				// am Rechner: Namen auf einen anderen Platz desselben Dienstes ziehen = tauschen
				if (s.canManage && future && !ev.cancelled && s.positions.length > 1 && online && !s.fixedPositions) {
					row.setAttribute('draggable', 'true')
					row.title = 'Auf einen anderen Platz ziehen = tauschen'
					row.addEventListener('dragstart', (e) => { slotDrag = { ev: ev.id, sid: s.id, p }; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', String(p)); row.classList.add('is-drag') })
					row.addEventListener('dragend', () => { row.classList.remove('is-drag'); slotDrag = null })
					row.addEventListener('dragover', (e) => { if (slotDrag && slotDrag.ev === ev.id && slotDrag.sid === s.id && slotDrag.p !== p) { e.preventDefault(); row.classList.add('is-over') } })
					row.addEventListener('dragleave', () => row.classList.remove('is-over'))
					row.addEventListener('drop', (e) => {
						e.preventDefault(); row.classList.remove('is-over')
						const src = slotDrag; slotDrag = null
						if (src && src.ev === ev.id && src.sid === s.id && src.p !== p) act(() => api('POST', '/assign/swap', { eventId: ev.id, serviceId: s.id, a: src.p, b: p }), 'Plätze getauscht')
					})
				}
				return row
			})))
			const canSwap = s.canManage && future && !ev.cancelled && multi && Object.keys(a).length && !s.fixedPositions
			const swapBtn = canSwap ? h('button', { class: 'dp-btn is-small is-ghost dp-swapbtn', title: 'Plätze tauschen', disabled: !online, onclick: async () => {
				const pair = await chooseSwap(s, a)
				if (!pair) return
				act(() => api('POST', '/assign/swap', { eventId: ev.id, serviceId: s.id, a: pair[0], b: pair[1] }), 'Plätze getauscht')
			} }, '⇅ Plätze tauschen') : null
			const showHead = s.positions.length > 1 || !part.published || (ev.parts || []).length > 1
			const warns = s.canManage ? (part.warnings || []) : []
			if (opts.fold) {
				// auf-/zuklappbar: zugeklappt stehen die Namen hinter dem Dienst, offene Plätze farbig
				const key = `${ev.id}:${s.id}`
				const folded = isFolded(key)
				const expand = (e) => { e.stopPropagation(); setFold(key, false) }
				const toggle = () => setFold(key, !folded)
				const names = h('span', { class: 'dp-fold-names', title: 'Doppelklick: Kürzel ⇄ volle Namen' }, ...s.positions.map((pname, i) => {
					const uid = a[i + 1]
					const label = multi ? pname + ': ' : ''
					if (!uid) {
						const searching = open.has(slotKey(ev.id, s.id, i + 1))
						return h('button', { class: 'dp-fn is-open', title: label + (searching ? 'Ersatz gesucht' : 'offen') + ' – antippen zum Aufklappen', onclick: expand }, searching ? 'Ersatz gesucht' : 'offen')
					}
					const mine = uid === me()
					return h('span', { class: 'dp-fn' + (mine ? ' is-me' : ''), title: label + nameOf(uid) }, mine ? 'Du' : (ui.nameFull ? nameOf(uid) : shortName(uid)))
				}))
				onDouble(names, (e) => { if (e.target.closest('button')) return; ui.nameFull = !ui.nameFull; saveUi(); renderView() })
				const empty = s.positions.filter((_, i) => !a[i + 1]).length
				const head = h('div', { class: 'dp-part-head is-fold' + (folded ? ' is-folded' : '') + (empty && !ev.cancelled ? ' has-open' : ''), onclick: (e) => { if (!e.target.closest('.dp-fold-names, .dp-swapbtn, .dp-warn-mini')) toggle() } },
					h('button', { class: 'dp-fold', 'aria-expanded': folded ? 'false' : 'true', title: folded ? 'Aufklappen' : 'Zuklappen' },
						h('span', { class: 'dp-fold-arrow', 'aria-hidden': 'true' }), h('i', { class: 'dp-dot', style: { background: svcColor(s.id) } }), h('strong', {}, s.name)),
					!part.published ? h('span', { class: 'dp-tag dp-tag-draft' }, 'Entwurf') : null,
					folded ? names : null,
					folded && warns.length ? h('button', { class: 'dp-warn-mini', title: warns.join(' '), onclick: expand }, '⚠ ' + warns.length) : null,
					!folded ? swapBtn : null)
				return h('div', { class: 'dp-part' + (folded ? ' is-folded' : ''), style: { '--dp-svc': svcColor(s.id) } },
					head,
					folded ? null : h('div', { class: 'dp-slots' }, ...slots),
					!folded ? partHint(ev, part) : null,
					!folded && warns.length ? h('ul', { class: 'dp-warn' }, ...warns.map((w) => h('li', {}, w))) : null)
			}
			return h('div', { class: 'dp-part', style: { '--dp-svc': svcColor(s.id) } },
				showHead && s.positions.length > 1 ? h('div', { class: 'dp-part-head' }, h('i', { class: 'dp-dot', style: { background: svcColor(s.id) } }), h('strong', {}, s.name),
					!part.published ? h('span', { class: 'dp-tag dp-tag-draft' }, 'Entwurf') : null, swapBtn) : null,
				s.positions.length === 1 && !part.published ? h('div', { class: 'dp-part-head is-mini' }, h('span', { class: 'dp-tag dp-tag-draft' }, 'Entwurf: ' + s.name)) : null,
				h('div', { class: 'dp-slots' }, ...slots),
				partHint(ev, part),
				s.canManage && (part.warnings || []).length ? h('ul', { class: 'dp-warn' }, ...part.warnings.map((w) => h('li', {}, w))) : null)
		})
		return h('article', { class: classes.join(' '), style: { '--dp-series': seriesColor(ev) } },
			h('div', { class: 'dp-ev-head' },
				h('div', { class: 'dp-ev-when' }, ev.allweek ? h('strong', {}, fmtWeek(ev)) : [opts.showDate !== false ? h('strong', {}, fmtDay(ev.start)) : null, ` ${fmtTime(ev.start)}–${fmtTime(ev.end)}`]),
				h('div', { class: 'dp-ev-title' }, ev.title, ...badges),
				(isLead() || castMode()) && !ev.cancelled ? h('span', { class: 'dp-ev-links' },
					castMode() && !ev.allweek && future && castGroups().length ? h('button', { class: 'dp-link', disabled: !online, onclick: () => castSheet(ev) }, 'Wer dient?') : null,
					isLead() ? h('button', { class: 'dp-link', disabled: !online, onclick: () => eventSheet(ev) }, 'Bearbeiten') : null) : null),
			ev.note ? h('div', { class: 'dp-ev-note' }, ev.note) : null,
			// abgesagt: nur noch eine schmale Zeile, ohne die Dienste
			ev.cancelled ? (isLead() ? h('div', { class: 'dp-row-end dp-offbtns' }, btn('Findet doch statt', () => act(() => api('POST', '/events', { id: ev.id, cancelled: false }), 'Findet wieder statt'), 'is-small is-ghost'),
				btn('Löschen', () => removeEvent(ev), 'is-small is-ghost')) : null) : null,
			ev.cancelled ? null : castLine(ev),
			!(ev.parts || []).length && !ev.cancelled ? h('p', { class: 'dp-hint' }, 'Kein Dienst zugeordnet.') : null,
			...(ev.cancelled ? [] : blocks))
	}
	/** Termin ganz löschen – aus dem Dienstplan und allen Kalendern */
	async function removeEvent(ev) {
		let scope = 'one'
		if (ev.series !== null && (B.series || []).some((x) => x.id === ev.series)) {
			scope = await choose('Termin löschen?', `„${ev.title}“ (${fmtWhen(ev)}) gehört zu einer Reihe. Was soll gelöscht werden? Es verschwindet aus dem Dienstplan und aus den Kalendern, auch wenn es schon freigegeben ist. Vergangene Termine bleiben.`,
				[['one', 'Nur dieser Termin'], ['following', 'Dieser und alle folgenden'], ['all', 'Ganze Reihe', 'is-danger'], ['', 'Abbrechen', 'is-ghost']])
			if (!scope) return
		} else if (!await ask('Termin löschen?', `„${ev.title}“ (${fmtWhen(ev)}) endgültig löschen? Er verschwindet aus dem Dienstplan und aus den Kalendern.`, 'Löschen', true)) return
		act(() => api('DELETE', '/events/' + ev.id + (scope === 'one' ? '' : '?scope=' + scope)), scope === 'one' ? 'Gelöscht' : 'Reihe gelöscht')
	}

	// ------------------------------------------------------------ Kalender
	function monthOf(iso) { return iso.slice(0, 7) }
	/** Doppelklick bzw. doppelt tippen (Handy) erkennen */
	function onDouble(el, fn) {
		let last = 0
		el.addEventListener('dblclick', (e) => { e.preventDefault(); fn(e) })
		el.addEventListener('pointerup', (e) => {
			if (e.pointerType === 'mouse') return
			const now = Date.now()
			if (now - last < 320) { last = 0; fn(e) } else last = now
		})
		return el
	}
	// Doppeltipp über Neuaufbau hinweg erkennen (der erste Tipp baut die Ansicht neu auf)
	let lastTap = { k: null, t: 0 }
	const isDoubleTap = (k) => { const now = Date.now(), d = lastTap.k === k && now - lastTap.t < 400; lastTap = d ? { k: null, t: 0 } : { k, t: now }; return d }
	const openDay = (iso) => { ui.sel = iso; ui.month = monthOf(iso); ui.calView = 'day'; renderView() }
	const hhmm = (min) => String(Math.floor(min / 60) % 24).padStart(2, '0') + ':' + String(min % 60).padStart(2, '0')
	/** Beschriftung eines Wochen-Balkens: „Hausmeisterwoche · Bernd“ */
	function weekBarLabel(e) {
		const names = []
		const ps = partsOf(e)
		for (const p of ps) {
			const n = Object.values(assignOf(p)).map((u) => (u === me() ? 'du' : nameOf(u))).join(', ') || 'offen'
			names.push(ps.length > 1 ? `${(svcById(p.service) || {}).name}: ${n}` : n)
		}
		return e.title + (names.length ? ' · ' + names.join(' · ') : '')
	}
	/** Tageskästchen eines Monats */
	function monthGrid(month, byDay, open, today) {
		const first = `${month}-01`
		const firstWd = (new Date(first + 'T12:00:00Z').getUTCDay() + 6) % 7 // Mo = 0
		const gridStart = isoAdd(first, -firstWd)
		const weeks = []
		for (let w = 0; w < 6; w++) {
			const monday = isoAdd(gridStart, w * 7)
			if (w >= 5 && monthOf(monday) !== month) break
			// Ferien als Band über den Ferientagen dieser Woche 
			const fsegs = []
			for (let i = 0; i < 7; i++) {
				const n = ferienOf(isoAdd(monday, i))
				const last = fsegs[fsegs.length - 1]
				if (n && last && last.name === n && last.c1 === i - 1) last.c1 = i
				else if (n) fsegs.push({ name: n, c0: i, c1: i })
			}
			const frow = fsegs.length ? 1 : 0
			const cells = []
			for (let i = 0; i < 7; i++) {
				const iso = isoAdd(monday, i)
				const list = byDay[iso] || [], all = list
				cells.push(h('div', {
					class: 'dp-day' + (monthOf(iso) !== month ? ' is-out' : '') + (iso === today ? ' is-today' : '') + (iso === ui.sel ? ' is-sel' : '') + (all.some(isMine) ? ' has-mine' : '') + (feiertag(iso) ? ' is-hol' : ''),
					role: 'button', tabindex: '0',
					onclick: () => {
						if (isDoubleTap('d' + iso)) return openDay(iso)
						ui.sel = iso; if (monthOf(iso) !== ui.month) ui.month = monthOf(iso); renderView()
					},
					onkeydown: (k) => { if (k.key === 'Enter') openDay(iso) },
					'aria-label': fmtIso(iso) + (feiertag(iso) ? ` (${feiertag(iso)})` : '') + (all.length ? `, ${all.length} Termin(e)` : '') + ' – doppelt tippen öffnet den Tag',
					title: feiertag(iso) || undefined,
				}, h('span', { class: 'dp-day-top' }, h('span', { class: 'dp-day-n' }, +iso.slice(8)), feiertag(iso) ? h('span', { class: 'dp-day-hol' }, feiertag(iso)) : null),
				h('span', { class: 'dp-day-evs' }, ...list.slice(0, 3).map((e) => h('span', {
					class: 'dp-chip' + (e.id === ui.draft ? ' is-focus' : '') + (isMine(e) ? ' is-mine' : '') + (e.cancelled ? ' is-cancelled' : '') + (isDraft(e) ? ' is-draft' : '') + (hasKey(e, open) ? ' is-open' : ''),
					style: { '--dp-series': seriesColor(e) },
				}, h('span', { class: 'dp-chip-t' }, e.allweek ? 'Woche' : fmtTime(e.start)), h('span', { class: 'dp-chip-x' }, e.title))), list.length > 3 ? h('span', { class: 'dp-more' }, '+' + (list.length - 3)) : null)))
			}
			const ferEls = fsegs.map((f) => h('div', { class: 'dp-fbar', style: { '--c0': f.c0, '--c1': f.c1 }, title: f.name, 'aria-hidden': 'true' }, h('span', {}, f.name)))
			weeks.push(h('div', {
				class: 'dp-wk', style: { '--fr': frow },
				// Tipp auf den Ferien-Balken wählt den Tag darunter, Doppeltipp öffnet ihn
				onclick: (ev) => {
					if (!ev.target.closest('.dp-fbar')) return
					const r = ev.currentTarget.getBoundingClientRect()
					const i = Math.max(0, Math.min(6, Math.floor((ev.clientX - r.left) / r.width * 7)))
					const iso = isoAdd(monday, i)
					if (isDoubleTap('d' + iso)) return openDay(iso)
					ui.sel = iso; if (monthOf(iso) !== ui.month) ui.month = monthOf(iso); renderView()
				},
			}, ...cells, ...ferEls))
		}
		return h('div', { class: 'dp-cal-panel', 'data-month': month }, ...weeks)
	}
	/** Termin im Detail (wie ein Klick in Teams): Karte mit Tauschen, Ändern … */
	/**
	 * Leiste nach „Anlegen + Vorschlag“: der neue Termin ist als Entwurf eingeteilt – im Kalender ansehen,
	 * dann hier freigeben (oder später über „Planen“).
	 */
	function renderDraftBar() {
		if (!draftEl) return
		const e = ui.draft && allEvents().find((x) => x.id === ui.draft)
		const ps = e ? (e.parts || []).filter((p) => canSvc(p.service)) : []
		if (!e || e.cancelled || !ps.length) { ui.draft = null; draftEl.dpFill(); return }
		const drafts = ps.filter((p) => !p.published)
		const done = !drafts.length
		const line = (p) => {
			const sv = svcById(p.service) || { name: '?', positions: [] }
			const a = assignOf(p)
			const ks = kindsOf(sv)
			const who = ks.map((k) => (ks.length > 1 ? k.name + ': ' : '') + k.slots.map((p) => (a[p] ? nameOf(a[p]) : 'offen')).join(', ')).join(' · ')
			return h('div', { class: 'dp-draftbar-line' }, h('i', { class: 'dp-dot', style: { background: svcColor(p.service) } }), h('strong', {}, sv.name), ' ', who,
				p.published ? h('span', { class: 'dp-tag dp-tag-ok' }, '✓') : null,
				(p.warnings || []).length ? h('div', { class: 'dp-hint dp-draftbar-warn' }, p.warnings.join(' ')) : null)
		}
		const iso = parts(e.start).iso
		draftEl.dpFill(h('div', { class: 'dp-draftbar', role: 'region', 'aria-label': 'Neuer Termin' },
			h('div', { class: 'dp-draftbar-head' }, h('span', { class: 'dp-tag dp-tag-draft' }, done ? 'freigegeben' : 'Entwurf'), h('strong', {}, e.title), h('span', { class: 'dp-hint' }, fmtWhen(e)),
				h('button', { class: 'dp-icon-btn', 'aria-label': 'Leiste schließen', title: done ? 'Schließen' : 'Schließen – der Entwurf bleibt, freigeben geht auch später unter „Planen“', onclick: () => { ui.draft = null; renderDraftBar() } }, svg(ICON.close, 18))),
			h('div', { class: 'dp-draftbar-body' }, ...ps.map(line)),
			h('div', { class: 'dp-draftbar-btns' },
				btn('Zeigen', () => { ui.sel = iso; ui.month = monthOf(iso); ui.draftScroll = true; if (ui.tab !== 'cal') go('cal'); else renderView() }, 'is-small is-ghost', { title: 'Im Kalender zeigen' }),
				btn('Ändern', () => eventDetail(e), 'is-small', { title: 'Einteilung ändern' }),
				done ? btn('Fertig', () => { ui.draft = null; renderDraftBar() }, 'is-small is-primary')
					: btn('Freigeben', async () => {
						const how = await askPublish(`„${e.title}“ (${fmtWhen(e)}) freigeben?`)
						if (!how) return
						const r = await act(() => api('POST', '/plan/publish', { from: iso, to: iso, services: drafts.map((p) => p.service), events: [e.id], notify: how === 'send' }))
						if (r) toast(publishedMsg(r), !!(r.failed || []).length)
						if (r) { ui.draft = null; renderDraftBar() }
					}, 'is-small is-primary'))))
		// nach dem Anlegen bzw. „Zeigen“: Termin im Kalender sichtbar machen (oberhalb der Leiste)
		if (ui.draftScroll) {
			ui.draftScroll = false
			requestAnimationFrame(() => {
				const el = viewEl.querySelector('.is-focus') || viewEl.querySelector('.dp-day.is-sel')
				if (el) el.scrollIntoView({ block: 'center', behavior: 'smooth' })
			})
		}
	}

	function eventDetail(e) {
		openSheet(e.allweek ? fmtWeek(e) : `${fmtDayLong(e.start)}, ${fmtTime(e.start)}–${fmtTime(e.end)}`, eventCard(e, { showDate: false }))
	}
	const minOf = (ts) => { const [hh, mm] = parts(ts).time.split(':').map(Number); return hh * 60 + mm }
	/**
	 * Zeitraster wie in MS Teams/Outlook: links Uhrzeiten, je Tag eine Spalte, Termine als Blöcke nach Beginn und Dauer,
	 * rote Linie für „jetzt“.
	 */
	function timeGrid(days, byDay, open, today, compact) {
		const timed = days.map((iso) => (byDay[iso] || []).filter((e) => !e.allweek))
		// sichtbarer Bereich: 7–21 Uhr, bei früheren/späteren Terminen erweitert
		let from = 7, to = 21
		for (const list of timed) for (const e of list) {
			from = Math.min(from, Math.floor(minOf(e.start) / 60))
			const em = parts(e.end).iso !== parts(e.start).iso ? 24 * 60 : minOf(e.end)
			to = Math.max(to, Math.ceil(em / 60))
		}
		// Pixel je Stunde: so groß, dass in jedem Block Titel, Zeit und alle Namen Platz haben (wie viel Zeilen braucht der Termin?)
		const perSlot = days.length > 1 || compact // je Platz eine Zeile (Woche, Handy); Tag am Rechner: je Dienst eine Zeile
		const lineCount = (e) => 2 + partsOf(e).reduce((n, p) => n + (perSlot ? (kindsOf(svcById(p.service)).length || 1) : 1), 0)
		const lh = perSlot ? 16 : 19
		const detailed = !compact || days.length === 1
		const needPx = (e) => (detailed ? lineCount(e) * lh + 10 : 0)
		let H = compact ? 40 : 52
		if (detailed) {
			for (const list of timed) for (const e of list) H = Math.max(H, Math.ceil(needPx(e) / Math.max(1, (e.end - e.start) / 3600)))
			H = Math.min(H, 96)
		}
		const hours = []
		for (let hh = from; hh < to; hh++) hours.push(hh)
		const nowIso = todayIso(), nowMin = minOf(Date.now() / 1000)
		// frühere Wochen-Einträge ohne Termine in der Woche: nur am Montag
		const weekEvs = []
		for (const iso of days) for (const e of byDay[iso] || []) if (e.allweek && !weekEvs.includes(e)) weekEvs.push(e)
		const band = weekEvs.length ? h('div', { class: 'dp-tg-band', style: { '--n': days.length } },
			h('div', { class: 'dp-tg-gut dp-tg-bandlbl' }, 'Woche'),
			h('div', { class: 'dp-tg-bandbars' }, ...weekEvs.map((e) => {
				const startIdx = Math.max(0, days.indexOf(parts(e.start).iso))
				return h('button', {
					class: 'dp-tg-bar' + (e.id === ui.draft ? ' is-focus' : '') + (isMine(e) ? ' is-mine' : '') + (isDraft(e) ? ' is-draft' : '') + (e.cancelled ? ' is-cancelled' : '') + (hasKey(e, open) ? ' is-open' : ''),
					style: { '--dp-series': seriesColor(e), gridColumn: String(startIdx + 1) },
					onclick: () => eventDetail(e),
				}, h('span', {}, weekBarLabel(e)))
			}))) : null
		// Spalten
		const cols = days.map((iso, di) => {
			const list = timed[di].slice().sort((x, y) => x.start - y.start || y.end - x.end)
			// Überschneidungen nebeneinander (Bahnen je Gruppe)
			const placed = []
			let group = [], groupEnd = -1
			const flush = () => { const n = Math.max(...group.map((g) => g.lane)) + 1; for (const g of group) g.lanes = n; group = [] }
			for (const e of list) {
				// kurze Termine dürfen etwas höher sein als ihre Dauer, damit alle Namen lesbar sind
				const s0 = minOf(e.start), e0 = Math.max(parts(e.end).iso !== iso ? 24 * 60 : Math.max(minOf(e.end), s0 + 15), s0 + Math.ceil(needPx(e) / H * 60))
				if (group.length && s0 >= groupEnd) flush()
				const used = group.filter((g) => g.e0 > s0).map((g) => g.lane)
				let lane = 0; while (used.includes(lane)) lane++
				const item = { e, s0, e0, lane }
				group.push(item); placed.push(item); groupEnd = Math.max(groupEnd, e0)
			}
			if (group.length) flush()
			const blocks = placed.map(({ e, s0, e0, lane, lanes }) => {
				const top = (s0 - from * 60) / 60 * H, height = Math.max((e0 - s0) / 60 * H, compact ? 20 : 24)
				const short = height < 44
				const ps = partsOf(e)
				// schmale Woche: überlappende Termine leicht versetzt übereinander (wie Teams mobil), sonst nebeneinander
				const cascade = compact && days.length > 1
				const pos = cascade
					? { left: lane * 7 + 'px', width: `calc(100% - ${lane * 7 + 3}px)`, zIndex: 1 + lane }
					: { left: `calc(${lane} * 100% / ${lanes})`, width: `calc(100% / ${lanes} - 3px)` }
				return h('div', {
					class: 'dp-tg-ev' + (e.id === ui.draft ? ' is-focus' : '') + (isMine(e) ? ' is-mine' : '') + (isDraft(e) ? ' is-draft' : '') + (e.cancelled ? ' is-cancelled' : '') + (hasKey(e, open) ? ' is-open' : '') + (short ? ' is-short' : ''),
					style: Object.assign({ '--dp-series': seriesColor(e), top: top + 'px', height: height - 2 + 'px' }, pos),
					role: 'button', tabindex: '0',
					onclick: () => eventDetail(e),
					onkeydown: (k) => { if (k.key === 'Enter' || k.key === ' ') { k.preventDefault(); eventDetail(e) } },
					title: `${fmtTime(e.start)}–${fmtTime(e.end)} ${e.title}`,
				}, h('span', { class: 'dp-tg-ev-x' }, e.title),
				h('span', { class: 'dp-tg-ev-t' }, `${fmtTime(e.start)}–${fmtTime(e.end)}`),
				...(short ? [] : ps.map((p) => {
					// wer macht was: je Platz Name + Aufgabe (Woche: eine Zeile je Platz, Tag: Dienst mit allen Plätzen in einer Zeile)
					const s = svcById(p.service) || { name: '', positions: [] }
					const a = assignOf(p)
					const ks = kindsOf(s)
					const one = ks.length === 1
					const slot = (k) => {
						const us = k.slots.map((q) => a[q])
						const nm = us.map((u) => (u ? (u === me() ? 'du' : nameOf(u)) : 'offen')).join(', ')
						const role = one ? s.name : k.name
						return h('span', { class: 'dp-tg-slot' + (us.every(Boolean) ? '' : ' is-open') + (us.includes(me()) ? ' is-me' : ''), title: `${role}: ${nm}`, style: one ? null : { '--dp-svc': slotColor(p.service, k.slots[0]) } },
							h('span', { class: 'r' }, role), h('span', { class: 'n' }, nm))
					}
					if (!perSlot) {
						return h('span', { class: 'dp-tg-part', style: { '--dp-svc': svcColor(p.service) } },
							!one ? h('span', { class: 'dp-tg-svc' }, s.name) : null, ...ks.map(slot))
					}
					return ks.map((k) => h('span', { class: 'dp-tg-line', style: { '--dp-svc': slotColor(p.service, k.slots[0]) } }, slot(k)))
				}).flat()))
			})
			const nowLine = iso === nowIso && nowMin >= from * 60 && nowMin <= to * 60 ? h('div', { class: 'dp-tg-now', style: { top: (nowMin - from * 60) / 60 * H + 'px' } }) : null
			const col = h('div', { class: 'dp-tg-col' + (iso === today ? ' is-today' : '') + (iso === ui.sel && days.length > 1 ? ' is-sel' : ''), style: { height: hours.length * H + 'px', '--h': H + 'px' } }, ...blocks, nowLine)
			if (days.length > 1) onDouble(col, (e) => { if (!e.target.closest('.dp-tg-ev, .dp-tg-new')) { clearTimeout(ghostTimer); openDay(iso) } })
			if (isLead()) slotPicker(col, iso, from, H)
			return col
		})
		const head = days.length > 1 ? h('div', { class: 'dp-tg-head', style: { '--n': days.length } }, h('div', { class: 'dp-tg-gut' }),
			...days.map((iso, i) => {
				const d = new Date(iso + 'T12:00:00Z')
				return h('button', { class: 'dp-tg-dh' + (iso === today ? ' is-today' : '') + (iso === ui.sel ? ' is-sel' : ''), title: 'Doppelklick: Tag öffnen', onclick: () => { if (narrow()) openDay(iso) } },
					h('span', { class: 'dn' }, d.getUTCDate()), h('span', { class: 'wd' }, WDL[(d.getUTCDay() + 6) % 7 + 1].slice(0, compact ? 2 : 10)),
					feiertag(iso) ? h('span', { class: 'hol', title: feiertag(iso) }, feiertag(iso)) : ferienOf(iso) ? h('span', { class: 'fer', title: ferienOf(iso) }, ferienOf(iso)) : null)
			})) : null
		const holLine = days.length === 1 && (feiertag(days[0]) || ferienOf(days[0])) ? h('div', { class: 'dp-hol-line' },
			feiertag(days[0]) ? h('span', { class: 'dp-holpill is-fei' }, feiertag(days[0])) : null,
			ferienOf(days[0]) ? h('span', { class: 'dp-holpill is-fer' }, ferienOf(days[0])) : null) : null
		if (head) for (const b of head.querySelectorAll('.dp-tg-dh')) { const iso = days[[...head.querySelectorAll('.dp-tg-dh')].indexOf(b)]; onDouble(b, () => openDay(iso)) }
		return h('div', { class: 'dp-tg' + (compact ? ' is-compact' : '') + (days.length === 1 ? ' is-day' : ''), style: { '--n': days.length } },
			head || band || holLine ? h('div', { class: 'dp-tg-top' }, holLine, head, band) : null,
			h('div', { class: 'dp-tg-body' },
				h('div', { class: 'dp-tg-gut dp-tg-hours', style: { height: hours.length * H + 'px' } }, ...hours.map((hh, i) => h('span', { style: { top: i * H + 'px' } }, String(hh).padStart(2, '0') + ':00'))),
				...cols))
	}
	/**
	 * Termin anlegen wie in Teams: freie Zeit antippen (30-Min-Raster, 1 Std.) oder mit der Maus ziehen.
	 * Es erscheint „Neuer Termin …“; Antippen öffnet das Formular mit Datum und Uhrzeit.
	 */
	let ghostEl = null, ghostTimer = null
	function slotPicker(col, iso, from, H) {
		const minAt = (y) => Math.max(0, Math.round((from * 60 + y / H * 60) / 30) * 30)
		const show = (a, b) => {
			if (ghostEl) ghostEl.remove()
			const s0 = Math.min(a, b), e0 = Math.max(Math.max(a, b), s0 + 30)
			ghostEl = h('button', {
				class: 'dp-tg-new', style: { top: (s0 - from * 60) / 60 * H + 'px', height: (e0 - s0) / 60 * H - 2 + 'px' },
				onclick: (ev) => { ev.stopPropagation(); const g = ghostEl; ghostEl = null; g.remove(); eventSheet(null, { date: iso, start: hhmm(s0), end: hhmm(Math.min(e0, 24 * 60 - 1)) }) },
			}, h('b', {}, '+ Neuer Termin'), h('span', {}, `${hhmm(s0)}–${hhmm(e0)}`))
			col.append(ghostEl)
		}
		let down = null
		col.addEventListener('pointerdown', (e) => {
			if (e.button !== 0 || e.target.closest('.dp-tg-ev, .dp-tg-new') || !online) return
			const y = e.clientY - col.getBoundingClientRect().top
			down = { y, t: Date.now(), mouse: e.pointerType === 'mouse', start: minAt(y) }
		})
		col.addEventListener('pointermove', (e) => {
			if (!down || !down.mouse || !(e.buttons & 1)) return
			const y = e.clientY - col.getBoundingClientRect().top
			if (Math.abs(y - down.y) > 6) { down.dragged = true; show(down.start, minAt(y)) }
		})
		col.addEventListener('pointerup', () => {
			if (!down) return
			const d = down; down = null
			if (d.dragged || Date.now() - swipeBlockClick < 350) return
			// kurzer Tipp: 1 Stunde ab der angetippten halben Stunde
			const s0 = Math.floor((d.start) / 30) * 30
			clearTimeout(ghostTimer)
			ghostTimer = setTimeout(() => { if (document.contains(col)) show(s0, s0 + 60) }, 280) // kurz warten: Doppelklick öffnet stattdessen den Tag
		})
	}
	const narrow = () => window.matchMedia && window.matchMedia('(max-width: 640px)').matches
	function weekPanel(monday, byDay, open, today) {
		const days = []
		for (let i = 0; i < 7; i++) days.push(isoAdd(monday, i))
		return h('div', { class: 'dp-week-panel' }, timeGrid(days, byDay, open, today, narrow()))
	}
	function dayPanel(iso, byDay, open, today) {
		const n = (byDay[iso] || []).length
		return h('div', { class: 'dp-day-panel' }, timeGrid([iso], byDay, open, today, narrow()),
			!n ? h('p', { class: 'dp-hint dp-day-empty' }, 'Keine Termine an diesem Tag.') : null)
	}
	/** Übersicht zum Hinspringen (Klick auf Monat/Woche/Tag im Kopf) */
	function jumpSheet(view) {
		let year = +ui.month.slice(0, 4)
		let shown = ui.month
		const body = h('div', { class: 'dp-jump' })
		const go = (fn) => { fn(); ui.month = monthOf(ui.sel); closeSheet(); renderView() }
		const today = todayIso()
		const draw = () => {
			if (view === 'month') {
				body.dpFill(
					h('div', { class: 'dp-jump-nav' },
						h('button', { class: 'dp-icon-btn', 'aria-label': 'Vorheriges Jahr', onclick: () => { year--; draw() } }, svg(ICON.left)),
						h('strong', {}, String(year)),
						h('button', { class: 'dp-icon-btn', 'aria-label': 'Nächstes Jahr', onclick: () => { year++; draw() } }, svg(ICON.right))),
					h('div', { class: 'dp-jump-months' }, ...MONTHS.map((mn, i) => {
						const mm = `${year}-${String(i + 1).padStart(2, '0')}`
						return h('button', { class: (mm === ui.month ? 'is-sel' : '') + (mm === monthOf(today) ? ' is-today' : ''),
							onclick: () => { ui.month = mm; if (monthOf(ui.sel) !== mm) ui.sel = mm + '-01'; closeSheet(); renderView() } }, mn.slice(0, 3))
					})))
				return
			}
			// Woche/Tag: kleiner Monatskalender (bei Woche ganze Zeile wählbar, mit KW)
			const first = shown + '-01'
			const start = mondayOf(first)
			const rows = []
			for (let w = 0; w < 6; w++) {
				const mon = isoAdd(start, w * 7)
				if (w >= 4 && monthOf(mon) !== shown) break
				const kw = weekTitle(mon).split(' · ')[0].replace('KW ', '')
				const cells = []
				for (let i = 0; i < 7; i++) {
					const iso = isoAdd(mon, i)
					cells.push(h('button', { class: 'dp-jd' + (monthOf(iso) !== shown ? ' is-out' : '') + (iso === today ? ' is-today' : '') + (iso === ui.sel ? ' is-sel' : ''),
						onclick: () => go(() => { ui.sel = view === 'week' ? iso : iso }) }, +iso.slice(8)))
				}
				const selWeek = view === 'week' && mondayOf(ui.sel) === mon
				rows.push(h('div', { class: 'dp-jrow' + (view === 'week' ? ' is-weekpick' : '') + (selWeek ? ' is-sel' : '') },
					h('button', { class: 'dp-jkw', title: 'Kalenderwoche ' + kw, onclick: () => go(() => { ui.sel = view === 'week' ? mon : mon }) }, kw), ...cells))
			}
			const [yy, mm] = shown.split('-').map(Number)
			body.dpFill(
				h('div', { class: 'dp-jump-nav' },
					h('button', { class: 'dp-icon-btn', 'aria-label': 'Vorheriger Monat', onclick: () => { shown = isoAddMonths(first, -1).slice(0, 7); draw() } }, svg(ICON.left)),
					h('strong', {}, `${MONTHS[mm - 1]} ${yy}`),
					h('button', { class: 'dp-icon-btn', 'aria-label': 'Nächster Monat', onclick: () => { shown = isoAddMonths(first, 1).slice(0, 7); draw() } }, svg(ICON.right))),
				h('div', { class: 'dp-jrow dp-jhead' }, h('span', { class: 'dp-jkw' }, 'KW'), ...WD.slice(1).map((d) => h('span', {}, d))),
				...rows)
		}
		draw()
		openSheet(view === 'month' ? 'Monat wählen' : view === 'week' ? 'Woche wählen' : 'Tag wählen', body,
			h('div', { class: 'dp-row-end' }, btn('Heute', () => go(() => { ui.sel = today }), '', { offlineOk: true })))
	}
	const mondayOf = (iso) => isoAdd(iso, -((new Date(iso + 'T12:00:00Z').getUTCDay() + 6) % 7))
	const weekTitle = (mon) => {
		const a = new Date(mon + 'T12:00:00Z'), b = new Date(isoAdd(mon, 6) + 'T12:00:00Z')
		const kw = (() => { const t = new Date(a); t.setUTCDate(t.getUTCDate() + 3); const y0 = new Date(Date.UTC(t.getUTCFullYear(), 0, 4)); return 1 + Math.round(((t - y0) / 86400000 - 3 + ((y0.getUTCDay() + 6) % 7)) / 7) })()
		return `KW ${kw} · ${a.getUTCDate()}.${a.getUTCMonth() + 1}.–${b.getUTCDate()}.${b.getUTCMonth() + 1}.`
	}
	const dayTitle = (iso) => { const d = new Date(iso + 'T12:00:00Z'); return `${WD[(d.getUTCDay() + 6) % 7 + 1]}, ${d.getUTCDate()}. ${MONTHS[d.getUTCMonth()]} ${d.getUTCFullYear()}` }

	function viewCalendar() {
		if (!ui.sel) ui.sel = todayIso()
		if (!ui.month) ui.month = monthOf(ui.sel)
		const view = ['month', 'week', 'day'].includes(ui.calView) ? ui.calView : 'month'
		const first = `${ui.month}-01`
		const prevM = isoAddMonths(first, -1).slice(0, 7), nextM = isoAddMonths(first, 1).slice(0, 7)
		ensureMonth(ui.month); ensureMonth(prevM); ensureMonth(nextM)
		if (view !== 'month') { ensureMonth(monthOf(isoAdd(ui.sel, -7))); ensureMonth(monthOf(isoAdd(ui.sel, 7))) }
		const evs = allEvents().filter((e) => !ui.mine || isMine(e))
		const byDay = {}
		for (const e of evs) {
			// frühere Wochen-Einträge ohne Termine in der Woche stehen nur am Montag (kein Balken)
			(byDay[parts(e.start).iso] ||= []).push(e)
		}
		for (const k in byDay) byDay[k].sort((a, b) => (b.allweek - a.allweek) || (a.start - b.start))
		const open = openKeys()
		const today = todayIso()
		const monthTitle = (mm) => { const [yy, m2] = mm.split('-').map(Number); return `${MONTHS[m2 - 1]} ${yy}` }

		// drei Seiten (vorher | jetzt | nachher) fürs Wischen
		let panels, titles, onGo
		if (view === 'month') {
			panels = [prevM, ui.month, nextM].map((mm) => monthGrid(mm, byDay, open, today))
			titles = [prevM, ui.month, nextM].map(monthTitle)
			onGo = (dir) => { ui.month = dir < 0 ? prevM : nextM }
		} else if (view === 'week') {
			const mon = mondayOf(ui.sel)
			const mons = [isoAdd(mon, -7), mon, isoAdd(mon, 7)]
			panels = mons.map((m0) => weekPanel(m0, byDay, open, today))
			titles = mons.map(weekTitle)
			onGo = (dir) => { ui.sel = isoAdd(ui.sel, dir * 7); ui.month = monthOf(ui.sel) }
		} else {
			const ds = [isoAdd(ui.sel, -1), ui.sel, isoAdd(ui.sel, 1)]
			panels = ds.map((d) => dayPanel(d, byDay, open, today))
			titles = ds.map(dayTitle)
			onGo = (dir) => { ui.sel = isoAdd(ui.sel, dir); ui.month = monthOf(ui.sel) }
		}
		const title = h('h2', {}, titles[1])
		const carousel = monthCarousel(panels, title, titles, onGo)
		const label = { month: ['Vorheriger Monat', 'Nächster Monat'], week: ['Vorherige Woche', 'Nächste Woche'], day: ['Vorheriger Tag', 'Nächster Tag'] }[view]
		const setView = (v) => { ui.calView = v; if (v === 'month') ui.month = monthOf(ui.sel); renderView() }
		const selList = byDay[ui.sel] || []
		const inRange = B.range && first >= monthOf(B.range.from) + '-01' && first <= B.range.to
		return [
			h('div', { class: 'dp-sticky' },
			serviceFilter(),
			h('div', { class: 'dp-cal-head' },
				// wie Teams: Heute · ‹ › · Titel ▾ – die Pfeile stehen immer an derselben Stelle
				h('button', { class: 'dp-btn is-small dp-today', onclick: () => { ui.sel = todayIso(); ui.month = monthOf(ui.sel); renderView() } }, 'Heute'),
				isLead() && online ? h('button', { class: 'dp-btn is-small is-primary dp-newbtn', title: 'Neuen Termin anlegen', onclick: () => newSheet() }, '+ Neu') : null,
				h('div', { class: 'dp-navarrows' },
					h('button', { class: 'dp-icon-btn', 'aria-label': label[0], title: label[0], onclick: () => carousel.go(-1) }, svg(ICON.left)),
					h('button', { class: 'dp-icon-btn', 'aria-label': label[1], title: label[1], onclick: () => carousel.go(1) }, svg(ICON.right))),
				h('button', { class: 'dp-titlebtn', title: 'Springen zu …', 'aria-haspopup': 'dialog', onclick: () => jumpSheet(view) }, title, h('span', { class: 'dp-caret', 'aria-hidden': 'true' }, '▾')),
				h('div', { class: 'dp-seg dp-viewseg', role: 'tablist', 'aria-label': 'Ansicht' }, ...[['month', 'Monat'], ['week', 'Woche'], ['day', 'Tag']].map(([id, l]) =>
					h('button', { class: view === id ? 'is-active' : '', role: 'tab', 'aria-selected': view === id ? 'true' : 'false', onclick: () => setView(id) }, l))),
				h('button', { class: 'dp-mine-toggle' + (ui.mine ? ' is-on' : ''), 'aria-pressed': ui.mine ? 'true' : 'false', title: 'Nur Termine zeigen, bei denen ich eingeteilt bin',
					onclick: () => { ui.mine = !ui.mine; saveUi(); renderView() } }, svg(ICON.me, 16), 'Nur meine')),
			view === 'month' ? h('div', { class: 'dp-cal dp-cal-wds' }, ...WD.slice(1).map((d) => h('div', { class: 'dp-wd' }, d))) : null),
			!inRange && !online && !extraEvents[ui.month] ? h('p', { class: 'dp-hint' }, 'Dieser Monat ist nicht offline gespeichert.') : null,
			carousel.el,
			view !== 'day' ? legend() : null,
			view === 'month' ? h('section', { class: 'dp-daylist' },
				h('div', { class: 'dp-daylist-head' }, h('h3', {}, fmtDayLong(Date.parse(ui.sel + 'T12:00:00Z') / 1000)), selList.length ? viewOptions() : null,
					feiertag(ui.sel) ? h('span', { class: 'dp-holpill is-fei' }, feiertag(ui.sel)) : null,
					ferienOf(ui.sel) ? h('span', { class: 'dp-holpill is-fer' }, ferienOf(ui.sel)) : null),
				selList.length ? selList.map((e) => eventCard(e, { showDate: false, fold: true })) : h('p', { class: 'dp-hint' }, 'Keine Termine an diesem Tag.')) : null,
			fab(),
		]
	}
	/**
	 * Monats-Karussell: drei Monate nebeneinander. Beim Ziehen schiebt sich der Nachbarmonat sichtbar herein;
	 * beim Loslassen gleitet er an seinen Platz (oder federt zurück). Pfeile nutzen dieselbe Bewegung.
	 */
	let swipeBlockClick = 0
	function monthCarousel(panels, titleEl, titles, onGo) {
		const track = h('div', { class: 'dp-cal-track' }, ...panels)
		const el = h('div', { class: 'dp-cal-viewport' }, track)
		let x0 = null, y0 = 0, t0 = 0, dx = 0, mode = null, busy = false
		const W = () => el.clientWidth || 1
		const setX = (px, anim) => {
			track.style.transition = anim ? 'transform .26s cubic-bezier(.2,.8,.2,1)' : 'none'
			track.style.transform = `translateX(calc(-100% / 3 + ${px}px))`
		}
		// Höhe an den jeweils sichtbaren Monat anpassen (5 oder 6 Wochen)
		const fitHeight = (frac) => {
			const hs = panels.map((p) => p.offsetHeight)
			const side = frac < 0 ? hs[2] : hs[0]
			el.style.height = Math.round(hs[1] + (side - hs[1]) * Math.min(1, Math.abs(frac))) + 'px'
		}
		const go = (dir) => {
			if (busy) return
			busy = true
			if (!el.style.height) lockHeight()
			el.style.transition = 'height .26s'
			fitHeight(-dir)
			titleEl.textContent = titles[1 + dir]
			setX(-dir * W(), true)
			const done = () => { onGo(dir); renderView() }
			track.addEventListener('transitionend', done, { once: true })
			setTimeout(() => { if (busy && document.contains(track)) done() }, 400) // falls transitionend ausbleibt
		}
		const lockHeight = () => { el.style.transition = 'none'; el.style.height = panels[1].offsetHeight + 'px'; void el.offsetHeight }
		// Höhe immer nach dem sichtbaren Monat (sonst bestimmt der höchste Nachbar die Höhe)
		if (window.ResizeObserver) new ResizeObserver(() => { if (x0 === null && !busy) { el.style.transition = 'none'; el.style.height = panels[1].offsetHeight + 'px' } }).observe(panels[1])
		el.addEventListener('touchstart', (e) => {
			if (busy || e.touches.length !== 1) { x0 = null; return }
			x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; t0 = Date.now(); dx = 0; mode = null
			lockHeight()
		}, { passive: true })
		el.addEventListener('touchmove', (e) => {
			if (x0 === null) return
			const t = e.touches[0]
			dx = t.clientX - x0
			const dy = t.clientY - y0
			if (!mode && (Math.abs(dx) > 8 || Math.abs(dy) > 8)) mode = Math.abs(dx) > Math.abs(dy) ? 'h' : 'v'
			if (mode !== 'h') return
			e.preventDefault()
			setX(dx, false)
			fitHeight(dx / W())
		}, { passive: false })
		el.addEventListener('touchend', () => {
			if (x0 === null) return
			x0 = null
			if (mode !== 'h') return
			swipeBlockClick = Date.now()
			const fast = Math.abs(dx) > 30 && Math.abs(dx) / Math.max(1, Date.now() - t0) > 0.4
			if (Math.abs(dx) > W() * 0.25 || fast) { busy = false; go(dx < 0 ? 1 : -1); return }
			el.style.transition = 'height .26s'
			setX(0, true); fitHeight(0)

		})
		el.addEventListener('touchcancel', () => { x0 = null; setX(0, true); fitHeight(0) })
		// Tipp direkt nach dem Wischen nicht als Klick auf einen Tag werten
		el.addEventListener('click', (e) => { if (Date.now() - swipeBlockClick < 350) { e.stopPropagation(); e.preventDefault() } }, true)
		return { el, go }
	}
	function legend() {
		const list = services().filter((s) => svcOn(s.id))
		return h('div', { class: 'dp-legend' },
			h('span', {}, h('i', { class: 'dp-lg dp-lg-mine' }), 'Mein Dienst'),
			...list.map((s) => h('span', {}, h('i', { class: 'dp-lg', style: { background: svcColor(s.id) } }), s.name)),
			h('span', {}, h('i', { class: 'dp-lg dp-lg-open' }), 'Ersatz gesucht'),
			isManager() ? h('span', {}, h('i', { class: 'dp-lg dp-lg-draft' }), 'Entwurf') : null,
			h('span', {}, h('i', { class: 'dp-lg dp-lg-off' }), 'abgesagt'),
			Object.keys(holMaps().fei).length ? h('span', {}, h('i', { class: 'dp-lg dp-lg-fei' }), 'Feiertag') : null,
			holMaps().fer.length ? h('span', {}, h('i', { class: 'dp-lg dp-lg-fer' }), 'Ferien' + (B.holidays.stateName ? ` (${B.holidays.stateName})` : '')) : null)
	}

	/** „+ Neu“ / runder Knopf: einzelner oder regelmäßiger Termin */
	function newSheet() {
		if (!online) { toast('Offline – Anlegen geht erst wieder mit Verbindung.', true); return }
		const d = ui.sel || todayIso()
		openSheet('Neu anlegen',
			h('button', { class: 'dp-big', onclick: () => { closeSheet(); eventSheet(null, { date: d }) } },
				h('b', {}, 'Einzelner Termin'), h('span', {}, `am ${fmtIso(d)} (änderbar) – z. B. Konzert, Sondertermin oder eine einzelne Woche`)),
			h('button', { class: 'dp-big', onclick: () => { closeSheet(); seriesSheet(null) } },
				h('b', {}, 'Regelmäßiger Termin'), h('span', {}, 'z. B. jeden Sonntag Gottesdienst oder jede Woche Hausmeister')))
	}
	/** runder „+“-Knopf am Handy (nur Gesamtverantwortliche) */
	const fab = () => isLead() && online && !ui.draft ? h('button', { class: 'dp-fab', title: 'Neuen Termin anlegen', 'aria-label': 'Neuen Termin anlegen', onclick: () => newSheet() }, '+') : null
	async function ensureMonth(month) {
		if (!B.range || extraEvents[month] || !online) return
		const first = month + '-01', last = isoAdd(isoAddMonths(first, 1), -1)
		if (first >= B.range.from && last <= B.range.to) return
		extraEvents[month] = []
		try {
			const { events } = await api('GET', `/events?from=${first}&to=${last}`)
			extraEvents[month] = events
			if (ui.tab === 'cal' && ui.month === month) renderView()
		} catch (e) { delete extraEvents[month] }
	}

	// ------------------------------------------------------------ Liste
	function viewList() {
		const today = todayIso()
		let evs = allEvents().filter((e) => parts(e.end).iso >= today)
		const open = openKeys()
		const incomplete = (e) => partsOf(e).some((p) => { const s = svcById(p.service); return s && Object.keys(assignOf(p)).length < s.positions.length })
		const off = evs.filter((e) => e.cancelled).length
		if (ui.hideOff) evs = evs.filter((e) => !e.cancelled)
		if (ui.listFilter === 'mine') evs = evs.filter(isMine)
		if (ui.listFilter === 'open') evs = evs.filter((e) => !e.cancelled && (hasKey(e, open) || incomplete(e)))
		const out = [h('div', { class: 'dp-sticky' }, serviceFilter(), h('div', { class: 'dp-list-bar' }, h('div', { class: 'dp-seg' }, ...[['all', 'Alle'], ['mine', 'Meine'], ['open', 'Offen']].map(([id, l]) => h('button', {
			class: ui.listFilter === id ? 'is-active' : '', onclick: () => { ui.listFilter = id; saveUi(); renderView() },
		}, l))), viewOptions()))]
		if (off) out.push(h('button', { class: 'dp-link dp-offtoggle', onclick: () => { ui.hideOff = !ui.hideOff; saveUi(); renderView() } }, ui.hideOff ? `Abgesagte zeigen (${off})` : `Abgesagte ausblenden (${off})`))
		if (!evs.length) out.push(h('p', { class: 'dp-empty' }, 'Keine Termine.'))
		let month = ''
		for (const e of evs) {
			const p = parts(e.start)
			const key = `${MONTHS[p.m - 1]} ${p.y}`
			if (key !== month) { month = key; out.push(h('h3', { class: 'dp-month' }, key)) }
			out.push(eventCard(e, { fold: true }))
		}
		out.push(fab())
		return out
	}

	/** Ansicht der Termin-Karten: alle Dienste auf-/zuklappen, Namen als Kürzel oder ausgeschrieben */
	function viewOptions() {
		const folded = ui.foldAll !== false
		return h('div', { class: 'dp-viewopts' },
			h('button', { class: 'dp-btn is-small is-ghost', title: folded ? 'Alle Dienste aufklappen' : 'Alle Dienste zuklappen', 'aria-pressed': folded ? 'false' : 'true',
				onclick: () => { ui.foldAll = !folded; foldEx.clear(); saveUi(); renderView() } }, folded ? '▾ Alle aufklappen' : '▸ Alle zuklappen'),
			folded ? h('button', { class: 'dp-btn is-small is-ghost', title: 'Namen im zugeklappten Zustand: Kürzel oder ausgeschrieben (auch Doppelklick auf die Namen)',
				onclick: () => { ui.nameFull = !ui.nameFull; saveUi(); renderView() } }, ui.nameFull ? 'Namen: voll' : 'Namen: Kürzel') : null)
	}

	// ------------------------------------------------------------ Meine
	/** Meine Plätze: [{ev, part, pos}] */
	function mySlots(evs) {
		const out = []
		for (const ev of evs) {
			for (const part of ev.parts || []) {
				for (const [p, u] of Object.entries(assignOf(part))) if (u === me()) out.push({ ev, part, pos: +p })
			}
		}
		return out
	}
	function viewMe() {
		const now = Date.now() / 1000
		const all = [...(B.events || []), ...Object.values(extraEvents).flat()].filter((e, i, a) => !(e.castOnly && !(e.cast || []).length) && a.findIndex((x) => x.id === e.id) === i).sort((a, b) => a.start - b.start)
		const mine = mySlots(all.filter((e) => !e.cancelled && e.end > now)).filter((x) => x.part.published)
		const out = []
		const member = S().myServices.length > 0
		if (!member && !isManager()) out.push(h('p', { class: 'dp-hint' }, 'Du bist (noch) in keinem Dienst eingetragen.'))
		if (member) {
			out.push(h('div', { class: 'dp-mysvc' }, 'Meine Dienste: ', ...S().myServices.map((id) => h('span', { class: 'dp-svc-tag', style: { '--dp-svc': svcColor(id) } }, (svcById(id) || {}).name))))
			const next = mine[0]
			if (next) {
				const s = svcById(next.part.service)
				const others = Object.entries(assignOf(next.part)).filter(([p]) => +p !== next.pos).map(([p, u]) => nameOf(u) + (kindsOf(s).length > 1 ? ` (${posName(s.id, +p)})` : ''))
				out.push(h('section', { class: 'dp-hero', style: { '--dp-series': svcColor(s.id) } },
					h('div', { class: 'dp-hero-k' }, 'Nächster Dienst · ', relDays(next.ev.start)),
					h('div', { class: 'dp-hero-t' }, next.ev.title),
					h('div', { class: 'dp-hero-d' }, next.ev.allweek ? fmtWeek(next.ev) : [fmtDayLong(next.ev.start), ', ', fmtTime(next.ev.start), ' Uhr']),
					h('div', { class: 'dp-hero-s' }, h('span', { class: 'dp-pos' }, slotLabel(s.id, next.pos)), others.length ? ` mit ${others.join(', ')}` : (s.positions.length > 1 ? ' – weitere Plätze noch offen' : '')),
					h('div', { class: 'dp-row' }, btn('Tauschen …', () => swapSheet(next.ev, s.id, next.pos), 'is-small'))))
			} else {
				out.push(h('section', { class: 'dp-hero is-empty' }, h('div', { class: 'dp-hero-t' }, 'Keine anstehenden Dienste')))
			}
			out.push(h('h3', { class: 'dp-month' }, `Meine Dienste (${mine.length})`))
			const rest = [...new Set(mine.slice(1).map((x) => x.ev))]
			out.push(...(rest.length ? rest.map((e) => eventCard(e, { all: true })) : [h('p', { class: 'dp-hint' }, mine.length ? 'Weitere sind noch nicht eingeplant.' : '')]))
		}
		const serving = all.filter((e) => !e.cancelled && e.end > now && (e.cast || []).some((c) => c.uids.includes(me())))
		if (serving.length) {
			out.push(h('section', { class: 'dp-card' }, h('h3', {}, 'Hier diene ich mit'), h('p', { class: 'dp-hint' }, 'Zu diesen Zeiten wirst du für nichts anderes eingeteilt.'),
				h('ul', { class: 'dp-list' }, ...serving.map((e) => h('li', {}, h('span', { class: 'dp-grow' }, h('strong', {}, fmtDay(e.start)), ` ${fmtTime(e.start)} ${e.title}`,
					h('div', { class: 'dp-hint' }, e.cast.filter((c) => c.uids.includes(me())).map((c) => c.name || 'persönlich').join(', '))))))))
		}
		out.push(absenceCard(), holidayCard(), isExt() ? null : calendarPrefsCard(), notifyCard(), isExt() ? accessCard() : null)
		return out
	}

	function absenceCard() {
		const list = (B.absences || []).filter((a) => !a.to || a.to >= todayIso()).filter((a) => isManager() ? a.uid === me() || ui.allAbs : true)
		const describe = (a) => {
			let s = a.to ? (a.from === a.to ? fmtIso(a.from) : `${fmtIso(a.from)} – ${fmtIso(a.to)}`) : `ab ${fmtIso(a.from)}`
			if (a.weekdays.length) s += ', ' + a.weekdays.map((d) => WD[d]).join(' ')
			if (a.interval > 1) s += `, jede ${a.interval}. Woche`
			s += a.timeFrom ? `, ${a.timeFrom}–${a.timeTo} Uhr` : ', ganztägig'
			return s
		}
		return h('section', { class: 'dp-card' },
			h('div', { class: 'dp-card-head' }, h('h3', {}, 'Wann kann ich nicht?'), btn('+ Eintragen', () => absenceSheet(), 'is-small is-primary')),
			h('p', { class: 'dp-hint' }, 'Gilt für alle Dienste.'),
			isManager() ? h('label', { class: 'dp-switch' }, h('input', { type: 'checkbox', checked: !!ui.allAbs, onchange: (e) => { ui.allAbs = e.target.checked; renderView() } }), h('span', {}, 'Alle Personen zeigen')) : null,
			list.length ? h('ul', { class: 'dp-list' }, ...list.map((a) => h('li', {},
				h('span', { class: 'dp-grow' }, isManager() && a.uid !== me() ? h('strong', {}, a.name + ': ') : null, describe(a), a.note ? h('em', {}, ' – ' + a.note) : null),
				btn('Löschen', () => act(() => api('DELETE', '/absences/' + a.id), 'Gelöscht'), 'is-small is-ghost'))))
				: h('p', { class: 'dp-hint' }, 'Nichts eingetragen.'))
	}

	function absenceSheet() {
		const people = Object.entries(S().people || {}).sort((a, b) => a[1].localeCompare(b[1], 'de'))
		if (!people.find(([u]) => u === me())) people.unshift([me(), S().meName])
		const who = h('select', {}, ...people.map(([u, n]) => h('option', { value: u }, n)))
		who.value = me()
		const from = h('input', { type: 'date', value: todayIso() })
		const to = h('input', { type: 'date' })
		const days = [1, 2, 3, 4, 5, 6, 7].map((d) => h('input', { type: 'checkbox', value: d }))
		const interval = h('select', {}, ...[1, 2, 3, 4].map((n) => h('option', { value: n }, n === 1 ? 'jede Woche' : `jede ${n}. Woche`)))
		const tf = h('input', { type: 'time' }), tt = h('input', { type: 'time' })
		const note = h('input', { type: 'text', placeholder: 'z. B. Spätschicht, Urlaub' })
		const preset = (f, t, d, a, b, n) => { from.value = f; to.value = t; days.forEach((c) => { c.checked = d.includes(+c.value) }); tf.value = a; tt.value = b; note.value = n }
		const mon = (() => { const t = todayIso(); const wd = (new Date(t + 'T12:00:00Z').getUTCDay() + 6) % 7; return isoAdd(t, 7 - wd) })()
		openSheet('Abwesenheit eintragen',
			h('div', { class: 'dp-chips' },
				h('button', { class: 'dp-chipbtn', onclick: () => preset(mon, isoAdd(mon, 4), [1, 2, 3, 4, 5], '13:00', '23:00', 'Spätschicht') }, 'Spätschicht nächste Woche'),
				h('button', { class: 'dp-chipbtn', onclick: () => preset(todayIso(), isoAdd(todayIso(), 13), [], '', '', 'Urlaub') }, 'Urlaub 2 Wochen')),
			h('div', { class: 'dp-form' },
				isManager() ? field('Person', who, 'is-wide') : null,
				field('Von', from), field('Bis (leer = unbegrenzt)', to),
				field('Nur an diesen Tagen (leer = alle)', h('div', { class: 'dp-days' }, ...days.map((c, i) => h('label', {}, c, h('span', {}, WD[i + 1])))), 'is-wide'),
				field('Rhythmus', interval), field('Uhrzeit von (leer = ganzer Tag)', tf), field('bis', tt), field('Notiz', note, 'is-wide')),
			h('div', { class: 'dp-row-end' }, btn('Eintragen', async () => {
				const r = await act(() => api('POST', '/absences', {
					uid: isManager() ? who.value : '', from: from.value, to: to.value || null,
					weekdays: days.filter((c) => c.checked).map((c) => +c.value), interval: +interval.value,
					timeFrom: tf.value || null, timeTo: tt.value || null, note: note.value,
				}), 'Eingetragen')
				if (!r) return
				closeSheet()
				// eigene Abwesenheit: Dienste in dieser Zeit zeigen, damit man gleich abgeben/tauschen kann
				if (!isManager() || who.value === me()) absenceConflicts(from.value, to.value || null, days.filter((c) => c.checked).map((c) => +c.value), tf.value || null, tt.value || null)
			}, 'is-primary')))
	}

	/** Nach dem Eintragen einer Abwesenheit: eigene freigegebene Dienste, die in diese Zeit fallen */
	function absenceConflicts(from, to, weekdays, tf, tt) {
		const until = to || isoAdd(from, 366)
		const hit = []
		for (const e of allEvents()) {
			if (e.cancelled) continue
			const ds = e.allweek ? [...Array(7)].map((_, i) => isoAdd(parts(e.start).iso, i)) : [parts(e.start).iso]
			const days = ds.filter((d) => d >= from && d <= until && (!weekdays.length || weekdays.includes(((new Date(d + 'T12:00:00Z').getUTCDay() + 6) % 7) + 1)))
			if (!days.length) continue
			if (tf && tt && !e.allweek && !(fmtTime(e.start) < tt && fmtTime(e.end) > tf)) continue
			for (const p of e.parts || []) {
				if (!p.published) continue
				for (const [pos, u] of Object.entries(assignOf(p))) if (u === me()) hit.push({ e, sid: p.service, pos: +pos })
			}
		}
		if (!hit.length) return
		openSheet('Du bist in dieser Zeit eingeteilt',
			h('p', { class: 'dp-hint' }, 'Bitte gib diese Dienste ab oder frag jemanden – sonst bleibt der Platz bei dir.'),
			h('ul', { class: 'dp-list' }, ...hit.map(({ e, sid, pos }) => h('li', {},
				h('span', { class: 'dp-grow' }, h('b', {}, slotLabel(sid, pos)), ' – ', whenTxt(e)),
				btn('Tauschen …', () => { closeSheet(); swapSheet(e, sid, pos) }, 'is-small')))))
	}

	function holidayCard() {
		const p = B.holidayPrefs
		if (!p) return null
		const states = Object.entries(p.states)
		const sel = h('select', {},
			h('option', { value: 'default' }, 'Wie voreingestellt' + (p.default ? ` (${p.states[p.default]})` : ' (keins)')),
			...states.map(([k, n]) => h('option', { value: k }, n)),
			h('option', { value: 'none' }, 'Keins – nichts anzeigen'))
		sel.value = p.state
		const fei = h('input', { type: 'checkbox', checked: p.feiertage })
		const fer = h('input', { type: 'checkbox', checked: p.ferien })
		return h('section', { class: 'dp-card' },
			h('h3', {}, 'Feiertage & Ferien'),
			h('div', { class: 'dp-form' }, field('Bundesland', sel, 'is-wide')),
			h('label', { class: 'dp-switch' }, fei, h('span', {}, 'Feiertage zeigen')),
			h('label', { class: 'dp-switch' }, fer, h('span', {}, 'Schulferien zeigen')),
			h('p', { class: 'dp-hint' }, 'Nur zur Anzeige im Kalender – die Einteilung ändert sich dadurch nicht.'),
			h('div', { class: 'dp-row-end' }, btn('Speichern', async () => {
				const r = await act(() => api('POST', '/holidays', { state: sel.value, feiertage: fei.checked, ferien: fer.checked }), 'Gespeichert')
				if (r) { B.holidayPrefs = r.prefs; B.holidays = r.holidays; renderView() }
			}, 'is-small')))
	}

	function calendarPrefsCard() {
		if (!S().myServices.length) return null
		const { prefs, calendars } = B.myCalendar
		const read = h('input', { type: 'checkbox', checked: prefs.read })
		const write = h('input', { type: 'checkbox', checked: prefs.write })
		const chosen = prefs.ids === null ? calendars.filter((c) => c.default).map((c) => c.id) : prefs.ids
		const boxes = calendars.map((c) => ({ c, el: h('input', { type: 'checkbox', checked: chosen.includes(c.id) }) }))
		return h('section', { class: 'dp-card' },
			h('h3', {}, 'Mein Kalender'),
			h('label', { class: 'dp-switch' }, read, h('span', {}, 'Termine aus meinem Kalender berücksichtigen')),
			calendars.length ? h('div', { class: 'dp-chips' }, ...boxes.map(({ c, el }) => h('label', { class: 'dp-chipbtn' }, el, c.color ? h('i', { class: 'dp-dot', style: { background: c.color } }) : null, c.name))) : null,
			h('p', { class: 'dp-hint' }, 'Es zählen nur die Zeiten. Termine mit „frei“ zählen nicht, ganztägige blockieren den Tag.'),
			h('label', { class: 'dp-switch' }, write, h('span', {}, 'Meine Dienste in den Kalender „Dienstplan“ eintragen')),
			h('div', { class: 'dp-row-end' }, btn('Speichern', () => act(() => api('POST', '/mycalendar', { read: read.checked, write: write.checked, ids: boxes.filter((b) => b.el.checked).map((b) => b.c.id) }), 'Gespeichert'), 'is-small')))
	}

	const isExt = () => !!(S() && S().external)

	/** Dienstplan-Zugang (ohne Nextcloud-Konto): Passwort ändern, abmelden */
	function accessCard() {
		const old = h('input', { type: 'password', autocomplete: 'current-password' })
		const nw = h('input', { type: 'password', autocomplete: 'new-password', minlength: 8 })
		const nw2 = h('input', { type: 'password', autocomplete: 'new-password', minlength: 8 })
		const logout = h('form', { method: 'post', action: P.logoutUrl, class: 'dp-inline-form' },
			h('input', { type: 'hidden', name: 'requesttoken', value: token() }),
			h('button', { type: 'submit', class: 'dp-btn is-small', onclick: () => { try { localStorage.removeItem(STORE_KEY) } catch (e) { /* egal */ } } }, 'Abmelden'))
		return h('section', { class: 'dp-card' }, h('h3', {}, 'Mein Zugang'),
			h('p', { class: 'dp-hint' }, `Angemeldet als ${S().meName}. Anmeldeseite: `, h('a', { href: P.loginUrl, class: 'dp-break' }, location.origin + P.loginUrl)),
			h('div', { class: 'dp-sub' }, 'Passwort ändern'),
			h('div', { class: 'dp-form' }, field('Bisheriges Passwort', old, 'is-wide'), field('Neues Passwort (mind. 8 Zeichen)', nw, 'is-wide'), field('Neues Passwort wiederholen', nw2, 'is-wide')),
			h('p', { class: 'dp-hint' }, 'Nach dem Ändern sind alle anderen Geräte abgemeldet.'),
			h('div', { class: 'dp-row-end' }, logout, btn('Passwort ändern', async () => {
				if (nw.value !== nw2.value) { toast('Die beiden neuen Passwörter stimmen nicht überein.', true); return }
				const r = await act(() => api('POST', '/account/password', { old: old.value, new: nw.value }), 'Passwort geändert')
				if (r) { old.value = nw.value = nw2.value = '' }
			}, 'is-small is-primary')))
	}

	// ------------------------------------------------------------ Push (dieses Gerät)
	const pushSupported = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window
	const isIOS = () => /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
	async function pushSub() {
		if (!pushSupported()) return null
		const reg = await navigator.serviceWorker.getRegistration(P.swUrl)
		return reg && reg.pushManager ? reg.pushManager.getSubscription() : null
	}
	const keyBytes = (b64) => { const s = atob(b64.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((b64.length + 3) % 4)); return Uint8Array.from(s, (c) => c.charCodeAt(0)) }
	const b64u = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
	async function pushOn() {
		const perm = await Notification.requestPermission()
		if (perm !== 'granted') throw new Error('Mitteilungen sind für diese Seite nicht erlaubt – in den Browser- bzw. Handy-Einstellungen freigeben.')
		registerWorker()
		const reg = await navigator.serviceWorker.ready
		let sub = await reg.pushManager.getSubscription()
		if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(S().push.key) })
		const j = sub.toJSON()
		const dev = (navigator.userAgentData && navigator.userAgentData.platform) || (/Android/.test(navigator.userAgent) ? 'Android' : isIOS() ? 'iPhone/iPad' : navigator.platform || '')
		await api('POST', '/push', { endpoint: j.endpoint, p256dh: j.keys.p256dh, auth: j.keys.auth, device: dev })
	}
	async function pushOff() {
		const sub = await pushSub()
		if (sub) {
			try { await api('POST', '/push/remove', { endpoint: sub.endpoint }) } catch (e) { /* trotzdem abmelden */ }
			await sub.unsubscribe()
		}
	}
	function pushPart() {
		if (!S().push || !S().push.available) return []
		const out = h('p', { class: 'dp-hint' })
		const box = h('input', { type: 'checkbox' })
		const row = h('label', { class: 'dp-switch' }, box, h('span', {}, 'Push-Nachrichten auf diesem Gerät'))
		const testBtn = btn('Test-Push', async () => {
			out.textContent = ''
			try { const r = await api('POST', '/push/test', {}); out.textContent = `Test-Push an ${r.sent} Gerät(e) gesendet.` } catch (e) { out.textContent = e.message }
		}, 'is-small is-ghost')
		let hint = 'Alle Benachrichtigungen (Erinnerungen, Änderungen, Tauschanfragen) kommen dann auch als Mitteilung aufs Handy – kostenlos. Für jedes Gerät einzeln einschalten.'
		if (!pushSupported()) {
			box.disabled = true
			hint = isIOS() ? 'Auf iPhone/iPad gehen Push-Nachrichten nur in der installierten App (Teilen → „Zum Home-Bildschirm“, ab iOS 16.4). Dort hier einschalten.'
				: 'Dieser Browser unterstützt keine Push-Nachrichten.'
		}
		pushSub().then((sub) => { box.checked = !!sub && Notification.permission === 'granted'; testBtn.hidden = !box.checked }).catch(() => { /* egal */ })
		box.addEventListener('change', async () => {
			out.textContent = ''
			box.disabled = true
			try {
				if (box.checked) { await pushOn(); out.textContent = 'Push ist auf diesem Gerät eingeschaltet.' } else { await pushOff(); out.textContent = 'Push ist auf diesem Gerät ausgeschaltet.' }
			} catch (e) { box.checked = !box.checked; out.textContent = e.message || String(e) }
			box.disabled = false
			testBtn.hidden = !box.checked
		})
		return [h('div', { class: 'dp-sub' }, 'Push aufs Handy'), row, h('p', { class: 'dp-hint' }, hint), h('div', { class: 'dp-row-start' }, testBtn), out]
	}

	function notifyCard() {
		const p = B.notify
		const mail = h('input', { type: 'checkbox', checked: p.mail })
		const list = p.reminders.slice()
		const chips = h('div', { class: 'dp-chips' })
		const text = (m) => (REMINDERS.find((r) => r[0] === m) || [m, m + ' Minuten'])[1] + ' vorher'
		const draw = () => chips.dpFill(...(list.length ? list.map((m, i) => h('span', { class: 'dp-chipbtn' }, text(m),
			h('button', { class: 'dp-x', 'aria-label': 'Entfernen', onclick: () => { list.splice(i, 1); draw() } }, '×'))) : [h('span', { class: 'dp-hint' }, 'Keine Erinnerung')]))
		draw()
		const add = h('select', {}, h('option', { value: '' }, '+ Erinnerung …'), ...REMINDERS.map(([m, t]) => h('option', { value: m }, t + ' vorher')))
		add.addEventListener('change', () => { const m = +add.value; if (m && !list.includes(m)) { list.push(m); list.sort((a, b) => a - b); draw() } add.value = '' })
		// SMS-Erinnerung (nur wenn ein Admin den SMS-Versand eingerichtet hat)
		const smsSel = h('select', {}, h('option', { value: 0 }, 'keine SMS'), ...REMINDERS.map(([m, t]) => h('option', { value: m }, t + ' vorher')))
		smsSel.value = String(p.sms || 0)
		const phone = h('input', { type: 'tel', value: p.phone || '', placeholder: p.profilePhone || '0171 1234567', maxlength: 32 })
		const smsOut = h('p', { class: 'dp-hint' })
		const smsPart = p.smsAvailable ? [
			h('div', { class: 'dp-sub' }, 'Erinnerung per SMS'),
			h('div', { class: 'dp-form' }, field('Wann', smsSel), field('Handynummer', phone, 'is-wide')),
			h('p', { class: 'dp-hint' }, 'Eine SMS je Dienst, zusätzlich zu den Erinnerungen oben. Nachts (21–8 Uhr) kommt sie erst um 8 Uhr.'
				+ (p.profilePhone ? ' Leer lassen = Nummer aus deinem Nextcloud-Profil.' : '')),
			h('div', { class: 'dp-row-start' }, btn('Test-SMS an mich', async () => {
				smsOut.textContent = ''
				try { const r = await api('POST', '/sms/test', {}); smsOut.textContent = 'Test-SMS an ' + r.to + ' gesendet.' } catch (e) { smsOut.textContent = e.message }
			}, 'is-small is-ghost')), smsOut] : []
		const email = h('input', { type: 'email', value: p.email || '', placeholder: 'name@beispiel.de', maxlength: 254 })
		const ext = isExt()
		const saveBody = () => Object.assign({ mail: mail.checked, reminders: list }, p.smsAvailable || ext ? { sms: +smsSel.value, phone: phone.value } : {}, ext ? { email: email.value } : {})
		return h('section', { class: 'dp-card' },
			h('h3', {}, 'Benachrichtigungen'),
			h('p', { class: 'dp-hint' }, ext ? 'Bei neuem Plan, Änderungen, Tauschanfragen und „Ersatz gesucht“ – für alle deine Dienste.'
				: 'Nextcloud-Benachrichtigung bei neuem Plan, Änderungen, Tauschanfragen und „Ersatz gesucht“ – für alle deine Dienste.'),
			ext ? h('div', { class: 'dp-form' }, field('E-Mail-Adresse', email, 'is-wide')) : null,
			h('label', { class: 'dp-switch' }, mail, h('span', {}, (ext ? 'Per E-Mail' : 'Zusätzlich per E-Mail') + (!ext && p.email ? ` (${p.email})` : ''))),
			p.email || ext ? null : h('p', { class: 'dp-warn-text' }, 'In deinem Nextcloud-Profil ist keine E-Mail-Adresse eingetragen.'),
			...pushPart(),
			h('div', { class: 'dp-sub' }, 'Erinnerung vor dem Dienst'), chips, add,
			...smsPart,
			h('div', { class: 'dp-row-end' }, btn('Speichern', async () => {
				const r = await act(() => api('POST', '/mynotify', saveBody()), 'Gespeichert')
				if (r && r.warning) toast(r.warning, true)
			}, 'is-small')))
	}

	// ------------------------------------------------------------ Anfragen
	const whenTxt = (e) => e ? `${fmtWhen(e)} (${e.title})` : ''
	function viewRequests() {
		const sw = B.swaps
		const out = []
		const card = (title, items, empty) => h('section', { class: 'dp-card' }, h('h3', {}, title), items.length ? h('ul', { class: 'dp-list' }, ...items) : h('p', { class: 'dp-hint' }, empty))
		out.push(card('An mich', sw.incoming.map((s) => h('li', { class: 'dp-req' },
			h('div', { class: 'dp-grow' }, h('strong', {}, s.fromName), s.kind === 'trade'
				? ` möchte tauschen: Du übernimmst „${s.label}“ am ${whenTxt(s.event)}, dafür übernimmt ${s.fromName} deinen Dienst „${s.otherLabel}“ am ${whenTxt(s.otherEvent)}.`
				: s.kind === 'open' ? ` kann nicht. Du bist Reserve: Übernimmst du „${s.label}“ am ${whenTxt(s.event)}?`
					: ` fragt: Übernimmst du „${s.label}“ am ${whenTxt(s.event)}?`, s.note ? h('div', { class: 'dp-quote' }, s.note) : null),
			h('div', { class: 'dp-row' }, btn('Ablehnen', () => act(() => api('POST', `/swaps/${s.id}/answer`, { accept: false }), 'Abgelehnt'), 'is-small'),
				btn('Annehmen', () => act(() => api('POST', `/swaps/${s.id}/answer`, { accept: true }), 'Übernommen'), 'is-small is-primary')))), 'Keine offenen Anfragen.'))
		out.push(card('Ersatz gesucht', sw.openSlots.map((s) => {
			const blocked = (s.problems || []).length
			return h('li', { class: 'dp-req' }, h('div', { class: 'dp-grow' }, h('span', { class: 'dp-tag dp-tag-open' }, 'Ersatz gesucht'), ` „${s.label}“ am ${whenTxt(s.event)} – von ${s.fromName}`,
				blocked ? h('div', { class: 'dp-hint' }, 'Du kannst nicht: ' + s.problems.join(' ')) : null, s.note ? h('div', { class: 'dp-quote' }, s.note) : null),
			blocked ? null : btn('Übernehmen', () => act(() => api('POST', `/swaps/${s.id}/take`, {}), 'Dienst übernommen'), 'is-small is-primary'))
		}), 'Zurzeit wird in deinen Diensten kein Ersatz gesucht.'))
		out.push(card('Von mir', sw.outgoing.map((s) => h('li', { class: 'dp-req' }, h('div', { class: 'dp-grow' }, s.kind === 'open'
			? `Du hast „${s.label}“ am ${whenTxt(s.event)} abgegeben – ${s.to ? `gefragt ist ${s.toName} (Reserve)` : 'Ersatz wird gesucht'}.`
			: `Anfrage an ${s.toName}: „${s.label}“ am ${whenTxt(s.event)}${s.kind === 'trade' ? ' (Tausch gegen „' + s.otherLabel + '“ am ' + whenTxt(s.otherEvent) + ')' : ''} – wartet.`, s.note ? h('div', { class: 'dp-quote' }, s.note) : null),
		btn('Zurückziehen', () => act(() => api('POST', `/swaps/${s.id}/cancel`, {}), 'Zurückgezogen'), 'is-small'))), 'Keine eigenen Anfragen.'))
		if (isManager()) {
			// Reserve gefragt: Verantwortliche tragen die Antwort ein, wenn die Person es nicht selbst kann
			const asked = sw.all.filter((s) => s.kind === 'open' && s.status === 'open' && s.to)
			if (asked.length) out.unshift(card('Reserve ist gefragt', asked.map((s) => h('li', { class: 'dp-req' },
				h('div', { class: 'dp-grow' }, h('strong', {}, s.toName), ` für „${s.label}“ am ${whenTxt(s.event)} (abgegeben von ${s.fromName})`,
					h('div', { class: s.toCanAnswer ? 'dp-hint' : 'dp-warn-text' }, s.toCanAnswer ? 'Wartet auf die Antwort. Du kannst sie auch selbst eintragen, z. B. nach einem Anruf.' : 'Kann nicht selbst antworten (kein Zugang). Bitte fragen und die Antwort hier eintragen.')),
				h('div', { class: 'dp-row' }, btn('Kann nicht – Nächsten fragen', () => act(() => api('POST', `/swaps/${s.id}/answer`, { accept: false }), 'Der Nächste wird gefragt'), 'is-small'),
					btn('Hat zugesagt', () => act(() => api('POST', `/swaps/${s.id}/answer`, { accept: true }), `${s.toName} ist eingetragen`), 'is-small is-primary')))), ''))
			out.push(card('Verlauf (14 Tage, deine Dienste)', sw.all.map((s) => h('li', {}, h('span', { class: 'dp-tag ' + (s.status === 'done' ? 'dp-tag-ok' : s.status === 'open' ? 'dp-tag-open' : 'dp-tag-off') }, STATUS[s.status] || s.status),
				h('span', { class: 'dp-grow' }, ' ', s.kind === 'open' ? `${s.fromName} hat „${s.label}“ am ${whenTxt(s.event)} abgegeben` : `${s.fromName} → ${s.toName}: „${s.label}“ am ${whenTxt(s.event)}`,
					s.status === 'done' && s.kind === 'open' ? ` – übernommen von ${s.decidedByName}${s.to ? ' (Reserve)' : ''}` : '', s.note ? h('div', { class: 'dp-quote' }, s.note) : null),
				s.status === 'open' ? btn('Zurückziehen', () => act(() => api('POST', `/swaps/${s.id}/cancel`, {}), 'Zurückgezogen'), 'is-small is-ghost') : null)), 'Nichts in den letzten 14 Tagen.'))
		}
		return out
	}

	async function swapSheet(ev, sid, p) {
		if (!online) { toast('Offline – Tauschen geht erst wieder mit Verbindung.', true); return }
		const body = openSheet(`Dein Dienst: ${slotLabel(sid, p)} – ${ev.allweek ? fmtWeek(ev) : fmtDay(ev.start)}`, h('p', { class: 'dp-hint' }, 'Lade Möglichkeiten …'))
		let options
		try { ({ options } = await api('GET', `/swaps/options?eventId=${ev.id}&serviceId=${sid}&position=${p}`)) } catch (e) { toast(e.message, true); closeSheet(); return }
		const note = h('input', { type: 'text', placeholder: 'Nachricht (optional)' })
		const send = async (b, msg) => { const r = await act(() => api('POST', '/swaps', Object.assign({ eventId: ev.id, serviceId: sid, position: p, note: note.value }, b)), msg); if (r) closeSheet() }
		body.querySelector('.dp-sheet-body').dpFill(
			field('Nachricht', note, 'is-wide'),
			h('button', { class: 'dp-big', onclick: async () => { if (await ask('Dienst abgeben?', `Der Platz wird frei. Hat „${(svcById(sid) || {}).name}“ eine Reserveliste, wird sie der Reihe nach gefragt. Sonst werden alle benachrichtigt, die passen.`, 'Abgeben', true)) send({ kind: 'open' }, 'Dienst abgegeben – Ersatz wird gesucht') } },
				h('strong', {}, '✋ Ich kann nicht – Dienst abgeben'), h('span', {}, 'Die Reserve wird gefragt, sonst alle Passenden')),
			h('div', { class: 'dp-sub' }, 'Oder jemanden direkt fragen'),
			options.length ? h('ul', { class: 'dp-list' }, ...options.map((o) => {
				if (o.problems.length) return h('li', { class: 'is-muted' }, h('span', { class: 'dp-grow' }, o.name), h('small', {}, o.problems[0]))
				const sel = o.trades.length ? h('select', { class: 'dp-small-sel' }, h('option', { value: '' }, 'Tauschen …'), ...o.trades.map((t) => h('option', { value: [t.eventId, t.serviceId, t.position].join(':') }, `${fmtDay(t.start)} ${t.title} (${t.label})`))) : null
				if (sel) sel.addEventListener('change', () => { if (sel.value) { const [e, s2, q] = sel.value.split(':'); send({ kind: 'trade', to: o.uid, otherEventId: +e, otherServiceId: +s2, otherPosition: +q }, 'Tauschanfrage gesendet') } })
				return h('li', {}, h('span', { class: 'dp-grow' }, o.name), sel, btn('Übernehmen?', () => send({ kind: 'ask', to: o.uid }, 'Anfrage gesendet'), 'is-small'))
			})) : h('p', { class: 'dp-hint' }, 'Niemand sonst im Dienst.'))
	}

	async function candidateSheet(ev, sid, p, current, onBack = null) {
		const body = openSheet(`${slotLabel(sid, p)} – ${fmtWhen(ev)}`, h('p', { class: 'dp-hint' }, 'Lade Vorschläge …'))
		if (onBack) sheetBack(onBack)
		const sb = body.querySelector('.dp-sheet-body')
		// Wochendienst: Standard nur dieser Termin, auf Wunsch alle Termine der Woche
		const load = async (week) => {
			let candidates, weekCount = 1
			try { ({ candidates, weekCount = 1 } = await api('GET', `/candidates?eventId=${ev.id}&serviceId=${sid}&position=${p}&week=${week ? 1 : 0}`)) } catch (e) { toast(e.message, true); onBack ? onBack() : closeSheet(); return }
			const msg = week ? 'Für die ganze Woche gespeichert' : 'Gespeichert'
			const set = async (uid) => {
				if (onBack) { busy(true); try { await api('POST', '/assign', { eventId: ev.id, serviceId: sid, position: p, uid, week }); toast(msg) } catch (e) { toast(e.message, true) } finally { busy(false) } onBack(); return }
				const r = await act(() => api('POST', '/assign', { eventId: ev.id, serviceId: sid, position: p, uid, week }), msg); if (r) closeSheet()
			}
			const part = (ev.parts || []).find((x) => x.service === sid) || {}
			const why = current && (part.why || {})[p]
			const reserve = ((svcById(sid) || {}).members || []).some((m) => m.reserve !== null && m.reserve !== undefined && m.uid !== current)
			const giveUp = async () => {
				if (!await ask(`${nameOf(current)} kann nicht?`, (reserve ? 'Der Platz wird frei und die Reserve der Reihe nach gefragt. Eingetragen wird erst, wer zusagt.' : 'Der Platz wird frei. Alle, die passen, werden benachrichtigt und können übernehmen.') + (weekCount > 1 ? ` Gilt für alle ${weekCount} Termine dieser Woche.` : ''), reserve ? 'Reserve fragen' : 'Ersatz suchen')) { if (onBack) onBack(); return }
				if (onBack) { busy(true); try { await api('POST', '/swaps', { eventId: ev.id, serviceId: sid, position: p, kind: 'open' }); toast(reserve ? 'Reserve wird gefragt' : 'Ersatz wird gesucht') } catch (e) { toast(e.message, true) } finally { busy(false) } onBack(); return }
				await act(() => api('POST', '/swaps', { eventId: ev.id, serviceId: sid, position: p, kind: 'open' }), reserve ? 'Reserve wird gefragt' : 'Ersatz wird gesucht')
			}
			const weekBox = weekCount > 1 ? h('input', { type: 'checkbox', checked: week }) : null
			if (weekBox) weekBox.addEventListener('change', () => load(weekBox.checked))
			sb.dpFill(
				onBack ? h('button', { class: 'dp-link dp-back', onclick: () => onBack() }, '‹ Zurück zur Übersicht') : null,
				weekBox ? h('label', { class: 'dp-switch dp-weekscope' }, weekBox, h('span', {}, `Für alle ${weekCount} Termine dieser Woche`)) : null,
				weekBox ? h('p', { class: 'dp-hint dp-switch-hint' }, week ? 'Die Auswahl gilt für die ganze Woche.' : 'Ohne Haken ändert sich nur dieser Termin – die übrigen Termine der Woche bleiben, wie sie sind.') : null,
				why ? h('p', { class: 'dp-hint' }, h('b', {}, `${nameOf(current)} – ${why[1]}. `), why[2]) : null,
				current && part.published && !ev.cancelled ? h('button', { class: 'dp-big', onclick: giveUp }, h('strong', {}, `✋ ${nameOf(current)} kann nicht`), h('span', {}, reserve ? 'Reserve der Reihe nach fragen' : 'Ersatz suchen: alle Passenden fragen')) : null,
				current ? h('button', { class: 'dp-big', onclick: () => set('') }, h('strong', {}, 'Platz leeren'), h('span', {}, 'derzeit: ' + nameOf(current))) : null,
				candidates.length ? null : h('p', { class: 'dp-hint' }, 'Dieser Dienst hat noch keine Mitglieder (Mehr → Dienste).'),
				h('ul', { class: 'dp-list dp-pick' }, ...candidates.filter((c) => c.uid !== current).map((c) => {
					const bad = !c.available || c.violations.length
					return h('li', { class: bad ? 'is-muted is-warn' : '' }, h('button', { class: 'dp-pick-btn', onclick: () => set(c.uid) },
						h('span', { class: 'dp-grow' }, c.name, c.experienced ? '' : h('em', {}, ' (Neuling)'), c.reserve ? h('em', {}, c.onlyReserve ? ' (nur Reserve)' : ' (Reserve)') : null, (c.also || []).length ? h('em', {}, ` (auch ${c.also.map((q) => posName(sid, q)).join(', ')})`) : null),
						h('small', {}, !c.available ? '⚠ ' + (c.reason || 'kann nicht') : (c.violations.length ? '⚠ ' + c.violations[0] : (c.due ? 'laut Reihenfolge dran · ' : '') + `bisher ${c.count} Dienst${c.count === 1 ? '' : 'e'}`))))
				})))
		}
		await load(false)
	}

	/** „Ganze Woche“: für welche der gewählten Dienste gilt eine Besetzung für alle Termine der Woche? (Wochendienste immer) */
	function weekPicker(pick, on) {
		on = on.filter((id) => !isWeekSvc(id))
		const box = h('input', { type: 'checkbox', checked: on.length > 0 })
		const off = new Set(on.length ? pick.get().filter((id) => !on.includes(id)) : [])
		const list = h('div', { class: 'dp-chips' }), wrap = h('div', { class: 'dp-field is-wide dp-weekpick' }, h('span', {}, 'Für welche Dienste?'), list)
		const el = h('div', {}, h('label', { class: 'dp-switch' }, box, h('span', {}, 'Ganze Woche – gleiche Person bei allen Terminen dieser Woche')),
			h('p', { class: 'dp-hint dp-switch-hint' }, 'Gilt für alle Termine der Woche (Mo–So), bei denen derselbe Dienst gebraucht wird. Die Person steht bei jedem dieser Termine.'), wrap)
		const ids = () => pick.get().filter((id) => !isWeekSvc(id))
		const get = () => (box.checked ? ids().filter((id) => !off.has(id)) : [])
		const draw = () => {
			const l = ids()
			el.hidden = !l.length
			wrap.hidden = !box.checked || l.length < 2
			list.dpFill(...l.map((id) => {
				const c = h('input', { type: 'checkbox', checked: !off.has(id) })
				c.addEventListener('change', () => { if (c.checked) off.delete(id); else off.add(id); if (!get().length) { box.checked = false; off.clear() } draw() })
				return h('label', { class: 'dp-chipbtn' }, c, h('i', { class: 'dp-dot', style: { background: svcColor(id) } }), svcById(id).name)
			}))
		}
		box.addEventListener('change', () => { if (box.checked && !on.length) off.clear(); draw() })
		pick.el.addEventListener('change', draw)
		draw()
		return { el, get, before: get() }
	}
	/** „Ganze Woche“ neu gesetzt und an anderen Terminen stehen andere (oder niemand): auf Wunsch dieselbe Besetzung eintragen */
	async function fillWeek(ev, others) {
		for (const o of others) {
			const p = (ev.parts || []).find((x) => x.service === o.service)
			const who = Object.entries(p ? assignOf(p) : {})
			if (!who.length) continue
			const s = svcById(o.service)
			if (!await ask('Ganze Woche eintragen?', `„${s.name}“: ${[...new Set(who.map(([, u]) => nameOf(u)))].join(', ')} auch bei ${o.events === 1 ? 'dem anderen Termin' : `den ${o.events} anderen Terminen`} dieser Woche eintragen? Wer dort bisher steht, wird ersetzt.`, 'Eintragen')) continue
			await act(async () => { for (const [pos, uid] of who) await api('POST', '/assign', { eventId: ev.id, serviceId: o.service, position: +pos, uid, week: true }); return true }, 'Für die ganze Woche eingetragen')
		}
	}

	function eventSheet(ev, preset = {}) {
		const isNew = !ev
		ev = ev || { id: 0, title: 'Gottesdienst', start: 0, end: 0, note: '', series: null, cancelled: false, parts: [] }
		const d = ev.start ? parts(ev.start).iso : (preset.date || ui.sel || todayIso())
		const title = h('input', { type: 'text', value: ev.title })
		const date = h('input', { type: 'date', value: d })
		const st = h('input', { type: 'time', value: ev.start ? fmtTime(ev.start) : (preset.start || '10:00') })
		const en = h('input', { type: 'time', value: ev.end ? fmtTime(ev.end) : (preset.end || '11:00') })
		const note = h('input', { type: 'text', value: ev.note || '', placeholder: 'optional' })
		linkTimes(st, en)
		const special = specialSelect(isNew ? 1 : ev.line ? 2 : ev.special ? 1 : 0, true)
		const prBefore = isNew || ev.print === null || ev.print === undefined ? '' : ev.print ? '1' : '0'
		const pr = h('select', {}, h('option', { value: '' }, 'automatisch (nach den Druck-Regeln)'), h('option', { value: '1' }, 'immer drucken'), h('option', { value: '0' }, 'nicht drucken'))
		pr.value = prBefore
		const fSt = field('Beginn', st), fEn = field('Ende', en)
		const fDate = field(ev.allweek ? 'Ein Tag der Woche' : 'Datum', date)
		fSt.hidden = fEn.hidden = !!ev.allweek
		const col = colorPicker(ev.color, seriesColor(Object.assign({}, ev, { color: null })))
		const current = (ev.parts || []).map((p) => p.service)
		// Wer dient an diesem Termin? (nur Termine mit Uhrzeit)
		const cast = castPicker(ev)
		const castBefore = JSON.stringify(cast.get())
		const fCast = castGroups().length ? h('div', { class: 'dp-field is-wide' }, h('span', {}, 'Wer dient? (optional – befreit von anderen Diensten)'), cast.el) : null
		/** nach dem Speichern: Wer dient? mitspeichern. → doppelt Eingeteilte */
		const saveCastOf = async (id) => (!ev.allweek && fCast && JSON.stringify(cast.get()) !== castBefore ? (await api('POST', '/cast', Object.assign({ eventId: id }, cast.get()))).conflicts : [])
		if (fCast) fCast.hidden = !!ev.allweek
		// neuer Termin mit Uhrzeit: Wochendienste (Einteilung je Woche) nicht vorwählen
		const pick = servicePicker(isNew ? (svcAll() ? services().map((s) => s.id) : ui.svcs.slice()).filter((id) => !isWeekSvc(id)) : current)
		const wk = weekPicker(pick, (ev.parts || []).filter((p) => p.week).map((p) => p.service))
		if (ev.allweek) wk.el.hidden = true
		// neuer Termin: nur anlegen – oder anlegen, gleich einteilen und im Kalender ansehen (Leiste mit „Freigeben“)
		const createEvent = async (withPlan) => {
			const body = { id: 0, title: title.value, date: date.value, start: st.value, end: en.value, note: note.value, color: col.get(), services: pick.get(), weekServices: wk.get(), special: +special.value, print: pr.value, scope: 'one' }
			const r = await act(async () => { const x = await api('POST', '/events', body); await saveCastOf(x.id); return x }, withPlan ? null : 'Angelegt')
			if (!r) return
			closeSheet()
			if (!withPlan || !body.services.length) return
			const p = await act(() => api('POST', '/plan/propose', { from: date.value, to: date.value, services: body.services, events: [r.id], keepManual: true }), 'Angelegt – Vorschlag erstellt')
			if (!p) { toast('Termin angelegt, aber kein Vorschlag möglich – bitte unter „Planen“ einteilen.', true); return }
			ui.draft = r.id; ui.draftScroll = true
			ui.sel = date.value; ui.month = monthOf(date.value)
			if (ui.tab !== 'cal') go('cal'); else renderView()
		}
		openSheet(isNew ? 'Einzelnen Termin anlegen' : 'Termin bearbeiten',
			h('div', { class: 'dp-form' }, field('Titel', title, 'is-wide'),
				fDate, fSt, fEn, field('Hinweis bzw. Text (steht im Druck quer in der Zeile)', note, 'is-wide'),
				fCast,
				h('div', { class: 'dp-field is-wide' }, h('span', {}, 'Welche Dienste werden gebraucht? (keiner = nur für „Wer dient?“)'), pick.el)),
			wk.el,
			!isNew ? h('p', { class: 'dp-hint' }, 'Wird ein Dienst abgewählt, geht dessen Einteilung für diesen Termin verloren.') : null,
			h('details', { class: 'dp-more-opts' }, h('summary', {}, 'Weitere Optionen (Standard/Sonder, Druck, Farbe)'),
				h('div', { class: 'dp-form' }, field('Unter „Wer dient?“', special, 'is-wide'), field('Auf dem Druckblatt „Wer dient?“', pr, 'is-wide')),
				h('div', { class: 'dp-field is-wide' }, h('span', {}, ev.series !== null ? 'Farbe („A“ = Farbe des regelmäßigen Termins)' : 'Farbe'), col.el)),
			h('div', { class: 'dp-row-end' },
				!isNew ? btn('Löschen', () => removeEvent(ev), 'is-ghost') : null,
				!isNew ? btn(ev.cancelled ? 'Findet statt' : 'Absagen', async () => { const r = await act(() => api('POST', '/events', { id: ev.id, cancelled: !ev.cancelled }), ev.cancelled ? 'Wieder aktiv' : 'Abgesagt'); if (r) closeSheet() }) : null,
				isNew ? btn('Anlegen', () => createEvent(false)) : null,
				isNew ? btn('Anlegen + Vorschlag', () => createEvent(true), 'is-primary', { title: 'Termin anlegen, gleich einteilen (Entwurf) und im Kalender ansehen – dann freigeben' }) : null,
				isNew ? null : btn('Speichern', async () => {
					const body = { id: ev.id, title: title.value, date: date.value, start: st.value, end: en.value, allweek: !!ev.allweek, note: note.value, color: col.get(), services: pick.get(), weekServices: wk.get(), scope: 'one' }
					if (+special.value !== (ev.line ? 2 : ev.special ? 1 : 0)) body.special = +special.value
					if (pr.value !== prBefore) body.print = pr.value
					// Termin aus einer Reihe: fragen, für welche Termine die Änderung gilt (wie in Outlook)
					if (!isNew && ev.series !== null) {
						const same = (a, b) => JSON.stringify(a.slice().sort()) === JSON.stringify(b.slice().sort())
						const changed = title.value !== ev.title || date.value !== d || (!ev.allweek && (st.value !== fmtTime(ev.start) || en.value !== fmtTime(ev.end)))
							|| (col.get() || null) !== (ev.color || null) || !same(pick.get(), current) || !same(wk.get(), wk.before) || body.special !== undefined
						if (changed) {
							const moved = date.value !== d
							const scope = await choose('Regelmäßigen Termin ändern', `„${ev.title}“ gehört zu einer Reihe. Für welche Termine soll die Änderung gelten?` + (moved ? ' Ein anderes Datum verschiebt bei mehreren Terminen jeden um gleich viele Tage.' : ''),
								[['one', 'Nur dieser Termin'], ['following', 'Dieser und alle folgenden'], ['all', 'Alle Termine der Reihe', 'is-primary']])
							if (!scope) { eventSheet(Object.assign({}, ev, { title: title.value, note: note.value })); return }
							body.scope = scope
						}
					}
					let conflicts = []
					const r = await act(async () => { const x = await api('POST', '/events', body); conflicts = await saveCastOf(ev.id); return x }, body.scope === 'one' ? 'Gespeichert' : 'Gespeichert – für mehrere Termine')
					if (r) { closeSheet(); if ((r.weekOthers || []).length) await fillWeek(ev, r.weekOthers); castConflicts(ev.id, conflicts) }
				}, 'is-primary')))
	}

	// ------------------------------------------------------------ Mehr
	function viewMore() {
		const tabs = []
		if (isManager()) tabs.push(['plan', 'Planen', 'Vorschlag erstellen, prüfen, freigeben'])
		if (isLead() || (castMode() && castGroups().length)) tabs.push(['cast', 'Wer dient?', 'Chor, Kinderchor, Posaunen … je Gottesdienst'])
		if (isLead()) tabs.push(['events', 'Termine', 'Regelmäßige Termine anlegen und ändern'])
		if (isManager()) tabs.push(['services', 'Dienste', 'Mitglieder, Plätze und Regeln'])
		if (isManager()) tabs.push(['settings', 'Einstellungen', 'Kalender, Benachrichtigungen, Verantwortliche'])
		tabs.push(['print', 'Drucken', 'Plan drucken oder als PDF'])
		tabs.push(['app', 'App', 'Installieren und Info'])
		if (!tabs.find((t) => t[0] === ui.moreTab)) ui.moreTab = tabs[0][0]
		const narrow = window.matchMedia('(max-width: 760px)').matches && tabs.length > 3
		// Handy: erst eine übersichtliche Auswahl, dann der Bereich mit Rückweg
		if (narrow && !ui.moreOpen) {
			return h('div', { class: 'dp-moremenu' }, ...tabs.map(([id, l, d]) => h('button', { class: 'dp-big', onclick: () => { ui.moreTab = id; ui.moreOpen = true; saveUi(); renderView(); window.scrollTo(0, 0); root.scrollTop = 0 } }, h('b', {}, l), h('span', {}, d))))
		}
		const fn = { plan: morePlan, cast: moreCast, events: moreEvents, services: moreServices, settings: moreSettings, print: morePrint, app: moreApp }[ui.moreTab]
		// Reiterleiste (Planen, Termine, Dienste …) bleibt beim Scrollen oben stehen
		if (narrow) return [h('div', { class: 'dp-sticky dp-more-tabs' }, h('button', { class: 'dp-link dp-back', onclick: () => { ui.moreOpen = false; renderView(); window.scrollTo(0, 0); root.scrollTop = 0 } }, '‹ Mehr')), fn()].flat()
		return [tabs.length > 1 ? h('div', { class: 'dp-sticky dp-more-tabs' }, h('div', { class: 'dp-seg dp-seg-scroll' }, ...tabs.map(([id, l]) => h('button', { class: ui.moreTab === id ? 'is-active' : '', onclick: () => { ui.moreTab = id; saveUi(); renderView(); window.scrollTo(0, 0); root.scrollTop = 0 } }, l)))) : null, fn()].flat()
	}

	function morePlan() {
		const mine = managedSvcs()
		if (!mine.length) return h('p', { class: 'dp-hint' }, isLead() ? 'Noch keine Dienste – unter „Dienste“ anlegen.' : 'Du bist für keinen Dienst verantwortlich.')
		const from = h('input', { type: 'date', value: ui.planFrom || todayIso(), onchange: (e) => { ui.planFrom = e.target.value } })
		const to = h('input', { type: 'date', value: ui.planTo || isoAddMonths(todayIso(), 3), onchange: (e) => { ui.planTo = e.target.value } })
		const remembered = (ui.planSvcs || []).filter((id) => canSvc(id))
		const pick = servicePicker(remembered.length ? remembered : (!svcAll() && ui.svcs.some(canSvc) ? ui.svcs.filter(canSvc) : mine.map((s) => s.id)), mine)
		// Reihenfolge: Vorgabe des Dienstes – oder nur für diesen Vorschlag anders
		const order = h('select', {}, h('option', { value: '' }, 'wie beim Dienst eingestellt'), h('option', { value: 'turnus' }, 'feste Reihenfolge – geht im nächsten Zeitraum weiter'), h('option', { value: 'fair' }, 'gleichmäßig verteilen'))
		const orderHint = h('div', { class: 'dp-hint dp-orderhint' })
		const drawOrder = () => orderHint.dpFill(...pick.get().map((id) => {
			const s = svcById(id), how = order.value || s.rhythm || 'fair'
			const names = (s.members || []).filter((m) => m.active).map((m) => m.name)
			return h('div', {}, h('b', {}, s.name + ': '), how === 'turnus' ? names.slice(0, 12).join(' → ') + (names.length > 12 ? ' …' : '') : how === 'fair' ? 'gleichmäßig verteilt' : `alle ${s.rhythmWeeks || 6} Wochen`)
		}))
		order.addEventListener('change', drawOrder)
		pick.el.addEventListener('change', () => { ui.planSvcs = pick.get(); drawOrder() })
		drawOrder()
		const drafts = {}
		for (const e of allEvents()) for (const p of e.parts || []) if (!p.published && !e.cancelled && canSvc(p.service)) drafts[p.service] = (drafts[p.service] || 0) + 1
		const draftTxt = Object.entries(drafts).map(([sid, n]) => `${(svcById(sid) || {}).name}: ${n}`).join(' · ')
		const chosen = () => { const s = pick.get(); if (!s.length) toast('Bitte mindestens einen Dienst wählen.', true); return s }
		const names = (ids) => ids.map((id) => (svcById(id) || {}).name).join(', ')
		return [h('section', { class: 'dp-card' },
			h('h3', {}, 'Plan erstellen'),
			h('p', { class: 'dp-hint' }, draftTxt ? `Entwürfe (nur Verantwortliche sehen sie, gestrichelt im Kalender) – ${draftTxt}` : 'Keine Entwürfe. Neue Termine aus regelmäßigen Terminen entstehen automatisch für 6 Monate.'),
			field('Dienste', pick.el, 'is-wide'),
			h('div', { class: 'dp-form' }, field('Von', from), field('Bis', to), field('Reihenfolge der Personen', order, 'is-wide')), orderHint,
			h('div', { class: 'dp-row-end' },
				btn('Vorschlag erstellen', async () => {
					const s = chosen(); if (!s.length) return
					// Entwürfe, schon Freigegebenes (künftig) und von Hand gesetzte Plätze zählen → passend fragen
					let manualDraft = 0, manualAll = 0, pub = 0, drafts = 0
					try {
						// Termine jenseits der nächsten 6 Monate entstehen erst hier – sonst stimmt die Anzahl in der Frage nicht
						await api('POST', '/plan/prepare', { from: from.value, to: to.value, services: s })
						const { events } = await api('GET', `/events?from=${from.value}&to=${to.value}`)
						const now = Date.now() / 1000
						for (const e of events) for (const p of e.parts || []) {
							if (!s.includes(p.service) || e.cancelled) continue
							const m = Object.keys(p.manual || {}).length
							if (p.published) { if (e.start > now) { pub++; manualAll += m } } else { drafts++; manualDraft += m; manualAll += m }
						}
					} catch (e) { /* ohne Zählung weiter */ }
					// immer wählbar: nur Entwürfe – oder alles, auch schon Freigegebenes
					const c = await choose('Neu einteilen', `„${names(s)}“ vom ${fmtIso(from.value)} bis ${fmtIso(to.value)}: ${drafts} Entwurf-Teil(e), ${pub} schon freigegeben.`
						+ ' Beim Einteilen zählen Abwesenheiten, Kalender-Termine der Personen, andere Dienste und alle Regeln.',
						[['drafts', `Nur Entwürfe neu einteilen (${drafts})`, pub ? '' : 'is-primary'],
							['all', `Alles neu einteilen (${drafts + pub}) – Freigegebenes wird wieder Entwurf`, pub ? 'is-primary' : ''],
							['', 'Abbrechen', 'is-ghost']])
					if (!c) return
					const includePublished = c === 'all' && pub > 0
					const manual = includePublished ? manualAll : manualDraft
					let keepManual = false
					if (manual) {
						const c = await choose('Neu einteilen', `${manual} Platz/Plätze sind von Hand gesetzt (🔒). Sollen sie bleiben?`,
							[['keep', 'Behalten – Rest neu verteilen', 'is-primary'], ['all', 'Alles neu verteilen', ''], ['', 'Abbrechen', 'is-ghost']])
						if (!c) return
						keepManual = c === 'keep'
					}
					const r = await act(() => proposeSteps(from.value, to.value, s, keepManual, includePublished, order.value))
					if (r && r.unpublished) toast(`${r.unpublished} Termin-Teil(e) neu eingeteilt – bitte prüfen und freigeben`)
					if (r) planOverview(from.value, to.value, s, r)
				}),
				btn('Übersicht', () => { const s = chosen(); if (s.length) planOverview(from.value, to.value, s, null) }, '', { offlineOk: false }),
				btn('Freigeben', async () => {
					const s = chosen(); if (!s.length) return
					const how = await askPublish(`„${names(s)}“ vom ${fmtIso(from.value)} bis ${fmtIso(to.value)} freigeben? Danach sehen alle den Plan.`)
					if (!how) return
					const r = await act(() => api('POST', '/plan/publish', { from: from.value, to: to.value, services: s, notify: how === 'send' }))
					if (r) toast(publishedMsg(r), !!(r.failed || []).length)
				}, 'is-primary'),
				btn('🖨 Drucken / PDF', () => { const s = pick.get(); printOpen(from.value, to.value, true, s.length === 1 ? s[0] : null) }, '', { offlineOk: false }))),
		isLead() ? h('section', { class: 'dp-card' }, h('div', { class: 'dp-card-head' }, h('h3', {}, 'Einzelner Termin'), btn('+ Anlegen', () => eventSheet(null), 'is-small is-primary')),
			h('p', { class: 'dp-hint' }, 'Für besondere Termine außerhalb der regelmäßigen. Termine bearbeiten: im Kalender auf den Tag tippen → „Bearbeiten“.')) : null]
	}

	/**
	 * Übersicht nach „Vorschlag erstellen“ – umschaltbar Kalender / Wochen × Personen / Liste.
	 * Platz antippen = Person wählen (mit Hinweisen), am Rechner Namen auf einen anderen Platz ziehen = tauschen.
	 * Von Hand gesetzte Plätze tragen ein 🔒.
	 */
	async function planOverview(from, to, sids, result) {
		const panel = openSheet('Übersicht des Plans', h('p', { class: 'dp-hint' }, 'Lade …'))
		panel.classList.add('is-full')
		const bodyEl = panel.querySelector('.dp-sheet-body')
		const footEl = h('div', { class: 'dp-ov-foot' })
		panel.append(footEl)
		const sel = new Set(sids.map(Number))
		// Plätze auswählen (z. B. bei Tontechnik nur „Aufnahme“) – leer = alle Plätze; gemerkt
		const posSel = new Set((ui.ovPos || []).filter((k) => sel.has(+k.split(':')[0]) && kindsOf(svcById(+k.split(':')[0])).length > 1))
		const posOn = (sid, pos) => { if (kindsOf(svcById(sid)).length < 2) return true; const any = [...posSel].some((k) => +k.split(':')[0] === +sid); return !any || posSel.has(sid + ':' + pos) }
		const posList = (p) => (svcById(p.service) || { positions: [] }).positions.map((_, i) => i + 1).filter((pos) => posOn(p.service, pos))
		let events = []
		const reopen = async () => { await planOverview(from, to, sids, result); refresh(true) }
		const load = async () => {
			busy(true)
			try { events = (await api('GET', `/events?from=${from}&to=${to}`)).events } catch (e) { toast(e.message, true); closeSheet(); return false } finally { busy(false) }
			return true
		}
		if (!await load()) return
		const tab = () => ui.ovTab || 'cal'
		let dragSrc = null
		// ein Platz (Name) – antippen: auswählen, ziehen: tauschen
		const slotEl = (ev, p, pos) => {
			const s = svcById(p.service) || { positions: [] }
			const uid = assignOf(p)[pos] || null
			const manual = !!(p.manual || {})[pos]
			const role = kindsOf(s).length > 1 ? s.positions[pos - 1] : s.name
			const el = h('button', {
				class: 'dp-ovs' + (uid ? '' : ' is-open') + (manual ? ' is-manual' : '') + (uid === me() ? ' is-me' : ''),
				style: { '--dp-svc': slotColor(p.service, pos) }, draggable: 'true',
				title: `${s.name}${role !== s.name ? ' · ' + role : ''}: ${uid ? nameOf(uid) : 'offen'}${(p.why || {})[pos] ? ' – ' + p.why[pos][1] + (p.why[pos][2] ? ': ' + p.why[pos][2] : '') : manual ? ' (von Hand gesetzt)' : ''} – antippen: Termin öffnen, ziehen: tauschen`,
				onclick: (e) => { e.stopPropagation(); openEv(ev) },
			}, h('span', { class: 'r' }, role), h('span', { class: 'n' }, uid ? nameOf(uid) : 'offen'), manual ? h('span', { class: 'lk', 'aria-label': 'von Hand' }, '🔒') : null)
			el.addEventListener('dragstart', (e) => { dragSrc = { ev, sid: p.service, pos, uid }; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', uid || ''); el.classList.add('is-drag') })
			el.addEventListener('dragend', () => { el.classList.remove('is-drag'); dragSrc = null })
			el.addEventListener('dragover', (e) => { if (dragSrc && dragSrc.sid === p.service) { e.preventDefault(); el.classList.add('is-over') } })
			el.addEventListener('dragleave', () => el.classList.remove('is-over'))
			el.addEventListener('drop', async (e) => {
				e.preventDefault(); el.classList.remove('is-over')
				const src = dragSrc; dragSrc = null
				if (!src || (src.ev.id === ev.id && src.sid === p.service && src.pos === pos)) return
				if (src.sid !== p.service) { toast('Nur innerhalb desselben Dienstes tauschen', true); return }
				if (src.pos !== pos && (svcById(p.service) || {}).fixedPositions) { toast('Bei diesem Dienst sind die Plätze fest – nur auf denselben Platz ziehen', true); return }
				busy(true)
				try {
					await api('POST', '/assign', { eventId: ev.id, serviceId: p.service, position: pos, uid: src.uid || '' })
					await api('POST', '/assign', { eventId: src.ev.id, serviceId: src.sid, position: src.pos, uid: uid || '' })
					toast(uid ? 'Getauscht' : 'Verschoben')
				} catch (err) { toast(err.message, true) } finally { busy(false) }
				reopen()
			})
			return el
		}
		const partsSel = (ev) => (ev.parts || []).filter((p) => sel.has(p.service) && posList(p).length)
		// Termin aus der Übersicht öffnen: alle Plätze, Hinweise, Personen wählen, tauschen – und zurück zur Übersicht
		const back = () => planOverview(from, to, sids, result)
		const reloadEvents = async () => { try { events = (await api('GET', `/events?from=${from}&to=${to}`)).events } catch (e) { toast(e.message, true) } }
		const openEv = (ev0) => {
			const ev = events.find((x) => x.id === ev0.id) || ev0
			const again = async () => { await reloadEvents(); openEv(ev) }
			const ps = partsSel(ev)
			const fei = !ev.allweek ? feiertag(parts(ev.start).iso) : null
			const body = openSheet(`${ev.title} – ${ev.allweek ? fmtWeek(ev) : fmtDayLong(ev.start) + ', ' + fmtTime(ev.start) + '–' + fmtTime(ev.end)}`,
				h('button', { class: 'dp-link dp-back', onclick: back }, '‹ Zurück zur Übersicht'),
				fei ? h('span', { class: 'dp-holpill is-fei' }, fei) : null,
				ev.note ? h('p', { class: 'dp-ev-note' }, ev.note) : null,
				...ps.map((p) => {
					const s = svcById(p.service) || { positions: [], name: '?' }
					const a = assignOf(p)
					const man = p.manual || {}
					return h('section', { class: 'dp-ovd-part', style: { '--dp-svc': svcColor(p.service) } },
						h('div', { class: 'dp-ovd-head' }, h('i', { class: 'dp-dot', style: { background: svcColor(p.service) } }), h('strong', {}, s.name),
							h('span', { class: 'dp-tag ' + (p.published ? 'dp-tag-ok' : 'dp-tag-draft') }, p.published ? 'freigegeben' : 'Entwurf'),
							kindsOf(s).length > 1 && Object.keys(a).length && !s.fixedPositions ? h('button', { class: 'dp-btn is-small is-ghost', onclick: async () => {
								const pair = await chooseSwap(s, a)
								if (!pair) { openEv(ev); return }
								busy(true); try { await api('POST', '/assign/swap', { eventId: ev.id, serviceId: p.service, a: pair[0], b: pair[1] }); toast('Plätze getauscht') } catch (e) { toast(e.message, true) } finally { busy(false) }
								again()
							} }, '⇅ Plätze tauschen') : null),
						h('div', { class: 'dp-ovd-slots' }, ...s.positions.map((pn, i) => {
							const pos = i + 1, uid = a[pos] || null
							if (!posOn(p.service, pos)) return null
							return h('button', { class: 'dp-ovd-slot' + (uid ? '' : ' is-open'), onclick: () => candidateSheet(ev, p.service, pos, uid, again) },
								h('span', { class: 'r' }, kindsOf(s).length > 1 ? pn : s.name),
								h('span', { class: 'n' }, uid ? nameOf(uid) : 'offen', man[pos] ? h('span', { class: 'lk', title: 'von Hand gesetzt' }, ' 🔒') : null),
								h('span', { class: 'go' }, 'Person wählen ›'))
						})),
						(p.warnings || []).length ? h('ul', { class: 'dp-warn' }, ...p.warnings.map((w) => h('li', {}, w))) : null)
				}),
				h('div', { class: 'dp-row-end' },
					btn('Zurück zur Übersicht', back),
					isLead() ? btn('Termin bearbeiten', () => eventSheet(ev), 'is-small') : null))
			sheetBack(back)
		}
		/** Überschneidungen nach dem Vorschlag: was getauscht wurde – ändern oder zurücknehmen */
		const casesEl = () => {
			const list = (result && result.cases) || []
			if (!list.length) return null
			const n = (t) => list.filter((c) => c.type === t).length
			const at = (ts, week) => (week ? 'Woche ab ' : '') + fmtDay(ts)
			const row = (c) => {
				const ev = events.find((x) => x.id === c.event)
				const text = c.type === 'swap' ? [h('b', {}, c.name), ` wäre für „${c.label}“ dran, hat da aber „${c.other}“. `, h('b', {}, 'Getauscht'), `: ${c.with} übernimmt hier, ${c.name} dafür ${c.toWeek ? 'die ' : 'am '}${at(c.toStart, c.toWeek)}`]
					: c.type === 'sub' ? [h('b', {}, c.name), ` wäre für „${c.label}“ dran, hat da aber „${c.other}“. `, h('b', {}, 'Kein Tausch möglich'), c.sub ? `, eingesprungen ist ${c.sub}.` : ', der Platz ist offen.']
						: [h('b', {}, c.name), ` steht zur selben Zeit bei „${c.label}“ und „${c.other}“ `, h('b', {}, '– bitte entscheiden.'), ' Von Hand Gesetztes und Freigegebenes ändert die App nicht.']
				return h('li', { class: 'dp-case' + (c.undone ? ' is-muted' : '') }, h('span', { class: 'dp-tag ' + (c.type === 'swap' ? 'dp-tag-ok' : 'dp-tag-open') }, at(c.start, c.week)), h('span', { class: 'dp-grow' }, ...text, c.undone ? ' (zurückgenommen)' : ''),
					h('span', { class: 'dp-row' }, c.type === 'swap' && !c.undone ? btn('Zurücknehmen', async () => {
						// spätere Tausche, die dieselben Plätze noch einmal geändert haben, gehören dazu
						const chain = [c], hits = (x) => chain.some((y) => y.service === x.service && y.changes.some((a) => x.changes.some((b) => a.position === b.position && a.events[0] === b.events[0])))
						for (const x of list.slice(list.indexOf(c) + 1)) if (x.type === 'swap' && !x.undone && hits(x)) chain.push(x)
						if (chain.length > 1) {
							const yes = await ask('Tausch zurücknehmen?', `Darauf ${chain.length === 2 ? 'baut ein weiterer Tausch' : `bauen ${chain.length - 1} weitere Tausche`} auf (${chain.slice(1).map((x) => fmtDay(x.start) + ' ' + x.name).join(', ')}). Sie werden mit zurückgenommen.`, 'Alle zurücknehmen')
							if (!yes) { back(); return }
						}
						busy(true)
						try { for (const x of chain.reverse()) { await api('POST', '/plan/resolve/undo', { serviceId: x.service, changes: x.changes }); x.undone = true } toast(chain.length > 1 ? `${chain.length} Tausche zurückgenommen` : 'Tausch zurückgenommen') } catch (e) { toast(e.message, true) } finally { busy(false) }
						back()
					}, 'is-small is-ghost') : null, ev ? btn('Ändern', () => openEv(ev), 'is-small') : null))
			}
			const head = [[n('swap'), 'getauscht'], [n('sub'), 'mit Ersatz'], [n('open'), 'zu entscheiden']].filter(([x]) => x).map(([x, t]) => `${x} ${t}`).join(', ')
			return h('details', { class: 'dp-ov-warns dp-ov-cases', open: list.length <= 8 || n('open') > 0 }, h('summary', {}, `Überschneidungen (${head})`),
				h('ul', { class: 'dp-list' }, ...list.map(row)))
		}
		/** Verteilung je Platz: kleinste und größte Zahl unter allen, die ihn übernehmen können */
		const spread = (rows) => {
			const out = []
			for (const id of sel) {
				const s = svcById(id); if (!s) continue
				for (const k of kindsOf(s)) {
					if (!posOn(id, k.slots[0])) continue
					const pool = (s.members || []).filter((m) => m.active && (!(m.allowed || []).length || k.slots.some((q) => m.allowed.includes(q))))
					const got = Object.fromEntries(pool.map((m) => [m.uid, new Set()])), units = new Set()
					let week = s.period === 'week'
					for (const ev of rows) for (const p of ev.parts || []) if (p.service === id) {
						week = week || p.week
						const u = p.week ? mondayOf(parts(ev.start).iso) : ev.id
						units.add(u)
						for (const q of k.slots) { const who = assignOf(p)[q]; if (got[who]) got[who].add(u) }
					}
					if (!units.size || !pool.length) continue
					// wer überwiegend andere Plätze übernimmt, zählt bei der Verteilung dieses Platzes nicht mit
					const list = pool.map((m) => ({ name: m.name, n: got[m.uid].size, only: (m.allowed || []).length > 0 && m.allowed.every((q) => k.slots.includes(q)) }))
					const fair = list.filter((x) => x.n || x.only)
					if (!fair.length) continue
					const lo = Math.min(...fair.map((x) => x.n)), hi = Math.max(...fair.map((x) => x.n))
					out.push({ name: kindsOf(s).length > 1 ? `${s.name} · ${k.name}` : s.name, lo, hi, n: fair.length, seats: k.slots.length, units: units.size, week, most: fair.filter((x) => x.n === hi).map((x) => x.name), least: fair.filter((x) => x.n === lo).map((x) => x.name),
						uneven: hi - lo > Math.max(2, hi / 3), tight: units.size > 3 && fair.length < 3 * k.slots.length && fair.length > 0 })
				}
			}
			return out
		}
		const spreadEl = (list) => !list.length ? null : h('details', { class: 'dp-ov-warns dp-ov-spread', open: list.some((x) => x.uneven || x.tight) }, h('summary', {}, 'Wie oft ist jeder dran?'),
			h('ul', { class: 'dp-list' }, ...list.map((x) => h('li', {}, h('span', { class: 'dp-grow' }, h('b', {}, x.name + ': '), x.lo === x.hi ? `jeder ${x.hi}-mal` : `${x.lo}- bis ${x.hi}-mal`, ` (${x.week ? 'Wochen' : 'Termine'}, ${peopleCount(x.n)})`,
				x.uneven ? h('div', { class: 'dp-warn-text' }, `Am häufigsten: ${x.most.slice(0, 4).join(', ')}${x.most.length > 4 ? ' …' : ''} · am seltensten: ${x.least.slice(0, 4).join(', ')}${x.least.length > 4 ? ' …' : ''}`) : null,
				x.tight ? h('div', { class: 'dp-hint' }, `Nur ${peopleCount(x.n)} für ${x.seats === 1 ? '1 Platz' : x.seats + ' Plätze'}: Jeder ist etwa jedes ${Math.max(1, Math.round(x.n / x.seats)) === 1 ? '' : Math.round(x.n / x.seats) + '. '}Mal dran. Seltener geht es nur mit mehr Leuten.`) : null)))))
		const evBox = (ev) => {
			const ps = partsSel(ev)
			const warn = ps.some((p) => (p.warnings || []).length)
			return h('div', { class: 'dp-ove' + (warn ? ' has-warn' : '') + (ps.every((p) => p.published) ? ' is-pub' : ''), style: { '--dp-series': seriesColor(ev) },
				title: ps.flatMap((p) => p.warnings || []).join('\n'), role: 'button', tabindex: '0',
				onclick: () => openEv(ev), onkeydown: (k) => { if (k.key === 'Enter') openEv(ev) } },
			h('div', { class: 'dp-ove-h' }, h('b', {}, ev.allweek ? 'Woche ' + fmtIso(parts(ev.start).iso).slice(0, 6) + '–' + fmtIso(isoAdd(parts(ev.start).iso, 6)).slice(0, 6) : fmtTime(ev.start)), ' ', ev.title, warn ? h('span', { class: 'dp-ove-w' }, '⚠') : null),
			...ps.map((p) => h('div', { class: 'dp-ove-p', style: { '--dp-svc': svcColor(p.service) } }, ...posList(p).map((pos) => slotEl(ev, p, pos)))))
		}
		// Platz-Auswahl: je Dienst mit mehreren Plätzen „Alle“ oder einzelne Plätze
		const placeChips = () => {
			const multi = [...sel].map((id) => svcById(id)).filter((sv) => kindsOf(sv).length > 1)
			if (!multi.length) return null
			const toggle = (sid, slots) => {
				const del = slots && posSel.has(sid + ':' + slots[0])
				if (!slots) { for (const x of [...posSel]) if (+x.split(':')[0] === sid) posSel.delete(x) } else for (const p of slots) { if (del) posSel.delete(sid + ':' + p); else posSel.add(sid + ':' + p) }
				// alle Plätze eines Dienstes gewählt = „Alle“
				const sv = svcById(sid)
				if (sv && sv.positions.every((_, i) => posSel.has(sid + ':' + (i + 1)))) for (let i = 1; i <= sv.positions.length; i++) posSel.delete(sid + ':' + i)
				ui.ovPos = [...posSel]; saveUi(); draw()
			}
			return h('div', { class: 'dp-ov-places' }, ...multi.map((sv) => {
				const any = [...posSel].some((k) => +k.split(':')[0] === sv.id)
				return h('div', { class: 'dp-ov-place' }, h('span', { class: 'dp-ov-place-s' }, h('i', { class: 'dp-dot', style: { background: svcColor(sv.id) } }), sv.name + ':'),
					h('button', { class: 'dp-chipbtn' + (!any ? ' is-on' : ''), onclick: () => toggle(sv.id, null) }, 'Alle Plätze'),
					...kindsOf(sv).map((k) => h('button', { class: 'dp-chipbtn' + (any && posSel.has(sv.id + ':' + k.slots[0]) ? ' is-on' : ''), title: `nur ${k.name}`, onclick: () => toggle(sv.id, k.slots) }, h('i', { class: 'dp-dot', style: { background: slotColor(sv.id, k.slots[0]) } }), k.name)))
			}))
		}
		// Dienst ohne Termine: in vorhandene Termine aufnehmen (regelmäßige und einzelne) 
		const attachable = (sid) => {
			const free = events.filter((e) => !e.cancelled && !e.allweek && !e.line && !e.castOnly && (e.parts || []).length && e.start * 1000 > Date.now() && !e.parts.some((p) => p.service === sid))
			const series = (B.series || []).filter((x) => x.kind !== 'week').map((x) => ({ s: x, n: free.filter((e) => e.series === x.id).length })).filter((x) => x.n)
			return { series, single: free.filter((e) => !series.some((x) => x.s.id === e.series)) }
		}
		const canAttach = (sid) => { const a = attachable(sid); return a.series.length + a.single.length > 0 }
		const planNew = async (sid, save, okText) => {
			busy(true)
			try {
				const x = await save()
				const r = await proposeSteps(from, to, [sid], true, false)
				toast(okText(x))
				await refresh(true)
				planOverview(from, to, sids, r)
			} catch (e) { toast(e.message, true); await refresh(true); planOverview(from, to, sids, null) } finally { busy(false) }
		}
		const attachSheet = (sid) => {
			const sv = svcById(sid), { series, single } = attachable(sid)
			const box = (on = true) => h('input', { type: 'checkbox', checked: on })
			const row = (el, name, sub) => h('li', {}, h('label', { class: 'dp-attach' }, el, h('span', { class: 'dp-grow' }, h('strong', {}, name), h('div', { class: 'dp-hint' }, sub))))
			const sBox = series.map((x) => ({ ...x, el: box() })), eBox = single.map((e) => ({ e, el: box() }))
			const own = (B.series || []).some((x) => x.kind === 'week' && x.services.length === 1 && x.services[0] === sid)
			const drop = own ? box() : null
			openSheet(`„${sv.name}“ in vorhandene Termine einteilen`,
				h('p', { class: 'dp-text' }, `Bei welchen Terminen wird „${sv.name}“ gebraucht?` + (sv.period === 'week' ? ' Es ist ein Wochendienst: Für alle gewählten Termine einer Woche gilt dieselbe Besetzung.' : '')),
				h('ul', { class: 'dp-list' }, ...sBox.map((x) => row(x.el, x.s.title, `${describeSeries(x.s)} · ${x.n} Termin${x.n === 1 ? '' : 'e'} im Zeitraum`))),
				eBox.length ? h('details', { class: 'dp-ov-warns', open: eBox.length <= 6 || !sBox.length }, h('summary', {}, `Einzelne Termine (${eBox.length})`),
					h('ul', { class: 'dp-list' }, ...eBox.map((x) => row(x.el, x.e.title, fmtWhen(x.e))))) : null,
				drop ? h('label', { class: 'dp-attach' }, drop, h('span', {}, 'Eigene Wochen-Einträge (Mo–So) dieses Dienstes entfernen')) : null,
				h('p', { class: 'dp-hint' }, `Gilt ab ${fmtIso(from)}, bei regelmäßigen Terminen auch für alle späteren. Die anderen Dienste dieser Termine bleiben unverändert.`),
				h('div', { class: 'dp-row-end' }, btn('Abbrechen', back), btn('Aufnehmen und einteilen', () => {
					const ser = sBox.filter((x) => x.el.checked).map((x) => x.s.id), evs = eBox.filter((x) => x.el.checked).map((x) => x.e.id)
					if (!ser.length && !evs.length) { toast('Bitte mindestens einen Termin wählen.', true); return }
					planNew(sid, () => api('POST', '/events/attach', { service: sid, from, series: ser, events: evs, dropWeeks: !!(drop && drop.checked) }),
						(x) => `In ${x.events} Termine aufgenommen und eingeteilt` + (x.weeksLeft ? ` – ${x.weeksLeft} freigegebene Wochen-Einträge bleiben stehen` : ''))
				}, 'is-primary')))
			sheetBack(back)
		}
		const draw = () => {
			const scroll = bodyEl.scrollTop
			const rows = events.filter((e) => !e.cancelled && partsSel(e).length)
			const warns = [], count = {}, weekSeen = new Set()
			let slots = 0, filled = 0, drafts = 0, manualN = 0
			for (const ev of rows) for (const p of partsSel(ev)) {
				const s = svcById(p.service); if (!s) continue
				if (!p.published) drafts++
				const pl = posList(p)
				const a = Object.fromEntries(Object.entries(assignOf(p)).filter(([k]) => pl.includes(+k)))
				slots += pl.length; filled += Object.keys(a).length; manualN += Object.keys(p.manual || {}).filter((k) => pl.includes(+k)).length
				const wk = p.week ? `${s.id}|${mondayOf(parts(ev.start).iso)}` : null
				if (!wk || !weekSeen.has(wk)) {
					if (wk) weekSeen.add(wk)
					for (const u of Object.values(a)) { const c = (count[u] ||= { total: 0, by: {} }); c.total++; c.by[s.id] = (c.by[s.id] || 0) + 1 }
				}
				for (const w of p.warnings || []) warns.push({ ev, text: `${fmtWhen(ev)} · ${s.name}: ${w}` })
			}
			for (const id of sel) for (const m of (svcById(id) || {}).members || []) if (m.active) count[m.uid] ||= { total: 0, by: {} }
			const people = Object.entries(count).sort((a, b) => b[1].total - a[1].total || nameOf(a[0]).localeCompare(nameOf(b[0])))
			const max = Math.max(1, ...people.map(([, c]) => c.total))
			const open = slots - filled
			const even = spread(rows)
			const peopleEl = h('div', { class: 'dp-ov-people' }, ...people.map(([u, c]) => h('div', { class: 'dp-ov-person' + (c.total ? '' : ' is-zero') },
				h('span', {}, nameOf(u)),
				h('span', { class: 'dp-ov-bar' }, ...Object.entries(c.by).map(([sid, n]) => h('i', { style: { width: (n / max * 100) + '%', background: svcColor(sid) }, title: `${(svcById(sid) || {}).name}: ${n}` }))),
				h('span', { class: 'dp-ov-n' }, c.total))))
			let main
			if (tab() === 'cal') {
				// Monatskalender je Monat im Zeitraum
				const byDay = {}
				for (const ev of rows) {
					(byDay[parts(ev.start).iso] ||= []).push(ev)
				}
				const months = []
				for (let m = from.slice(0, 7); m <= to.slice(0, 7); m = isoAddMonths(m + '-01', 1).slice(0, 7)) {
					const first = m + '-01', start = mondayOf(first)
					const weeks = []
					for (let w = 0; w < 6; w++) {
						const mon = isoAdd(start, w * 7)
						if (w >= 4 && monthOf(mon) !== m) break
						const cells = []
						for (let i = 0; i < 7; i++) {
							const iso = isoAdd(mon, i)
							const out = monthOf(iso) !== m || iso < from || iso > to
							const has = !out && (byDay[iso] || []).length
							cells.push(h('div', { class: 'dp-ovc-d' + (out ? ' is-out' : '') + (has ? ' has-ev' : '') + (iso === todayIso() ? ' is-today' : '') },
								h('span', { class: 'dp-ovc-n' }, h('span', { class: 'wd' }, WD[i + 1] + ' '), +iso.slice(8) + '.'), ...(out ? [] : (byDay[iso] || []).map((ev) => evBox(ev)))))
						}
						weeks.push(h('div', { class: 'dp-ovc-row' }, ...cells))
					}
					const [yy, mm] = m.split('-').map(Number)
					months.push(h('section', { class: 'dp-ovc-month' }, h('h4', {}, `${MONTHS[mm - 1]} ${yy}`),
						h('div', { class: 'dp-ovc-row dp-ovc-wds' }, ...WD.slice(1).map((d) => h('span', {}, d))), ...weeks))
				}
				main = rows.length ? h('div', { class: 'dp-ovc' }, ...months) : h('p', { class: 'dp-hint' }, 'Keine Termine im Zeitraum.')
			} else if (tab() === 'weeks') {
				// Wochen × Personen
				const mons = []
				for (let d = mondayOf(from); d <= to; d = isoAdd(d, 7)) mons.push(d)
				const cell = {}
				const usedSlots = new Set()
				for (const ev of rows) for (const p of partsSel(ev)) for (const [pos, u] of Object.entries(assignOf(p))) {
					if (!posOn(p.service, +pos)) continue
					const k = u + '|' + mondayOf(parts(ev.start).iso), key = p.service + ':' + (kindsOf(svcById(p.service)).find((x) => x.slots.includes(+pos)) || { slots: [pos] }).slots[0]
					usedSlots.add(key)
					const c = (cell[k] ||= {}); c[key] = (c[key] || 0) + 1
				}
				const sidOf = (key) => +String(key).split(':')[0], posOf = (key) => +String(key).split(':')[1]
				const abbr = (key) => slotAbbr(sidOf(key), posOf(key))
				const slotName = (key) => { const sv = svcById(sidOf(key)) || { positions: [] }; return sv.name + (kindsOf(sv).length > 1 ? ' · ' + sv.positions[posOf(key) - 1] : '') }
				main = h('div', { class: 'dp-ovw-wrap' }, h('table', { class: 'dp-ovw' },
					h('thead', {}, h('tr', {}, h('th', {}, 'Name'), ...mons.map((m0) => h('th', {}, h('b', {}, weekTitle(m0).split(' · ')[0]), h('small', {}, fmtIso(m0).slice(0, 6)))), h('th', {}, 'Σ'))),
					h('tbody', {}, ...people.map(([u, c]) => h('tr', { class: u === me() ? 'is-me' : '' }, h('th', {}, nameOf(u)),
						...mons.map((m0) => { const x = cell[u + '|' + m0] || {}; const ids = Object.keys(x)
							return h('td', { class: ids.length === 1 ? 'one' : '', style: ids.length === 1 ? { '--dp-svc': slotColor(sidOf(ids[0]), posOf(ids[0])) } : null },
								...ids.map((id) => h('span', { class: 'mk', style: { '--dp-svc': slotColor(sidOf(id), posOf(id)) }, title: `${slotName(id)}${x[id] > 1 ? ' ' + x[id] + '×' : ''}` }, abbr(id), x[id] > 1 ? h('sup', {}, x[id]) : null))) }),
						h('td', { class: 'sum' }, c.total))))),
				h('div', { class: 'dp-legend' }, ...[...usedSlots].sort((a, b) => sidOf(a) - sidOf(b) || posOf(a) - posOf(b)).map((key) => h('span', {}, h('i', { class: 'dp-lg', style: { background: slotColor(sidOf(key), posOf(key)) } }), `${abbr(key)} = ${slotName(key)}`))))
			} else {
				main = h('ul', { class: 'dp-ov-list' }, ...rows.map((ev) => h('li', { class: partsSel(ev).some((p) => (p.warnings || []).length) ? 'has-warn' : '', onclick: () => openEv(ev) },
					h('div', { class: 'd' }, ev.allweek ? fmtWeek(ev) : fmtDay(ev.start) + ' ' + fmtTime(ev.start), h('div', { class: 'dp-hint' }, ev.title)),
					h('div', { class: 'w' }, ...partsSel(ev).map((p) => h('div', { class: 'dp-ove-p', style: { '--dp-svc': svcColor(p.service) } }, h('span', { class: 's' }, (svcById(p.service) || {}).name),
						...(svcById(p.service) || { positions: [] }).positions.map((_, i) => slotEl(ev, p, i + 1))))))))
			}
			const unused = sids.filter((id) => !rows.some((ev) => partsSel(ev).some((p) => p.service === +id)))
			const unusedEl = unused.length ? h('div', { class: 'dp-ov-unused' }, ...unused.map((id) => {
				const sv = svcById(id) || {}
				return h('div', {}, h('b', {}, `„${sv.name}“ wird in diesem Zeitraum bei keinem Termin gebraucht – deshalb wurde niemand eingeteilt. `),
					isLead() ? null : h('span', {}, 'Eine gesamtverantwortliche Person kann den Dienst in die Termine aufnehmen.'),
					isLead() && canAttach(+id) ? btn('In vorhandene Termine einteilen …', () => attachSheet(+id), 'is-small is-primary') : null,
					isLead() && !canAttach(+id) ? h('span', {}, 'Lege unter „Mehr → Termine“ einen Termin mit diesem Dienst an, dann „Vorschlag erstellen“.') : null)
			})) : null
			// Dienst steht nur in eigenen Wochen-Einträgen, obwohl es Termine gibt: Umzug anbieten
			const weekOnly = isLead() ? sids.map(Number).filter((id) => { const r = rows.filter((ev) => partsSel(ev).some((p) => p.service === id)); return r.length && r.every((ev) => ev.allweek) && canAttach(id) }) : []
			bodyEl.dpFill(
				unusedEl,
				...weekOnly.map((id) => h('p', { class: 'dp-hint' }, `„${(svcById(id) || {}).name}“ steht in eigenen Wochen-Einträgen (Mo–So), nicht in den Terminen. `, btn('In vorhandene Termine einteilen …', () => attachSheet(id), 'is-small'))),
				result ? h('p', { class: 'dp-hint' }, `Vorschlag erstellt: ${result.planned} Einteilung(en)` + (result.unpublished ? `, ${result.unpublished} bisher freigegebene neu eingeteilt (jetzt Entwurf)` : '') + (result.manualKept ? `, ${result.manualKept} von Hand gesetzte behalten` : '') + (result.kept ? `, ${result.kept} freigegebene unverändert` : '') + '.') : null,
				h('p', { class: 'dp-hint' }, `${fmtIso(from)} – ${fmtIso(to)} · ` + sids.map((id) => (svcById(id) || {}).name).join(', ')),
				h('div', { class: 'dp-ov-sum' },
					h('div', {}, h('b', {}, rows.length), h('span', {}, 'Termine')),
					h('div', {}, h('b', {}, filled + '/' + slots), h('span', {}, 'Plätze besetzt')),
					h('div', { class: open ? 'is-bad' : '' }, h('b', {}, open), h('span', {}, 'offen')),
					h('div', { class: warns.length ? 'is-bad' : '' }, h('b', {}, warns.length), h('span', {}, 'Hinweise')),
					h('div', {}, h('b', {}, manualN), h('span', {}, '🔒 von Hand'))),
				warns.length ? h('details', { class: 'dp-ov-warns', open: warns.length <= 4 }, h('summary', {}, `Hinweise / Probleme (${warns.length})`),
					h('ul', { class: 'dp-ov-warn' }, ...warns.map((w) => h('li', {}, w.text)))) : null,
				casesEl(),
				spreadEl(even),
				placeChips(),
				h('div', { class: 'dp-seg dp-ov-tabs' }, ...[['cal', 'Kalender'], ['weeks', 'Wochen × Personen'], ['list', 'Liste']].map(([id, l]) =>
					h('button', { class: tab() === id ? 'is-active' : '', onclick: () => { ui.ovTab = id; saveUi(); draw() } }, l))),
				h('p', { class: 'dp-hint dp-ov-help' }, tab() === 'weeks' ? 'Wer ist wann dran – je Woche und Person.' : 'Termin antippen = öffnen (Personen wählen, tauschen, Hinweise). Am Rechner: Namen auf einen anderen Platz ziehen = tauschen. 🔒 = von Hand gesetzt.'),
				h('div', { class: 'dp-ov-main' + (tab() === 'weeks' ? ' is-wide' : '') }, main,
					tab() !== 'weeks' ? h('aside', { class: 'dp-ov-side' }, h('div', { class: 'dp-ov-h' }, 'Dienste je Person'), peopleEl,
						h('div', { class: 'dp-legend dp-ov-legend' }, ...[...sel].map((id) => h('span', {}, h('i', { class: 'dp-lg', style: { background: svcColor(id) } }), (svcById(id) || {}).name || '?'))),
						weekSeen.size ? h('p', { class: 'dp-hint' }, '„Ganze Woche“ zählt je Woche einmal.') : null) : null))
				footEl.dpFill(
					drafts ? h('span', { class: 'dp-ov-state' }, `Entwurf – nur Verantwortliche sehen ihn. ${drafts} Teil(e) noch nicht freigegeben.`) : rows.length ? h('span', { class: 'dp-ov-state is-done' }, 'Alles freigegeben.') : h('span', { class: 'dp-ov-state' }, 'Keine Termine im Zeitraum.'),
					h('span', { class: 'dp-grow' }),
					btn('Schließen', () => { closeSheet(); refresh(true) }),
					btn('🖨 Drucken', () => { closeSheet(); printOpen(from, to, true, sids.length === 1 ? sids[0] : null, null, [...posSel].join(',')) }, '', { offlineOk: false }),
					drafts ? btn(`Freigeben …`, async () => {
						const bad = even.filter((x) => x.uneven)
						const how = await askPublish(`${drafts} Entwurfsteil(e) vom ${fmtIso(from)} bis ${fmtIso(to)} freigeben? Danach sehen alle den Plan.`
							+ (bad.length ? ` Achtung, ungleich verteilt: ${bad.map((x) => `${x.name} ${x.lo}- bis ${x.hi}-mal`).join(', ')}.` : '') + (warns.length ? ` Es gibt noch ${warns.length} ${warns.length === 1 ? 'Hinweis' : 'Hinweise'}.` : ''))
						if (!how) { planOverview(from, to, sids, result); return }
						const r = await act(() => api('POST', '/plan/publish', { from, to, services: sids, notify: how === 'send' }))
						if (r) toast(publishedMsg(r), !!(r.failed || []).length)
					}, 'is-publish') : null)
			bodyEl.scrollTop = scroll
		}
		draw()
	}

	function describeSeries(s) {
		if (s.kind === 'week') {
			let w = (s.interval > 1 ? `jede ${s.interval}. Woche` : 'jede Woche') + ` – gleiche Person bei allen Terminen der Woche, ab ${fmtIso(s.from)}`
			if (s.until) w += ` bis ${fmtIso(s.until)}`
			return w
		}
		let r = s.nth ? `jeden ${NTH[s.nth]} ${WDL[s.weekday]} im Monat` : (s.interval > 1 ? `jeden ${s.interval}. ${WDL[s.weekday]}` : `jeden ${WDL[s.weekday]}`)
		r += `, ${s.start}–${s.end} Uhr, ab ${fmtIso(s.from)}`
		if (s.until) r += ` bis ${fmtIso(s.until)}`
		return r
	}
	function moreEvents() {
		return h('section', { class: 'dp-card' },
			h('div', { class: 'dp-card-head' }, h('h3', {}, 'Regelmäßige Termine'), btn('+ Neu', () => seriesSheet(null), 'is-small is-primary')),
			!services().length ? h('p', { class: 'dp-warn-text' }, 'Lege zuerst unter „Dienste“ mindestens einen Dienst an.') : null,
			B.series.length ? h('ul', { class: 'dp-list' }, ...B.series.map((s) => h('li', {},
				h('i', { class: 'dp-dot', style: { background: seriesColor({ series: s.id }) } }),
				h('span', { class: 'dp-grow' }, h('strong', {}, s.title), h('div', { class: 'dp-hint' }, describeSeries(s)),
					h('div', {}, ...s.services.map((id) => h('span', { class: 'dp-svc-tag', style: { '--dp-svc': svcColor(id) } }, (svcById(id) || {}).name || '?')))),
				btn('Ändern', () => seriesSheet(s), 'is-small'),
				btn('Löschen', async () => {
					const c = await choose('Regelmäßigen Termin löschen?', `„${s.title}“ löschen – was soll mit den künftigen Terminen passieren? Vergangene bleiben immer.`,
						[['open', 'Nur Entwürfe entfernen, Freigegebenes bleibt'], ['all', 'Alle künftigen Termine entfernen', 'is-danger'], ['', 'Abbrechen', 'is-ghost']])
					if (c) act(() => api('DELETE', '/series/' + s.id + (c === 'all' ? '?all=1' : '')), 'Gelöscht')
				}, 'is-small is-ghost'))))
				: h('p', { class: 'dp-hint' }, 'Noch keine angelegt.'))
	}
	const specialSelect = (v, line = false) => { const el = h('select', {}, h('option', { value: '0' }, 'Standardveranstaltung – steht oben'), h('option', { value: '1' }, 'Sonderveranstaltung – eingeklappt'), line ? h('option', { value: '2' }, 'nur Hinweiszeile (z. B. „Jugendtreffen in Espelkamp“)') : null); el.value = String(+v); return el }
	function seriesSheet(s) {
		const title = h('input', { type: 'text', value: s ? s.title : 'Gottesdienst' })
		const wd = h('select', {}, ...[7, 1, 2, 3, 4, 5, 6].map((d) => h('option', { value: d }, WDL[d])))
		wd.value = s ? s.weekday : 7
		const st = h('input', { type: 'time', value: s ? s.start : '10:00' }), en = h('input', { type: 'time', value: s ? s.end : '11:00' })
		const rhythm = h('select', {}, ...[['w1', 'jede Woche'], ['w2', 'jede 2. Woche'], ['w3', 'jede 3. Woche'], ['w4', 'jede 4. Woche'], ['n1', 'jeden 1. im Monat'], ['n2', 'jeden 2. im Monat'], ['n3', 'jeden 3. im Monat'], ['n4', 'jeden 4. im Monat'], ['n-1', 'jeden letzten im Monat']].map(([v, l]) => h('option', { value: v }, l)))
		rhythm.value = s ? (s.nth ? 'n' + s.nth : 'w' + s.interval) : 'w1'
		const from = h('input', { type: 'date', value: s ? s.from : todayIso() }), until = h('input', { type: 'date', value: s ? (s.until || '') : '' })
		linkTimes(st, en)
		const autoC = SERIES_COLORS[((s ? s.id : B.series.length + 1) - 1) % SERIES_COLORS.length]
		const col = colorPicker(s ? s.color : null, autoC)
		const pick = servicePicker(s ? s.services : services().map((x) => x.id))
		// „jede Woche ohne Uhrzeit“ gibt es nur noch bei früher angelegten: verteilt sich auf die Termine der Woche
		const oldWeek = !!(s && s.kind === 'week')
		const wk = weekPicker(pick, s ? s.weekServices || [] : [])
		const fWd = field('Wochentag', wd), fSt = field('Beginn', st), fEn = field('Ende', en)
		if (oldWeek) {
			fWd.hidden = fSt.hidden = fEn.hidden = wk.el.hidden = true
			for (const o of rhythm.options) o.hidden = o.value[0] === 'n'
		}
		const special = specialSelect(!!(s && s.special))
		openSheet(s ? 'Regelmäßigen Termin ändern' : 'Regelmäßiger Termin',
			h('div', { class: 'dp-form' }, field('Titel', title, 'is-wide'), fWd, field('Rhythmus', rhythm), fSt, fEn, field('Gültig ab', from), field('Gültig bis (optional)', until),
				field('Welche Dienste werden gebraucht?', pick.el, 'is-wide'),
				field('Unter „Wer dient?“', special, 'is-wide'),
				field('Farbe im Kalender', col.el, 'is-wide')),
			wk.el,
			oldWeek ? h('p', { class: 'dp-hint' }, 'Gilt für die ganze Woche: Die Dienste stehen bei den einzelnen Terminen der Woche, überall mit derselben Person.') : null,
			h('p', { class: 'dp-hint' }, 'Die Termine erscheinen sofort im Kalender (für die nächsten 6 Monate, zunächst als Entwurf). Eingeteilt wird mit „Mehr → Planen → Vorschlag erstellen“. Wer an welchem Termin dient (Chor, Kinderchor …), muss hier nicht feststehen – das trägst du später unter „Mehr → Wer dient?“ ein.' + (s ? ' Eine neue Uhrzeit oder ein neuer Wochentag gilt auch für schon freigegebene Termine.' : '')),
			h('div', { class: 'dp-row-end' }, btn('Speichern', async () => {
				const r = rhythm.value
				const res = await act(() => api('POST', '/series', { id: s ? s.id : 0, title: title.value, weekday: +wd.value, start: st.value, end: en.value, from: from.value, until: until.value || null, interval: r[0] === 'w' ? +r.slice(1) : 1, nth: r[0] === 'n' ? +r.slice(1) : 0, kind: oldWeek ? 'week' : 'time', special: special.value === '1', color: col.get(), services: pick.get(), weekServices: wk.get() }), 'Gespeichert – Termine stehen im Kalender')
				if (res) { closeSheet(); if (res.outside) toast(`${res.outside} schon freigegebene(r) Termin(e) passen nicht mehr zur Reihe und bleiben stehen – bei Bedarf einzeln löschen.`, true) }
			}, 'is-primary')))
	}

	// ---- Dienste verwalten
	/** Reserveliste: wer der Reihe nach gefragt wird, wenn jemand nicht kann */
	function reserveCard(s) {
		const list = s.members.filter((m) => m.reserve !== null && m.reserve !== undefined).sort((a, b) => a.reserve - b.reserve)
		const save = (uids, ok) => act(() => api('POST', '/members/reserve', { serviceId: s.id, uids }), ok)
		const uids = list.map((m) => m.uid)
		const move = (i, d) => { const u = uids.slice(); [u[i], u[i + d]] = [u[i + d], u[i]]; save(u, 'Reihenfolge gespeichert') }
		const rest = s.members.filter((m) => !uids.includes(m.uid))
		const pick = h('select', {}, h('option', { value: '' }, 'Mitglied wählen …'), ...rest.map((m) => h('option', { value: m.uid }, m.name)))
		pick.addEventListener('change', () => { if (pick.value) save([...uids, pick.value], 'Steht jetzt auf der Reserveliste') })
		return h('section', { class: 'dp-card' }, h('h3', {}, `Reserveliste (${list.length})`),
			h('p', { class: 'dp-hint' }, 'Gibt jemand seinen Dienst ab, wird der Erste gefragt, der kann. Sagt er ab, der Nächste. Eingetragen wird erst nach der Zusage. Kann niemand, sehen es alle Passenden.'),
			list.length ? h('ul', { class: 'dp-list' }, ...list.map((m, i) => h('li', {}, h('span', { class: 'dp-turnus' }, h('span', { class: 'dp-turn-n' }, (i + 1) + '.'),
				h('button', { type: 'button', class: 'dp-icon-btn', 'aria-label': 'Früher fragen', disabled: !online || i === 0, onclick: () => move(i, -1) }, '▲'),
				h('button', { type: 'button', class: 'dp-icon-btn', 'aria-label': 'Später fragen', disabled: !online || i === list.length - 1, onclick: () => move(i, 1) }, '▼')),
			h('span', { class: 'dp-grow' }, h('strong', {}, m.name), h('div', { class: 'dp-hint' }, (m.active ? 'dient auch regulär' : 'nur Reserve') + (m.external && !(m.login && m.hasPassword && !m.loginOff) ? ' · ohne Zugang: Verantwortliche fragen und tragen die Antwort ein' : ''))),
			btn('Entfernen', () => save(uids.filter((u) => u !== m.uid), 'Von der Reserveliste genommen'), 'is-small is-ghost')))) : h('p', { class: 'dp-hint' }, 'Noch niemand. Ohne Reserveliste werden gleich alle Passenden gefragt.'),
			online ? h('div', { class: 'dp-form' }, field('Mitglied auf die Liste', pick, 'is-wide'), h('div', { class: 'dp-field is-wide' }, h('span', {}, 'Oder jemand anderes, nur als Reserve'), userSearch((u) => { if (!uids.includes(u.uid)) save([...uids, u.uid], u.name + ' ist jetzt Reserve') }, 'Name suchen …', true))) : null)
	}

	function moreServices() {
		const list = isLead() ? services() : managedSvcs()
		if (ui.svcEdit === null || !list.find((s) => s.id === ui.svcEdit)) ui.svcEdit = list.length ? list[0].id : null
		const out = [h('div', { class: 'dp-card-head' }, h('h3', {}, 'Dienste'), isLead() ? btn('+ Neuer Dienst', () => serviceSheet(null), 'is-small is-primary') : null)]
		if (!list.length) {
			out.push(h('p', { class: 'dp-hint' }, 'Noch keine Dienste. Ein Dienst ist ein Team mit eigenen Plätzen, z. B. „Technik“ (Ton + Aufnahme), „Klavier“ oder „Schlüsseldienst“.'))
			return out
		}
		out.push(h('div', { class: 'dp-filter' }, ...list.map((s) => h('button', {
			class: 'dp-fchip' + (ui.svcEdit === s.id ? ' is-active' : ''), style: { '--dp-svc': svcColor(s.id) }, onclick: () => { ui.svcEdit = s.id; saveUi(); renderView() },
		}, h('i', { class: 'dp-dot', style: { background: svcColor(s.id) } }), s.name))))
		const s = list.find((x) => x.id === ui.svcEdit)
		out.push(serviceDetail(s))
		if (isLead() && (services().length > 1 || kindsOf(s).length > 1)) out.push(combineCard())
		return out
	}

	/** Was darf eine Person am selben Termin zusammen übernehmen? Ganze Dienste oder einzelne Plätze, auch im selben Dienst */
	function combineCard() {
		const rules = (S().combine || []).slice()
		const save = (list) => act(() => api('POST', '/combine', { rules: list }), 'Gespeichert')
		const key = (x) => x.join(':')
		const parse = (v) => v.split(':').map(Number)
		// Seite = [Dienst, Platz]; Platz 0 = ganzer Dienst
		const name = ([sid, p]) => { const s = svcById(sid); return !s ? '?' : p ? `${s.name} · ${posName(sid, p)}` : kindsOf(s).length > 1 ? `${s.name} (alle Plätze)` : s.name }
		const may = (m, slots) => !(m.allowed || []).length || slots.some((p) => m.allowed.includes(p))
		const people = ([sid, p]) => {
			const s = svcById(sid), k = p ? kindsOf(s).find((x) => x.slots[0] === p) : null
			return new Set((s.members || []).filter((m) => m.active && (!k || may(m, k.slots))).map((m) => m.uid))
		}
		const common = (x, y) => { const u = people(x); return [...people(y)].some((v) => u.has(v)) }
		// schon erlaubt, auch über eine Regel für den ganzen Dienst
		const in1 = (r, x) => r[0] === x[0] && (!r[1] || r[1] === x[1])
		const has = (x, y) => rules.some((r) => (in1(r.a, x) && in1(r.b, y)) || (in1(r.a, y) && in1(r.b, x)))
		const sides = services().flatMap((s) => { const ks = kindsOf(s); return ks.length > 1 ? [[s.id, 0], ...ks.map((k) => [s.id, k.slots[0]])] : [[s.id, 0]] })
		// Zur Wahl steht nur, was etwas bewirkt: verschieden, noch nicht erlaubt, mindestens eine gemeinsame Person
		const fits = (x, y) => (x[0] !== y[0] || (x[1] && y[1] && x[1] !== y[1])) && !has(x, y) && common(x, y)
		const partners = (x) => sides.filter((y) => fits(x, y))
		const options = (list) => services().map((s) => {
			const l = list.filter((x) => x[0] === s.id)
			if (!l.length) return null
			const opts = l.map((x) => h('option', { value: key(x) }, name(x)))
			return kindsOf(s).length > 1 ? h('optgroup', { label: s.name }, ...opts) : opts[0]
		}).filter(Boolean)
		const first = sides.filter((x) => partners(x).length)
		const a = h('select', { onchange: () => fill() }, ...options(first)), b = h('select', {})
		const modes = [['need', 'nur wenn es eng wird'], ['together', 'möglichst immer zusammen']]
		const modeSel = (v, on) => { const s = h('select', { class: on ? 'dp-small-sel dp-mode-sel' : '', onchange: on, 'aria-label': 'Wann zusammen einteilen?' }, ...modes.map(([m, l]) => h('option', { value: m }, l))); s.value = v; return s }
		const mode = modeSel('need', null)
		const why = h('p', { class: 'dp-hint' })
		const fill = () => {
			const x = parse(a.value)
			b.dpFill(...options(partners(x)))
			const none = services().filter((s) => s.id !== x[0] && !common(x, [s.id, 0]))
			why.textContent = none.length ? `Nicht zur Wahl: ${none.map((s) => `„${s.name}“`).join(', ')} – dort ist niemand, der auch „${name(x)}“ übernimmt.` : ''
			why.hidden = !none.length
		}
		if (first.length) fill()
		return h('section', { class: 'dp-card' }, h('h3', {}, 'Mehrere Dienste gleichzeitig'),
			h('p', { class: 'dp-hint' }, 'Das darf eine Person am selben Termin zusammen übernehmen: ganze Dienste oder einzelne Plätze, auch zwei Plätze im selben Dienst (z. B. Ton + Aufnahme). Alles andere bleibt ausgeschlossen.'),
			h('p', { class: 'dp-hint' }, '„Nur wenn es eng wird“: Die App nimmt bevorzugt andere. „Möglichst immer zusammen“: Dieselbe Person macht nach Möglichkeit beides. Gilt beim nächsten Vorschlag.'),
			rules.length ? h('ul', { class: 'dp-list' }, ...rules.map((r, i) => h('li', {}, h('span', { class: 'dp-grow' }, h('strong', {}, name(r.a)), ' + ', h('strong', {}, name(r.b))),
				modeSel(r.mode, (e) => save(rules.map((x, j) => (j === i ? Object.assign({}, x, { mode: e.target.value }) : x)))),
				btn('Löschen', () => save(rules.filter((_, j) => j !== i)), 'is-small is-ghost')))) : h('p', { class: 'dp-hint' }, 'Noch nichts erlaubt: Jede Person hat je Termin höchstens einen Platz.'),
			first.length ? [h('div', { class: 'dp-form dp-combine' }, field('Dienst oder Platz', a), field('zusammen mit', b), field('Wann?', mode), h('div', { class: 'dp-field' }, h('span', {}, ' '),
				btn('Erlauben', () => save([...rules, { a: parse(a.value), b: parse(b.value), mode: mode.value }]), 'is-primary'))), why]
				: h('p', { class: 'dp-hint' }, 'Nichts (weiter) zu kombinieren: Es gibt keine Plätze mit gemeinsamen Personen, die noch nicht erlaubt sind.'))
	}

	// ---- Umzug auf eine andere Nextcloud (nur Admins)
	/** Datei zum Lesen und Einlesen: Listen mit einem Eintrag je Zeile */
	const transferText = (data) => '{\n' + Object.entries(data).map(([k, v]) => {
		const rows = (l, pad) => '[\n' + l.map((x) => pad + '\t' + JSON.stringify(x)).join(',\n') + '\n' + pad + ']'
		if (Array.isArray(v) && v.length) return `${JSON.stringify(k)}: ${rows(v, '')}`
		if (k === 'tables') return `"tables": {\n${Object.entries(v).map(([t, l]) => `\t${JSON.stringify(t)}: ${l.length ? rows(l, '\t') : '[]'}`).join(',\n')}\n}`
		return `${JSON.stringify(k)}: ${JSON.stringify(v)}`
	}).join(',\n') + '\n}\n'
	async function transferDownload(prefix = 'dienstplan-umzug', secrets = true) {
		const data = await api('GET', '/transfer?secrets=' + (secrets ? 1 : 0))
		const url = URL.createObjectURL(new Blob([transferText(data)], { type: 'application/json' }))
		const a = h('a', { href: url, download: `${prefix}-${todayIso()}.json` })
		document.body.append(a); a.click(); a.remove()
		setTimeout(() => URL.revokeObjectURL(url), 60000)
		return data
	}
	function transferCard() {
		const file = h('input', { type: 'file', accept: '.json,application/json', hidden: true })
		file.addEventListener('change', async () => {
			const f = file.files[0]
			file.value = ''
			if (!f) return
			let data
			try { data = JSON.parse(await f.text()) } catch (e) { toast('Die Datei lässt sich nicht lesen.', true); return }
			transferSheet(data)
		})
		const run = async (prefix, secrets) => { busy(true); try { const d = await transferDownload(prefix, secrets); toast(`Exportiert: ${d.counts.dp_services} Dienste, ${d.counts.dp_events} Termine, ${d.counts.dp_assign} Einteilungen`) } catch (e) { toast(e.message, true) } finally { busy(false) } }
		return h('section', { class: 'dp-card' }, h('h3', {}, 'Exportieren und einlesen'),
			h('p', { class: 'dp-hint' }, 'Schreibt den ganzen Dienstplan in eine Datei. Oben steht zum Lesen, wer wann eingeteilt ist, woher das kommt (von Hand, Reihenfolge, Ersatz, Tausch, Reserve) und warum. Eine andere Nextcloud mit dem Dienstplan kann dieselbe Datei einlesen.'),
			h('p', { class: 'dp-hint' }, h('b', {}, 'Mit Zugängen: '), 'für den Umzug. Enthält auch Passwörter (verschlüsselt) und SMS-Zugänge, bitte sicher aufbewahren. ', h('b', {}, 'Ohne Zugänge: '), 'zum Nachsehen oder Weitergeben. Namen, E-Mail-Adressen und Handynummern stehen trotzdem darin.'),
			h('div', { class: 'dp-row-end' }, file,
				btn('Datei einlesen …', () => file.click(), '', { offlineOk: false }),
				btn('Ohne Zugänge exportieren', () => run('dienstplan-export', false), '', { offlineOk: false }),
				btn('Alles exportieren', () => run('dienstplan-umzug', true), 'is-primary', { offlineOk: false })))
	}
	async function transferSheet(data) {
		busy(true)
		let pre
		try { pre = await api('POST', '/transfer/preview', { file: { format: data.format, formatVersion: data.formatVersion, appVersion: data.appVersion, accounts: data.accounts, groups: data.groups } }) } catch (e) { toast(e.message, true); return } finally { busy(false) }
		const map = {}
		const rows = pre.accounts.map((x) => {
			map[x.uid] = x.to
			const li = h('li', {})
			let label = x.toName, note = x.check ? 'gleicher Benutzername, anderer Name – bitte prüfen' : { uid: '', email: 'gleiche E-Mail-Adresse', name: 'gleicher Name' }[x.how] || ''
			const draw = (pick = false) => li.dpFill(
				h('span', { class: 'dp-grow' }, h('strong', {}, x.name), h('small', {}, ' ' + x.uid), h('br'), map[x.uid] ? `→ ${label} (${map[x.uid]})` : '→ Person ohne Konto', note ? h('small', {}, ' · ' + note) : null),
				map[x.uid] ? btn('Ohne Konto', () => { map[x.uid] = ''; note = ''; draw() }, 'is-small is-ghost') : null,
				btn(pick ? 'Abbrechen' : 'Konto wählen', () => draw(!pick), 'is-small is-ghost'),
				pick ? userSearch((u) => { map[x.uid] = u.uid; label = u.name; note = ''; draw() }, 'Konto hier suchen …') : null)
			draw()
			return li
		})
		const c = data.counts || {}
		const gone = pre.groups.filter((g) => !g.exists), more = pre.groups.filter((g) => g.exists)
		const full = pre.existing.services || pre.existing.events
		openSheet('Dienstplan einlesen',
			h('p', { class: 'dp-text' }, `Datei vom ${new Date(data.created).toLocaleString('de-DE')}, Version ${data.appVersion}: ${c.dp_services} Dienste, ${c.dp_events} Termine, ${c.dp_assign} Einteilungen, ${c.dp_absence} Abwesenheiten, ${c.dp_persons} Personen ohne Konto.`),
			full ? h('p', { class: 'dp-text' }, h('strong', {}, `Achtung: Der Dienstplan hier (${pre.existing.services} Dienste, ${pre.existing.events} Termine) wird vollständig ersetzt.`), ' Vorher wird er als Datei gesichert.') : null,
			rows.length ? [h('div', { class: 'dp-sub' }, 'Welches Konto ist hier wer?'), h('p', { class: 'dp-hint' }, 'Wer hier kein Konto hat, kommt als Person ohne Konto mit – alle Einteilungen bleiben erhalten.'), h('ul', { class: 'dp-list' }, ...rows)] : null,
			gone.length ? h('p', { class: 'dp-hint' }, `Diese Gruppen gibt es hier nicht: ${gone.map((g) => g.name).join(', ')}. Ihre Mitglieder werden direkt in die Dienste eingetragen.`) : null,
			more.length ? h('p', { class: 'dp-hint' }, `Diese Gruppen gibt es hier auch: ${more.map((g) => `${g.name} (hier ${g.here} Mitglieder)`).join(', ')}. Alle Mitglieder dieser Gruppen gehören dann zum jeweiligen Dienst.`) : null,
			h('p', { class: 'dp-hint' }, 'Nicht übertragbar, weil es nur auf dem alten Server gilt: Push-Nachrichten je Gerät, offene Anmeldungen und die persönliche Auswahl, welche Kalender als „belegt“ zählen. Die Kalender-Einträge legt die App hier neu an.'),
			h('div', { class: 'dp-row-end' }, h('button', { class: 'dp-btn', onclick: () => closeSheet() }, 'Abbrechen'),
				btn(full ? 'Sichern und ersetzen' : 'Einlesen', async () => {
					busy(true)
					let r
					try {
						if (full) await transferDownload('dienstplan-sicherung')
						// der Teil zum Lesen muss nicht mit hochgeladen werden
						const { lesen, dienste, einteilungen, haeufigkeit, ...rest } = data
						r = await api('POST', '/transfer', { file: rest, map })
					} catch (e) { toast(e.status === 413 ? 'Die Datei ist für diesen Server zu groß (post_max_size erhöhen).' : e.message, true); return } finally { busy(false) }
					await refresh(true)
					openSheet('Umzug fertig',
						h('p', { class: 'dp-text' }, `Alles übernommen und nachgezählt: ${r.counts.dp_services} Dienste, ${r.counts.dp_events} Termine, ${r.counts.dp_assign} Einteilungen, ${r.counts.dp_absence} Abwesenheiten.` + (r.noAccount ? ` ${peopleCount(r.noAccount)} ohne Konto übernommen.` : '')),
						r.notes.length ? h('ul', { class: 'dp-warn' }, ...r.notes.map((n) => h('li', {}, n))) : null,
						h('p', { class: 'dp-hint' }, 'Bitte den Dienstplan auf der alten Nextcloud jetzt abschalten, sonst verschicken beide Erinnerungen. Push-Nachrichten schaltet jede Person auf ihrem Gerät neu ein; Personen mit Dienstplan-Zugang brauchen die neue Adresse.'),
						h('div', { class: 'dp-row-end' }, h('button', { class: 'dp-btn is-primary', onclick: () => closeSheet() }, 'Fertig')))
				}, full ? 'is-danger' : 'is-primary')))
	}

	/** Dabei ab / bis – danach den schon verteilten Plan sparsam anpassen (erst als Vorschlag) */
	function datesSheet(s, p, preset = null) {
		const from = h('input', { type: 'date', value: preset ? preset.from || '' : p.from || '' })
		const until = h('input', { type: 'date', value: p.until || '' })
		openSheet(`${p.name} – „${s.name}“`,
			h('p', { class: 'dp-text' }, preset ? `Ab wann ist ${p.name} dabei? Ab diesem Tag wird fair mit eingeteilt, ohne frühere Dienste der anderen nachzuholen.` : 'Von wann bis wann ist die Person in diesem Dienst? Leer = unbegrenzt.'),
			h('div', { class: 'dp-form' }, field('Dabei ab', from), field('Dabei bis (letzter Tag)', until)),
			h('p', { class: 'dp-hint' }, 'Ist der Plan für diese Zeit schon verteilt, schlägt die App danach vor, wer mit wem wechselt – nur so viel wie nötig. Die Termine bleiben, wie sie sind.'),
			h('div', { class: 'dp-row-end' }, btn('Speichern', async () => {
				const r = await act(() => api('POST', '/members/dates', { serviceId: s.id, uid: p.uid, from: from.value, until: until.value }), 'Gespeichert')
				if (r) await rebalanceSheet(s, p, true)
			}, 'is-primary')))
	}
	async function rebalanceSheet(s, p, quiet = false) {
		busy(true)
		let r
		try { r = await api('POST', '/plan/rebalance', { serviceId: s.id, uid: p.uid }) } catch (e) { toast(e.message, true); closeSheet(); return } finally { busy(false) }
		if (!r.changes.length) { closeSheet(); renderView(); if (!quiet) toast('Am Plan muss nichts geändert werden.'); return }
		const open = r.changes.filter((c) => !c.new).length, pub = r.changes.filter((c) => c.published).length
		openSheet('Vorschlag: Plan anpassen',
			h('p', { class: 'dp-text' }, `${r.changes.length} ${r.changes.length === 1 ? 'Platz wechselt' : 'Plätze wechseln'} in „${s.name}“, alles andere bleibt.` + (r.count ? ` ${p.name} hat danach ${r.count} Dienst${r.count === 1 ? '' : 'e'}.` : '')),
			open ? h('p', { class: 'dp-warn-text' }, `Für ${open} ${open === 1 ? 'Platz' : 'Plätze'} gibt es keinen passenden Ersatz – ${open === 1 ? 'er wird' : 'sie werden'} offen.`) : null,
			h('ul', { class: 'dp-list dp-rebal' }, ...r.changes.map((c) => h('li', {}, h('span', { class: 'dp-grow' }, h('strong', {}, c.week ? 'Woche ab ' + fmtDay(c.start) : fmtDay(c.start)), ' ' + (c.week ? '' : c.title), h('div', { class: 'dp-hint' }, c.label)),
				h('span', {}, h('s', {}, c.oldName || 'offen'), ' → ', h('strong', {}, c.newName || 'offen'))))),
			h('p', { class: 'dp-hint' }, pub ? 'Freigegebene Dienste bleiben freigegeben. Die Betroffenen erfahren es erst, wenn du die Änderungen verschickst.' : 'Diese Termine sind noch Entwurf.'),
			h('div', { class: 'dp-row-end' }, btn('Nicht ändern', () => { closeSheet(); renderView() }, 'is-ghost'), btn('Übernehmen', async () => {
				if (await act(() => api('POST', '/plan/rebalance/apply', { serviceId: s.id, changes: r.changes }), 'Plan angepasst')) { closeSheet(); renderView() }
			}, 'is-primary')))
	}

	/** Neu im Dienst: Wird er schon eingeteilt, gleich fragen, ab wann die Person dabei ist */
	const joined = (s, u) => { if (allEvents(true).some((e) => (e.parts || []).some((x) => x.service === s.id && Object.keys(assignOf(x)).length))) datesSheet(s, u, { from: todayIso() }) }
	/** Künftige Plätze einer Person in einem Dienst (auch Entwürfe; nächste 6 Monate) */
	const futureCount = (sid, uid) => allEvents(true).filter((e) => !e.cancelled && e.end * 1000 > Date.now())
		.reduce((n, e) => n + (e.parts || []).filter((x) => x.service === sid).reduce((m, x) => m + Object.values(assignOf(x)).filter((u) => u === uid).length, 0), 0)
	/** Person hört auf: sollen ihre künftigen Plätze frei werden? → 'free' | 'keep' | '' */
	const askFree = (s, p, title, verb) => {
		const n = futureCount(s.id, p.uid)
		return choose(title, `${p.name} ist in „${s.name}“ noch ${n}-mal eingeteilt. Was soll mit ${n === 1 ? 'diesem Platz' : 'diesen Plätzen'} passieren?`,
			[['spread', `${verb} und neu verteilen (erst Vorschlag)`, 'is-primary'], ['free', `${verb} und ${n === 1 ? 'Platz' : n + ' Plätze'} frei machen`], ['keep', `${verb}, Einteilung bleibt`], ['', 'Abbrechen', 'is-ghost']])
	}

	function serviceDetail(s) {
		const gName = (gid) => ((S().groups || []).find((g) => g.id === gid) || { name: gid }).name
		const st = Object.fromEntries(((B.stats || {})[s.id] || []).map((x) => [x.uid, x]))
		const max = Math.max(1, ...Object.values(st).map((x) => x.total))
		const turnus = s.rhythm === 'turnus'
		const byWeeks = s.rhythm === 'target' || s.rhythm === 'strict'
		const moveTurn = (i, d) => {
			const order = s.members.map((m) => m.uid)
			const j = i + d
			if (j < 0 || j >= order.length) return
			;[order[i], order[j]] = [order[j], order[i]]
			act(() => api('POST', '/members/turnus', { serviceId: s.id, uids: order }), 'Reihenfolge gespeichert')
		}
		const rows = s.members.map((p, idx) => {
			const exp = h('input', { type: 'checkbox', checked: p.experienced, disabled: !online })
			const actv = h('input', { type: 'checkbox', checked: p.active, disabled: !online })
			// erlaubte Plätze (leer = alle)
			const gp = (p.groupPositions || []).length ? p.groupPositions : s.positions.map((_, i) => i + 1)
			const allowed = (p.positions || []).length ? p.positions.filter((x) => gp.includes(x)) : gp
			// gespeicherte Plätze; „aktiv“ aus = alle Häkchen weg (Plätze bleiben für das Wiedereinschalten gemerkt)
			let savedPos = (allowed.length ? allowed : gp).slice()
			const posBoxes = kindsOf(s).length > 1 ? kindsOf(s).map((k) => ({ i: k.slots[0], k, el: h('input', { type: 'checkbox', checked: p.active && gp.includes(k.slots[0]) && savedPos.includes(k.slots[0]), disabled: !online || !gp.includes(k.slots[0]),
				title: gp.includes(k.slots[0]) ? '' : 'Über die Gruppe nicht freigegeben' }) })) : []
			const syncPos = () => { for (const b of posBoxes) b.el.checked = actv.checked && gp.includes(b.i) && savedPos.includes(b.i) }
			const saveP = () => act(() => api('POST', '/members', { serviceId: s.id, uid: p.uid, experienced: exp.checked, active: actv.checked,
				positions: posBoxes.length ? savedPos : null }), 'Gespeichert')
			exp.addEventListener('change', saveP)
			actv.addEventListener('change', async () => {
				if (!actv.checked && futureCount(s.id, p.uid)) {
					actv.checked = true // bleibt an, bis entschieden ist (auch bei ✕)
					const c = await askFree(s, p, 'Nicht mehr einteilen?', 'Ausschalten')
					if (!c) return
					actv.checked = false
					if (c === 'free') { syncPos(); if (await act(() => api('POST', '/members/free', { serviceId: s.id, uid: p.uid }))) saveP(); return }
					if (c === 'spread') { syncPos(); if (await saveP()) await rebalanceSheet(s, p); return }
				}
				if (actv.checked && !savedPos.some((x) => gp.includes(x))) savedPos = gp.slice()
				syncPos(); saveP()
			})
			for (const b of posBoxes) b.el.addEventListener('change', () => {
				const on = posBoxes.filter((x) => x.el.checked).flatMap((x) => x.k.slots)
				if (!on.length) { actv.checked = false; toast('Kein Platz mehr angehakt – „aktiv“ ausgeschaltet.'); saveP(); return }
				savedPos = on
				if (!actv.checked) actv.checked = true
				saveP()
			})
			const x = st[p.uid] || { total: 0, pos: s.positions.map(() => 0), last: null, next: null }
			// Rhythmus je Person: eigene Wochenzahl (leer = Vorgabe des Dienstes) und optional ab Datum
			let rhythmEl = null
			if (byWeeks) {
				const wk = h('input', { type: 'number', min: 1, max: 52, value: p.rhythmWeeks || '', placeholder: String(s.rhythmWeeks || 6), disabled: !online, title: 'Leer = Vorgabe des Dienstes' })
				const st0 = h('input', { type: 'date', value: p.rhythmStart || '', disabled: !online, title: 'Erster Dienst im Rhythmus – danach alle N Wochen ab diesem Datum. Leer = N Wochen nach dem letzten Dienst.' })
				const saveR = () => act(() => api('POST', '/members/rhythm', { serviceId: s.id, uid: p.uid, rhythmWeeks: +wk.value || null, rhythmStart: st0.value }), 'Gespeichert')
				wk.addEventListener('change', saveR)
				st0.addEventListener('change', saveR)
				rhythmEl = h('div', { class: 'dp-member-rhythm' }, h('span', { class: 'dp-hint' }, 'alle'), wk, h('span', { class: 'dp-hint' }, 'Wochen, ab'), st0)
			}
			return h('li', { class: 'dp-team-row' },
				turnus ? h('span', { class: 'dp-turnus' }, h('span', { class: 'dp-turn-n' }, (idx + 1) + '.'),
					h('button', { type: 'button', class: 'dp-icon-btn', 'aria-label': 'In der Reihenfolge nach oben', disabled: !online || idx === 0, onclick: () => moveTurn(idx, -1) }, '▲'),
					h('button', { type: 'button', class: 'dp-icon-btn', 'aria-label': 'In der Reihenfolge nach unten', disabled: !online || idx === s.members.length - 1, onclick: () => moveTurn(idx, 1) }, '▼')) : null,
				h('div', { class: 'dp-grow' }, h('strong', {}, p.name), p.inGroup ? ((p.groups || []).length && (s.groups || []).length > 1 ? h('span', { class: 'dp-hint' }, ' · ' + p.groups.map(gName).join(', ')) : null)
					: p.external ? h('span', { class: 'dp-hint' }, ' · ohne Konto' + (p.email ? ' · ' + p.email : ' · keine E-Mail') + (p.phone ? ' · SMS ' + p.phone : '')
						+ (p.login ? (p.loginOff ? ' · Zugang gesperrt' : p.hasPassword ? ' · Dienstplan-Zugang' : ' · eingeladen') : '')) : h('span', { class: 'dp-hint' }, ' · direkt hinzugefügt'),
					h('div', { class: 'dp-bar' }, ...x.pos.map((n, i) => h('span', { style: { width: (n / max * 100) + '%', background: slotColor(s.id, i + 1) } }))),
					h('div', { class: 'dp-hint' }, `${x.total} ${x.total === 1 ? 'Dienst' : 'Dienste'}` + (kindsOf(s).length > 1 ? ' · ' + kindsOf(s).map((k) => `${k.name} ${k.slots.reduce((n, q) => n + (x.pos[q - 1] || 0), 0)}`).join(' · ') : '') + (x.last ? ` · zuletzt ${fmtDay(x.last)}` : '') + (x.next ? ` · nächster ${fmtDay(x.next)}` : '')),
					posBoxes.length ? h('div', { class: 'dp-member-pos', title: 'Welche Plätze diese Person übernehmen kann' }, h('span', { class: 'dp-hint' }, 'Plätze:'),
						...posBoxes.map((b) => h('label', { class: 'dp-mini-switch' + (gp.includes(b.i) ? '' : ' is-na'), title: gp.includes(b.i) ? '' : 'Über die Gruppe nicht freigegeben' }, b.el, h('span', {}, s.positions[b.i - 1])))) : null,
					p.from || p.until ? h('div', { class: 'dp-hint' }, 'dabei ' + [p.from ? 'ab ' + fmtIso(p.from) : '', p.until ? 'bis ' + fmtIso(p.until) : ''].filter(Boolean).join(' ')) : null,
					rhythmEl),
				s.newbieRule ? h('label', { class: 'dp-mini-switch' }, exp, h('span', {}, 'erfahren')) : null,
				h('label', { class: 'dp-mini-switch' }, actv, h('span', {}, 'aktiv')),
				btn('Ab / bis', () => datesSheet(s, p), 'is-small is-ghost'),
				p.external ? btn('Bearbeiten', () => personSheet(p), 'is-small is-ghost') : null,
				!p.inGroup ? btn('Entfernen', async () => {
					const n = futureCount(s.id, p.uid)
					if (!n) {
						if (await ask('Aus dem Dienst entfernen?', `${p.name} aus „${s.name}“ entfernen?`, 'Entfernen', true)) act(() => api('POST', '/members/remove', { serviceId: s.id, uid: p.uid }), 'Entfernt')
						return
					}
					const c = await askFree(s, p, 'Aus dem Dienst entfernen?', 'Entfernen')
					if (!c) return
					if (c === 'spread') { if (await act(() => api('POST', '/members/remove', { serviceId: s.id, uid: p.uid }), 'Entfernt')) await rebalanceSheet(s, p); return }
					act(async () => { if (c === 'free') await api('POST', '/members/free', { serviceId: s.id, uid: p.uid }); return api('POST', '/members/remove', { serviceId: s.id, uid: p.uid }) }, c === 'free' ? 'Entfernt – die Plätze sind frei' : 'Entfernt')
				}, 'is-small is-ghost') : null)
		})
		const a = h('select', {}, ...s.members.map((p) => h('option', { value: p.uid }, p.name)))
		const b = h('select', {}, ...s.members.map((p) => h('option', { value: p.uid }, p.name)))
		if (s.members.length > 1) b.value = s.members[1].uid
		const grp = (s.groups || []).length ? s.groups.map((g) => gName(g.gid) + (g.positions.length ? ` (${[...new Set(g.positions.map((p) => s.positions[p - 1]))].join(', ')})` : '')).join(' · ') : null
		return [
			h('section', { class: 'dp-card dp-svc-card', style: { '--dp-svc': svcColor(s.id) } },
				h('div', { class: 'dp-card-head' }, h('h3', {}, h('i', { class: 'dp-dot', style: { background: svcColor(s.id) } }), ' ', s.name), btn('Einstellungen', () => serviceSheet(s), 'is-small')),
				h('dl', { class: 'dp-facts' },
					h('dt', {}, 'Plätze je Termin'), h('dd', {}, ...kindsOf(s).map((k, n, all) => { const i = k.slots[0] - 1; return h('span', { class: 'dp-posfact' }, n ? ', ' : '', h('i', { class: 'dp-dot', style: { background: slotColor(s.id, i + 1) } }), kindLabel(k),
						all.length > 1 && (s.posPrio || [])[i] && s.posPrio[i] !== 2 ? ` (Vorrang ${s.posPrio[i] === 1 ? 'hoch' : 'niedrig'})` : '') })),
					h('dt', {}, 'Nextcloud-Gruppen'), h('dd', {}, grp || '– keine –'),
					h('dt', {}, 'Verantwortliche'), h('dd', {}, s.managers.length ? s.managers.map((m) => m.name).join(', ') : 'nur Gesamtverantwortliche'),
					h('dt', {}, 'Einteilung'), h('dd', {}, s.period === 'week' ? 'je Woche – eine Besetzung für alle Termine der Woche' : 'je Termin'),
					h('dt', {}, 'Regeln'), h('dd', {}, [s.newbieRule ? 'Neuling nie allein' : 'Neulinge wie alle', `Mindestabstand ${s.minGapDays} Tage (über alle Dienste)`,
						...(s.fixedPositions && kindsOf(s).length > 1 ? ['Plätze fest (nicht tauschbar)'] : []),
						...(s.rules || []).map((r) => `Aufrücken: ${s.positions[r.from - 1]} → nächstes Mal ${s.positions[r.to - 1]}`)].join(' · ')),
					h('dt', {}, 'Reihenfolge'), h('dd', {}, { '': 'gleichmäßig verteilt', target: `Ziel: alle ${s.rhythmWeeks || 6} Wochen (je Person änderbar)`, strict: `fest: alle ${s.rhythmWeeks || 6} Wochen (je Person änderbar)`, turnus: 'feste Reihenfolge (siehe Mitglieder)' }[s.rhythm || '']),
					h('dt', {}, 'Vorrang'), h('dd', {}, { 1: 'hoch – wird vor anderen Diensten eingeteilt', 2: 'normal', 3: 'niedrig – wird nach anderen Diensten eingeteilt' }[s.priority || 2]),
					h('dt', {}, 'Teamkalender'), h('dd', {}, s.sharedCalendar ? `„Dienstplan – ${s.name}“, gehört ${s.sharedOwner}` : 'aus'))),
			h('section', { class: 'dp-card' }, h('h3', {}, `Mitglieder (${s.members.length})`),
				s.members.length ? h('ul', { class: 'dp-list' }, ...rows) : h('p', { class: 'dp-hint' }, 'Noch niemand: Gruppe wählen (Einstellungen) oder Personen direkt hinzufügen.'),
				h('div', { class: 'dp-sub' }, 'Person direkt hinzufügen'),
				online ? userSearch(async (u) => { if (await act(() => api('POST', '/members', { serviceId: s.id, uid: u.uid, experienced: true, active: true }), u.name + ' hinzugefügt')) joined(s, u) }, 'Name suchen …', true) : h('p', { class: 'dp-hint' }, 'Offline nicht möglich.'),
				online ? h('div', { class: 'dp-row-start' }, btn('+ Person ohne Nextcloud-Konto', () => personSheet(null, s.id), 'is-small')) : null,
				turnus ? h('p', { class: 'dp-hint' }, 'Die Mitglieder kommen in dieser Reihenfolge dran (▲▼ zum Ändern), nach dem letzten wieder der erste. Kann jemand nicht, springt Ersatz ein und die Reihenfolge bleibt. Sie gilt auch im Druck.') : null,
				byWeeks ? h('p', { class: 'dp-hint' }, `Rhythmus je Person: leeres Feld = Vorgabe des Dienstes (alle ${s.rhythmWeeks || 6} Wochen). Mit Datum gilt ein fester Plan ab diesem Tag (z. B. alle 6 Wochen ab 7.12.), sonst zählt der Abstand zum letzten Dienst.`) : null,
				h('p', { class: 'dp-hint' }, 'Balken: Dienste der letzten 12 und nächsten 6 Monate (inkl. Entwürfe).' + (s.newbieRule ? ' Neulinge („erfahren“ ausgeschaltet) werden nie allein und nie nur mit anderen Neulingen eingeteilt' + (s.positions.length === 1 ? ' – bei nur einem Platz also gar nicht.' : '.') : ''))),
			reserveCard(s),
			teamsCard(s),
			h('section', { class: 'dp-card' }, h('h3', {}, 'Feste Paare'),
				h('p', { class: 'dp-hint' }, 'Einseitige Regel: Eine Person wird nur eingeteilt, wenn die andere dabei ist – die andere darf auch ohne sie dienen.'),
				s.positions.length === 1 ? h('p', { class: 'dp-hint' }, 'Bei nur einem Platz je Termin ergeben feste Paare keinen Sinn – eine Person mit Paar-Regel würde nie eingeteilt.') : null,
				s.pairs.length ? h('ul', { class: 'dp-list' }, ...s.pairs.map((p) => h('li', {}, h('span', { class: 'dp-grow' }, h('strong', {}, nameOf(p.a)), ' nur zusammen mit ', h('strong', {}, nameOf(p.b))),
					btn('Löschen', () => act(() => api('DELETE', '/pairs/' + p.id), 'Gelöscht'), 'is-small is-ghost')))) : h('p', { class: 'dp-hint' }, 'Keine festen Paare.'),
				s.members.length > 1 ? h('div', { class: 'dp-form' }, field('Person', a), field('nur zusammen mit', b), h('div', { class: 'dp-field' }, h('span', {}, ' '), btn('Hinzufügen', () => act(() => api('POST', '/pairs', { serviceId: s.id, a: a.value, b: b.value }), 'Gespeichert'), 'is-primary'))) : null),
		]
	}

	/** Feste Gruppen: Personen, die immer zusammen eingeteilt werden */
	function teamsCard(s) {
		const ks = kindsOf(s)
		const label = (t) => (t.position && ks.length > 1 ? (ks.find((k) => k.slots.includes(t.position)) || {}).name : null)
		const exp = Object.fromEntries(s.members.map((m) => [m.uid, m]))
		return h('section', { class: 'dp-card' }, h('div', { class: 'dp-card-head' }, h('h3', {}, 'Feste Gruppen'), s.positions.length > 1 && s.members.length > 1 ? btn('+ Neue Gruppe', () => teamSheet(s, null), 'is-small is-primary') : null),
			h('p', { class: 'dp-hint' }, s.positions.length > 1 ? 'Diese Personen werden immer zusammen eingeteilt. Kann jemand nicht, sucht die App nur für diese Person Ersatz.' : 'Feste Gruppen gibt es ab zwei Personen je Termin (Einstellungen → Plätze je Termin).'),
			(s.teams || []).length ? h('ul', { class: 'dp-list' }, ...s.teams.map((t) => {
				const gone = t.uids.filter((u) => !exp[u] || !exp[u].active)
				const cap = t.position ? (ks.find((k) => k.slots.includes(t.position)) || { slots: [] }).slots.length : s.positions.length
				const warn = t.uids.length > cap ? `Zu wenige Plätze (${cap}) für diese Gruppe – die Personen werden deshalb einzeln eingeteilt.`
					: gone.length ? `Nicht aktiv: ${gone.map(nameOf).join(', ')}` : s.newbieRule && !t.uids.some((u) => exp[u] && exp[u].experienced) ? 'Nur Neulinge – die Gruppe braucht eine erfahrene Person auf einem weiteren Platz.' : null
				return h('li', {}, h('span', { class: 'dp-grow' }, h('strong', {}, t.uids.map(nameOf).join(', ')),
					t.name || label(t) ? h('div', { class: 'dp-hint' }, [t.name, label(t)].filter(Boolean).join(' · ')) : null, warn ? h('div', { class: 'dp-warn-text' }, warn) : null),
				btn('Ändern', () => teamSheet(s, t), 'is-small'))
			})) : null)
	}
	function teamSheet(s, t) {
		const ks = kindsOf(s)
		const taken = new Set((s.teams || []).filter((x) => !t || x.id !== t.id).flatMap((x) => x.uids))
		const uids = new Set(t ? t.uids : [])
		const name = h('input', { type: 'text', maxlength: 100, value: t ? t.name : '', placeholder: 'z. B. Familie Berger (freiwillig)' })
		const big = ks.filter((k) => k.slots.length > 1)
		const place = h('select', {}, ...big.map((k) => h('option', { value: k.slots[0] }, `${k.name} (${k.slots.length} Personen)`)), ...(ks.length > 1 ? [h('option', { value: 0 }, 'egal – alle Plätze des Dienstes')] : []))
		place.value = String(t ? (ks.length > 1 || !big.length ? t.position : big[0].slots[0]) : big.length ? big[0].slots[0] : 0)
		openSheet(t ? 'Feste Gruppe ändern' : 'Neue feste Gruppe',
			ks.length > 1 ? h('div', { class: 'dp-form' }, field('Für welchen Platz?', place, 'is-wide')) : null,
			h('div', { class: 'dp-sub' }, 'Wer gehört dazu?'),
			h('div', { class: 'dp-chips' }, ...s.members.filter((m) => m.active || uids.has(m.uid)).map((m) => {
				const el = h('button', { type: 'button', class: 'dp-chipbtn' + (uids.has(m.uid) ? ' is-on' : ''), 'aria-pressed': uids.has(m.uid) ? 'true' : 'false', disabled: taken.has(m.uid), title: taken.has(m.uid) ? 'Schon in einer anderen festen Gruppe' : '',
					onclick: () => { if (uids.has(m.uid)) uids.delete(m.uid); else uids.add(m.uid); el.classList.toggle('is-on', uids.has(m.uid)); el.setAttribute('aria-pressed', uids.has(m.uid) ? 'true' : 'false') } }, m.name)
				return el
			})),
			h('div', { class: 'dp-form' }, field('Name', name, 'is-wide')),
			h('p', { class: 'dp-hint' }, 'Gilt ab dem nächsten Vorschlag. Wer in einer festen Gruppe ist, wird von der App nicht allein eingeteilt – nur als Ersatz, wenn sonst niemand kann. Von Hand geht es weiterhin.'),
			h('div', { class: 'dp-row-end' },
				t ? btn('Löschen', async () => { if (await ask('Feste Gruppe löschen?', 'Die Personen bleiben im Dienst und werden wieder einzeln eingeteilt.', 'Löschen', true)) act(() => api('DELETE', '/teams/' + t.id), 'Gelöscht') }, 'is-danger') : null,
				btn('Speichern', async () => {
					const r = await act(() => api('POST', '/teams', { id: t ? t.id : 0, serviceId: s.id, name: name.value, uids: [...uids], position: ks.length > 1 ? +place.value : 0 }), 'Gespeichert')
					if (r) closeSheet()
				}, 'is-primary')))
	}

	function serviceSheet(s) {
		const isNew = !s
		const lead = isLead()
		const name = h('input', { type: 'text', value: s ? s.name : '', placeholder: 'z. B. Technik, Klavier, Schlüsseldienst', disabled: !lead })
		const col = colorPicker(s ? s.color : PICK_COLORS[services().length % PICK_COLORS.length], PICK_COLORS[0], false)
		const kinds0 = kindsOf(s)
		const posList = kinds0.map((k) => k.name)
		// Personen je Platz; posOld = bisherige Platznummern der Zeile (Einteilungen ziehen beim Speichern mit um)
		const posCount = kinds0.map((k) => k.slots.length)
		const posOld = kinds0.map((k) => k.slots)
		const rowOf = (slot) => kinds0.findIndex((k) => k.slots.includes(slot)) + 1
		// je Platz: eigene Farbe (null = aus der Dienstfarbe abgeleitet) und Vorrang (1 hoch, 2 normal, 3 niedrig)
		const posCol = kinds0.map((k) => (s.posColors || [])[k.slots[0] - 1] || null)
		const posPrio = kinds0.map((k) => (s.posPrio || [])[k.slots[0] - 1] || 2)
		const posBox = h('div', { class: 'dp-poslist' })
		const addRow = () => { posList.push(''); posCol.push(null); posPrio.push(2); posCount.push(1); posOld.push([]) }
		// Zeile entfernt: Aufrück-Regeln und Gruppen-Plätze zeigen weiter auf die richtigen Zeilen
		const dropRow = (n) => {
			const mv = (x) => (x > n ? x - 1 : x)
			for (let i = rules.length - 1; i >= 0; i--) if (rules[i].from === n || rules[i].to === n) rules.splice(i, 1); else Object.assign(rules[i], { from: mv(rules[i].from), to: mv(rules[i].to) })
			for (const g of groups) if (g.positions.length) g.positions = g.positions.filter((x) => x !== n).map(mv)
		}
		// Handy: Überschriften statt „Pers.“ und „Vorrang“ in jeder Zeile, sonst wäre für den Namen kein Platz
		const tight = window.matchMedia('(max-width: 600px)').matches
		const posHead = () => h('div', { class: 'dp-poshead', 'aria-hidden': 'true' }, ...[['', 14], ['Name', 0], ['Pers.', 38], ['Farbe', 52], ['Vorrang', 86], ['', 28]].map(([t, w]) => h('span', { style: w ? { width: w + 'px', flex: 'none' } : { flex: '1' } }, t)))
		const drawPos = () => posBox.dpFill(posList.length > 1 ? posHead() : null, ...posList.map((pn, i) => {
			const auto = autoSlotColor(col.get() || svcColor(s ? s.id : 0), i + 1)
			const ci = h('input', { type: 'color', value: posCol[i] || auto, title: 'Farbe dieses Platzes', 'aria-label': 'Farbe des Platzes' })
			const reset = h('button', { type: 'button', class: 'dp-icon-btn' + (posCol[i] ? '' : ' is-off'), 'aria-label': 'Farbe automatisch aus der Dienstfarbe', title: 'Farbe automatisch aus der Dienstfarbe', onclick: () => { posCol[i] = null; drawPos() } }, '↺')
			ci.addEventListener('input', () => { posCol[i] = ci.value.toLowerCase(); reset.classList.remove('is-off') })
			const pr = h('select', { 'aria-label': 'Vorrang dieses Platzes', title: 'Vorrang beim Einteilen: wichtigere Plätze bekommen zuerst die am besten passende Person', onchange: (e) => { posPrio[i] = +e.target.value } },
				h('option', { value: 1 }, tight ? 'hoch' : 'Vorrang hoch'), h('option', { value: 2 }, tight ? 'normal' : 'Vorrang normal'), h('option', { value: 3 }, tight ? 'niedrig' : 'Vorrang niedrig'))
			pr.value = String(posPrio[i] || 2)
			const cnt = h('input', { type: 'number', class: 'dp-poscount', min: 1, max: 20, value: posCount[i], inputmode: 'numeric', 'aria-label': 'Personen auf diesem Platz', title: 'Wie viele Personen werden je Termin auf diesem Platz gebraucht?',
				oninput: (e) => { posCount[i] = Math.max(1, Math.min(20, Math.round(+e.target.value) || 1)) }, onchange: (e) => { e.target.value = posCount[i] } })
			return h('div', { class: 'dp-posrow' },
				h('span', { class: 'dp-posnum' }, i + 1 + '.'),
				h('input', { type: 'text', value: pn, placeholder: 'Name des Platzes', oninput: (e) => { posList[i] = e.target.value } }),
				h('label', { class: 'dp-poscnt' }, cnt, h('span', { class: 'dp-hint' }, 'Pers.')),
				h('span', { class: 'dp-poscol' }, ci, reset),
				posList.length > 1 ? pr : null,
				posList.length > 1 ? h('button', { type: 'button', class: 'dp-icon-btn', 'aria-label': 'Platz entfernen', onclick: () => { for (const l of [posList, posCol, posPrio, posCount, posOld]) l.splice(i, 1); dropRow(i + 1); drawPos() } }, svg(ICON.close, 16)) : null)
		}),
		posList.length < 8 ? h('button', { type: 'button', class: 'dp-btn is-small', onclick: () => { addRow(); drawPos() } }, '+ Platz') : null)
		if (!posList.length) addRow()
		drawPos()
		col.el.addEventListener('click', () => setTimeout(drawPos, 0))
		col.el.addEventListener('input', () => setTimeout(drawPos, 0))
		const period = h('select', {}, h('option', { value: 'event' }, 'je Termin (jeder Termin einzeln)'), h('option', { value: 'week' }, 'je Woche (eine Besetzung macht alle Termine der Woche)'))
		period.value = s && s.period === 'week' ? 'week' : 'event'
		const newbie = h('input', { type: 'checkbox', checked: s ? s.newbieRule : false })
		const fixedPos = h('input', { type: 'checkbox', checked: s ? !!s.fixedPositions : false })
		const gap = h('input', { type: 'number', min: 0, max: 60, value: s ? s.minGapDays : 6 })
		const prio = h('select', { disabled: !lead }, h('option', { value: 1 }, 'hoch – wird zuerst eingeteilt'), h('option', { value: 2 }, 'normal'), h('option', { value: 3 }, 'niedrig – wird zuletzt eingeteilt'))
		prio.value = String(s ? s.priority || 2 : 2)
		const rhythm = h('select', {}, h('option', { value: 'turnus' }, 'feste Reihenfolge (Anna, Ben, Clara, wieder Anna …)'), h('option', { value: '' }, 'gleichmäßig verteilen (nach Anzahl und Abstand)'), h('option', { value: 'target' }, '„alle N Wochen“ als Ziel'),
			h('option', { value: 'strict' }, '„alle N Wochen“ fest (lieber Platz offen lassen)'))
		rhythm.value = s ? s.rhythm || '' : 'turnus'
		const rWeeks = h('input', { type: 'number', min: 1, max: 52, value: s && s.rhythmWeeks ? s.rhythmWeeks : 6 })
		const rWeeksField = field('Vorgabe: alle … Wochen (je Person änderbar unter Mitglieder)', rWeeks, 'is-wide')
		const rHint = h('p', { class: 'dp-hint' })
		const syncRhythm = () => {
			rWeeksField.style.display = ['target', 'strict'].includes(rhythm.value) ? '' : 'none'
			rHint.textContent = { '': 'Die App verteilt nach Anzahl und Abstand.', target: 'Die App versucht, jede Person etwa alle N Wochen einzuteilen; wer nicht kann, kommt später dran.', strict: 'Eine Person wird frühestens nach N Wochen wieder eingeteilt (mit Startdatum: nur in ihren Wochen). Passt niemand, bleibt der Platz offen.', turnus: 'Die Mitglieder kommen immer in derselben Reihenfolge dran, auch im nächsten Zeitraum geht sie weiter. Kann jemand nicht oder wird getauscht, springt Ersatz ein und die Reihenfolge bleibt. Festlegen unter Mitglieder mit ▲▼.' }[rhythm.value]
		}
		rhythm.addEventListener('change', syncRhythm)
		syncRhythm()
		const shared = h('input', { type: 'checkbox', checked: s ? s.sharedCalendar : false })
		// Aufrück-Regeln: „Wer auf Platz A war, ist beim nächsten Mal auf Platz B“
		const rules = s ? (s.rules || []).map((r) => ({ from: rowOf(r.from), to: rowOf(r.to) })) : []
		const rulesBox = h('div', { class: 'dp-rules' })
		const drawRules = () => {
			const names = posList.map((x, i) => x.trim() || `Platz ${i + 1}`)
			if (names.length < 2) { rulesBox.dpFill(h('p', { class: 'dp-hint' }, 'Aufrücken gibt es ab zwei Plätzen.')); return }
			const sel = (r, k) => { const el = h('select', {}, ...names.map((n, i) => h('option', { value: i + 1 }, n))); el.value = String(r[k]); el.addEventListener('change', () => { r[k] = +el.value }); return el }
			rulesBox.dpFill(
				...rules.map((r, i) => h('div', { class: 'dp-rule' }, h('span', {}, 'Wer auf'), sel(r, 'from'), h('span', {}, 'war, ist beim nächsten Mal auf'), sel(r, 'to'),
					h('button', { type: 'button', class: 'dp-icon-btn', 'aria-label': 'Regel entfernen', onclick: () => { rules.splice(i, 1); drawRules() } }, svg(ICON.close, 16)))),
				h('button', { type: 'button', class: 'dp-btn is-small', onclick: () => { rules.push({ from: names.length, to: 1 }); drawRules() } }, '+ Aufrück-Regel'),
				h('p', { class: 'dp-hint' }, '„Nächstes Mal“ = nächster Termin dieses Dienstes (bei „je Woche“: nächste Woche). Kann die Person dann nicht, wird normal eingeteilt und die Übersicht zeigt einen Hinweis. Die übrigen Plätze verteilt die App weiter fair.'))
		}
		posBox.addEventListener('input', () => drawRules())
		posBox.addEventListener('click', () => setTimeout(drawRules, 0))
		drawRules()
		// mehrere Nextcloud-Gruppen, je Gruppe die Plätze, die ihre Mitglieder übernehmen
		const groups = s ? (s.groups || []).map((g) => ({ gid: g.gid, positions: [...new Set((g.positions || []).map(rowOf))] })) : []
		const groupBox = h('div', { class: 'dp-groups' })
		const drawGroups = () => {
			if (!lead) return
			const names = posList.map((x, i) => x.trim() || `Platz ${i + 1}`)
			const used = new Set(groups.map((g) => g.gid))
			const avail = (S().groups || []).filter((g) => !used.has(g.id))
			groupBox.dpFill(
				...groups.map((g, i) => {
					const gname = ((S().groups || []).find((x) => x.id === g.gid) || { name: g.gid }).name
					const all = !g.positions.length
					return h('div', { class: 'dp-grouprow' },
						h('strong', {}, gname),
						names.length > 1 ? h('span', { class: 'dp-grouppos' }, h('span', { class: 'dp-hint' }, 'Plätze:'), ...names.map((n, j) => {
							const cb = h('input', { type: 'checkbox', checked: all || g.positions.includes(j + 1) })
							cb.addEventListener('change', () => {
								let cur = all ? names.map((_, k) => k + 1) : g.positions.slice()
								cur = cb.checked ? [...new Set([...cur, j + 1])] : cur.filter((x) => x !== j + 1)
								if (!cur.length) { cb.checked = true; toast('Mindestens ein Platz je Gruppe.', true); return }
								g.positions = cur.length >= names.length ? [] : cur.sort((a, b) => a - b)
								drawGroups()
							})
							return h('label', { class: 'dp-mini-switch' }, cb, h('span', {}, n))
						})) : null,
						h('button', { type: 'button', class: 'dp-icon-btn', 'aria-label': 'Gruppe entfernen', onclick: () => { groups.splice(i, 1); drawGroups() } }, svg(ICON.close, 16)))
				}),
				avail.length ? (() => {
					const sel = h('select', {}, h('option', { value: '' }, '+ Gruppe hinzufügen …'), ...avail.map((g) => h('option', { value: g.id }, g.name)))
					sel.addEventListener('change', () => { if (sel.value) { groups.push({ gid: sel.value, positions: [] }); drawGroups() } })
					return sel
				})() : null,
				!groups.length ? h('p', { class: 'dp-hint' }, 'Keine Gruppe – Mitglieder nur direkt hinzufügen.') : null)
		}
		const managers = s ? s.managers.map((m) => ({ uid: m.uid, name: m.name })) : []
		const mlist = h('ul', { class: 'dp-list' })
		const drawM = () => mlist.dpFill(...(managers.length ? managers.map((m, i) => h('li', {}, h('span', { class: 'dp-grow' }, m.name),
			lead ? h('button', { type: 'button', class: 'dp-btn is-small is-ghost', onclick: () => { managers.splice(i, 1); drawM() } }, 'Entfernen') : null)) : [h('li', { class: 'is-muted' }, 'Keine – nur Gesamtverantwortliche planen diesen Dienst.')]))
		drawM()
		drawGroups()
		posBox.addEventListener('input', () => drawGroups())
		posBox.addEventListener('click', () => setTimeout(drawGroups, 0))
		openSheet(isNew ? 'Neuer Dienst' : `Dienst „${s.name}“`,
			h('div', { class: 'dp-form' },
				field('Name', name, 'is-wide'),
				field('Farbe', col.el, 'is-wide'),
				h('div', { class: 'dp-field is-wide' }, h('span', {}, 'Plätze je Termin mit Personenzahl (z. B. „Schlüsseldienst“ 1, „Ordner“ 3)'), posBox),
				lead ? field('Mitglieder aus Nextcloud-Gruppen (zusätzlich können Personen direkt hinzugefügt werden)', groupBox, 'is-wide') : null),
			h('div', { class: 'dp-sub' }, 'Verantwortliche dieses Dienstes'), mlist,
			lead ? userSearch((u) => { if (!managers.find((m) => m.uid === u.uid)) managers.push(u); drawM() }, 'Verantwortlichen hinzufügen …') : h('p', { class: 'dp-hint' }, 'Verantwortliche legen Gesamtverantwortliche fest.'),
			h('div', { class: 'dp-sub' }, 'Regeln'),
			h('div', { class: 'dp-form' }, field('Einteilung', period, 'is-wide')),
			h('label', { class: 'dp-switch' }, newbie, h('span', {}, 'Neuling nie allein (immer mit einer erfahrenen Person)')),
			h('p', { class: 'dp-hint dp-switch-hint' }, 'Bei nur einer Person je Termin werden dann ausschließlich Erfahrene eingeteilt.'),
			h('label', { class: 'dp-switch' }, fixedPos, h('span', {}, 'Plätze fest – nicht untereinander tauschen')),
			h('p', { class: 'dp-hint dp-switch-hint' }, 'Kein „Plätze tauschen“ bei einem Termin; wer seinen Dienst tauscht, bekommt nur Dienste auf demselben Platz angeboten. Einteilen von Hand bleibt möglich. Nur bei mehreren Plätzen wirksam.'),
			h('div', { class: 'dp-form' }, field('Mindestabstand zwischen zwei Diensten (Tage, zählt über alle Dienste)', gap, 'is-wide')),
			h('div', { class: 'dp-sub' }, 'Reihenfolge'),
			h('div', { class: 'dp-form' }, field('Wer kommt wann dran? (Vorgabe, beim Erstellen des Plans änderbar)', rhythm, 'is-wide'), rWeeksField), rHint,
			h('div', { class: 'dp-sub' }, 'Vorrang'),
			h('div', { class: 'dp-form' }, field('Vorrang gegenüber anderen Diensten (wer in mehreren Diensten ist, wird zuerst für den wichtigeren eingeteilt)', prio, 'is-wide')),
			!lead ? h('p', { class: 'dp-hint' }, 'Den Vorrang zwischen Diensten legen Gesamtverantwortliche fest.') : null,
			h('p', { class: 'dp-hint' }, 'Vorrang der Plätze steht oben bei den Plätzen.'),
			h('div', { class: 'dp-sub' }, 'Aufrücken'), rulesBox,
			h('label', { class: 'dp-switch' }, shared, h('span', {}, `Teamkalender „Dienstplan – ${(s && s.name) || 'Name des Dienstes'}“ für alle Mitglieder führen`)),
			S().sharedAll ? h('p', { class: 'dp-hint' }, 'Es gibt schon den gemeinsamen Kalender „Dienstplan“ (Mehr → Einstellungen) – ein Teamkalender zeigt die Termine dann doppelt.') : null,
			h('div', { class: 'dp-row-end' },
				!isNew && lead ? btn('Löschen', async () => {
					if (await ask('Dienst löschen?', `„${s.name}“ mit allen Einteilungen, Mitglieder-Einstellungen und Paaren löschen? Termine bleiben, brauchen diesen Dienst aber nicht mehr.`, 'Löschen', true)) {
						const r = await act(() => api('DELETE', '/services/' + s.id), 'Dienst gelöscht')
						if (r) { ui.svcEdit = null; ui.svcs = ui.svcs.filter((x) => x !== s.id); closeSheet(); renderView() }
					}
				}, 'is-danger') : null,
				btn('Speichern', async () => {
					const names = posList.map((x) => x.trim())
					if (new Set(names.filter(Boolean)).size < names.filter(Boolean).length) { toast('Zwei Plätze heißen gleich – bitte nur einmal anlegen und die Personenzahl erhöhen.', true); return }
					const nm = name.value.trim()
					if (lead && !nm) { toast('Bitte einen Namen angeben.', true); return }
					// Farbe/Vorrang zu den Plätzen mit Namen (leere Zeilen fallen weg)
					const keep = names.map((x, i) => (x ? i : -1)).filter((i) => i >= 0)
					if (!keep.length) { names[0] = nm; keep.push(0) }
					// Zeilen → einzelne Plätze (Ordner 3 Personen = 3 Plätze hintereinander)
					const rows = []
					for (const i of keep) for (let n = 0; n < posCount[i]; n++) rows.push([i, n])
					const slotsOf = (row) => rows.map((r, j) => (r[0] === row - 1 ? j + 1 : 0)).filter(Boolean)
					const pos = rows.map(([i]) => names[i])
					const posFrom = rows.map(([i, n]) => (posOld[i] || [])[n] || 0)
					const body = { id: s ? s.id : 0, color: col.get(), positions: pos, posFrom, period: period.value, newbieRule: newbie.checked, fixedPositions: fixedPos.checked, minGapDays: +gap.value, sharedCalendar: shared.checked,
						posColors: rows.map(([i]) => posCol[i]), posPrio: rows.map(([i]) => posPrio[i]), rhythm: rhythm.value, rhythmWeeks: +rWeeks.value || 0,
						rules: rules.filter((r) => r.from !== r.to).map((r) => ({ from: slotsOf(r.from)[0], to: slotsOf(r.to)[0] })).filter((r) => r.from && r.to) }
					if (lead) Object.assign(body, { priority: +prio.value, name: nm, groups: groups.map((g) => ({ gid: g.gid, positions: g.positions.flatMap(slotsOf) })), managers: managers.map((m) => m.uid) })
					if (s && s.positions.some((_, i) => !posFrom.includes(i + 1)) && !await ask('Plätze entfernen?', 'Einteilungen auf den entfernten Plätzen werden gelöscht.', 'Weiter', true)) return
					const r = await act(() => api('POST', '/services', body), 'Gespeichert')
					if (r) { ui.svcEdit = r.id; closeSheet(); renderView() }
				}, 'is-primary')))
	}

	/** SMS-Versand einrichten (nur Nextcloud-Admins) */
	function smsAdminCard() {
		const c = S().smsConfig
		const prov = h('select', {}, ...[['', 'aus'], ['seven', 'seven.io (Anbieter, kostet je SMS)'], ['twilio', 'Twilio (Anbieter, kostet je SMS)'], ['android', 'eigenes Android-Handy (SMS Gateway for Android)'], ['http', 'eigener SMS-Dienst (Adresse und Inhalt selbst festlegen)']]
			.map(([v, l]) => h('option', { value: v, selected: (c.provider || '') === v }, l)))
		const inp = (k, ph, type = 'text') => h('input', { type, value: c[k] || '', placeholder: ph, autocomplete: 'off' })
		const secret = (k) => h('input', { type: 'password', value: '', placeholder: c[k + '_set'] ? 'gespeichert – leer lassen zum Behalten' : '', autocomplete: 'new-password' })
		const f = {
			seven_key: secret('seven_key'), seven_from: inp('seven_from', 'z. B. Gemeinde (max. 11 Zeichen)'),
			twilio_sid: inp('twilio_sid', 'AC…'), twilio_token: secret('twilio_token'), twilio_from: inp('twilio_from', '+49… (Twilio-Nummer)'),
			android_url: inp('android_url', 'http://192.168.1.50:8080 oder https://api.sms-gate.app/3rdparty/v1'), android_user: inp('android_user', 'Benutzername aus der App'), android_pass: secret('android_pass'),
			http_url: inp('http_url', 'https://api.anbieter.de/sms'),
			http_method: h('select', {}, ...['POST', 'GET', 'PUT'].map((m) => h('option', { value: m, selected: (c.http_method || 'POST') === m }, m))),
			http_format: h('select', {}, ...[['json', 'JSON'], ['form', 'Formular (key=value&…)'], ['text', 'reiner Text']].map(([v, l]) => h('option', { value: v, selected: (c.http_format || 'json') === v }, l))),
			http_headers: h('textarea', { rows: 3, placeholder: 'Authorization: Bearer {schluessel}', spellcheck: 'false' }, c.http_headers || ''),
			http_body: h('textarea', { rows: 4, placeholder: '{"to": "{nummer}", "text": "{text}"}', spellcheck: 'false' }, c.http_body || ''),
			http_user: inp('http_user', 'nur bei Anmeldung mit Benutzer + Passwort (Basic)'), http_secret: secret('http_secret'),
			http_ok: inp('http_ok', 'z. B. "success" – leer = jede Antwort 200–299 gilt als gesendet'),
		}
		const parts = {
			seven: h('div', {}, h('div', { class: 'dp-form' }, field('API-Schlüssel', f.seven_key, 'is-wide'), field('Absendername (freiwillig)', f.seven_from, 'is-wide')),
				h('p', { class: 'dp-hint' }, 'Konto bei seven.io anlegen, Guthaben aufladen, unter „Entwickler“ einen API-Schlüssel erzeugen.')),
			twilio: h('div', {}, h('div', { class: 'dp-form' }, field('Account SID', f.twilio_sid, 'is-wide'), field('Auth Token', f.twilio_token, 'is-wide'), field('Absender-Nummer', f.twilio_from, 'is-wide')),
				h('p', { class: 'dp-hint' }, 'Daten aus der Twilio-Konsole; die Absender-Nummer muss in Twilio gekauft bzw. freigeschaltet sein.')),
			android: h('div', {}, h('div', { class: 'dp-form' }, field('Adresse', f.android_url, 'is-wide'), field('Benutzername', f.android_user, 'is-wide'), field('Passwort', f.android_pass, 'is-wide')),
				h('p', { class: 'dp-hint' }, 'App „SMS Gateway for Android“ (sms-gate.app) auf einem Handy mit SIM-Karte installieren. „Lokaler Server“: Adresse und Zugang stehen in der App – '
					+ 'das Handy muss im selben Netz wie die Nextcloud sein und immer an bleiben. „Cloud-Server“: Adresse https://api.sms-gate.app/3rdparty/v1. Die SMS laufen über den Handyvertrag.')),
		}
		parts.http = h('div', {}, h('div', { class: 'dp-form' }, field('Adresse', f.http_url, 'is-wide'), field('Methode', f.http_method), field('Format des Inhalts', f.http_format),
			field('Kopfzeilen (eine je Zeile, „Name: Wert“)', f.http_headers, 'is-wide'), field('Inhalt', f.http_body, 'is-wide'),
			field('Benutzer (freiwillig)', f.http_user, 'is-wide'), field('Schlüssel / Passwort', f.http_secret, 'is-wide'), field('Erfolg, wenn die Antwort enthält (freiwillig)', f.http_ok, 'is-wide')),
			h('p', { class: 'dp-hint' }, 'Für jeden Anbieter mit Web-Schnittstelle (z. B. sipgate, Vonage, BulkSMS, ClickSend) oder eigene Technik im Netz. Platzhalter in Adresse, Kopfzeilen und Inhalt: '
				+ '{nummer} (+491711234567), {nummer_ohne_plus} (491711234567), {text}, {schluessel} (das gespeicherte Geheimnis). Die Werte werden passend zum Format eingesetzt. '
				+ 'Mit „Benutzer“ wird Benutzer + Schlüssel als Basic-Anmeldung mitgeschickt. Beispiel JSON: {"to": "{nummer}", "message": "{text}"} mit Kopfzeile „Authorization: Bearer {schluessel}“.'))
		const draw = () => { Object.entries(parts).forEach(([k, el]) => { el.hidden = prov.value !== k }) }
		prov.addEventListener('change', draw); draw()
		const out = h('p', { class: 'dp-hint' })
		return h('section', { class: 'dp-card' }, h('h3', {}, 'SMS-Erinnerungen'),
			h('p', { class: 'dp-hint' }, 'Wenn eingerichtet, kann jede Person unter „Meine“ eine SMS-Erinnerung mit eigener Handynummer einschalten; für Personen ohne Konto tragen Verantwortliche die Nummer ein. '
				+ 'Es gehen nur Erinnerungen per SMS raus. Die Nummern gehen an den gewählten Anbieter – vorher das Einverständnis klären.'),
			h('div', { class: 'dp-form' }, field('Versand über', prov, 'is-wide')), parts.seven, parts.twilio, parts.android, parts.http,
			h('div', { class: 'dp-row-end' },
				btn('Test-SMS an mich', async () => {
					out.textContent = ''
					try { const r = await api('POST', '/sms/test', {}); out.textContent = 'Test-SMS an ' + r.to + ' gesendet.' } catch (e) { out.textContent = e.message + (/Handynummer/.test(e.message) ? ' (unter „Meine“ → Benachrichtigungen eintragen)' : '') }
				}, 'is-small'),
				btn('Speichern', async () => {
					const body = { provider: prov.value }
					Object.entries(f).forEach(([k, el]) => { body[k] = el.value })
					const r = await act(() => api('POST', '/sms', body), 'Gespeichert')
					if (r) renderView()
				}, 'is-primary')), out)
	}

	function moreSettings() {
		const out = []
		if (S().isAdmin) {
			const leads = S().leads.map((m) => ({ uid: m.uid, name: m.name }))
			const mlist = h('ul', { class: 'dp-list' })
			const drawM = () => mlist.dpFill(...(leads.length ? leads.map((m, i) => h('li', {}, h('span', { class: 'dp-grow' }, m.name),
				h('button', { class: 'dp-btn is-small is-ghost', onclick: () => { leads.splice(i, 1); drawM() } }, 'Entfernen'))) : [h('li', { class: 'is-muted' }, 'Keine – nur Nextcloud-Admins.')]))
			drawM()
			out.push(h('section', { class: 'dp-card' }, h('h3', {}, 'Gesamtverantwortliche'),
				h('p', { class: 'dp-hint' }, 'Legen Dienste und Termine an und können alle Dienste planen. Nextcloud-Admins sind es immer. Verantwortliche einzelner Dienste stehen beim jeweiligen Dienst.'),
				mlist, userSearch((u) => { if (!leads.find((m) => m.uid === u.uid)) leads.push(u); drawM() }, 'Person hinzufügen …'),
				h('div', { class: 'dp-row-end' }, btn('Speichern', () => act(() => api('POST', '/settings', { leads: leads.map((m) => m.uid) }), 'Gespeichert'), 'is-primary'))))
		}
		if (S().isAdmin && B.holidayPrefs) {
			const p = B.holidayPrefs
			const sel = h('select', {}, h('option', { value: '' }, 'Keins'), ...Object.entries(p.states).map(([k, n]) => h('option', { value: k }, n)))
			sel.value = p.default || ''
			const stand = h('p', { class: 'dp-hint' }, p.ferienStand ? `Schulferien zuletzt geladen: ${new Date(p.ferienStand * 1000).toLocaleString('de-DE')} (von openholidaysapi.org, wöchentlich automatisch).` : 'Schulferien noch nicht geladen – das passiert automatisch beim ersten Anzeigen bzw. wöchentlich.')
			out.push(h('section', { class: 'dp-card' }, h('h3', {}, 'Feiertage & Ferien'),
				h('p', { class: 'dp-hint' }, 'Voreinstellung für alle. Jede Person kann unter „Meine“ ein anderes Bundesland wählen oder die Anzeige abschalten.'),
				h('div', { class: 'dp-form' }, field('Bundesland (Voreinstellung)', sel, 'is-wide')), stand,
				h('div', { class: 'dp-row-end' },
					btn('Ferien jetzt neu laden', async () => {
						const r = await act(() => api('POST', '/holidays/refresh', {}), 'Schulferien geladen')
						if (r) { B.holidayPrefs = r.prefs; B.holidays = r.holidays; renderView() }
					}, 'is-small'),
					btn('Speichern', async () => {
						const r = await act(() => api('POST', '/settings', { holidayState: sel.value }), 'Gespeichert')
						if (r) { try { const x = await api('GET', '/holidays'); B.holidayPrefs = x.prefs; B.holidays = x.holidays } catch (e) { /* kommt mit dem nächsten Laden */ } renderView() }
					}, 'is-primary'))))
		}
		if (S().isAdmin && S().smsConfig) out.push(smsAdminCard())
		if (isLead()) {
			// gemeinsamer Nextcloud-Kalender: ein Eintrag je Termin mit allen Diensten
			const on = h('input', { type: 'checkbox', checked: !!S().sharedAll })
			const anyTeam = services().some((x) => x.sharedCalendar)
			const teamOff = h('input', { type: 'checkbox', checked: true })
			const offRow = h('label', { class: 'dp-switch' }, teamOff, h('span', {}, 'Teamkalender der einzelnen Dienste dabei abschalten (sonst steht jeder Termin mehrfach im Kalender)'))
			const syncOff = () => { offRow.hidden = !on.checked || !anyTeam }
			on.addEventListener('change', syncOff); syncOff()
			out.push(h('section', { class: 'dp-card' }, h('h3', {}, 'Nextcloud-Kalender'),
				h('label', { class: 'dp-switch' }, on, h('span', {}, 'Ein gemeinsamer Kalender „Dienstplan“ für alle Dienste – ein Eintrag je Termin')),
				h('p', { class: 'dp-hint' }, 'Im Eintrag stehen alle Dienste mit ihren Plätzen, z. B. „Tontechnik – Mischpult: …, Aufnahme: …“. Geteilt (nur lesen) mit allen Gruppen und Mitgliedern aller Dienste.'
					+ (S().sharedAll ? ` Eingeschaltet, Kalender gehört ${S().sharedAll}.` : '') + ' Der eigene Kalender „Dienstplan“ jeder Person (nur eigene Dienste) bleibt unabhängig davon.'),
				offRow,
				h('div', { class: 'dp-row-end' }, btn('Speichern', async () => {
					const r = await act(() => api('POST', '/sharedcalendar', { on: on.checked, teamOff: on.checked && anyTeam && teamOff.checked }), 'Gespeichert')
					if (r) renderView()
				}, 'is-primary'))))
			// Termine, die in der Kalender-App im Team- bzw. gemeinsamen Kalender angelegt werden
			const imp = h('select', {}, ...[['create', 'nur anlegen – einteilen und freigeben im Dienstplan'], ['draft', 'anlegen und gleich einteilen (Entwurf)'], ['publish', 'anlegen, einteilen und gleich freigeben']]
				.map(([v, l]) => h('option', { value: v, selected: (S().calImport || 'create') === v }, l)))
			out.push(h('section', { class: 'dp-card' }, h('h3', {}, 'Termine aus der Kalender-App'),
				h('p', { class: 'dp-hint' }, 'Wer einen Teamkalender „Dienstplan – …“ bzw. den gemeinsamen Kalender besitzt, kann dort in der Nextcloud-Kalender-App Termine anlegen. '
					+ 'Sie kommen automatisch in den Dienstplan: aus dem Teamkalender mit diesem Dienst, aus dem gemeinsamen Kalender ohne Dienst (Dienste hier wählen). '
					+ 'Verschieben im Kalender verschiebt den Termin, Löschen sagt ihn ab. Abgesagte Termine verschwinden aus den Kalendern. Eine Serie wird in einzelne Termine (6 Monate) aufgeteilt.'),
				field('Neue Termine aus dem Teamkalender', imp, 'is-wide'),
				h('div', { class: 'dp-row-end' }, btn('Speichern', async () => {
					const r = await act(() => api('POST', '/calimport', { mode: imp.value }), 'Gespeichert')
					if (r) renderView()
				}, 'is-primary'))))
		}
		if (S().isAdmin) out.push(transferCard())
		const testOut = h('p', { class: 'dp-hint' })
		out.push(h('section', { class: 'dp-card' }, h('h3', {}, 'Benachrichtigungen prüfen'),
			h('p', { class: 'dp-hint' }, isExt() ? 'Schickt dir eine E-Mail (und Push, wenn eingeschaltet).' : 'Schickt dir eine Nextcloud-Benachrichtigung und eine E-Mail (und Push, wenn eingeschaltet).'),
			btn('Testnachricht an mich', async () => {
				try { const r = await api('POST', '/notify/test', {}); testOut.textContent = 'Benachrichtigung gesendet. ' + (r.mail ? `E-Mail an ${r.email} gesendet.` : (r.email ? 'E-Mail fehlgeschlagen (Mailserver prüfen).' : 'Keine E-Mail-Adresse im Profil.')) + mailCheckText(r.check) } catch (e) { toast(e.message, true) }
			}, 'is-small'), testOut))
		return out
	}

	/** Hinweis für Admins, warum Mails im Spam landen können */
	function mailCheckText(c) {
		if (!c) return ''
		const at = ` Absender: ${c.from}, Postausgang: ${c.host || '–'}. `
		if (c.hint === 'server') return at + 'Das passt nicht zusammen: Mit dieser Adresse dürfen nur die Server des Anbieters senden – andere Mails landen im Spam oder werden abgelehnt. Postausgang des Anbieters eintragen (Nextcloud → Verwaltung → Grundeinstellungen).'
		if (c.hint === 'login') return at + 'Angemeldet ist ein anderes Konto als der Absender – beide sollten gleich sein, sonst landen Mails leicht im Spam.'
		if (c.free) return at + 'Absender und Postausgang passen zusammen.'
		const miss = [c.spf === false ? 'SPF' : null, c.dmarc === false ? 'DMARC' : null].filter(Boolean)
		const dom = c.from.split('@')[1]
		return ` Absender: ${c.from}. ` + (miss.length ? `Für „${dom}“ fehlt im DNS der Eintrag ${miss.join(' und ')} – deshalb landen Mails leicht im Spam.` : (c.spf === null ? 'Die DNS-Einträge ließen sich nicht prüfen.' : 'SPF und DMARC sind eingetragen.'))
	}
	const lsGet = (k, d = '') => { try { const v = localStorage.getItem(k); return v === null ? d : v } catch (e) { return d } }
	const lsSet = (k, v) => { try { localStorage.setItem(k, v) } catch (e) { /* egal */ } }
	function printOpen(from, to, drafts, service, list = null, pos = null) {
		const sv = list ? (list.length === 1 ? list[0] : null) : (service !== undefined ? service : svcOne())
		const each = lsGet('dienstplan:printEach', '0') === '1'
		const q = new URLSearchParams({ from, to, mine: ui.mine && !each ? '1' : '', drafts: drafts && isManager() ? '1' : '', service: sv ? String(sv) : '' })
		q.set('mark', lsGet('dienstplan:printMark', '1') === '0' ? '0' : '1')
		if (each) q.set('each', '1')
		// einzelne Plätze (z. B. nur „Aufnahme“)
		const pv = pos !== null ? pos : lsGet('dienstplan:printPos')
		if (pv) q.set('pos', pv)
		let lay = null
		try { lay = localStorage.getItem('dienstplan:printLayout') } catch (e) { /* egal */ }
		if (lay) q.set('layout', lay)
		if (list && list.length > 1 && list.length < services().length) q.set('services', list.join(','))
		// mehrere Dienste: aus dem Dienst-Filter, sonst die zuletzt beim Drucken gewählten
		if (!sv && !list) {
			let multi = ui.svcs.length > 1 ? ui.svcs.join(',') : ''
			if (!multi) { try { multi = localStorage.getItem('dienstplan:printServices') || '' } catch (e) { /* egal */ } }
			if (multi) q.set('services', multi)
		}
		try { const pp = localStorage.getItem('dienstplan:printPaper'), po = localStorage.getItem('dienstplan:printOrient'); if (pp) q.set('paper', pp); if (po) q.set('orient', po) } catch (e) { /* egal */ }
		q.set('ret', '1')
		q.set('back', P.standalone || isStandalone() ? 'app' : 'page')
		saveUi()
		if (!sheetEl.hidden) closeSheet(true)
		window.location.href = P.base + '/print?' + q.toString()
	}

	/** Mehr → Drucken: Zeitraum, Dienste, Ansicht, eigene markieren, für jede Person einzeln */
	/** Blatt „Wer dient?“ (A5/A4 hoch) */
	function printCast(from, to) {
		const q = new URLSearchParams({ layout: 'cast', from, to, paper: lsGet('dienstplan:printCastPaper', 'A4'), ret: '1', back: P.standalone || isStandalone() ? 'app' : 'page' })
		for (const k of ['two', 'time', 'names', 'program', 'fit']) { const v = lsGet('dienstplan:cast_' + k); if (v) q.set(k, v) }
		saveUi()
		window.location.href = P.base + '/print?' + q.toString()
	}

	function morePrint() {
		const from = h('input', { type: 'date', value: ui.printFrom || todayIso(), onchange: (e) => { ui.printFrom = e.target.value } })
		const to = h('input', { type: 'date', value: ui.printTo || isoAddMonths(todayIso(), 3), onchange: (e) => { ui.printTo = e.target.value } })
		const stored = lsGet('dienstplan:printServices').split(',').map(Number).filter((id) => svcById(id))
		// Dienst ↔ Plätze gekoppelt: Dienst aus → Plätze aus, Dienst an → alle Plätze an; Platz an → Dienst an, letzter Platz aus → Dienst aus
		let posBoxes = []
		const pick = servicePicker(!svcAll() ? ui.svcs.slice() : (stored.length ? stored : services().map((s) => s.id)), services(), (sid, on, el) => {
			if (!on && !pick.get().length) { el.checked = true; toast('Mindestens einen Dienst wählen', true); return }
			const pb = posBoxes.find((x) => x.sv.id === sid)
			if (pb) for (const b of pb.boxes) b.el.checked = on
		})
		const layouts = [['table', 'Tabelle'], ['calendar', 'Kalender'], ['weeks', 'Wochen (nur Wochendienste)'], ['people', 'Je Person']]
		const lay = h('select', {}, ...layouts.map(([k, l]) => h('option', { value: k }, l)))
		lay.value = lsGet('dienstplan:printLayout', 'table')
		const posStored = new Set(lsGet('dienstplan:printPos').split(',').filter(Boolean))
		const svcSel = new Set(pick.get())
		posBoxes = services().filter((sv) => kindsOf(sv).length > 1).map((sv) => {
			const any = [...posStored].some((k) => +k.split(':')[0] === sv.id)
			const boxes = kindsOf(sv).map((k) => ({ key: k.slots.map((q) => sv.id + ':' + q).join(','), pn: k.name, i: k.slots[0], el: h('input', { type: 'checkbox', checked: svcSel.has(sv.id) && (!any || posStored.has(sv.id + ':' + k.slots[0])) }) }))
			for (const b of boxes) b.el.addEventListener('change', () => {
				const on = pick.get().includes(sv.id)
				if (!boxes.some((x) => x.el.checked)) {
					if (pick.get().length <= 1) { b.el.checked = true; toast('Mindestens einen Dienst wählen', true); return }
					pick.set(sv.id, false) // letzter Platz aus → Dienst aus
				} else if (b.el.checked && !on) {
					pick.set(sv.id, true) // Platz an → Dienst an, nur dieser Platz
					for (const x of boxes) x.el.checked = x === b
				}
			})
			return { sv, boxes }
		})
		const posGet = () => posBoxes.flatMap(({ sv, boxes }) => !pick.get().includes(sv.id) || boxes.every((b) => b.el.checked) || !boxes.some((b) => b.el.checked) ? [] : boxes.filter((b) => b.el.checked).map((b) => b.key)).join(',')
		const mark = h('input', { type: 'checkbox', checked: lsGet('dienstplan:printMark', '1') !== '0' })
		const each = h('input', { type: 'checkbox', checked: lsGet('dienstplan:printEach', '0') === '1' })
		const mine = h('input', { type: 'checkbox', checked: !!ui.mine })
		const sync = () => { mine.disabled = mark.disabled = each.checked; mine.closest('label') && mine.closest('label').classList.toggle('is-disabled', each.checked); mark.closest('label') && mark.closest('label').classList.toggle('is-disabled', each.checked) }
		each.addEventListener('change', sync)
		const go = () => {
			const list = pick.get()
			if (!list.length) { toast('Mindestens einen Dienst wählen', true); return }
			lsSet('dienstplan:printLayout', lay.value)
			lsSet('dienstplan:printMark', mark.checked ? '1' : '0')
			lsSet('dienstplan:printEach', each.checked ? '1' : '0')
			lsSet('dienstplan:printServices', list.length === services().length ? '' : list.join(','))
			const pv = posGet()
			lsSet('dienstplan:printPos', pv)
			ui.mine = mine.checked
			printOpen(from.value, to.value, true, null, list, pv)
		}
		const out = [
			h('section', { class: 'dp-card' }, h('h3', {}, 'Drucken / PDF'),
				h('div', { class: 'dp-form' }, field('Von', from), field('Bis', to), field('Ansicht', lay)),
				h('div', { class: 'dp-field' }, h('span', { class: 'dp-label' }, 'Dienste'), pick.el),
				posBoxes.length ? h('div', { class: 'dp-field dp-print-places' }, h('span', { class: 'dp-label' }, 'Plätze (z. B. nur „Aufnahme“)'),
					...posBoxes.map(({ sv, boxes }) => h('div', { class: 'dp-ov-place' }, h('span', { class: 'dp-ov-place-s' }, h('i', { class: 'dp-dot', style: { background: svcColor(sv.id) } }), sv.name + ':'),
						...boxes.map((b) => h('label', { class: 'dp-chipbtn' }, b.el, h('i', { class: 'dp-dot', style: { background: slotColor(sv.id, b.i) } }), b.pn))))) : null,
				h('label', { class: 'dp-switch' }, mine, h('span', {}, 'Nur meine Dienste')),
				h('label', { class: 'dp-switch' }, mark, h('span', {}, 'Eigene Dienste markieren')),
				h('label', { class: 'dp-switch' }, each, h('span', {}, 'Für jede Person einzeln drucken')),
				h('p', { class: 'dp-hint dp-switch-hint' }, 'Für jede eingeteilte Person ein eigener Ausdruck des ganzen Plans, jeweils mit ihren Diensten markiert (jede Person beginnt auf einer neuen Seite). Bei „Je Person“: jede Person auf eigenen Seiten.'),
				h('div', { class: 'dp-row-end' }, btn('Druckansicht öffnen', go, 'is-primary', { offlineOk: false }))),
		]
		requestAnimationFrame(sync)
		out.push(h('section', { class: 'dp-card' }, h('div', { class: 'dp-card-head' }, h('h3', {}, 'Wer dient?'), btn('Druckansicht öffnen', () => printCast(from.value, to.value), 'is-small', { offlineOk: false })),
			h('p', { class: 'dp-hint' }, 'Einfaches Blatt im Hochformat (A4 oder A5): je Gruppe eine Spalte mit X, Texte quer darüber – für den oben gewählten Zeitraum.')))
		return out
	}

	function moreApp() {
		const standalone = P.standalone || isStandalone()
		return [
			h('section', { class: 'dp-card' }, h('h3', {}, 'Als App'),
				standalone ? h('p', { class: 'dp-hint' }, 'Du nutzt die installierte App.') : h('p', { class: 'dp-hint' }, 'Den Dienstplan als App auf Handy oder PC installieren – startet direkt und funktioniert auch ohne Internet (nur ansehen).'),
				!standalone ? h('div', { class: 'dp-row' },
					h('button', { class: 'dp-btn is-primary', onclick: install }, svg(ICON.install, 18), 'Als App installieren'),
					h('button', { class: 'dp-btn', onclick: installSheet }, 'Anleitung anzeigen')) : h('a', { class: 'dp-btn', href: P.embeddedUrl }, 'In Nextcloud öffnen'),
				!standalone && installState().dismissed ? h('button', { class: 'dp-link', style: { marginLeft: 0 }, onclick: () => { save(INSTALL_KEY, Object.assign(installState(), { dismissed: false })); renderBanner() } }, 'Hinweis-Balken wieder anzeigen') : null),
			h('section', { class: 'dp-card' }, h('h3', {}, 'Offline-Daten'),
				h('p', { class: 'dp-hint' }, `Gespeichert: ${fmtIso(B.range.from)} bis ${fmtIso(B.range.to)} · Stand ${new Date(B.saved * 1000).toLocaleString('de-DE')}`),
				h('div', { class: 'dp-row' }, btn('Jetzt aktualisieren', () => refresh(false), '', { offlineOk: false })),
				h('p', { class: 'dp-hint' }, `Version ${P.version}`)),
		]
	}

	// ------------------------------------------------------------ Installieren
	function showInstall() { return !isStandalone() && !installState().installed }
	function renderBanner() {
		if (!bannerEl) return
		const st = installState()
		if (!showInstall() || st.dismissed) { bannerEl.dpFill(pendingBar()); return }
		bannerEl.dpFill(pendingBar(), h('div', { class: 'dp-banner' },
			h('span', { class: 'dp-banner-ic' }, svg(ICON.install, 22)),
			h('div', { class: 'dp-grow' }, h('strong', {}, 'Dienstplan als App installieren'), h('div', {}, 'Startet direkt vom Startbildschirm und funktioniert auch ohne Internet.')),
			h('button', { class: 'dp-btn is-small is-primary', onclick: install }, 'Installieren'),
			h('button', { class: 'dp-icon-btn', 'aria-label': 'Hinweis ausblenden', title: 'Nicht mehr anzeigen', onclick: () => { save(INSTALL_KEY, Object.assign(installState(), { dismissed: true })); renderBanner() } }, svg(ICON.close, 18))))
	}

	function browserInfo() {
		const ua = navigator.userAgent
		const ios = /iphone|ipad|ipod/i.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1)
		const android = /android/i.test(ua)
		const samsung = /SamsungBrowser/i.test(ua)
		const edge = /Edg(A|iOS)?\//.test(ua)
		const firefox = /Firefox|FxiOS/i.test(ua)
		const chrome = /Chrome|CriOS/i.test(ua) && !edge && !samsung
		const safari = /Safari/i.test(ua) && !chrome && !edge && !firefox && !samsung && !/CriOS|FxiOS/.test(ua)
		return { ios, android, samsung, edge, firefox, chrome, safari, mac: /Macintosh/.test(ua) && !ios }
	}

	function installSteps() {
		const b = browserInfo()
		const step = (...t) => h('li', {}, ...t)
		const k = (t) => h('strong', {}, t)
		if (b.ios) {
			return { title: b.safari ? 'Safari auf iPhone / iPad' : 'iPhone / iPad', steps: [
				!b.safari ? step('Am einfachsten in ', k('Safari'), ' öffnen (in Chrome geht es ab iOS 16.4 genauso).') : null,
				step('Unten (iPhone) bzw. oben (iPad) auf ', k('Teilen'), ' tippen – das Quadrat mit dem Pfeil nach oben.'),
				step('Nach unten scrollen und ', k('„Zum Home-Bildschirm“'), ' wählen.'),
				step('Oben rechts auf ', k('„Hinzufügen“'), ' tippen. Der Dienstplan erscheint als App auf dem Home-Bildschirm.')] }
		}
		if (b.safari && b.mac) {
			return { title: 'Safari auf dem Mac', steps: [
				step('In der Menüleiste ', k('Ablage → „Zum Dock hinzufügen …“'), ' wählen (oder in der Symbolleiste ', k('Teilen → „Zum Dock hinzufügen“'), ').'),
				step('Namen bestätigen und ', k('„Hinzufügen“'), ' klicken. Die App liegt danach im Dock und im Programme-Ordner.'),
				step('Benötigt macOS Sonoma (14) oder neuer.')] }
		}
		if (b.samsung) {
			return { title: 'Samsung Internet', steps: [
				step('Unten rechts auf ', k('Menü ☰'), ' tippen.'),
				step(k('„Seite hinzufügen zu“ → „Startbildschirm“'), ' wählen.')] }
		}
		if (b.firefox && b.android) {
			return { title: 'Firefox auf Android', steps: [
				step('Oben rechts auf ', k('⋮'), ' tippen.'),
				step(k('„Installieren“'), ' bzw. ', k('„Zum Startbildschirm hinzufügen“'), ' wählen.')] }
		}
		if (b.firefox) {
			return { title: 'Firefox am Computer', steps: [
				step('Firefox kann Web-Apps am Computer nicht installieren.'),
				step('Bitte diese Seite in ', k('Chrome'), ', ', k('Edge'), ' oder (am Mac) ', k('Safari'), ' öffnen und dort installieren.')] }
		}
		if (b.edge) {
			return { title: 'Microsoft Edge', steps: [
				step('In der Adressleiste auf das Symbol ', k('„App verfügbar“'), ' klicken – oder'),
				step(k('Menü … → Apps → „Diese Website als App installieren“'), ' wählen.')] }
		}
		if (b.android) {
			return { title: 'Chrome auf Android', steps: [
				step('Oben rechts auf ', k('⋮'), ' tippen.'),
				step(k('„App installieren“'), ' wählen und im Fenster ', k('„Installieren“'), ' tippen (nicht „Verknüpfung erstellen“).'),
				step('Falls schon eine ältere Version mit Browserleiste installiert ist: diese vorher vom Startbildschirm entfernen.')] }
		}
		return { title: 'Chrome am Computer', steps: [
			step('In der Adressleiste rechts auf das Symbol ', k('„Installieren“'), ' (Bildschirm mit Pfeil) klicken – oder'),
			step(k('Menü ⋮ → „Streamen, speichern und teilen“ → „Seite als App installieren …“'), ' wählen.')] }
	}

	function installSheet() {
		const s = installSteps()
		const promptBox = h('div', {})
		const drawPrompt = () => promptBox.dpFill(installPrompt
			? h('button', { class: 'dp-big dp-big-primary', onclick: () => doPrompt() }, h('strong', {}, 'Jetzt installieren'), h('span', {}, 'Dein Browser kann den Dienstplan direkt installieren.'))
			: null)
		drawPrompt()
		installSheet.redraw = drawPrompt
		openSheet('Als App installieren',
			h('div', { class: 'dp-install-head' }, h('img', { src: P.icon192 || P.icon, alt: '', width: 64, height: 64 }),
				h('div', {}, h('strong', {}, 'Dienstplan'), h('div', { class: 'dp-hint' }, 'Startet vom Startbildschirm, ohne Browserleiste, und zeigt den Plan auch ohne Internet.'))),
			promptBox,
			h('div', { class: 'dp-sub' }, installPrompt ? 'Falls nichts passiert – so geht es von Hand' : 'So geht es: ' + s.title),
			h('ol', { class: 'dp-steps' }, ...s.steps.filter(Boolean)),
			h('details', { class: 'dp-other' }, h('summary', {}, 'Anleitung für andere Browser'),
				h('p', { class: 'dp-hint' }, h('strong', {}, 'iPhone/iPad (Safari): '), 'Teilen → „Zum Home-Bildschirm“ → „Hinzufügen“.'),
				h('p', { class: 'dp-hint' }, h('strong', {}, 'Mac (Safari, ab macOS 14): '), 'Ablage → „Zum Dock hinzufügen …“.'),
				h('p', { class: 'dp-hint' }, h('strong', {}, 'Android (Chrome): '), '⋮ → „App installieren“.'),
				h('p', { class: 'dp-hint' }, h('strong', {}, 'Computer (Chrome/Edge): '), 'Installieren-Symbol in der Adressleiste.'),
				h('p', { class: 'dp-hint' }, h('strong', {}, 'Firefox am Computer: '), 'nicht möglich – bitte Chrome, Edge oder Safari nutzen.')))
	}

	async function doPrompt() {
		if (!installPrompt) return installSheet()
		const ev = installPrompt
		installPrompt = null
		closeSheet()
		ev.prompt()
		try {
			const choice = await ev.userChoice
			if (choice && choice.outcome === 'accepted') toast('Wird installiert …')
		} catch (e) { /* ignorieren */ }
		renderTop()
	}

	function install() {
		if (installPrompt) return doPrompt()
		// Installieren immer von der App-Seite aus: nur dort gelten eigenes Manifest, Symbol und Startadresse
		// (Safari übernimmt beim „Zum Home-Bildschirm“ die gerade offene Seite)
		if (!P.standalone) {
			window.location.href = P.appUrl + '?install=1'
			return
		}
		installSheet()
	}

	// ------------------------------------------------------------ Start
	window.addEventListener('beforeinstallprompt', (e) => {
		e.preventDefault()
		// nur auf der App-Seite direkt installieren – dort gilt sicher unser Manifest
		if (!P.standalone) return
		installPrompt = e
		if (installSheet.redraw && !sheetEl.hidden) installSheet.redraw()
		if (ui.tab === 'more') renderView()
	})
	window.addEventListener('appinstalled', () => {
		save(INSTALL_KEY, Object.assign(installState(), { installed: true }))
		installPrompt = null
		toast('Als App installiert')
		renderTop()
	})

	function registerWorker() {
		if (!('serviceWorker' in navigator) || !P.swUrl) return
		const q = new URLSearchParams({ app: P.appUrl, css: P.css, js: P.js, icon: P.icon })
		navigator.serviceWorker.register(P.swUrl + '?' + q.toString()).then((reg) => {
			if (reg.active) reg.active.postMessage('warm')
		}).catch(() => { /* ohne Worker geht alles außer Offline-Start */ })
	}

	async function start() {
		shell()
		B = load(STORE_KEY)
		if (B && !(B.state && B.state.services)) B = null // altes Datenformat
		if (B) render()
		try {
			await refresh(true)
		} catch (e) {
			viewEl.dpFill(h('div', { class: 'dp-empty' },
				h('p', {}, authProblem ? (P.external || (P.loginUrl || '').includes('/zugang') ? 'Bitte melde dich beim Dienstplan an.' : 'Bitte melde dich bei Nextcloud an.') : 'Keine Verbindung und noch keine gespeicherten Daten.'),
				authProblem ? h('a', { class: 'dp-btn is-primary', href: P.loginUrl }, 'Anmelden') : h('button', { class: 'dp-btn', onclick: () => start() }, 'Erneut versuchen')))
			renderTop()
		}
		registerWorker()
		if (P.standalone && new URLSearchParams(location.search).get('install') === '1' && !isStandalone()) {
			history.replaceState(null, '', location.pathname)
			setTimeout(installSheet, 600)
		}
		document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible' && online && B && Date.now() / 1000 - B.saved > 120) refresh(true) })
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start)
	else start()
})()
