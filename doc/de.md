# Echtzeit

Dieses Modul ist ein gemeinsamer Dienst. Allein zeigt es nichts: die anderen Module (Anwesenheit auf Karten, Nachrichten...) nutzen es, um in wenigen Sekunden zu zeigen, was Ihre Kollegen tun, ohne die Seite neu zu laden.

## Modi

- **Standard**: nichts ändert sich. Jedes Modul behält seine übliche Aktualisierung.
- **Schnell**: ein einziger Tab pro Browser fragt den Server alle paar Sekunden ab, für alle anderen offenen Tabs. Dieser Aufruf ist leicht: er startet Dolibarr nicht und liefert nur Nummern. Versetzt der Browser diesen Tab in den Ruhezustand (ein im Hintergrund gelassenes Fenster), übernimmt nach etwa anderthalb Minuten ein sichtbarer Tab.
- **Sofort**: ebenso, und ein neben Dolibarr installierter Push-Dienst (Mercure) liefert die Ereignisse sofort. Der leichte Aufruf holt dann nur noch einmal pro Minute nach. Hält der Dienst an, kehren die Browser von selbst zum Modus Schnell zurück, nichts geht verloren.

Der Rhythmus folgt der Aktivität. Das aktive Intervall gilt, solange der Benutzer in einem Tab arbeitet, das Leerlaufintervall nach 2 Minuten ohne Aktion. Nach 30 Minuten ohne Aktion fragt der Browser bis zur nächsten Aktion nicht mehr ab.

## Push-Dienst (Modus Sofort)

1. Den Hub installieren: der Ordner `dev/mercure/` des Moduls startet einen einzigen Docker-Container für ein oder mehrere Dolibarr. `dev/mercure/hub.sh start`, dann `dev/mercure/hub.sh add <Name> <Name des Hubs> <Adresse von Dolibarr>`. Ohne Docker: `mercure.service` (systemd). Einzelheiten: `dev/mercure/README.md`. Die Schlüssel kommen nach `~/.dolirealtime-mercure`, nie in den Ordner des Moduls (vom Webserver ausgeliefert).
2. Im Abschnitt Push-Dienst die von `hub.sh add` angezeigten Einstellungen eingeben (Adresse, Aussteller, zwei Schlüssel), speichern, auf **Testen** klicken.
3. Den Modus Sofort wählen (abgelehnt, solange der Test mit den aktuellen Einstellungen nicht bestanden ist).

Ein Server kann mehrere Kunden bedienen: jeder hat seinen eigenen Hub mit eigenen Schlüsseln. Ein Token eines Kunden wird vom Hub eines anderen abgelehnt. Der Betreiber des Servers sieht Nummern und Uhrzeiten, nie einen Inhalt.

## Systembenachrichtigungen (Web Push)

Module, die sie nutzen (zum Beispiel ein Nachrichtendienst), können einen Benutzer **bei geschlossenem Dolibarr** benachrichtigen, auf Computer oder Telefon, über den Push-Dienst seines Browsers (Google für Chrome und Android, Apple für Safari und iPhone, Mozilla für Firefox).

- Kein Konto nötig: die Schlüssel der Instanz werden beim Aktivieren des Moduls einmalig erstellt.
- Der Inhalt ist **für den Browser verschlüsselt**: der Push-Dienst sieht nur, dass eine Benachrichtigung durchgeht. Das ist die einzige Ausnahme von der Regel « nur Nummern » unten: jedes Modul sagt, was es sendet, und überlässt dem Benutzer die Wahl.
- Der Server muss diese Dienste per ausgehendem HTTPS erreichen. Die Schaltfläche **Eine Benachrichtigung an diesen Browser senden** der Einrichtung prüft es.
- Die Seite muss in HTTPS sein (außer `localhost`).

## Vertrauenswürdige Geräte (Telefone)

Ein Modul kann ein Telefon **nur mit sich** verbunden lassen, ohne Sitzung von Dolibarr (zum Beispiel DoliTalk).

