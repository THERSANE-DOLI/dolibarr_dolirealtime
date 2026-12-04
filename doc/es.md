# Tiempo real

Este módulo es un servicio común. Por sí solo no muestra nada: los demás módulos (presencia en las fichas, mensajería...) lo usan para mostrar en pocos segundos lo que hacen sus compañeros, sin recargar la página.

## Modos

- **Estándar**: nada cambia. Cada módulo conserva su actualización habitual.
- **Rápido**: una sola pestaña por navegador consulta el servidor cada pocos segundos, para todas las demás pestañas abiertas. Esta llamada es ligera: no arranca Dolibarr y solo devuelve números. Si el navegador duerme esa pestaña (una ventana dejada en segundo plano), una pestaña visible ocupa su lugar al cabo de un minuto y medio aproximadamente.
- **Instantáneo**: lo mismo, y un servicio push (Mercure) instalado junto a Dolibarr entrega los eventos al instante. La llamada ligera solo sirve entonces para recuperar, una vez por minuto. Si el servicio se detiene, los navegadores vuelven por sí mismos al modo Rápido, no se pierde nada.

El ritmo sigue la actividad. El intervalo activo se aplica mientras el usuario trabaja en una pestaña, el intervalo de inactividad tras 2 minutos sin acción. Tras 30 minutos sin acción, el navegador deja de consultar hasta la siguiente acción.

## Servicio push (modo Instantáneo)

1. Instalar el hub: la carpeta `dev/mercure/` del módulo lanza un solo contenedor Docker para uno o varios Dolibarr. `dev/mercure/hub.sh start`, luego `dev/mercure/hub.sh add <nombre> <nombre del hub> <dirección de Dolibarr>`. Sin Docker: `mercure.service` (systemd). Detalles: `dev/mercure/README.md`. Las claves van a `~/.dolirealtime-mercure`, nunca a la carpeta del módulo (servida por el servidor web).
2. Introducir en la sección Servicio push los ajustes mostrados por `hub.sh add` (dirección, emisor, dos claves), guardar, hacer clic en **Probar**.
3. Elegir el modo Instantáneo (rechazado mientras la prueba no haya funcionado con los ajustes actuales).

Un servidor puede atender a varios clientes: cada uno tiene su propio hub, con sus propias claves. Un token de un cliente es rechazado por el hub de otro. El operador del servidor ve números y horas, nunca un contenido.

## Notificaciones del sistema (Web Push)

Los módulos que las usan (por ejemplo una mensajería) pueden avisar a un usuario **con Dolibarr cerrado**, en su ordenador o su teléfono, mediante el servicio push de su navegador (Google para Chrome y Android, Apple para Safari y iPhone, Mozilla para Firefox).

- Ninguna cuenta que crear: las claves de la instancia se crean al activar el módulo, de una vez por todas.
- El contenido está **cifrado para el navegador**: el servicio push solo ve que pasa una notificación. Es la única excepción a la regla « solo números » de abajo: cada módulo dice lo que envía y deja la elección al usuario.
- El servidor debe poder llegar a estos servicios en HTTPS saliente. El botón **Enviar una notificación a este navegador** de la configuración lo comprueba.
- El sitio debe estar en HTTPS (salvo `localhost`).

## Dispositivos de confianza (teléfonos)

Un módulo puede dejar un teléfono conectado **solo a él**, sin sesión de Dolibarr (DoliTalk, por ejemplo).

- Emparejamiento por código QR de un solo uso (5 minutos), **aceptado en el ordenador** del usuario, que elige entre 3 el número de 2 cifras mostrado en el teléfono; solo se conecta el teléfono que lo pidió.
- El teléfono recibe un token limitado al módulo: su cookie solo se envía a las páginas de ese módulo, nunca al resto de Dolibarr. Una ficha pide la conexión habitual.
- En cada llamada: cuenta activa, fechas de validez, entidad, permiso del módulo, contraseña sin cambios, « desconectar todas las sesiones » respetado. El token cambia con regularidad; un token antiguo reutilizado desconecta este dispositivo, y se avisa al usuario con una notificación.
- Duración ajustable (30 días sin uso por defecto, 180 días como máximo, o desactivado). La configuración lista los dispositivos de la entidad y permite quitarlos.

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
- Evento efímero (« está escribiendo »): `realtimeSignal('mymodule', $topics, 'typing', array('conv' => 40))`, nunca escrito en el registro, entregado solo en modo Instantáneo (`event.signal` vale `true`).
- Script que funciona mucho tiempo (colector, demonio): `realtimeFlush()` después de sus publicaciones, si no el modo Instantáneo espera el final del script (una página no lo necesita).
- Otro servicio push: hook `realtimePushDrivers` (contexto `realtime`), una clase con los métodos de `DoliRealtimePushDriverInterface`.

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

`Dolibarr.tools.realtime.status()` devuelve `standard`, `fast`, `instant` o `fallback` (servidor inaccesible por el momento).
