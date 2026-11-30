#!/usr/bin/env python3
"""Erstellt die Screenshots für den App Store aus einer Test-Nextcloud mit den Daten aus seed.py.

Aufruf: shoot.py <Basis-URL> <Admin-Passwort> <Zielordner> [Chrome-Pfad]
"""
import datetime as dt
import os
import re
import sys
from playwright.sync_api import sync_playwright

BASE, ADMIN_PW, OUT = sys.argv[1].rstrip('/'), sys.argv[2], sys.argv[3]
CHROME = sys.argv[4] if len(sys.argv) > 4 else None
MEMBER, MEMBER_PW = 'anna', 'Test-Nutzer-2026!'
os.makedirs(OUT, exist_ok=True)


def login(browser, user, pw, mobile=False):
    ctx = browser.new_context(
        viewport={'width': 390, 'height': 844} if mobile else {'width': 1440, 'height': 900},
        device_scale_factor=2 if mobile else 1, is_mobile=mobile, has_touch=mobile,
        locale='de-DE', timezone_id='Europe/Berlin')
    pg = ctx.new_page()
    pg.goto(BASE + '/index.php/login')
    pg.fill('#user', user)
    pg.fill('#password', pw)
    pg.keyboard.press('Enter')
    pg.wait_for_load_state('networkidle')
    pg.goto(BASE + '/index.php/apps/dienstplan/')
    pg.wait_for_load_state('networkidle')
    pg.wait_for_timeout(1500)
    hint = pg.locator('button[aria-label="Hinweis ausblenden"]')  # Installations-Hinweis
    if hint.count():
        hint.first.click()
        pg.wait_for_timeout(300)
    return pg


def tab(pg, name):
    pg.locator('button.dp-tab', has_text=name).first.click()
    pg.wait_for_timeout(1200)


def shot(pg, name):
    path = os.path.join(OUT, name)
    pg.screenshot(path=path)
    print('gespeichert:', path)


with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=CHROME, args=['--no-sandbox', '--lang=de-DE'])

    # 1 Kalender: Monat, in dem in 10 Tagen ist (so ist er immer gut gefüllt)
    pg = login(browser, 'admin', ADMIN_PW)
    today = dt.date.today()
    if (today + dt.timedelta(days=10)).month != today.month:
        pg.locator('button[aria-label="Nächster Monat"]').click()
        pg.wait_for_timeout(1200)
    shot(pg, '01-kalender.png')

    # 2 Liste, aufgeklappt, mit vollen Namen
    tab(pg, 'Liste')
    for label in ('Alle aufklappen', 'Namen: Kürzel'):
        b = pg.locator('button', has_text=label)
        if b.count():
            b.first.click()
            pg.wait_for_timeout(500)
    shot(pg, '02-liste.png')

    # 3 Plan-Übersicht: Wochen × Personen
    tab(pg, 'Mehr')
    pg.get_by_role('button', name='Übersicht', exact=True).click()
    pg.wait_for_timeout(1500)
    pg.get_by_text('Wochen × Personen', exact=True).click()
    pg.wait_for_timeout(1200)
    shot(pg, '03-plan-uebersicht.png')
    pg.keyboard.press('Escape')
    pg.wait_for_timeout(500)

    # 4 Dienst-Einstellungen
    tab(pg, 'Mehr')
    pg.locator('button', has_text=re.compile(r'^\s*Dienste\s*$')).first.click()
    pg.wait_for_timeout(1200)
    shot(pg, '04-dienste.png')

    # 5 Mitglieder-Sicht: Meine Dienste
    pm = login(browser, MEMBER, MEMBER_PW)
    tab(pm, 'Meine')
    shot(pm, '05-meine-dienste.png')

    # 6 Handy (installierbare App): Liste
    ph = login(browser, MEMBER, MEMBER_PW, mobile=True)
    ph.locator('button.dp-nav-btn', has_text='Liste').first.click()
    ph.wait_for_timeout(1200)
    shot(ph, '06-handy.png')

    browser.close()
