#!/usr/bin/env python3
"""Erstellt die Bilder für den App Store aus einer Test-Nextcloud mit den Daten aus seed.py.

Aufruf: shoot.py <Basis-URL> <Admin-Passwort> <Zielordner> [Chrome-Pfad]

Ab 1.9.1 wie bei Audio Archive: Aufnahmen im klassischen Nextcloud-Design, gerahmt auf blauem Grund mit kurzer
Überschrift, 1600 x 1000. Schriften: Lora und Inter (sonst nimmt der Browser ähnliche).

Der App Store speichert Bilder dauerhaft unter ihrer Adresse. Darum setzt das Skript die Adressen in appinfo/info.xml auf
den Tag dieser Version und schreibt version.txt; der Release-Ablauf prüft beides.
"""
import base64
import datetime as dt
import os
import re
import sys
from pathlib import Path

from playwright.sync_api import sync_playwright

BASE, ADMIN_PW, OUT = sys.argv[1].rstrip('/'), sys.argv[2], Path(sys.argv[3])
CHROME = sys.argv[4] if len(sys.argv) > 4 else None
ROOT = Path(__file__).resolve().parents[2]
ADMIN, MEMBER = ('admin', ADMIN_PW), ('anna', 'Test-Nutzer-2026!')
APP = BASE + '/index.php/apps/dienstplan/'
SERIF = "'Lora','Libre Baskerville','Baskerville','DejaVu Serif',serif"
DESK = dict(viewport={'width': 1360, 'height': 850}, device_scale_factor=2)
PHONE = dict(viewport={'width': 390, 'height': 800}, device_scale_factor=2, is_mobile=True, has_touch=True)
OUT.mkdir(parents=True, exist_ok=True)


def login(browser, who, **context):
    ctx = browser.new_context(locale='de-DE', timezone_id='Europe/Berlin', **context)
    pg = ctx.new_page()
    pg.goto(BASE + '/index.php/login')
    pg.fill('#user', who[0])
    pg.fill('#password', who[1])
    pg.keyboard.press('Enter')
    pg.wait_for_url(lambda u: '/login' not in u)
    return pg


def open_app(pg, path=''):
    pg.goto(APP + path)
    pg.wait_for_load_state('networkidle')
    pg.wait_for_timeout(1200)
    hint = pg.locator('button[aria-label="Hinweis ausblenden"]')  # Installations-Hinweis
    if hint.count():
        hint.first.click()
        pg.wait_for_timeout(300)


def tab(pg, name, mobile=False):
    pg.locator('button.dp-nav-btn' if mobile else 'button.dp-tab', has_text=name).first.click()
    pg.wait_for_timeout(1000)


def next_month(pg):
    """Monat, in dem in 10 Tagen ist (so ist er immer gut gefüllt)."""
    today = dt.date.today()
    if (today + dt.timedelta(days=10)).month != today.month:
        pg.locator('button[aria-label="Nächster Monat"]').first.click()
        pg.wait_for_timeout(1000)


def snap(pg):
    pg.evaluate('() => document.activeElement && document.activeElement.blur()')
    pg.mouse.move(0, 0)
    pg.wait_for_timeout(500)
    return pg.screenshot()


def frame(browser, name, title, sub, shots, kind='desk'):
    """Setzt Aufnahmen (PNG) mit Überschrift auf ein Bild von 1600 x 1000."""
    css = {'desk': 'img{width:1280px;border-radius:14px}',
           'phone': 'img{height:796px;border-radius:38px;border:7px solid #10202c}',
           'paper': 'img{height:780px;border-radius:3px}'}[kind]
    pics = ''.join(f'<img src="data:image/png;base64,{base64.b64encode(s).decode()}">' for s in shots)
    pg = browser.new_page(viewport={'width': 1600, 'height': 1000})
    pg.set_content(f"""<style>
      *{{box-sizing:border-box}} body{{margin:0;height:1000px;overflow:hidden;text-align:center;color:#fff;
        background:radial-gradient(1200px 700px at 50% 0,#1a86bf 0,transparent 70%),linear-gradient(180deg,#00679e,#003a5a)}}
      h1{{font:400 46px/1.1 {SERIF};margin:36px 0 8px}} p{{font:400 21px/1.3 Inter,'Noto Sans',sans-serif;margin:0 0 30px;color:#d5e8f4}}
      .r{{display:flex;justify-content:center;gap:56px}} {css} img{{box-shadow:0 0 0 1px rgba(255,255,255,.3),0 26px 60px rgba(0,20,35,.45)}}
      </style><h1>{title}</h1><p>{sub}</p><div class="r">{pics}</div>""")
    pg.wait_for_timeout(400)
    pg.screenshot(path=str(OUT / name))
    pg.close()
    print('gespeichert:', OUT / name)


