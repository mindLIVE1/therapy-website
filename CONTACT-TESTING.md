# Kontaktformular lokal testen

Die Testumgebung führt die echte Formularvalidierung und das PHP-Backend aus.
Standardmäßig simuliert sie den Spamschutz offline und verwendet ein lokales
Testpostfach anstelle von SMTP. Keine E-Mail wird an das Praxispostfach oder an
eine eingetragene Absenderadresse verschickt. Es erfolgt kein Upload zu ALL-INKL.
Ein zusätzlicher, ausdrücklich gewählter Modus testet die echte
Cloudflare-Prüfschnittstelle mit offiziellen Testschlüsseln.

## Start

Voraussetzungen: Node.js, die installierten npm-Abhängigkeiten, PHP ab 8.1 mit
OpenSSL sowie die Composer-Abhängigkeiten. Im Projektverzeichnis:

```bash
npm run dev:contact
```

Falls die Abhängigkeiten auf einem anderen Rechner noch fehlen, zuvor
`npm ci` und `composer install` ausführen.

- Formular: <http://127.0.0.1:4321/kontakt>
- Testpostfach: <http://127.0.0.1:4321/__contact-preview>
- Beenden: `Ctrl+C` im Terminal. Ein Neustart beginnt mit einem leeren Testpostfach
  und einer neuen Versandbegrenzung.

Der Launcher verwendet nur lokale Adressen. Wenn einer der benötigten Ports
belegt ist, beendet er sich mit einer Meldung, statt einen fremden Prozess zu
beenden. Ein normales `npm run dev` startet weiterhin nur Astro und reicht für
den vollständigen PHP-Formulartest nicht aus.

Der normale lokale Test benötigt keine Verbindung zu Cloudflare. Er prüft die
Bedienung, serverseitige Eingabeprüfung, Sicherheitsantworten und Testmails.
Die Erkennungsqualität gegen echte Bots und die Verbindung zu Cloudflare werden
in diesem Offline-Modus nicht geprüft. Der Modus wird im Formular, Terminal und
Testpostfach ausdrücklich angezeigt.

## Was ausprobieren?

| Test | Eingabe oder Vorgehen | Erwartetes Ergebnis |
| --- | --- | --- |
| Normale Anfrage | Name `Erika Mustermann`, E-Mail `erika@example.test`, Thema auswählen, Einwilligung setzen, absenden | Erfolgsmeldung; im Testpostfach stehen die interne Anfrage und die neutrale Bestätigung. Keine echte E-Mail. |
| Spam aus dem Screenshot | Im Namensfeld `https://spam.example` eintragen | Fehlermeldung zum Namen; kein neuer Eintrag im Testpostfach. |
| Internationaler Name | Beispielsweise `Élodie O’Connor` oder `李明` eintragen | Wird als Name akzeptiert. |
| Link in echter Nachricht | Mit normalem Namen eine Nachricht mit `https://example.org` schreiben | Wird akzeptiert; Links im Nachrichtentext sind nicht grundsätzlich gesperrt. |
| Pflichtangaben fehlen | E-Mail, Thema oder Einwilligung weglassen | Formular zeigt einen Fehler und versendet nichts. |
| Mehrfachversand | Mehr als fünf Anfragen innerhalb von 15 Minuten senden | HTTP 429 mit Wartehinweis; keine weiteren E-Mails. Fehlgeschlagene Versuche können bereits mitzählen. |
| Noch eine Anfrage | Nach erfolgreichem Versand „Weitere Anfrage senden“ wählen | Formular ist erneut bedienbar und führt eine neue Sicherheitsprüfung aus. |

## Serverseitige Ablehnung offline testen

Den laufenden Test mit `Ctrl+C` beenden, dann:

```bash
npm run dev:contact -- --reject
```

Jetzt eine gültige Anfrage absenden. Die lokale Prüffunktion lehnt die Anfrage
serverseitig ab: Das Formular zeigt einen Fehler, die Angaben bleiben erhalten
und das Testpostfach bleibt leer. Für den normalen Test anschließend ohne
`--reject` neu starten.

## Echte Cloudflare-Anbindung zusätzlich testen

Hierfür muss `challenges.cloudflare.com` im Browser und vom PHP-Prozess aus
erreichbar sein. Den laufenden Test beenden, dann:

```bash
npm run dev:contact -- --cloudflare
```

Turnstile wird erst beim Absenden eines vollständig ausgefüllten Formulars
geladen. Die offiziellen öffentlichen Testschlüssel lassen gültige Test-Token
absichtlich bestehen. Es ist kein Cloudflare-Konto nötig. Mit
`npm run dev:contact -- --cloudflare --reject` lässt sich stattdessen eine echte
API-Ablehnung über den offiziellen Testschlüssel auslösen.

