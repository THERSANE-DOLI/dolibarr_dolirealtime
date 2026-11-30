# Echtzeit

Dieses Modul ist ein gemeinsamer Dienst. Allein zeigt es nichts: die anderen Module (Anwesenheit auf Karten, Nachrichten...) nutzen es, um in wenigen Sekunden zu zeigen, was Ihre Kollegen tun, ohne die Seite neu zu laden.

## Modi

- **Standard**: nichts ändert sich. Jedes Modul behält seine übliche Aktualisierung.
- **Schnell**: ein einziger Tab pro Browser fragt den Server alle paar Sekunden ab, für alle anderen offenen Tabs. Dieser Aufruf ist leicht: er startet Dolibarr nicht und liefert nur Nummern.

Der Rhythmus folgt der Aktivität. Das aktive Intervall gilt, solange der Benutzer in einem Tab arbeitet, das Leerlaufintervall nach 2 Minuten ohne Aktion. Nach 30 Minuten ohne Aktion fragt der Browser bis zur nächsten Aktion nicht mehr ab.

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

`Dolibarr.tools.realtime.status()` liefert `standard`, `fast` oder `fallback` (Server im Moment nicht erreichbar).
