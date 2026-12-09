/* Dienstplan – Service Worker (Version __VERSION__)
 * Hält die App-Seite und ihre Dateien für den Offline-Start bereit.
 * Die Plandaten speichert die Oberfläche selbst (localStorage), API-Aufrufe laufen immer übers Netz.
 */
const VERSION = '__VERSION__'
const CACHE = 'dienstplan-shell-' + VERSION
const params = new URL(self.location.href).searchParams
const APP = params.get('app') || ''
const ASSETS = ['css', 'js', 'icon'].map((k) => params.get(k)).filter(Boolean)

async function put(url) {
	try {
		const r = await fetch(url, { credentials: 'same-origin', redirect: 'manual', cache: 'no-store' })
		if (r.ok && r.type === 'basic') {
			const c = await caches.open(CACHE)
			await c.put(url, r)
		}
	} catch (e) { /* offline – später erneut */ }
}

self.addEventListener('install', (e) => {
	self.skipWaiting()
	e.waitUntil(Promise.all([APP, ...ASSETS].filter(Boolean).map(put)))
})

self.addEventListener('activate', (e) => {
	e.waitUntil(caches.keys()
		.then((keys) => Promise.all(keys.filter((k) => k.startsWith('dienstplan-shell-') && k !== CACHE).map((k) => caches.delete(k))))
		.then(() => self.clients.claim()))
})

self.addEventListener('message', (e) => {
	if (e.data === 'warm') e.waitUntil(Promise.all([APP, ...ASSETS].filter(Boolean).map(put)))
})

self.addEventListener('fetch', (e) => {
	const req = e.request
	if (req.method !== 'GET') return
	const url = new URL(req.url)
	if (url.origin !== self.location.origin) return

	if (req.mode === 'navigate') {
		const scope = new URL(self.registration.scope).pathname
		if (!url.pathname.startsWith(scope) || url.pathname.includes('/print')) return
		e.respondWith((async () => {
			try {
				// redirect: 'manual' – eine als „weitergeleitet“ markierte Antwort darf hier nicht zurückgegeben werden
				const r = await fetch(req, { redirect: 'manual' })
				if (r.ok && r.type === 'basic' && APP && url.pathname === new URL(APP, self.location.origin).pathname) {
					const c = await caches.open(CACHE)
					c.put(APP, r.clone())
				}
				return r
			} catch (err) {
				const c = await caches.open(CACHE)
				const hit = APP ? await c.match(APP) : null
				if (hit) return hit
				throw err
			}
		})())
		return
	}

	// eigene statische Dateien: Netz zuerst, sonst gespeicherte Fassung
	if (url.pathname.includes('/dienstplan/') && !url.pathname.includes('/api/') && /\.(js|css|png|svg)$/.test(url.pathname)) {
		e.respondWith((async () => {
			const c = await caches.open(CACHE)
			try {
				const r = await fetch(req)
				if (r.ok) c.put(req, r.clone())
				return r
			} catch (err) {
				const hit = await c.match(req) || await c.match(req, { ignoreSearch: true })
				if (hit) return hit
				throw err
			}
		})())
	}
})

// Push-Nachrichten (Erinnerungen, Änderungen, Tauschanfragen) als Mitteilung anzeigen
self.addEventListener('push', (e) => {
	let d = {}
	try { d = e.data ? e.data.json() : {} } catch (err) { d = { body: e.data ? e.data.text() : '' } }
	e.waitUntil(self.registration.showNotification(d.title || 'Dienstplan', {
		body: d.body || '',
		tag: d.tag || 'dienstplan',
		renotify: true,
		icon: params.get('icon') || undefined,
		badge: params.get('icon') || undefined,
		data: { url: d.url || APP || self.registration.scope },
	}))
})

// Antippen öffnet die App (vorhandenes Fenster bevorzugt)
self.addEventListener('notificationclick', (e) => {
	e.notification.close()
	const target = (e.notification.data && e.notification.data.url) || APP || self.registration.scope
	e.waitUntil((async () => {
		const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true })
		for (const w of wins) {
			if (new URL(w.url).pathname.startsWith(new URL(self.registration.scope).pathname) && 'focus' in w) return w.focus()
		}
		return self.clients.openWindow(target)
	})())
})
