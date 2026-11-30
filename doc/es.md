# Tiempo real

Este módulo es un servicio común. Por sí solo no muestra nada: los demás módulos (presencia en las fichas, mensajería...) lo usan para mostrar en pocos segundos lo que hacen sus compañeros, sin recargar la página.

## Modos

- **Estándar**: nada cambia. Cada módulo conserva su actualización habitual.
- **Rápido**: una sola pestaña por navegador consulta el servidor cada pocos segundos, para todas las demás pestañas abiertas. Esta llamada es ligera: no arranca Dolibarr y solo devuelve números.

El ritmo sigue la actividad. El intervalo activo se aplica mientras el usuario trabaja en una pestaña, el intervalo de inactividad tras 2 minutos sin acción. Tras 30 minutos sin acción, el navegador deja de consultar hasta la siguiente acción.

## Seguridad

- Solo circulan números (de usuario, de ficha, de mensaje), nunca un texto, un nombre o una dirección. El módulo rechaza cualquier otro contenido.
- Cada usuario recibe solo lo que le está destinado. El filtro se hace en el servidor, mediante un token firmado válido 5 minutos, nunca en el navegador.
- Un usuario desactivado, o el módulo desactivado, corta el acceso en la llamada siguiente.
- El registro de eventos se vacía cada día (tarea programada): solo conserva las últimas 24 horas.

## Requisitos

- Dolibarr 24 o superior, o Dolibarr 18 a 23 con el módulo BackportDolContext activado.
- Un identificador único de la instancia en `conf.php` (`$dolibarr_main_instance_unique_id`), presente en toda instalación reciente.
- Los ajustes valen para toda la instancia. Con varias entidades, solo el superadministrador los modifica.

## Para desarrolladores

En el servidor, un módulo publica sin conocer el nombre del módulo que proporciona el servicio:

```php
$parts = isset($conf->modules_parts['realtime']) ? $conf->modules_parts['realtime'] : array();
$path = isset($parts['realtime']) ? $parts['realtime'] : reset($parts);
if ($path && dol_include_once($path) && realtimeIsActive()) {
	realtimePublish('mymodule', array('user/12', 'user/15'), 'msg', array('conv' => 40, 'msg' => 812), $user);
}
```

- Temas: `user/<id>` (tema personal) o `<module>/<name>/<id>` (tema compartido, declarado por el hook `realtimeTopics` en el contexto `realtime`, añadiendo los temas en `$this->results['topics']`).
- Datos: solo enteros, booleanos y códigos cortos `[a-z0-9_]`, listas incluidas.

En el navegador:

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

`Dolibarr.tools.realtime.status()` devuelve `standard`, `fast` o `fallback` (servidor inaccesible por el momento).
