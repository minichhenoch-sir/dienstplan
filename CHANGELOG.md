# Änderungen

## 1.13.0 – 2026-12-31
- **Überschneidungen:** Wäre jemand dran, hat aber zur selben Zeit einen anderen Dienst, tauscht die App beim Vorschlag mit dem Nächsten, der kann. Die Übersicht listet alle Fälle auf. Jeder Tausch lässt sich zurücknehmen oder von Hand ändern. Von Hand Gesetztes und Freigegebenes ändert die App nicht, sie fragt nach. Steht jemand zur selben Zeit doppelt im Plan, gibt es jetzt einen Hinweis.
- **Reserveliste je Dienst:** Gibt jemand seinen Dienst ab, wird der Erste auf der Liste gefragt, der kann, bei einer Absage der Nächste. Eingetragen wird erst nach der Zusage. Für Personen ohne Zugang tragen Verantwortliche die Antwort unter „Anfragen“ ein. Kann niemand von der Reserve, sehen es wie bisher alle Passenden.
- **„… kann nicht“ für andere:** Verantwortliche können einen freigegebenen Dienst im Namen der Person abgeben (Platz antippen).
- **Gleichmäßiger verteilt:** Bei Regeln wie „A nur zusammen mit B“ kamen manche viel öfter dran als andere. Das ist behoben, auch bei Diensten mit verschiedenen Plätzen und fester Reihenfolge. Wer in mehreren Diensten dient, kommt beim gleichmäßigen Verteilen in jedem davon etwas seltener dran.
- **„Wie oft ist jeder dran?“:** Die Übersicht zeigt je Platz die kleinste und größte Zahl und warnt, wenn es ungleich ist oder zu wenige Leute da sind. Vor dem Freigeben steht es noch einmal da.
- **Export zum Lesen und Einlesen:** Die Datei enthält jetzt jede Einteilung mit Namen, Herkunft (von Hand, Reihenfolge, Ersatz, Tausch, Reserve …) und Grund. Eine andere Nextcloud kann sie weiterhin einlesen. Auf Wunsch ohne Passwörter und SMS-Zugänge. Bei Einteilungen von früher steht nur, was noch bekannt ist.

## 1.12.0 – 2026-12-30
- **Feste Reihenfolge, die weitergeht:** Die Mitglieder kommen immer in derselben Reihenfolge dran (Anna, Ben, Clara, wieder Anna …), auch im nächsten Zeitraum. Kann jemand nicht, wird abgegeben, getauscht oder von Hand geändert, springt Ersatz ein und die Reihenfolge bleibt. Beim Termin steht dann, wer eigentlich dran wäre. Ersatz ist möglichst jemand, der nicht gerade erst dran war oder gleich wieder dran ist.
- **Einstellbar beim Dienst und beim Erstellen des Plans:** „feste Reihenfolge“ oder „gleichmäßig verteilen“. Neue Dienste beginnen mit der festen Reihenfolge, vorhandene behalten ihre Einstellung. Der bisherige „feste Turnus“ ist jetzt die feste Reihenfolge.
- **„Ganze Woche“ heißt jetzt: gleiche Person bei allen Terminen der Woche,** bei denen der Dienst gebraucht wird. Sie steht bei jedem einzelnen Termin, es gibt keinen durchgezogenen Balken mehr. Einstellbar beim einzelnen und beim regelmäßigen Termin, auch nur für einzelne Dienste.
- **Vorhandene Wochen-Einträge ziehen beim Update um:** Person, Freigabe, Hinweis und offene Tauschanfragen kommen in die Termine dieser Woche. Braucht dort kein Termin den Dienst, wird er bei allen Terminen der Woche ergänzt. Bereits Eingeteilte werden nicht ersetzt; passt jemand nicht hinein oder hat die Woche keine Termine, bleibt der Eintrag am Montag stehen.
- **Behoben: Ein gelöschter Dienst stand weiter als Termin im Kalender** („Kein Dienst zugeordnet“), wenn er eigene Wochen-Einträge hatte. Diese leeren Einträge verschwinden beim Update und entstehen nicht mehr neu.
- **Fenster „Dienst bearbeiten“:** Je Platz steht alles in einer Zeile – Name, Personenzahl, Farbe, Vorrang und ×, auch am Handy.
- **Reihen direkt am Termin löschen:** Beim Löschen eines regelmäßigen Termins stehen zur Wahl: nur dieser Termin, dieser und alle folgenden oder die ganze Reihe. Vergangene Termine bleiben.

## 1.11.0 – 2026-12-30
- **Mehrere Dienste gleichzeitig – jetzt auch einzelne Plätze** (Mehr → Dienste): Zur Wahl stehen neben ganzen Diensten auch ihre Plätze, z. B. „Technik · Aufnahme“ + „Schlüsseldienst“ oder zwei Plätze im selben Dienst („Ton“ + „Aufnahme“). Bisher Erlaubtes bleibt erhalten.
- **Je Paar einstellbar, wann:** „nur wenn es eng wird“ (die App nimmt bevorzugt andere) oder „möglichst immer zusammen“ (dieselbe Person macht nach Möglichkeit beides).
- **Umzug auf eine andere Nextcloud** (Mehr → Einstellungen, nur für Nextcloud-Admins): „Alles exportieren“ schreibt den ganzen Dienstplan in eine Datei, „Datei einlesen“ übernimmt sie auf der anderen Nextcloud. Konten werden dort zugeordnet; wer keines hat, kommt als Person ohne Konto mit. Fehlende Gruppen werden durch ihre Mitglieder ersetzt. Die App zählt nach, ob alles angekommen ist, und ändert sonst nichts.
- Wer an einem Termin zwei Plätze im selben Dienst hat, bekommt dafür einen Eintrag im eigenen Kalender.

## 1.10.2 – 2026-12-29
- **Behoben: Wochendienst landete nicht in den vorhandenen Terminen.** Wird ein Dienst im Zeitraum bei keinem Termin gebraucht, legte der Knopf in der Übersicht nur eigene Wochen-Einträge (Mo–So) an. Jetzt heißt er „In vorhandene Termine einteilen …“: Regelmäßige und einzelne Termine auswählen, der Dienst wird dort aufgenommen und gleich eingeteilt, bei Wochendiensten mit derselben Besetzung für die ganze Woche. Eigene Wochen-Einträge gibt es weiterhin über einen zweiten Knopf.
- Steht ein Dienst schon in eigenen Wochen-Einträgen, bietet die Übersicht den Umzug in die vorhandenen Termine an und entfernt die Wochen-Einträge dabei auf Wunsch (freigegebene bleiben stehen).

## 1.10.1 – 2026-12-29
- **Behoben: „Mehrere Dienste gleichzeitig“** bot auch Dienste an, die sich gar nicht kombinieren lassen (z. B. „Ordner“ mit „Ordner“). Zur Wahl stehen jetzt nur noch verschiedene, noch nicht erlaubte Dienste mit mindestens einer gemeinsamen Person; darunter steht, welche fehlen und warum.

## 1.10.0 – 2026-12-29
- **Fortschritt beim „Vorschlag erstellen“:** Ein Fenster zeigt mit Balken und Prozent, welche Woche gerade berechnet wird und wie lange es noch etwa dauert. Mit „Stoppen“ lässt sich die Berechnung anhalten: Fertige Wochen bleiben, der Rest des Plans ist unverändert. Schließt man die Seite währenddessen, fragt der Browser nach.

