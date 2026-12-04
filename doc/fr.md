# Temps réel

Ce module est un service commun. Seul, il ne montre rien : il sert aux autres modules (présence sur les fiches, messagerie...) pour afficher en quelques secondes ce que font vos collègues, sans recharger la page.

## Les modes

- **Standard** : rien ne change. Chaque module garde son rafraîchissement habituel.
- **Rapide** : un seul onglet par navigateur interroge le serveur toutes les quelques secondes, pour tous les autres onglets ouverts. Cet appel est léger : il ne démarre pas Dolibarr et ne renvoie que des numéros. Si le navigateur endort cet onglet (une fenêtre laissée en arrière-plan), un onglet visible prend sa place au bout d'une minute et demie environ.
- **Instantané** : de même, et un service de push (Mercure) installé à côté de Dolibarr livre les événements aussitôt. L'appel léger ne sert plus qu'à rattraper, une fois par minute. Si le service s'arrête, les navigateurs reviennent d'eux-mêmes au mode Rapide, rien n'est perdu.

Le rythme suit l'activité. L'intervalle actif s'applique tant que l'utilisateur travaille dans un onglet, l'intervalle d'inactivité après 2 minutes sans action. Après 30 minutes sans action, le navigateur n'interroge plus du tout jusqu'à la prochaine action.

## Service de push (mode Instantané)

1. Installer le hub : le dossier `dev/mercure/` du module lance un seul conteneur Docker pour un ou plusieurs Dolibarr. `dev/mercure/hub.sh start`, puis `dev/mercure/hub.sh add <nom> <nom du hub> <adresse de Dolibarr>`. Sans Docker : `mercure.service` (systemd). Détails : `dev/mercure/README.md`. Les clés vont dans `~/.dolirealtime-mercure`, jamais dans le dossier du module (servi par le serveur web).
2. Saisir dans la section Service de push les réglages affichés par `hub.sh add` (adresse, émetteur, deux clés), enregistrer, cliquer sur **Tester**.
3. Choisir le mode Instantané (refusé tant que le test n'a pas réussi avec les réglages actuels).

Un serveur peut servir plusieurs clients : chacun a son propre hub, avec ses propres clés. Un jeton d'un client est refusé par le hub d'un autre. L'exploitant du serveur voit des numéros et des heures, jamais de contenu.

## Notifications système (Web Push)

Les modules qui s'en servent (par exemple une messagerie) peuvent prévenir un utilisateur **Dolibarr fermé**, sur son ordinateur ou son téléphone, par le service de notification de son navigateur (Google pour Chrome et Android, Apple pour Safari et iPhone, Mozilla pour Firefox).

- Aucun compte à créer : les clés de l'instance sont créées à l'activation du module, une fois pour toutes.
- Le contenu est **chiffré pour le navigateur** : le service de notification voit seulement qu'une notification passe. C'est la seule exception à la règle « seulement des numéros » ci-dessous : chaque module dit ce qu'il envoie et laisse le choix à l'utilisateur.
- Le serveur doit pouvoir joindre ces services en HTTPS sortant. Le bouton **Envoyer une notification à ce navigateur** de la configuration le vérifie.
- Le site doit être en HTTPS (sauf `localhost`).

## Appareils de confiance (téléphones)

Un module peut laisser un téléphone rester connecté **à lui seul**, sans session Dolibarr (DoliTalk, par exemple).

- Appairage par QR code à usage unique (5 minutes), **accepté sur l'ordinateur** de l'utilisateur, qui choisit parmi 3 le nombre à 2 chiffres affiché sur le téléphone ; seul le téléphone qui l'a demandé est connecté.
- Le téléphone reçoit un jeton limité au module : son cookie n'est envoyé qu'aux pages de ce module, jamais au reste de Dolibarr. Une fiche demande la connexion habituelle.
- À chaque appel : compte actif, dates de validité, entité, droit du module, mot de passe inchangé, « déconnecter toutes les sessions » respecté. Le jeton change régulièrement ; un ancien jeton réutilisé déconnecte cet appareil, et l'utilisateur en est prévenu par une notification.
- Durée réglable (30 jours sans usage par défaut, 180 jours au plus, ou désactivé). La configuration liste les appareils de l'entité et permet de les retirer.

## Sécurité

- Seuls des numéros circulent (numéro d'utilisateur, de fiche, de message), jamais un texte, un nom ou une adresse. Le module refuse tout autre contenu.
- Chaque utilisateur ne reçoit que ce qui lui est destiné. Le tri est fait sur le serveur, par un jeton signé valable 5 minutes, jamais dans le navigateur.
- Un utilisateur désactivé, ou le module désactivé, coupe l'accès dès l'appel suivant.
- Le journal des événements est vidé chaque jour (tâche planifiée) : il ne garde que les dernières 24 heures.

## Prérequis

- Dolibarr 24 ou plus, ou Dolibarr 18 à 23 avec le module BackportDolContext activé.
- Un identifiant unique d'instance dans `conf.php` (`$dolibarr_main_instance_unique_id`), présent sur toute installation récente.
- Les réglages valent pour toute l'instance. Avec plusieurs entités, seul le superadministrateur les modifie.

## Pour les développeurs

Côté serveur, un module publie sans connaître le nom du module qui fournit le service :

```php
$parts = isset($conf->modules_parts['realtime']) ? $conf->modules_parts['realtime'] : array();
$path = isset($parts['realtime']) ? $parts['realtime'] : reset($parts);
if ($path && dol_include_once($path) && realtimeIsActive()) {
	realtimePublish('monmodule', array('user/12', 'user/15'), 'msg', array('conv' => 40, 'msg' => 812), $user);
}
```

- Sujets : `user/<id>` (sujet personnel) ou `<module>/<nom>/<id>` (sujet partagé, déclaré par le hook `realtimeTopics` dans le contexte `realtime`, en ajoutant les sujets dans `$this->results['topics']`).
- Données : entiers, booléens et codes courts `[a-z0-9_]` seulement, listes comprises.
- Événement éphémère (« en train d'écrire ») : `realtimeSignal('monmodule', $topics, 'typing', array('conv' => 40))`, jamais écrit au journal, livré seulement en mode Instantané (`event.signal` vaut `true`).
- Script qui tourne longtemps (collecteur, démon) : `realtimeFlush()` après ses publications, sinon le mode Instantané attend la fin du script (une page n'en a pas besoin).
- Autre service de push : hook `realtimePushDrivers` (contexte `realtime`), une classe avec les méthodes de `DoliRealtimePushDriverInterface`.

Côté navigateur :

```js
document.addEventListener('DOMContentLoaded', () => {
	const rt = Dolibarr.tools.realtime;
	if (!rt) {
		return; // service absent: keep the usual refresh
	}
	rt.on('monmodule', 'msg', (event) => { /* read again what is shown */ });
	rt.on('monmodule', 'reset', () => { /* events were lost: read everything again */ });
	fetch(url, { headers: rt.headers() }); // your own change does not come back to this tab
});
```

`Dolibarr.tools.realtime.status()` renvoie `standard`, `fast`, `instant` ou `fallback` (serveur injoignable pour le moment).
