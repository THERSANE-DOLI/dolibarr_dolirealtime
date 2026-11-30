# Tempo reale

Questo modulo è un servizio comune. Da solo non mostra nulla: gli altri moduli (presenza sulle schede, messaggistica...) lo usano per mostrare in pochi secondi ciò che fanno i colleghi, senza ricaricare la pagina.

## Modalità

- **Standard**: non cambia nulla. Ogni modulo mantiene il suo aggiornamento abituale.
- **Rapida**: una sola scheda per browser interroga il server ogni pochi secondi, per tutte le altre schede aperte. Questa chiamata è leggera: non avvia Dolibarr e restituisce solo numeri.

Il ritmo segue l'attività. L'intervallo attivo vale finché l'utente lavora in una scheda, l'intervallo di inattività dopo 2 minuti senza azioni. Dopo 30 minuti senza azioni, il browser non interroga più fino all'azione successiva.

## Sicurezza

- Circolano solo numeri (di utente, di scheda, di messaggio), mai un testo, un nome o un indirizzo. Il modulo rifiuta qualsiasi altro contenuto.
- Ogni utente riceve solo ciò che gli è destinato. Il filtro è fatto sul server, da un token firmato valido 5 minuti, mai nel browser.
- Un utente disattivato, o il modulo disattivato, interrompe l'accesso alla chiamata successiva.
- Il registro degli eventi viene svuotato ogni giorno (operazione pianificata): conserva solo le ultime 24 ore.

## Requisiti

- Dolibarr 24 o successivo, oppure Dolibarr da 18 a 23 con il modulo BackportDolContext attivato.
- Un identificativo unico dell'istanza in `conf.php` (`$dolibarr_main_instance_unique_id`), presente in ogni installazione recente.
- Le impostazioni valgono per tutta l'istanza. Con più entità, solo il superamministratore le modifica.

## Per gli sviluppatori

Sul server, un modulo pubblica senza conoscere il nome del modulo che fornisce il servizio:

```php
$parts = isset($conf->modules_parts['realtime']) ? $conf->modules_parts['realtime'] : array();
$path = isset($parts['realtime']) ? $parts['realtime'] : reset($parts);
if ($path && dol_include_once($path) && realtimeIsActive()) {
	realtimePublish('mymodule', array('user/12', 'user/15'), 'msg', array('conv' => 40, 'msg' => 812), $user);
}
```

- Argomenti: `user/<id>` (argomento personale) o `<module>/<name>/<id>` (argomento condiviso, dichiarato dall'hook `realtimeTopics` nel contesto `realtime`, aggiungendo gli argomenti in `$this->results['topics']`).
- Dati: solo interi, booleani e codici brevi `[a-z0-9_]`, liste comprese.

Nel browser:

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

`Dolibarr.tools.realtime.status()` restituisce `standard`, `fast` o `fallback` (server per ora irraggiungibile).