## 1.9.1 – 2026-12-29
- **Behoben: Vorschlag brach ab, wenn ein Benutzername nur aus Ziffern besteht** (z. B. Mitgliedsnummern). Auch Kalenderabgleich, Tauschanfragen und das Bearbeiten solcher Personen gingen dann nicht.
- **Behoben: doppelte Termine.** Öffneten zwei Verantwortliche (oder zwei Geräte) den Plan gleichzeitig, konnten Termine einer Reihe zweimal entstehen. Schon vorhandene doppelte Termine bitte einmal löschen.
- **Behoben: Zwei Personen konnten denselben freien Dienst übernehmen,** wenn sie im selben Moment tippten – beide bekamen eine Zusage. Jetzt gilt der Schnellere, der andere bekommt einen Hinweis. Für vergangene Termine lassen sich Anfragen nicht mehr annehmen.
- **Behoben: Druck „Je Person“** fasste zwei Personen mit gleichem Namen zusammen.
- **Behoben:** Die Nextcloud-Suchleiste lag über großen Fenstern (z. B. „Übersicht“); am Handy blieb dort rechts ein Streifen frei. Ungültige Datumsangaben wie der 30. Februar werden abgelehnt.
- **Schneller bei vielen Personen:** Der Vorschlag rechnet bei großen Diensten rund fünfmal so schnell, mit demselben Ergebnis. Geprüft mit 1650 Personen, 12 Diensten und 2 Jahren.
- **Neue Bilder im App Store.** Sie werden jetzt mit jeder Version wirklich erneuert.

## 1.9.0 – 2026-12-28
- **Jemand kommt dazu oder hört auf:** Bei jedem Mitglied gibt es „Ab / bis“ (dabei ab, dabei bis). Ist der Plan schon verteilt, schlägt die App vor, wer mit wem wechselt – nur so viele Personen wie nötig, die Termine bleiben. Gespeichert wird erst mit „Übernehmen“. Auch beim Ausschalten und Entfernen einer Person wählbar. Wer neu dabei ist, muss frühere Dienste der anderen nicht nachholen.
- **Mehrere Dienste gleichzeitig** (Mehr → Dienste): Gesamtverantwortliche legen fest, welche Dienste eine Person am selben Termin zusammen übernehmen darf. Die App teilt zuerst andere ein.
- **Druckblatt „Wer dient?“ auf ein Blatt:** Zeilen und Schrift werden bei Bedarf kleiner, damit alles auf eine Seite passt (abschaltbar).
- **Spalte „Musikanten“:** Je Gruppe einstellbar. Diese Gruppen teilen sich im Druck eine Spalte, in der Zeile steht, welche dient.
- **Mit oder ohne Programm:** Je Termin und Gruppe ankreuzbar; im Druck mit (P) gekennzeichnet, auf Wunsch ohne.
- **Was steht auf dem Druckblatt?** Je regelmäßiger Veranstaltung einstellbar: drucken, nur wenn jemand dient, oder nicht – und nicht an Tagen mit einer anderen Veranstaltung (z. B. Jugend). Einzelne Termine lassen sich immer oder nie drucken.

## 1.8.1 – 2026-12-28
- **Behoben: Der Vorschlag für lange Zeiträume wurde nicht fertig.** Die App rechnete alles in einem Durchgang; auf langsameren Servern brach das ab, und der Plan blieb halb leer. Jetzt rechnet sie in Schritten von einigen Wochen, zeigt den Fortschritt in Prozent und versucht es nach einer Zeitüberschreitung mit kleineren Schritten noch einmal. Bricht ein Schritt trotzdem ab, bleibt für diese Wochen der bisherige Plan stehen.
- **Behoben: Platz für eine Person blieb leer.** Passte eine feste Gruppe nicht mehr auf ihren Platz (z. B. nachdem er von 2 auf 1 Person gestellt wurde), wurde niemand eingeteilt. Jetzt werden diese Personen einzeln eingeteilt. Findet sich für einen Platz sonst niemand, kommt auch jemand aus einer festen Gruppe allein dran.
- **Behoben:** Bei vielen Personen je Termin blieb selten ein Platz offen, obwohl alle hätten besetzt werden können.
- **Behoben:** Die Anzahl in der Frage „Neu einteilen“ zählte Termine nach den nächsten 6 Monaten nicht mit.
- **Behoben:** Wer sich als Verantwortlicher selbst für eine ganze Woche einteilte, bekam das für die übrigen Termine der Woche noch als offene Änderung angezeigt.
- Freigeben und Anlegen vieler Termine geht schneller. Auf einmal lassen sich höchstens 2 Jahre planen.

## 1.8.0 – 2026-12-27
- **Druckblatt „Wer dient?“ zweimal auf A4:** Mit „2× auf A4“ steht der Plan zweimal untereinander auf einem Blatt, zum Durchschneiden. Die Zeilen werden dafür bei Bedarf enger und die Schrift kleiner; ist er zu lang, sagt die App das und druckt ihn einmal.
- **Nur eine Gruppe:** z. B. ein Blatt nur mit den Terminen des Chors, mit Hinweis, wer noch dient – zum Mitnehmen für alle ohne Nextcloud.
- **Uhrzeit** neben dem Datum (abschaltbar), deutliche Linie zwischen den Monaten.

## 1.7.0 – 2026-12-27
- **Mehrere Personen pro Platz:** In den Einstellungen eines Dienstes steht bei jedem Platz die Personenzahl (z. B. „Ordner“ 3). In Karte, Kalender, Druck und Nextcloud-Kalender stehen die Namen in einer Zeile. Die Zahl lässt sich jederzeit ändern, bestehende Einteilungen bleiben.
- **Feste Gruppen** (Mehr → Dienste → Feste Gruppen): Personen, die immer zusammen eingeteilt werden, wahlweise für einen bestimmten Platz. Kann jemand nicht, sucht die App nur für diese Person Ersatz.
- **„Wer dient?“ drucken:** eigenes, schlichtes Blatt im Hochformat (A4 oder A5): Datum, Veranstaltung und je Gruppe eine Spalte mit X, auf Wunsch mit Namen. Texte wie „Samaritergruppe zu Besuch“ stehen quer in der Zeile, reine Hinweiszeilen über die ganze Breite. Zeitraum wählbar, Überschrift vor dem Drucken änderbar.
- **Standard- und Sonderveranstaltungen:** je Reihe und je Termin einstellbar. Unter „Wer dient?“ stehen Standardveranstaltungen oben, Sonderveranstaltungen eingeklappt darunter. Vorgabe: Reihen sind Standard, Einzeltermine Sonder.
- **„Wer dient?“:** Veranstaltungen lassen sich dort direkt anlegen, bearbeiten, löschen und mit einem Text versehen. Einzeltermine brauchen dafür keinen Dienst mehr.
- **Behoben:** Wurde in den Dienst-Einstellungen ein Platz entfernt, der nicht der letzte war, rutschten die Einteilungen auf den falschen Platz.
- **Behoben:** Unter kurzen Druckblättern wurde beim Drucken mit Hintergrundgrafiken der farbige Nextcloud-Hintergrund mitgedruckt.

## 1.6.0 – 2026-12-25
- **Person hört auf:** Beim Entfernen aus einem Dienst und beim Ausschalten von „aktiv“ fragt die App, ob die künftigen Plätze der Person frei werden sollen oder die Einteilung bleibt. Frei gewordene Plätze stehen als „offen“ im Plan; die Person erfährt davon wie bei jeder Änderung erst auf Knopfdruck.
- **Gelöschte Nextcloud-Konten:** Wird ein Konto gelöscht, werden seine künftigen Plätze frei, es verschwindet aus Diensten und Gruppen, und die Verantwortlichen bekommen eine Nachricht mit den freien Plätzen. Vergangene Dienste bleiben stehen.

## 1.5.1 – 2026-12-25
- **Behoben: Fehlgeschlagene E-Mails blieben unbemerkt.** Nach „Senden“ bzw. „Freigeben und benachrichtigen“ nennt die App jetzt, bei wem die E-Mail nicht verschickt werden konnte. Hat die Person kein Nextcloud-Konto und kein Push (hat also gar nichts erfahren), bleibt ihre Änderung in der Leiste offen, und Erinnerungen werden erneut versucht.
- **Behoben:** Wurde ein abgegebener Dienst mit „Alles neu einteilen“ neu vergeben, stand er weiter als „Ersatz gesucht“ da.

## 1.5.0 – 2026-12-25
- **Abmeldung trotz Einteilung:** Trägt jemand „kann nicht“ für eine Zeit ein, in der er schon eingeteilt ist, bekommen die Verantwortlichen dieses Dienstes sofort eine Nachricht (Nextcloud, E-Mail und Push nach ihren Einstellungen) – eine je Abmeldung, mit allen betroffenen Diensten. Bisher stand nur eine Warnung an der Karte.