- Kopplung per einmal gültigem QR-Code (5 Minuten), **auf dem Computer** des Benutzers bestätigt, der unter 3 Zahlen die zweistellige Zahl des Telefons wählt; nur das anfragende Telefon wird verbunden.
- Das Telefon erhält ein auf das Modul beschränktes Token: sein Cookie wird nur an die Seiten dieses Moduls gesendet, nie an den Rest von Dolibarr. Eine Karte verlangt die übliche Anmeldung.
- Bei jedem Aufruf: Konto aktiv, Gültigkeitsdaten, Entität, Recht des Moduls, Passwort unverändert, « alle Sitzungen trennen » beachtet. Das Token wechselt regelmäßig; ein wiederverwendetes altes Token trennt dieses Gerät, und der Benutzer wird per Benachrichtigung informiert.
- Dauer einstellbar (standardmäßig 30 Tage ohne Nutzung, höchstens 180 Tage, oder aus). Die Einrichtung listet die Geräte der Entität und entfernt sie.

## Sicherheit

- Es werden nur Nummern übertragen (Benutzer-, Karten- oder Nachrichtennummern), nie ein Text, ein Name oder eine Adresse. Das Modul lehnt jeden anderen Inhalt ab.
- Jeder Benutzer erhält nur, was für ihn bestimmt ist. Der Filter erfolgt auf dem Server, durch ein signiertes Token mit 5 Minuten Gültigkeit, nie im Browser.
- Ein deaktivierter Benutzer oder das deaktivierte Modul beendet den Zugang beim nächsten Aufruf.
- Das Journal der Ereignisse wird jeden Tag geleert (geplanter Auftrag): es behält nur die letzten 24 Stunden.

## Voraussetzungen

- Dolibarr 24 oder höher, oder Dolibarr 18 bis 23 mit aktiviertem Modul BackportDolContext.
- Eine eindeutige Kennung der Instanz in `conf.php` (`$dolibarr_main_instance_unique_id`), auf jeder neueren Installation vorhanden.
- Die Einstellungen gelten für die ganze Instanz. Mit mehreren Entitäten ändert sie nur der Superadministrator.

## Für Entwickler

Auf dem Server veröffentlicht ein Modul, ohne den Namen des Moduls zu kennen, das den Dienst liefert:

```php
$parts = isset($conf->modules_parts['realtime']) ? $conf->modules_parts['realtime'] : array();
$path = isset($parts['realtime']) ? $parts['realtime'] : reset($parts);
if ($path && dol_include_once($path) && realtimeIsActive()) {
	realtimePublish('mymodule', array('user/12', 'user/15'), 'msg', array('conv' => 40, 'msg' => 812), $user);
}
```

- Themen: `user/<id>` (persönliches Thema) oder `<module>/<name>/<id>` (geteiltes Thema, erklärt durch den Hook `realtimeTopics` im Kontext `realtime`, indem die Themen in `$this->results['topics']` ergänzt werden).
- Daten: nur ganze Zahlen, Boolesche Werte und kurze Codes `[a-z0-9_]`, Listen davon eingeschlossen.
- Kurzlebiges Ereignis (« schreibt gerade »): `realtimeSignal('mymodule', $topics, 'typing', array('conv' => 40))`, nie ins Journal geschrieben, nur im Modus Sofort geliefert (`event.signal` ist `true`).
- Lange laufendes Skript (Sammler, Dienst): `realtimeFlush()` nach seinen Veröffentlichungen, sonst wartet der Modus Sofort auf das Ende des Skripts (eine Seite braucht es nicht).
- Anderer Push-Dienst: Hook `realtimePushDrivers` (Kontext `realtime`), eine Klasse mit den Methoden von `DoliRealtimePushDriverInterface`.

Im Browser:

```js
document.addEventListener('DOMContentLoaded', () => {
	const rt = Dolibarr.tools.realtime;
	if (!rt) {
		return; // service absent: keep the usual refresh
	}
	rt.on('mymodule', 'msg', (event) => { /* read again what is shown */ });
	rt.on('mymodule', 'reset', () => { /* events were lost: read everything again */ });
	fetch(url, { headers: rt.headers() }); // your own change does not come back to this tab
});
```

`Dolibarr.tools.realtime.status()` liefert `standard`, `fast`, `instant` oder `fallback` (Server im Moment nicht erreichbar).