with sync_playwright() as p:
    # Deutsches Datumsformat in Datumsfeldern: Chromium richtet sich nach der Sprache des Prozesses
    browser = p.chromium.launch(executable_path=CHROME, args=['--no-sandbox', '--lang=de-DE'],
                                env={**os.environ, 'LANG': 'de_DE.UTF-8', 'LANGUAGE': 'de', 'LC_ALL': 'de_DE.UTF-8'})
    lead = login(browser, ADMIN, **DESK)

    # 1 Kalender
    open_app(lead)
    next_month(lead)
    frame(browser, '1-kalender.png', 'Alle Dienste auf einen Blick',
          'Technik, Musik, Ordner und mehr – ein gemeinsamer Plan, direkt in Nextcloud', [snap(lead)])

    # kleine Vorschau für die Übersicht im App Store
    small = browser.new_page(viewport={'width': 640, 'height': 400})
    small.set_content('<body style="margin:0"><img style="width:640px;display:block" src="data:image/png;base64,'
                      + base64.b64encode((OUT / '1-kalender.png').read_bytes()).decode() + '">')
    small.wait_for_timeout(300)
    small.screenshot(path=str(OUT / '1-kalender-small.png'))
    small.close()

    # 2 Plan-Übersicht: Wochen × Personen
    tab(lead, 'Mehr')
    lead.get_by_role('button', name='Übersicht', exact=True).click()
    lead.wait_for_timeout(1500)
    lead.get_by_text('Wochen × Personen', exact=True).click()
    lead.wait_for_timeout(1000)
    lead.get_by_text('Wochen × Personen', exact=True).evaluate("e => e.scrollIntoView({block: 'start'})")
    frame(browser, '2-fair-verteilt.png', 'Fair verteilt – auf Knopfdruck',
          'Die App schlägt den Plan vor und achtet auf Abwesenheiten, Abstände und feste Partner', [snap(lead)])
    lead.keyboard.press('Escape')

    # 3 Handy: Meine Dienste, Liste, Kalender dunkel
    ph = login(browser, MEMBER, **PHONE)
    open_app(ph, 'app')
    tab(ph, 'Meine', True)
    mine = snap(ph)
    tab(ph, 'Liste', True)
    lst = snap(ph)
    ph.context.close()
    ph = login(browser, MEMBER, color_scheme='dark', **PHONE)
    open_app(ph, 'app')
    tab(ph, 'Kalender', True)
    next_month(ph)
    dark = snap(ph)
    ph.context.close()
    frame(browser, '3-handy.png', 'Wie eine App auf dem Handy',
          'Installierbar, auch offline, mit Erinnerungen – hell oder dunkel', [mine, lst, dark], 'phone')

    # 4 Tauschen
    pm = login(browser, MEMBER, **DESK)
    open_app(pm)
    tab(pm, 'Meine')
    pm.locator('button', has_text='Tauschen').first.click()
    pm.wait_for_timeout(1500)
    frame(browser, '4-tauschen.png', 'Keine Zeit? Einfach tauschen',
          'Jemanden fragen, tauschen oder abgeben – die App zeigt, wer kann', [snap(pm)])
    pm.context.close()

    # 5 Dienste einrichten
    tab(lead, 'Mehr')
    lead.locator('button', has_text=re.compile(r'^\s*Dienste\s*$')).first.click()
    lead.wait_for_timeout(1000)
    frame(browser, '5-dienste.png', 'Für jedes Team passend',
          'Eigene Plätze, Mitglieder und Regeln je Dienst – auch für Personen ohne Nextcloud-Konto', [snap(lead)])

    # 6 Druck: Monatskalender
    first = (dt.date.today() + dt.timedelta(days=10)).replace(day=1)
    last = (first + dt.timedelta(days=32)).replace(day=1) - dt.timedelta(days=1)
    lead.set_viewport_size({'width': 1500, 'height': 1100})
    lead.goto(f'{APP}print?layout=calendar&from={first}&to={last}&orient=landscape&mark=0')
    lead.wait_for_load_state('networkidle')
    lead.wait_for_timeout(1500)
    paper = lead.locator('.dp-sheet-paper').first.screenshot()
    frame(browser, '6-drucken.png', 'Zum Aushängen und Mitnehmen',
          'Als Tabelle, Kalender oder je Person – drucken oder als PDF speichern', [paper], 'paper')
    browser.close()

info = ROOT / 'appinfo' / 'info.xml'
text = info.read_text()
version = re.search(r'<version>(.*?)</version>', text).group(1)
(OUT / 'version.txt').write_text(version + '\n')
new = re.sub(r'(raw\.githubusercontent\.com/[^/]+/[^/]+/)[^/]+(/screenshots/)', lambda m: f'{m[1]}v{version}{m[2]}', text)
if new != text:
    info.write_text(new)
    print(f'info.xml: Bild-Adressen auf v{version} gesetzt')