## 1.4.1 – 2026-12-25
- **Behoben: Ändern einer Reihe löschte Einträge.** Wurde ein regelmäßiger Termin unter „Termine“ geändert (auch nur die Farbe), gingen bei noch nicht freigegebenen Terminen Einteilung, Hinweis und „Wer dient?“ verloren. Jetzt bleiben sie erhalten.
- **Behoben:** Gelöschte Termine einer Reihe entstanden neu, wenn man danach „Dieser und alle folgenden“ bzw. „Alle Termine der Reihe“ änderte.
- Passen schon freigegebene Termine nach einer Änderung nicht mehr zur Reihe (z. B. früheres Ende), weist die App darauf hin.

## 1.4.0 – 2026-12-25
- **Einstellbar, wer „Wer dient?“ eintragen darf** (Mehr → Wer dient? → „Wer darf das eintragen?“): neben den Gesamtverantwortlichen auf Wunsch die Dirigenten (nur für ihre eigene Gruppe), die Verantwortlichen der Dienste und einzelne Personen. Dirigenten sehen dafür auch Termine, deren Plan noch nicht freigegeben ist – ohne die Einteilung. Ist dadurch jemand doppelt eingeteilt, bekommen die Verantwortlichen des Dienstes eine Nextcloud-Benachrichtigung (ohne Mail).
- **„Testnachricht an mich“** prüft für Admins jetzt auch, ob Absenderadresse, Postausgang und angemeldetes Konto zusammenpassen (z. B. bei gmail.com oder ik.me).

## 1.3.0 – 2026-12-25
- **Benachrichtigungen auf Knopfdruck statt bei jeder Änderung.** Umbesetzen, Verschieben, Absagen und Löschen verschicken nichts mehr von selbst. Oben erscheint für Verantwortliche eine Leiste „… Personen wissen noch nichts von Änderungen am Plan“ → „Ansehen und senden“. Jede Person bekommt **eine** Nachricht mit dem Endstand (hin und zurück geändert = keine Nachricht), wahlweise mit eigenem Text; einzelne Personen lassen sich abwählen, oder man erledigt es ohne Nachricht. Beim Freigeben wählt man „Freigeben und benachrichtigen“ oder „Nur freigeben“. Erinnerungen, Tauschanfragen und „Ersatz gesucht“ kommen weiter automatisch.
- **Abgesagte Termine verschwinden aus den Nextcloud-Kalendern** (Teamkalender und gemeinsamer Kalender). Bisher schrieb die App sie als „abgesagt“ immer wieder hinein, auch wenn man sie dort löschte. Im Dienstplan stehen sie als schmale Zeile mit „Findet doch statt“ und „Löschen“; in der Liste lassen sie sich ausblenden.
- **Termine einer Reihe lassen sich löschen** (bisher nur absagen) – sie entstehen nicht neu. Beim Löschen einer Reihe kann man auch die schon freigegebenen künftigen Termine entfernen.
- **„Wer dient?“** (Mehr → Wer dient?): Gruppen wie Chor, Kinderchor, Posaunen oder Kinderstunde mit Dirigenten bzw. Leitung und auf Wunsch Mitgliedern. In einer Liste aller kommenden Gottesdienste tippt man die Gruppe nur an, bei mehreren Dirigenten wahlweise einen; auch einzelne Personen gehen. Dirigenten – je Gruppe einstellbar auch die Mitglieder – werden zu dieser Zeit für keinen anderen Dienst eingeteilt. Wer schon eingeteilt ist, wird gemeldet und auf Wunsch automatisch ersetzt. Steht auf der Karte, im Kalender, im Druck und unter „Meine“.
- **Übersichtlicher:** „Mehr“ öffnet am Handy eine Auswahl mit Erklärung statt vieler Reiter; Termin-Dialog kürzer (Farbe und „ganze Woche“ unter „Weitere Optionen“).
- **Mails:** als automatische Nachricht gekennzeichnet; „Testnachricht an mich“ zeigt Admins Absender und ob SPF und DMARC im DNS eingetragen sind (häufigster Grund für Spam).
- **Behoben:** Gelöschter Einzeltermin oder aus einem Termin entfernter Dienst – die Eingeteilten erfuhren nichts davon. Abgesagter Entwurf erschien nach einer Änderung der Reihe wieder. Neue Uhrzeit einer Reihe legte neben schon freigegebenen Terminen doppelte an; jetzt ziehen diese mit um. Offene Tauschanfragen zu abgesagten Terminen blieben offen. Erinnerungen an Wochendienste kamen um Mitternacht, jetzt um 8 Uhr. Schnittstelle: eine Termin-Änderung ohne Angabe „scope“ änderte die ganze Reihe.

## 1.2.0 – 2026-12-09
- **Dienstplan-Zugang für Personen ohne Nextcloud-Konto.** Verantwortliche geben einer Person ohne Konto unter Dienste → Mitglieder → „Bearbeiten“ einen Benutzernamen und schicken eine **Einladung** (per E-Mail und/oder SMS, oder den Link selbst weitergeben). Über den Link legt die Person ihr Passwort selbst fest (gilt 14 Tage, nur einmal). Danach meldet sie sich auf der **festen Anmeldeseite** des Dienstplans (`/apps/dienstplan/zugang`) mit Benutzername und Passwort an, auf Wunsch „angemeldet bleiben“ (90 Tage). Sie kommt **nur in den Dienstplan**, nicht in die Nextcloud, und sieht ihn wie ein Mitglied: Plan ihrer Dienste, Meine Dienste, Abwesenheiten, Tauschen/Abgeben, Drucken, App installieren. E-Mail, Handynummer, Erinnerungen (auch SMS) und Push stellt sie selbst ein; unter Meine → „Mein Zugang“ ändert sie ihr Passwort oder meldet sich ab. Passwort vergessen → Verantwortliche schicken einen neuen Link. Verantwortliche können den Zugang sperren; neues Passwort oder Sperre meldet auf allen Geräten ab. Falsche Anmeldungen bremst Nextclouds Schutz gegen Passwort-Raten.
- **Push-Nachrichten aufs Handy** (Meine → Benachrichtigungen → „Push-Nachrichten auf diesem Gerät“) – für alle, mit und ohne Nextcloud-Konto, je Gerät einzuschalten, kostenlos. Es kommen alle Benachrichtigungen: Erinnerungen, neuer Plan, Änderungen, Tauschanfragen, „Ersatz gesucht“. Antippen öffnet die App. Auf iPhone/iPad nur in der installierten App (ab iOS 16.4). „Test-Push“ prüft es. Technik: Web Push mit eigenem Absender-Schlüssel, ohne fremde Dienste außer dem Push-Dienst des Browsers.
- **Eigener SMS-Dienst:** Neben seven.io, Twilio und Android-Handy lässt sich jeder SMS-Anbieter mit Web-Schnittstelle anbinden – Adresse, Methode, Kopfzeilen und Inhalt mit Platzhaltern `{nummer}`, `{nummer_ohne_plus}`, `{text}`, `{schluessel}`, optional Basic-Anmeldung und eine Erfolgsprüfung der Antwort.

## 1.1.0 – 2026-12-09
- **Erinnerung per SMS.** Ein Nextcloud-Admin richtet unter Mehr → Einstellungen → „SMS-Erinnerungen“ den Versand ein, wahlweise über einen **Anbieter** (seven.io oder Twilio, kostet je SMS) oder über ein **eigenes Android-Handy** mit der App „SMS Gateway for Android“ (lokal im eigenen Netz oder über deren Cloud; die SMS laufen über den Handyvertrag). Zugangsdaten werden als vertraulich gespeichert und nicht wieder angezeigt. „Test-SMS an mich“ prüft die Einrichtung.
- **Jede Person entscheidet selbst** (Meine → Benachrichtigungen → „Erinnerung per SMS“): wann (z. B. 1 Tag vorher, Vorgabe: keine SMS) und an welche Nummer; leer = Nummer aus dem Nextcloud-Profil. Eine SMS je Dienst, zusätzlich zu den bisherigen Erinnerungen. **Nachtruhe:** zwischen 21 und 8 Uhr wird keine SMS verschickt, sie kommt um 8 Uhr (außer der Dienst beginnt vorher).
- **Personen ohne Konto** können eine Handynummer bekommen (Bearbeiten in der Mitgliederliste); dann kommt 1 Tag vor jedem Dienst eine SMS. Per SMS gehen nur Erinnerungen, keine anderen Nachrichten.
- **Wochendienste im Kalender als „frei“:** Die ganztägigen Wochen-Einträge (Mo–So) stehen jetzt als „frei“ im Kalender. Vorher galt die Person die ganze Woche als beschäftigt (Besprechungsanfragen, ggf. Status „In einer Besprechung“). Dienste mit Uhrzeit bleiben „belegt“. Bestehende Einträge werden beim nächsten Abgleich angepasst.

