#!/usr/bin/env python3
"""Legt erfundene Testdaten für die Screenshots an (nur für eine leere Test-Nextcloud).

Aufruf: seed.py <Basis-URL> <Admin-Benutzer> <Admin-Passwort>
Alle Namen sind erfunden. Termine relativ zum heutigen Tag, damit die Bilder aktuell bleiben.
"""
import datetime as dt
import json
import sys
import urllib.parse
import urllib.request
import base64

BASE, ADMIN, PW = sys.argv[1].rstrip('/'), sys.argv[2], sys.argv[3]
AUTH = 'Basic ' + base64.b64encode(f'{ADMIN}:{PW}'.encode()).decode()
APP = BASE + '/index.php/apps/dienstplan/api'


def call(method, url, data=None, form=False):
    headers = {'Authorization': AUTH, 'OCS-APIRequest': 'true', 'Accept': 'application/json'}
    body = None
    if data is not None:
        if form:
            body = urllib.parse.urlencode(data, doseq=True).encode()
            headers['Content-Type'] = 'application/x-www-form-urlencoded'
        else:
            body = json.dumps(data).encode()
            headers['Content-Type'] = 'application/json'
    req = urllib.request.Request(url, data=body, method=method, headers=headers)
    try:
        with urllib.request.urlopen(req) as r:
            txt = r.read().decode()
    except urllib.error.HTTPError as e:
        txt = e.read().decode()
        if e.code >= 400 and 'already exists' not in txt:
            raise SystemExit(f'{method} {url} -> {e.code}: {txt[:300]}')
    try:
        return json.loads(txt)
    except ValueError:
        return txt


OCS = BASE + '/ocs/v2.php/cloud'
# Gesamtverantwortliche (der Admin) bekommt einen erfundenen Anzeigenamen
call('PUT', f'{OCS}/users/{ADMIN}', {'key': 'displayname', 'value': 'Miriam Hofmann'}, form=True)

PEOPLE = {
    'anna': 'Anna Berger', 'ben': 'Ben Krüger', 'clara': 'Clara Vogt', 'david': 'David Lenz',
    'emma': 'Emma Roth', 'felix': 'Felix Brandt', 'greta': 'Greta Haas', 'jonas': 'Jonas Weber',
    'lea': 'Lea Schulz', 'paul': 'Paul Neumann', 'sara': 'Sara Winter', 'tim': 'Tim Fischer',
    'nora': 'Nora Keller', 'max': 'Max Schuster', 'ida': 'Ida Lorenz', 'karl': 'Karl Busch',
    'lukas': 'Lukas Arndt', 'marie': 'Marie Sommer', 'julia': 'Julia Stein', 'simon': 'Simon Graf', 'eva': 'Eva Lang',
}
for uid, name in PEOPLE.items():
    call('POST', f'{OCS}/users', {'userid': uid, 'password': 'Test-Nutzer-2026!', 'displayName': name}, form=True)

# jede Person in einem Dienst – so sieht man in der Übersicht die gleichmäßige Verteilung
SERVICES = [
    ('Tontechnik', '#2f80c8', ['Mischpult', 'Aufnahme'], ['anna', 'ben', 'david', 'jonas', 'tim', 'felix'], []),
    ('Musik', '#8e44ad', ['Dirigent', 'Klavier'], ['clara', 'emma', 'greta', 'sara', 'ida', 'lukas'], ['clara']),
    ('Ordnerdienst', '#2e9d63', ['Eingang', 'Parkplatz'], ['lea', 'paul', 'nora', 'max', 'karl', 'marie'], []),
    ('Kinderstunde', '#d9822b', ['Leitung', 'Hilfe'], ['julia', 'simon', 'eva'], []),
]
ids = []
for name, color, pos, members, managers in SERVICES:
    sid = call('POST', APP + '/services', {'name': name, 'color': color, 'positions': pos, 'managers': managers})['id']
    ids.append(sid)
    for i, uid in enumerate(members):
        call('POST', APP + '/members', {'serviceId': sid, 'uid': uid, 'experienced': i < 5, 'active': True})

today = dt.date.today()
monday = today - dt.timedelta(days=today.weekday())
start = monday.isoformat()
until = (monday + dt.timedelta(weeks=16)).isoformat()
def series(title, weekday, begin, end, color, services, **extra):
    call('POST', APP + '/series', {'title': title, 'weekday': weekday, 'start': begin, 'end': end, 'from': start,
                                   'until': until, 'color': color, 'services': services, **extra})


series('Gottesdienst', 7, '10:00', '11:30', '#2f80c8', ids[:3])
series('Kinderstunde', 7, '10:15', '11:15', '#d9822b', [ids[3]])
series('Bibelstunde', 3, '19:00', '20:30', '#2f80c8', [ids[0], ids[2]])
series('Chorprobe', 5, '19:30', '21:00', '#8e44ad', [ids[1]])
series('Jugendabend', 6, '18:00', '20:00', '#2e9d63', [ids[0], ids[2]], interval=2)
series('Seniorenkreis', 2, '15:00', '16:30', '#8e44ad', [ids[1]], interval=2)

# Abwesenheit einer Person (zeigt die Berücksichtigung im Plan)
absent_from = (monday + dt.timedelta(weeks=2)).isoformat()
absent_to = (monday + dt.timedelta(weeks=2, days=6)).isoformat()
call('POST', APP + '/absences', {'uid': 'ben', 'from': absent_from, 'to': absent_to, 'note': 'Urlaub'})

frm, to = today.isoformat(), (today + dt.timedelta(days=92)).isoformat()
r = call('POST', APP + '/plan/propose', {'from': frm, 'to': to, 'services': ids})
print('Vorschlag:', str(r)[:200])
# die ersten neun Wochen freigeben, der Rest bleibt Entwurf
pub_to = (monday + dt.timedelta(weeks=9, days=-1)).isoformat()
print('Freigabe:', call('POST', APP + '/plan/publish', {'from': frm, 'to': pub_to, 'services': ids}))
# keine Leiste „… wissen noch nichts von Änderungen“ auf den Bildern
call('POST', APP + '/changes', {'send': False})