Wird die Cloudflare-Domain in den Browser-Entwicklertools blockiert, muss das
Formular einen verständlichen Fehler anzeigen, die Angaben erhalten und keine
Testmail erzeugen. Bei einem Lade- oder Netzwerkfehler wird nicht automatisch
auf eine Simulation umgeschaltet. Für den netzunabhängigen Test die Vorschau
ohne `--cloudflare` neu starten.

Auch dieser Integrationstest misst nicht die Erkennungsqualität gegen echte
Bots. Cloudflares Testantworten enthalten immer `example.com` als Hostnamen und
keine Aktion. Nur der nicht ausgerollte lokale Testadapter ergänzt deshalb die
bekannte Aktion `contact`. Der Produktionsprüfer prüft Hostname und Aktion
weiterhin strikt.

## Automatisierte Prüfungen

```bash
npm run test:contact
npm run build
```

Die Backendtests prüfen unter anderem ungültige, fehlende und zu lange Tokens,
falsche Hostnamen und Aktionen, Netzfehler, die Namensprüfung und die
Versandbegrenzung bei Speicherfehlern. Die Endpunkttests verwenden ausschließlich
eine lokale Prüffunktion und ein lokales Testpostfach, sodass auch direkte
Anfragen am JavaScript vorbei geprüft werden können. Wenn die Ausführungsumgebung
lokale Serverports verbietet, führt der Test dieselbe Endpunktlogik stattdessen
in isolierten PHP-Prozessen aus und weist auf die entfallene HTTP-Prüfung hin.
Der interaktive Browser-Test verwendet standardmäßig ebenfalls simulierte
Prüfantworten. Nur der Modus `--cloudflare` ruft die echte Prüfschnittstelle mit
öffentlichen Testschlüsseln auf. Offline-Simulation und lokale Testadapter
werden nicht mit dem Produktionsbackend veröffentlicht.

## Vor einem späteren Deployment

Für den lokalen Test ist kein Cloudflare-Konto nötig. Für den echten Betrieb:

1. In einem Cloudflare-Konto ein Turnstile-Widget im Modus „Invisible“ für
   `elena-roehrborn.de` und `www.elena-roehrborn.de` anlegen. Ein Domainumzug oder
   eine Änderung des Hostings ist nicht nötig. „Invisible“ führt die Prüfung
   ohne Checkbox oder sichtbares Cloudflare-Widget aus. Die Datenschutzhinweise
   bleiben in der Datenschutzerklärung verlinkt.
2. Den öffentlichen Site Key als GitHub-Repository-Variable `TURNSTILE_SITE_KEY`
   speichern. Den geheimen Schlüssel als GitHub-Secret `TURNSTILE_SECRET_KEY`
   hinterlegen; niemals hier oder im Frontend eintragen.
3. Die ergänzten Datenschutzhinweise und die Vertragsbedingungen zur
   Datenverarbeitung mit Cloudflare vor dem produktiven Einsatz prüfen.
4. Erst nach Abnahme der lokalen Tests deployen. Ein aktives Produktionsformular
   ohne echte Schlüssel wird vom Konfigurationsgenerator abgewiesen. Offizielle
   Testschlüssel werden in Produktionskonfigurationen auch während der Wartung
   abgewiesen.

**Achtung:** Im bestehenden GitHub-Workflow löst ein Push auf `main` bereits ein
Deployment aus. Zum lokalen Testen ist kein Push nötig.

## ALL-INKL-Postfachfilter

Diese Einstellung liegt außerhalb des Websitecodes. Im betroffenen Postfach
unter <https://webmail.all-inkl.com/> → Einstellungen → Spam- und E-Mail-Filter
die empfohlenen Filter kontrollieren und erkannte Nachrichten zunächst in den
Spamordner verschieben lassen. Keine pauschale Sperre des Formularabsenders
einrichten, da darüber auch echte Anfragen eintreffen.

Im KAS zusätzlich prüfen, ob ein unbenötigtes Catch-all-Postfach existiert.
Eine solche Adresse nicht ungeprüft entfernen, wenn sie für bislang nicht
einzeln angelegte Empfänger verwendet wird. Der lokale Test verändert keine
Postfacheinstellungen.

## Referenzen

- [Cloudflare: öffentliche Testschlüssel](https://developers.cloudflare.com/turnstile/troubleshooting/testing/)
- [Cloudflare: serverseitige Tokenprüfung](https://developers.cloudflare.com/turnstile/get-started/server-side-validation/)
- [Cloudflare: Datenschutzhinweise zu Turnstile](https://www.cloudflare.com/turnstile-privacy-policy/)
- [ALL-INKL: Spamfilter einrichten](https://all-inkl.com/wichtig/anleitungen/kas/e-mail/spam-und-virenfilter/einrichtung-spam-und-e-mail-filter_150.html)