## 1.0.1 – 2026-12-02
- **Autor** im App Store mit vollem Namen („Henoch Minich“ statt „H. Minich“). Funktion der App unverändert.

## 1.0.0 – 2026-12-02
- **Erste Veröffentlichung im Nextcloud App Store** (apps.nextcloud.com, App-ID `dienstplan`). Funktionsumfang wie 0.9.47.
- **Vorbereitung App Store:** info.xml mit englischem Namen, Kurztext und Beschreibung (Deutsch bleibt als Übersetzung), Lizenz als `AGPL-3.0-or-later` (Pflicht für Nextcloud über 30), Lizenztext `LICENSE`, `.gitignore`; Links zu Website, Fehlermeldungen und Repository (GitHub); sechs Screenshots (`screenshots/`), die ein GitHub-Ablauf bei jeder Änderung an der App neu aufnimmt (Test-Nextcloud mit erfundenen Daten, `tools/screenshots/`). Funktion der App unverändert.

## 0.9.47 – 2026-11-30
- **Farbe je Platz:** In den Dienst-Einstellungen hat jeder Platz eine eigene Farbe (z. B. Mischpult blau, Aufnahme grün). Ohne eigene Wahl leitet die App sie aus der Dienstfarbe ab (Platz 1 = Dienstfarbe, weitere Plätze mit verschobenem Farbton); „auto“ setzt eine eigene Farbe zurück. Die Platzfarbe erscheint in Karte, Kalender (Woche/Tag), Plan-Übersicht, „Wochen × Personen“, Balken der Mitglieder, Platz-Auswahl und im Druck (Spaltenkopf der Tabelle, Linie unter den Namen im Kalender, Marken in „Wochen“, „Je Person“).
- **Rhythmus je Dienst** (Dienste → Einstellungen → Rhythmus): kein fester Rhythmus (wie bisher faire Verteilung) · **„alle N Wochen“ als Ziel** · **„alle N Wochen“ fest** (früher wird niemand eingeteilt – passt niemand, bleibt der Platz offen) · **fester Turnus** (die Mitglieder kommen in einer festgelegten Reihenfolge dran, nach dem letzten wieder der erste; wer nicht kann, wird übersprungen). Bei „alle N Wochen“ gibt es unter Mitglieder je Person eine eigene Wochenzahl (leer = Vorgabe des Dienstes) und optional ein Startdatum (dann feste Wochen ab diesem Tag, sonst N Wochen nach dem letzten Dienst). Beim Turnus wird die Reihenfolge unter Mitglieder mit ▲▼ festgelegt. Beim Besetzen von Hand zeigt die Auswahl, wer laut festem Rhythmus nicht dran ist.
- **Druck in Turnus-Reihenfolge:** „Je Person“, „Wochen“ und „Für jede Person einzeln“ ordnen die Personen eines Turnus-Dienstes in der Turnus-Reihenfolge statt alphabetisch (übrige Personen danach alphabetisch).
- **Vorrang der Dienste:** hoch / normal / niedrig (nur Gesamtverantwortliche). „Vorschlag erstellen“ teilt Dienste mit höherem Vorrang zuerst ein – wer in mehreren Diensten zur selben Zeit infrage kommt, wird für den wichtigeren eingeteilt.
- **Vorrang der Plätze:** je Platz hoch / normal / niedrig. Der wichtigere Platz bekommt die am besten passende Person; fehlen Leute, wird er zuerst besetzt. Offen gelassen wird kein Platz, solange jemand passt.
- **Drucken – Dienst und Plätze gekoppelt** (Mehr → Drucken und oben in der Druckansicht): Dienst abwählen wählt seine Plätze ab, Dienst anwählen alle Plätze an; einen Platz eines abgewählten Dienstes anwählen wählt den Dienst (nur mit diesem Platz) wieder an; den letzten Platz abwählen wählt den Dienst ab. In der Druckansicht stehen die Plätze aller Dienste mit mehreren Plätzen da (abgewählte Dienste ohne Haken).

## 0.9.46 – 2026-11-27
- **Einzelne Plätze auswählen:** In der Plan-Übersicht (Planen → Übersicht) und beim Drucken (Mehr → Drucken und oben in der Druckansicht) lassen sich bei Diensten mit mehreren Plätzen einzelne Plätze wählen – z. B. bei Tontechnik nur „Aufnahme“ oder nur „Mischpult“. Kalender, Liste, „Wochen × Personen“, Zählungen und alle Druck-Ansichten zeigen dann nur diese Plätze; der Drucktitel nennt sie („Tontechnik (Aufnahme)“).
- **Kürzel mit Platz:** In „Wochen × Personen“ und im Druck „Wochen“ steht jetzt Dienst und Platz, z. B. „To Mi“ (Mischpult) und „To Au“ (Aufnahme) statt nur „To“; die Legende listet jeden Platz. Bei Diensten mit nur einem Platz bleibt es beim Dienst-Kürzel.

## 0.9.45 – 2026-11-27
- **Wochendienst – einen einzelnen Termin anders besetzen:** „Ändern“/„Besetzen“ bei einem Termin eines Wochendienstes (Einteilung je Woche) ändert jetzt nur diesen Termin; die übrigen Termine der Woche bleiben unverändert. Soll die ganze Woche wechseln, gibt es in der Auswahl den Haken „Für alle … Termine dieser Woche“ (die Vorschläge werden dann für alle Termine geprüft). Gilt auch für „Plätze tauschen“ und das Ziehen in der Plan-Übersicht: nur dieser Termin. Verantwortliche sehen bei abweichender Besetzung weiter den Hinweis „Andere Besetzung als an den übrigen Terminen dieser Woche“. Der Hinweis in der Karte heißt jetzt „Wochendienst (Einteilung je Woche)“.
- **Drucken hat einen eigenen Reiter unter Mehr → Drucken** (vorher unter „App“): Zeitraum, Dienste (mehrere), Ansicht, „Nur meine Dienste“, **„Eigene Dienste markieren“** (an/aus) und **„Für jede Person einzeln drucken“**.
- **Für jede Person einzeln drucken:** Die Druckansicht enthält den Plan einmal je eingeteilter Person (alphabetisch), jeweils mit „– für Name“ im Titel und ihren Diensten markiert; jede Person beginnt auf einer neuen Seite. Bei „Je Person“ steht jede Person auf eigenen Seiten. Beide Schalter gibt es auch oben in der Druckansicht; sie werden gemerkt.
- **Markierung im Druck** jetzt als gelber Textmarker (wird mitgedruckt) statt nur fett/unterstrichen – auch bei Wochen-Einträgen im Kalender.

