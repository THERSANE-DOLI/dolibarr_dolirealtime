# Temps réel

Ce module est un service commun. Seul, il ne montre rien : il sert aux autres modules (présence sur les fiches, messagerie...) pour afficher en quelques secondes ce que font vos collègues, sans recharger la page.

## Les modes

- **Standard** : rien ne change. Chaque module garde son rafraîchissement habituel.
- **Rapide** : un seul onglet par navigateur interroge le serveur toutes les quelques secondes, pour tous les autres onglets ouverts. Cet appel est léger : il ne démarre pas Dolibarr et ne renvoie que des numéros.

Le rythme suit l'activité. L'intervalle actif s'applique tant que l'utilisateur travaille dans un onglet, l'intervalle d'inactivité après 2 minutes sans action. Après 30 minutes sans action, le navigateur n'interroge plus du tout jusqu'à la prochaine action.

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

`Dolibarr.tools.realtime.status()` renvoie `standard`, `fast` ou `fallback` (serveur injoignable pour le moment).
