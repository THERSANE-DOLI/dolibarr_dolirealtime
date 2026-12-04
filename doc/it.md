# Tempo reale

Questo modulo è un servizio comune. Da solo non mostra nulla: gli altri moduli (presenza sulle schede, messaggistica...) lo usano per mostrare in pochi secondi ciò che fanno i colleghi, senza ricaricare la pagina.

## Modalità

- **Standard**: non cambia nulla. Ogni modulo mantiene il suo aggiornamento abituale.
- **Rapida**: una sola scheda per browser interroga il server ogni pochi secondi, per tutte le altre schede aperte. Questa chiamata è leggera: non avvia Dolibarr e restituisce solo numeri. Se il browser addormenta quella scheda (una finestra lasciata in secondo piano), una scheda visibile prende il suo posto dopo circa un minuto e mezzo.
- **Istantanea**: lo stesso, e un servizio push (Mercure) installato accanto a Dolibarr consegna subito gli eventi. La chiamata leggera serve allora solo a recuperare, una volta al minuto. Se il servizio si ferma, i browser tornano da soli alla modalità Rapida, non si perde nulla.

Il ritmo segue l'attività. L'intervallo attivo vale finché l'utente lavora in una scheda, l'intervallo di inattività dopo 2 minuti senza azioni. Dopo 30 minuti senza azioni, il browser non interroga più fino all'azione successiva.

## Servizio push (modalità Istantanea)

1. Installare l'hub: la cartella `dev/mercure/` del modulo avvia un solo container Docker per uno o più Dolibarr. `dev/mercure/hub.sh start`, poi `dev/mercure/hub.sh add <nome> <nome dell'hub> <indirizzo di Dolibarr>`. Senza Docker: `mercure.service` (systemd). Dettagli: `dev/mercure/README.md`. Le chiavi vanno in `~/.dolirealtime-mercure`, mai nella cartella del modulo (servita dal server web).
2. Inserire nella sezione Servizio push le impostazioni mostrate da `hub.sh add` (indirizzo, emittente, due chiavi), salvare, cliccare su **Testa**.
3. Scegliere la modalità Istantanea (rifiutata finché il test non è riuscito con le impostazioni attuali).

Un server può servire più clienti: ognuno ha il proprio hub, con le proprie chiavi. Un token di un cliente è rifiutato dall'hub di un altro. Il gestore del server vede numeri e orari, mai un contenuto.

## Notifiche di sistema (Web Push)

I moduli che le usano (per esempio una messaggistica) possono avvisare un utente **con Dolibarr chiuso**, sul computer o sul telefono, tramite il servizio push del suo browser (Google per Chrome e Android, Apple per Safari e iPhone, Mozilla per Firefox).

- Nessun account da creare: le chiavi dell'istanza sono create all'attivazione del modulo, una volta per tutte.
- Il contenuto è **cifrato per il browser**: il servizio push vede solo che passa una notifica. È l'unica eccezione alla regola « solo numeri » qui sotto: ogni modulo dice cosa invia e lascia la scelta all'utente.
- Il server deve raggiungere questi servizi in HTTPS in uscita. Il pulsante **Inviare una notifica a questo browser** della configurazione lo verifica.
- Il sito deve essere in HTTPS (tranne `localhost`).

## Dispositivi fidati (telefoni)

Un modulo può lasciare un telefono collegato **solo a sé**, senza sessione di Dolibarr (DoliTalk, per esempio).

- Associazione tramite codice QR monouso (5 minuti), **accettata sul computer** dell'utente, che sceglie tra 3 il numero di 2 cifre mostrato sul telefono; solo il telefono che l'ha chiesta viene collegato.
- Il telefono riceve un token limitato al modulo: il suo cookie è inviato solo alle pagine di quel modulo, mai al resto di Dolibarr. Una scheda chiede l'accesso abituale.
- A ogni chiamata: account attivo, date di validità, entità, permesso del modulo, password invariata, « disconnetti tutte le sessioni » rispettato. Il token cambia regolarmente; un vecchio token riusato disconnette questo dispositivo, e l'utente ne è avvisato con una notifica.
- Durata impostabile (30 giorni senza uso per impostazione predefinita, al massimo 180 giorni, o disattivato). La configurazione elenca i dispositivi dell'entità e li rimuove.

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
- Evento effimero (« sta scrivendo »): `realtimeSignal('mymodule', $topics, 'typing', array('conv' => 40))`, mai scritto nel registro, consegnato solo in modalità Istantanea (`event.signal` vale `true`).
- Script che gira a lungo (collettore, demone): `realtimeFlush()` dopo le sue pubblicazioni, altrimenti la modalità Istantanea attende la fine dello script (una pagina non ne ha bisogno).
- Altro servizio push: hook `realtimePushDrivers` (contesto `realtime`), una classe con i metodi di `DoliRealtimePushDriverInterface`.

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

`Dolibarr.tools.realtime.status()` restituisce `standard`, `fast`, `instant` o `fallback` (server per ora irraggiungibile).