## 0.9.44 – 2026-11-19
- **Liste und Tagesliste: Dienste auf-/zuklappen.** Jeder Dienst eines Termins hat einen Pfeil ▸/▾ (Antippen der Zeile genügt). Zugeklappt stehen die Eingeteilten direkt hinter dem Dienst, z. B. „▸ Tontechnik  JW · HF“ – als Kürzel (Initialen, bei gleichen Initialen etwas länger) oder ausgeschrieben. Umschalten per Doppelklick bzw. Doppeltipp auf die Namen oder oben mit „Namen: Kürzel/voll“; „Alle aufklappen/zuklappen“ stellt den Grundzustand um. Die Wahl wird gemerkt. Die eigene Einteilung steht als hervorgehobenes „Du“. Beim Öffnen eines Termins (Dialog) ist alles aufgeklappt.
- **Offene Plätze deutlich:** auch unter „Alle“ und im zugeklappten Zustand als orangefarbenes „offen“ bzw. „Ersatz gesucht“ – Antippen klappt den Dienst auf. Aufgeklappt ist ein offener Platz orange umrandet (vorher grau). Hinweise für Verantwortliche stehen zugeklappt als „⚠ Anzahl“.
- **Tag und Woche springen zum Termin:** Beim Öffnen eines Tages (oder einer Woche) scrollt der Kalender direkt zum ersten Termin bzw. zum hervorgehobenen Termin, statt bei 7 Uhr zu stehen. Ohne Termin am heutigen Tag zur aktuellen Uhrzeit.
- **Dienst-Einstellung „Plätze fest – nicht untereinander tauschen“** (Dienste → Einstellungen → Regeln): Bei solchen Diensten gibt es kein „Plätze tauschen“ (Knopf, Ziehen in der Karte und in der Plan-Übersicht); der Server lehnt es ebenfalls ab. Wer seinen Dienst tauscht, bekommt nur Dienste auf demselben Platz angeboten. Einteilen von Hand („Ändern“/„Besetzen“) bleibt möglich.

## 0.9.43 – 2026-11-18
- **Paket:** 0.9.41 und 0.9.42 ließen sich mit AppDrop nicht einspielen („Missing appinfo/info.xml“) – im ZIP fehlten die Ordner-Einträge. Inhalt wie 0.9.42.

## 0.9.42 – 2026-11-18
- **Termin anlegen: „Anlegen“ oder „Anlegen + Vorschlag“.** Mit Vorschlag wird nur dieser Termin gleich eingeteilt (andere Entwürfe bleiben unverändert), der Kalender springt zum Tag und hebt den Termin hervor. Unten erscheint eine Leiste mit der Einteilung und den Knöpfen „Zeigen“, „Ändern“ und „Freigeben“ – freigegeben wird nur dieser Termin.
- **Termine aus der Nextcloud-Kalender-App:** Wird im Teamkalender „Dienstplan – <Dienst>“ ein Termin angelegt, entsteht er im Dienstplan mit diesem Dienst; im gemeinsamen Kalender „Dienstplan“ ohne Dienst. Ein Einzeltermin bleibt als Eintrag stehen (nach dem Freigeben mit den Namen), eine Serie wird in einzelne Termine für 6 Monate aufgeteilt. Einstellung unter Mehr → Einstellungen: nur anlegen (Standard), gleich einteilen (Entwurf) oder einteilen und freigeben. Verschieben im Kalender verschiebt den Termin im Dienstplan, Löschen sagt ihn ab (Eingeteilte werden informiert) – auch bei Einträgen, die der Dienstplan selbst geschrieben hat. Anlegen darf dort nur, wer den Dienst verantwortet bzw. Gesamtverantwortliche.
- **Behoben:** „+ Neu → Einzelner Termin → Speichern“ (und andere Wechsel von einem Dialog in den nächsten) sprang im Browser zur vorherigen Seite (z. B. Nextcloud-Dashboard).

## 0.9.41 – 2026-11-17
- **Wochendienst – neue Termine in einer schon eingeteilten Woche:** Kommt in einer Woche, für die schon jemand eingeteilt ist, ein Termin dazu, nimmt „Vorschlag erstellen“ dieselbe Person (vorher wurde der neue Termin für sich eingeteilt und bekam oft jemand anderen). Gilt für Dienste „Einteilung je Woche“ und – bei Diensten je Termin – für einen Wochen-Eintrag (Mo–So) dieses Dienstes. Kann die Person am neuen Termin nicht (abgemeldet, Kalender belegt, anderer Dienst zur selben Zeit), wird wie bisher jemand anderes gesucht; die Übersicht zeigt dann „Andere Besetzung als an den übrigen Terminen dieser Woche“. Eine Woche zählt für die Fairness weiterhin nur einmal.
- **Personen ohne Nextcloud-Konto:** In „Dienste → Mitglieder“ gibt es „+ Person ohne Nextcloud-Konto“ (Name, E-Mail freiwillig). Sie werden wie alle anderen eingeteilt, stehen im Plan, im Druck und in den Teamkalendern. Benachrichtigungen und Erinnerungen bekommen sie per Mail, wenn eine Adresse hinterlegt ist. Die App selbst können sie nicht öffnen – Abwesenheiten, Abgeben und Tauschen tragen Verantwortliche für sie ein; als Tauschpartner werden sie nicht angeboten. Einmal angelegt, findet die Suche „Person direkt hinzufügen“ sie auch für weitere Dienste. Name und E-Mail lassen sich über „Bearbeiten“ ändern.

## 0.9.40 – 2026-11-09
- **Druck „Tabelle“ – Seitenumbrüche:** Auf jeder Seite stehen oben eine kleine Titelzeile „Dienstplan · Zeitraum“ (statt der großen Überschrift) und die Spaltenköpfe. Eine Zeile (Datum, Feiertag, Termin, Namen) wird nie mehr getrennt; der Feiertag steht in der Datumszelle. Eine Monatszeile steht nie allein unten auf der Seite. Eine Woche bleibt zusammen, außer das ließe eine große Lücke. Beim Drucken teilt die Seite die Tabelle selbst in Blätter mit eigenem Kopf und gleichen Spaltenbreiten – das klappt auch in Safari, wo sich Tabellenköpfe sonst nicht wiederholen. Ist die Tabelle breiter als das Blatt, wird die Schrift passend verkleinert (vorher wurde rechts abgeschnitten bzw. die ganze Seite verkleinert).
- Druck: PDFs mit Wochendiensten waren sehr groß und langsam (Schraffur „nicht gebraucht“) – im Druck jetzt eine graue Fläche.
- Druck „Kalender“: Geht ein Monat über zwei Seiten, steht der Monatsname auch auf der zweiten Seite; die Legende steht nie allein auf einer Seite.
- Druck „Je Person“: KW-Angaben werden umgebrochen statt abgeschnitten.
- **Dienste → Mitglieder:** „aktiv“ ausschalten nimmt alle Platz-Häkchen weg (beim Einschalten kommen die vorherigen Plätze zurück). Wird der letzte Platz abgewählt, schaltet sich „aktiv“ aus; ein Platz-Häkchen bei einer nicht aktiven Person schaltet sie wieder ein. Plätze, die über die Gruppe nicht freigegeben sind, sind deutlich ausgegraut und durchgestrichen.

## 0.9.39 – 2026-11-09
- Druck „Wochen“: Personen nach Diensten gruppiert (Reihenfolge der Dienste, farbige Zwischenzeile mit dem Dienstnamen), darin alphabetisch. Wer in mehreren Wochendiensten ist, steht beim ersten. Bei nur einem Dienst ohne Zwischenzeile.

## 0.9.38 – 2026-11-09
- Druck „Je Person“: Die Einträge liefen ohne Umbruch in die Nachbarspalte und überlagerten sich. Jetzt: Datum links, rechts Dienst/Platz und darunter der Termin, sauber umgebrochen.

## 0.9.37 – 2026-11-09
- Druck „Wochen“: zeigt nur noch Dienste mit Einteilung je Woche; einzelne Termine (Dienste je Termin) gehören in „Tabelle“/„Kalender“. Keine Zahlen mehr an den Marken – eine Woche zählt einmal; Σ = Wochen je Person. Ohne Wochendienst ein Hinweis.
- Druckansicht lässt sich wieder nach unten scrollen (Nextcloud hielt die Seite fest).
- Mehr Abstand zum Papierrand (A4 12 mm, A3 15 mm, A5 9 mm), bei „Je Person“ zusätzlich etwas mehr.

## 0.9.36 – 2026-11-09
- **Druck: Dienste auswählen** – oben in der Druckansicht Dienste an-/abwählen (mehrere möglich, wird gemerkt); aus der App wird ein Mehrfach-Filter übernommen. Titel zeigt die gewählten Dienste.
- **Querformat kommt jetzt im Druckdialog an:** Eine allgemeine Regel „A4 hoch“ im Stil konnte die gewählte Ausrichtung überstimmen – entfernt. (Chrome, Edge, Firefox und Safari ab 18.2 übernehmen Papier und Ausrichtung automatisch.)
- Druckansicht verbessert: Am Bildschirm wird das ganze Blatt verkleinert gezeigt (wie eine Vorschau, nichts mehr rechts abgeschnitten); Feiertage stehen in Tabelle und Kalender (rot), Ferien im Kalender als türkise Linie, mit Legende.

## 0.9.35 – 2026-11-09
- „Vorschlag erstellen“ fragt jetzt immer: „Nur Entwürfe neu einteilen“ oder „Alles neu einteilen“ (mit Anzahl) – auch wenn noch nichts freigegeben ist bzw. keine Entwürfe da sind.

## 0.9.34 – 2026-11-09
- **Neu einteilen auch für Freigegebenes:** Sind im Zeitraum schon freigegebene Termine, fragt „Vorschlag erstellen“: „Alles neu einteilen (Freigegebenes wird wieder Entwurf)“ oder „Nur Entwürfe“. Neu eingeteilt wird mit allen Abwesenheiten, Kalender-Terminen der Personen, anderen Diensten und Regeln. Die neu eingeteilten Termine sind danach Entwurf (aus den Kalendern genommen), bis du sie wieder freigibst – dann werden alle benachrichtigt. Vergangene Termine bleiben unverändert.

## 0.9.33 – 2026-11-09
- **Gemeinsamer Nextcloud-Kalender „Dienstplan“:** ein Eintrag je Termin statt einer je Dienst. Im Eintrag stehen alle Dienste mit Plätzen und Namen (z. B. „Tontechnik – Mischpult: …, Aufnahme: …“). Einschalten unter „Mehr → Einstellungen → Nextcloud-Kalender“ (Gesamtverantwortliche); dabei lassen sich die Teamkalender der einzelnen Dienste abschalten, damit nichts doppelt erscheint. Geteilt (nur lesen) mit allen Gruppen und Mitgliedern aller Dienste. Der persönliche Kalender jeder Person bleibt.

## 0.9.32 – 2026-11-09
- Plan-Übersicht: Unter „Dienste je Person“ steht jetzt eine Legende, welche Farbe zu welchem Dienst gehört.

## 0.9.31 – 2026-11-09
- Druckansicht „Kalender“: Namen liefen über den Rand in die Nachbartage (kein Umbruch) – jetzt bricht jede Zeile zwischen den Namen um. Wochentage ohne Termine im Monat sind schmal, die Tage mit Terminen entsprechend breiter. Wochen ganz ohne Termine sind niedriger. Offene Plätze orange.

## 0.9.30 – 2026-11-09
- Termin aus der Plan-Übersicht: Esc, ✕, Klick daneben und die Zurück-Taste (Browser/Handy) führen zurück zur Plan-Übersicht statt zu „Planen“. Aus „Person wählen“ geht es genauso zurück zum Termin.
- Allgemein: Die Zurück-Taste des Browsers/Handys schließt offene Dialoge, statt die Seite zu verlassen.

## 0.9.29 – 2026-11-09
- Plan-Übersicht: Ein Termin öffnet sich beim Antippen – egal ob auf Titel, Rand oder eine Person, am Rechner wie am Handy, im Kalender- und Listen-Reiter. Die Termin-Ansicht zeigt alle Plätze groß mit „Person wählen ›“, „⇅ Plätze tauschen“, Status (Entwurf/freigegeben), Hinweise und „Termin bearbeiten“; danach geht es zurück zur Übersicht. Ziehen zum Tauschen am Rechner bleibt.

## 0.9.28 – 2026-11-09
- Enthält alle Änderungen aus 0.9.27 (unten). 0.9.27 wurde mehrmals mit derselben Nummer neu gebaut – deshalb diese neue Nummer, damit das Update sicher eingespielt wird (inkl. Datenbank-Änderungen).

## 0.9.27 – 2026-11-09
- **Mehrere Nextcloud-Gruppen je Dienst**, bei jeder Gruppe ankreuzbar, welche Plätze ihre Mitglieder übernehmen (z. B. „Tontechnik“ → Mischpult + Aufnahme, „Jugend“ → nur Aufnahme). Wer in mehreren Gruppen ist, darf alle Plätze dieser Gruppen; je Person lässt es sich weiter einschränken. Teamkalender wird mit allen Gruppen geteilt. Die bisherige Gruppe wird übernommen.
- **Aufrück-Regeln je Dienst** (Dienst → Einstellungen → „Aufrücken“): „Wer auf [Aufnahme] war, ist beim nächsten Mal auf [Mischpult]“. Gilt für alle im Dienst; „nächstes Mal“ = nächster Termin des Dienstes, bei „je Woche“ die nächste Woche. Kann die Person dann nicht, wird normal eingeteilt; im Plan steht „Aufrücken: … wäre jetzt … dran“.
- **Plätze je Person:** Bei jedem Mitglied ankreuzen, welche Plätze es übernehmen kann (z. B. Neue nur Aufnahme). Vorgabe: alle. Die Planung hält sich daran, bei Handeinteilung erscheint ein Hinweis.
- **Termine aus Reihen ändern wie in Outlook:** Beim Speichern von Name, Datum/Uhrzeit, Farbe oder Diensten fragt die App „Nur dieser Termin“ / „Dieser und alle folgenden“ / „Alle Termine der Reihe“. Bei „folgende“ wird die Reihe ab hier geteilt; die Reihe selbst wird mit angepasst, damit künftige Termine passen. Eingeteilte bleiben, Konflikte erscheinen als Hinweis.
- Verschobene Termine: Eingeteilte freigegebener Dienste bekommen „Verschoben: … (vorher …)“ als Nextcloud-Benachrichtigung und Mail.
- **Fehler behoben:** Ein einzeln verschobener Reihen-Termin entstand beim nächsten Ergänzen der Reihe doppelt. Termine merken sich jetzt ihren ursprünglichen Platz in der Reihe (neue Spalte `series_ts`).
- **Plätze tauschen:** Knopf „⇅ Plätze tauschen“ im Termin (z. B. Ton ↔ Aufnahme; bei mehr Plätzen Auswahl), am Rechner auch per Ziehen eines Namens auf den anderen Platz.
- Farbwahl (Dienst, Termin, regelmäßiger Termin): gewählte Farbe deutlich markiert (größer, Ring, Häkchen) und daneben „Gewählt / Eigene Farbe / Automatisch“ mit Vorschau. Eigene Farbe: der Farbwähler des Browsers schloss sich bisher sofort wieder, weil die Knöpfe bei jeder Änderung neu aufgebaut wurden.
- Ferien im Monat nur noch als schmale farbige Linie unter der Tageszahl (statt breitem Band); Name im Tooltip, in der Tagesliste und in Woche/Tag.
- Schulferien werden für Vorjahr bis übernächstes Jahr geholt (vorher nur bis Ende des nächsten Jahres) und sofort geladen, sobald ein Admin das Bundesland speichert.

## 0.9.26 – 2026-11-09
- **Feiertage und Schulferien** je Bundesland im Kalender: Feiertag rot getönt mit Namen im Tag, Ferien als gestreiftes Band über den Ferientagen; auch in Woche/Tag, Tagesliste, Termin-Karten und Legende. Feiertage berechnet die App selbst, Schulferien holt der Server wöchentlich von openholidaysapi.org.
- Voreinstellung (Bundesland) für alle unter „Mehr → Einstellungen“ (Nextcloud-Admins), dort auch „Ferien jetzt neu laden“. Jede Person wählt unter „Meine → Feiertage & Ferien“ ein anderes Bundesland, „Keins“ oder schaltet Feiertage/Ferien einzeln ab.
- **Neuer Termin:** Das „+“ in den Tageskästchen ist weg. Stattdessen „+ Neu“ im Kalenderkopf (Rechner) bzw. runder „+“-Knopf unten rechts (Handy) – Auswahl einzelner oder regelmäßiger Termin, vorbelegt mit dem gewählten Tag. Antippen freier Zeit in Woche/Tag bleibt.
- **Doppelklick in der Monatsansicht** öffnet jetzt überall im Tag die Tagesansicht – auch oben im Kästchen (dort lag vorher das „+“) und auf Wochen-/Ferien-Balken.

## 0.9.25 – 2026-11-06
Funde aus dem Test als Mitglied (Testkonto):
- Nextcloud-Seite am Handy/im schmalen Fenster: Die untere Leiste (Kalender, Liste …) stand bei kurzem Inhalt mitten auf der Seite – jetzt immer ganz unten.
- Eigene Abwesenheit eintragen: Fallen freigegebene eigene Dienste in diese Zeit, zeigt die App sie gleich an – mit „Tauschen …“ zum Abgeben oder Fragen.

## 0.9.24 – 2026-11-06
Funde aus dem vollständigen Browser-Test (aircloud, NC 35):
- Monatskalender bei mittlerer Breite (641–760 px, z. B. Tablet/schmales Fenster): Wochen-Balken überdeckten die Termine darunter – Balkenmaße passen jetzt zu den kompakten Tageskästchen.
- Handy: Monatsname im Kalenderkopf war abgeschnitten („Nov…“) – „Nur meine“ steht jetzt neben Monat/Woche/Tag.
- Wochen-Balken stehen immer in derselben Reihenfolge (vorher wechselte z. B. Hausmeister/Schlüsseldienst von Woche zu Woche).
- Wochendienste: Die laufende Woche fehlte, wenn der Zeitraum mitten in der Woche beginnt (Wochen-Eintrag Mo–So wurde nicht angelegt und nicht eingeteilt). Jetzt angelegt, eingeteilt, freigegeben und angezeigt.
- Plan-Übersicht: Wochen-Einträge zeigen ihr Datum (am Handy fehlte es); ohne Termine „Keine Termine im Zeitraum“ statt „Alles freigegeben“.
- Neuer Einzeltermin mit Uhrzeit: Wochendienste werden nicht mehr vorgewählt.
- Anfragen: Nachricht wird auch bei „Von mir“ und im Verlauf gezeigt; am Handy wird der Text nicht mehr in eine schmale Spalte gequetscht.
- Druck „Wochen“: mehrere Dienste in einer Woche überlappten sich – Marken brechen jetzt um.
- Texte: „Neulinge … nie allein und nie nur mit anderen Neulingen“; Teamkalender-Schalter nennt den echten Namen.

## 0.9.23 – 2026-11-06
- Plan-Übersicht direkt bearbeiten: Platz antippen → Person wählen (mit Hinweisen, trotzdem erlaubt), danach zurück zur Übersicht; am Rechner Namen auf einen anderen Platz desselben Dienstes ziehen = tauschen.
- Übersicht umschaltbar: Kalender (Monat; am Handy als Tagesliste), Wochen × Personen, Liste – plus „Dienste je Person“ und Hinweise.
- Von Hand gesetzte Plätze sind mit 🔒 markiert. Beim erneuten „Vorschlag erstellen“ wird gefragt: behalten und Rest neu verteilen – oder alles neu.
- Freigeben sicherer: „Freigeben …“ steht nicht mehr an der Stelle von „Einteilen“, Statuszeile „Entwurf – noch nicht freigegeben“, schneller Doppelklick landet nicht im nächsten Dialog.
- Dienst ohne passende Termine (z. B. neuer Wochendienst): Hinweis in der Übersicht, bei Wochendiensten Knopf „Wochen-Einträge anlegen und einteilen“.
- „Neuling nie allein“ greift nicht, wenn ein Dienst (noch) gar keine erfahrene Person hat – sonst blieb alles offen.
- Ziehen & Ablegen funktionierte in der App gar nicht (Stil-Rücksetzung hatte es abgeschaltet).

## 0.9.22 – 2026-11-06
- „Mehr“: die Reiterleiste (Planen, Termine, Dienste, Einstellungen, App) bleibt beim Scrollen oben stehen; beim Wechsel des Reiters geht es nach oben.

## 0.9.21 – 2026-11-06
- Kalenderkopf am Handy: Pfeil „▾“ steht direkt hinter dem Titel.

## 0.9.20 – 2026-11-06
- Installierte App übernimmt das Nextcloud-Design (Farben, hell/dunkel, gewählte Themes) – vorher eigene Farben.
- Webansicht: Feld „Als App installieren“ wurde unten abgeschnitten (stehende Leiste lag darüber).
- Woche/Tag: wer was macht, klar lesbar – je Platz eine Zeile mit Name (fett) und Aufgabe (z. B. „Emil Ton“, „Gerd Klavier“), offene Plätze orange; Stundenhöhe passt sich an, kurze Termine werden so hoch, dass alle Namen sichtbar sind. Tag am Rechner: je Dienst eine Zeile „Technik  Ton: Emil  Aufnahme: Clara“.
- Kalenderkopf wie Teams: „Heute · ‹ › · Titel ▾“ – die Pfeile stehen immer an derselben Stelle.
- Klick auf den Titel (z. B. „Mai 2027“, „KW 51“, „Mi, 16. Dezember“) öffnet eine Übersicht zum Hinspringen: Monat = Jahr mit 12 Monaten, Woche/Tag = kleiner Kalender mit KW.

## 0.9.19 – 2026-11-06
- Woche/Tag: Tageskopf und Band mit Wochendiensten bleiben beim Scrollen stehen.
- Doppelklick bzw. doppelt tippen auf einen Tag in Monat oder Woche öffnet die Tagesansicht.
- Termine anlegen wie in Teams (für Gesamtverantwortliche): in Woche/Tag freie Zeit antippen (1 Std. ab der halben Stunde) oder mit der Maus einen Zeitraum ziehen → „+ Neuer Termin“ erscheint, Antippen öffnet das Formular mit Datum und Uhrzeit. Im Monat „+“ im Tag (am Rechner beim Darüberfahren, am Handy beim gewählten Tag).
- „Nur meine“ als schlichter Umschaltknopf statt Ankreuzkästchen.

## 0.9.18 – 2026-11-06
- Eigene Dienste klar von denen anderer unterscheidbar: eigene kräftig gefüllt in der Dienstfarbe mit weißer Schrift und „DU“-Schild (Monat, Wochenbalken, Woche/Tag-Raster); andere blass getönt mit farbigem Rand. Am Handy im Monat: eigene als dicker, umrandeter Strich, andere dünn und blass; Tage mit eigenem Dienst umrandet. Eigener Entwurf: gestrichelt umrandet bzw. gestreift. Legende angepasst.

## 0.9.17 – 2026-11-06
- Dienst-Auswahl neu: „Alle Dienste“ markiert alle Dienste; ein Tipp auf einen Dienst wählt ihn ab bzw. wieder an; sind alle an, ist auch „Alle Dienste“ markiert. Gedrückt halten (Rechner: Doppelklick) = nur dieser Dienst, danach weitere per Antippen dazu. Letzten abgewählt → wieder alle. Kurzer Hinweis neben den Knöpfen.

## 0.9.16 – 2026-11-06
- Dienst-Auswahl und Kalenderkopf (Monat/Woche/Tag, Pfeile, Heute, Wochentage) bleiben beim Hochwischen unter der Kopfzeile stehen; in der Liste ebenso Dienst-Auswahl und Alle/Meine/Offen.

## 0.9.15 – 2026-11-06
- Kopfzeile: bei mittlerer Fensterbreite (bis 900 px) „App“ statt „Als App installieren“ – vorher lief die Leiste über den Rand.

## 0.9.14 – 2026-11-06
- Wochen- und Tagesansicht als Zeitraster, angelehnt an MS Teams: links Uhrzeiten (7–21 Uhr, bei Bedarf erweitert), Termine als Blöcke nach Beginn und Dauer mit Titel, Zeit und Namen je Dienst, Wochendienste oben im Band, rote Linie für „jetzt“, heutiger Tag hervorgehoben. Überschneidende Termine nebeneinander (auf dem Handy leicht versetzt übereinander). Antippen eines Termins öffnet die Karte mit Tauschen/Ändern, Antippen des Tageskopfs die Tagesansicht.

## 0.9.13 – 2026-11-06
- Kalender mit drei Ansichten **Monat / Woche / Tag** (Umschalter neben „Heute“); beim Öffnen immer Monat.
  - Woche: Wochen-Einträge als Balken oben, darunter Mo–So mit Uhrzeit, Titel und Namen je Dienst; auf schmalen Bildschirmen Tage untereinander. Antippen eines Tages/Termins öffnet die Tagesansicht.
  - Tag: alle Termine des Tages als Karten (Tauschen, Ändern …).
  - Pfeile und Wischen blättern je nach Ansicht Monat, Woche oder Tag – der Nachbar ist beim Ziehen sichtbar.
- Dienst-Filter: Werden alle Dienste einzeln angetippt, bleiben sie einzeln gewählt („Alle Dienste“ springt nicht mehr automatisch an).

## 0.9.12 – 2026-11-06
- Kalender: Wochen-Einträge (Mo–So) erscheinen als ein durchgehender Balken über die Woche mit Titel und Namen (z. B. „Hausmeisterwoche · Hanna“), nicht mehr an jedem Tag einzeln. Antippen des Balkens wählt den Tag darunter.
- Dienst-Filter: „Alle Dienste“ wie bisher oder beliebig viele einzelne Dienste per Antippen an-/abwählen (z. B. Klavier und Technik zusammen). Die Wahl wird gemerkt; alte Einstellung wird übernommen.
- Kalenderhöhe richtet sich immer nach dem sichtbaren Monat.

## 0.9.11 – 2026-11-06
- Kalender als Monats-Karussell: Vormonat, Monat und Folgemonat liegen nebeneinander. Beim Ziehen schiebt sich der Nachbarmonat sichtbar herein, beim Loslassen gleitet er an seinen Platz (oder federt zurück). Die Höhe passt sich fließend an (5 oder 6 Wochen). Die Pfeile nutzen dieselbe Bewegung. Nachbarmonate werden vorgeladen.

## 0.9.10 – 2026-11-06
- Wischen im Kalender verbessert (Fund auf dem Pad: langsames Wischen ging nicht): Das Raster folgt dem Finger, geblättert wird ab ~22 % der Breite oder bei schnellem Wisch, kein Zeitlimit mehr; senkrechtes Scrollen bleibt möglich, Browser-Gesten werden beim waagrechten Wischen unterdrückt, kein versehentlicher Tipp auf einen Tag danach.

## 0.9.9 – 2026-11-06
- Druckansicht: Papiergröße (A5, A4, A3) und Format (automatisch, hoch, quer) wählbar, beides wird gemerkt. Schrift wird für A5 verkleinert und für A3 vergrößert; die Wochen-Ansicht teilt die Wochen passend zur Blattbreite auf (z. B. A5 hoch: 6 Wochen je Tabelle). Σ zählt je Tabelle.

## 0.9.8 – 2026-11-06
- Neue Druckansicht **„Wochen“**: oben die Kalenderwochen (mit Monat und Datum), links die Namen, in jedem Feld farbige Marken mit Dienst-Kürzel (z. B. Sc = Schlüsseldienst, Pa = Parkplatzdienst). Mehrere Termine in einer Woche als kleine Zahl, Entwürfe gestrichelt, Spalte Σ mit Einsätzen. Querformat, höchstens 18 Wochen je Blatt.

## 0.9.7 – 2026-11-06
- Druckansicht mit drei Ansichten (Umschalter oben, letzte Wahl wird gemerkt):
  - **Tabelle:** eine Zeile je Termin, eine Spalte je Dienst/Platz, nur Namen; nach Kalenderwoche gegliedert, Wochendienste oben in der Woche; Querformat automatisch bei mehr als 4 Spalten.
  - **Kalender:** je Monat eine Seite (quer), Namen in den Tageskästchen, Wochendienste als Band über der Woche.
  - **Je Person:** ein Block je Person mit ihren Diensten.
- Fehler behoben: Beim Drucken kam nur die erste Seite heraus (Nextcloud-Seitenrahmen war fest positioniert).
- Bildschirm zeigt eine Blatt-Vorschau; Entwürfe kursiv, eigene Dienste unterstrichen, offene Plätze orange.

## 0.9.6 – 2026-11-06
- Wochendienste, zwei Arten:
  - Dienst „Einteilung je Woche“: eine Besetzung übernimmt alle Termine dieser Woche (Planen, Ändern, Tausch, Abgabe wirken auf die ganze Woche).
  - Wochen-Eintrag Mo–So ohne Uhrzeit (regelmäßig: Art „Ganze Woche“, einzeln: „Ganze Woche“ beim Termin). Im Kalender an jedem Tag der Woche, im Nextcloud-Kalender ganztägig. Überschneidet sich nicht mit Terminen; zählt nicht für den Mindestabstand.
- Übersicht nach „Vorschlag erstellen“ (auch über „Übersicht“): alle Termine mit Besetzung, Anzahl je Person, offene Plätze, Hinweise, direkt „Freigeben“ oder „Drucken“.
- Kalender: Wischen nach links/rechts wechselt den Monat.
- Druckansicht neu: „Zurück“-Knopf, öffnet im selben Fenster (auch in der App), auf dem Handy als Karten, sauberes A4-Layout.
- Mindestabstand bei Wochendiensten über alle Termine der Woche geprüft.

## 0.9.5 – 2026-11-05
- „Mein Dienst“ (Farbe, „Nur meine“) richtet sich nach dem Dienst-Filter: bei Filter „Technik“ zählt ein eigener Klavier-Dienst nicht als markiert.

## 0.9.4 – 2026-11-05
- Installierte App lädt sich nach einem Update selbst neu (Server meldet Version im Datenpaket). Auf dem Xiaomi Pad lief nach dem Update noch 0.9.1, weil Android die Seite im Speicher hielt.

## 0.9.3 – 2026-11-05
- Eigener Dienst im Entwurf: Chip-Schrift war dunkel auf dunklem Grund (Kombination „Mein Dienst“ + „Entwurf“).

## 0.9.2 – 2026-11-05
Funde aus dem Test auf dem echten Xiaomi Pad:
- Termin-Chips (v. a. Entwürfe) im dunklen Design lesbar (Textfarbe fehlte).
- „Bitte warten …“-Anzeige bei längeren Aktionen (Freigeben dauerte ~10 s ohne Rückmeldung).
- Reiter unter „Mehr“ brechen im schmalen Fenster um statt abgeschnitten zu werden.
- „Meine“: Karten zeigen alle Dienste des Termins, unabhängig vom Dienst-Filter.
- Planen merkt sich gewählte Dienste und Zeitraum.
- Statistik: „zuletzt“ nur vergangene Dienste, zusätzlich „nächster“.

## 0.9.1 – 2026-11-05
- Mitglieder aus der Nextcloud-Gruppe gelten zunächst als erfahren; Neulinge werden ausdrücklich markiert (vorher wurde bei „Neuling nie allein“ ohne Markierung niemand eingeteilt).

## 0.9.0 – 2026-11-05
Neue App „Dienstplan“ (Nachfolger von „Dienstplan Tontechnik“, neue App-ID `dienstplan`, Start ohne Datenübernahme).
- Beliebige Dienste/Teams mit eigenen Plätzen (1–8), Farbe, Mitgliedern (Nextcloud-Gruppe und/oder direkt), Verantwortlichen und Regeln (Neuling nie allein, feste Paare, Mindestabstand).
- Ein Termin kann einen oder mehrere Dienste brauchen; Freigabe je Dienst.
- Gesamtverantwortliche legen Dienste und Termine an, Dienstverantwortliche planen nur ihren Dienst.
- Faire Einteilung je Dienst, niemand in zwei Diensten gleichzeitig, Mindestabstand dienstübergreifend.
- Tausch/Abgabe, Kalender (ein persönlicher „Dienstplan“ + Teamkalender je Dienst), Erinnerungen, Druck/PDF (alle Dienste oder einer), PWA mit Offline-Daten.
- Dienst-Filter im Kalender und in der Liste, neues Symbol (Kalender mit Haken).
