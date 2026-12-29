# API REST { #rest-api }

dotPulse tiene una API JSON para scripts y otras herramientas: listar y buscar
proyectos y tareas, crear y modificar tareas, y registrar trabajo. Los asistentes de IA
la usan a través del [servidor MCP](../user-guide/ai-assistants.md). La sirve `api.php`
y está **desactivada de forma predeterminada**.

El código está en [`api.php`](https://github.com/davmont/dotPulse/blob/devel/api.php),
[`classes/api.class.php`](https://github.com/davmont/dotPulse/blob/devel/classes/api.class.php)
y [`classes/apitoken.class.php`](https://github.com/davmont/dotPulse/blob/devel/classes/apitoken.class.php).

## Activarla { #turning-it-on }

Un administrador del sistema marca **Activar la API REST** (`api_enabled`) en
**Administración del Sistema › Seguridad y sesiones** (consulte
[API y auditoría](../administration/settings.md#api-and-audit)). Mientras está
desactivada, `api.php` responde a todas las peticiones con `404 api_disabled` y la
pestaña **Tokens de API** no aparece. Al desactivarla se detienen todos los tokens
a la vez; los tokens se conservan y vuelven a funcionar cuando se activa de nuevo.

## Tokens { #tokens }

Cada usuario crea sus propios tokens: **Mis datos** y después la pestaña
**Tokens de API** (consulte [Tokens de API](../user-guide/preferences.md#api-tokens)
en la guía del usuario).

- **Nombre:** para qué es el token ("bot de CI", "control de horas").
- **Acceso:** *Solo lectura* (solo peticiones GET) o *Lectura y escritura*.
- **Caduca:** a los 30, 90 (el valor predeterminado) o 365 días, o nunca.

El token (`dpp_` seguido de 40 dígitos hexadecimales) se muestra **una sola vez**,
justo después de crearlo. dotPulse solo guarda su SHA-256 y sus 12 primeros
caracteres, así que un token perdido no se puede volver a mostrar: revóquelo y cree
uno nuevo. La pestaña lista de cada token el nombre, los primeros caracteres, el
acceso, cuándo se creó, cuándo caduca y cuándo se usó por última vez, con un botón
**Revocar**. Un usuario puede tener como máximo 20 tokens.

Los administradores que pueden editar usuarios ven la pestaña de todos los usuarios
y pueden revocar sus tokens, pero no pueden crear tokens para ellos (consulte
[Tokens de API](../administration/users.md#api-tokens) en la guía de administración).

Un token actúa **como su usuario**: llega exactamente a lo que el usuario puede ver
y cambiar en la interfaz web, y a nada más. Un token de lectura y escritura de un
usuario con permisos de solo lectura sigue sin poder cambiar nada.

## Peticiones y respuestas { #requests-and-responses }

```
GET /api.php/v1/projects HTTP/1.1
Host: pm.example.com
Authorization: Bearer dpp_0123456789abcdef0123456789abcdef01234567
```

```sh
curl -H "Authorization: Bearer $TOKEN" https://pm.example.com/api.php/v1/me
```

- **Dirección:** `https://<your site>/api.php/v1/...`. Cuando el servidor no pasa la
  ruta que sigue a `api.php` (algunas configuraciones de nginx), use en su lugar
  `api.php?route=/v1/...`.
- **Los cuerpos** de las peticiones POST y PATCH son objetos JSON enviados con
  `Content-Type: application/json`, de 64 KB como máximo. Los campos desconocidos se
  ignoran.
- **Las respuestas** son JSON en UTF-8. Los registros sueltos son `{"data": {...}}`.
- **Las listas** admiten `limit` (1-200, 50 de forma predeterminada) y `offset`, y devuelven
  `{"data": [...], "meta": {"limit": 50, "offset": 0, "next_offset": 50}}`.
  `next_offset` es el `offset` de la página siguiente, o `null` en la última página.
- **Los números de la cadena de consulta** (`limit`, `offset` y los filtros que
  reciben un id) son enteros no negativos; cualquier otra cosa responde
  `400 invalid_parameter`.
- **Las fechas** están en la hora local del servidor, como `YYYY-MM-DDTHH:MM:SS`; las
  fechas vacías son `null`.
- **Los errores** usan el código de estado HTTP y un cuerpo como
  `{"error": {"code": "not_found", "message": "No such task."}}`:

  | Estado | Código | Cuándo |
  | --- | --- | --- |
  | 400 | `invalid_parameter`, `invalid_body` | Un parámetro o el cuerpo no son correctos |
  | 401 | `unauthorized` | Sin token, un token desconocido, caducado o revocado, o su usuario ya no puede iniciar sesión |
  | 403 | `read_only_token` | Un token de solo lectura envió un POST o un PATCH |
  | 403 | `forbidden` | El usuario puede ver la tarea pero no cambiarla, o no puede leer sus registros |
  | 404 | `api_disabled` | La API está desactivada |
  | 404 | `not_found` | No existe ese endpoint, o no existe ese registro *para este usuario* |
  | 405 | `method_not_allowed` | La cabecera `Allow` lista los métodos |
  | 413 | `body_too_large` | El cuerpo supera los 64 KB |
  | 415 | `unsupported_media_type` | El cuerpo no se envía como `application/json` |
  | 422 | `not_saved` | El registro se rechazó al guardarlo |
  | 429 | `too_many_attempts` | 20 autenticaciones fallidas desde una misma dirección en 10 minutos |
  | 500 | `server_error` | Se anota en el registro de errores de PHP como "dotPulse API: ..." |
  | 503 | `not_installed` | dotPulse aún no está instalado |

  Una respuesta 401 lleva además `WWW-Authenticate: Bearer realm="dotPulse"`. El
  bloqueo 429 se aplica a todas las peticiones desde esa dirección, con un token
  válido o sin él, hasta que el fallo más antiguo tiene 10 minutos. Las peticiones
  sin token no cuentan como fallos.

## Endpoints { #endpoints }

| Método y ruta | Necesita | Devuelve |
| --- | --- | --- |
| `GET /v1/me` | | El usuario del token |
| `GET /v1/projects` | | Los proyectos, en una lista |
| `POST /v1/projects` | token de escritura | El nuevo proyecto (201) |
| `GET /v1/projects/{id}` | | Un proyecto |
| `GET /v1/projects/{id}/tasks` | | Las tareas del proyecto, en una lista |
| `POST /v1/projects/{id}/tasks` | token de escritura | La nueva tarea (201) |
| `GET /v1/tasks` | | Las tareas, en una lista |
| `GET /v1/tasks/{id}` | | Una tarea |
| `PATCH /v1/tasks/{id}` | token de escritura | La tarea |
| `DELETE /v1/tasks/{id}` | token de escritura | Lo que se ha borrado |
| `POST /v1/tasks/{id}/claim` | token de escritura | La tarea, reservada (201) |
| `DELETE /v1/tasks/{id}/claim` | token de escritura | La tarea, liberada |
| `GET /v1/tasks/{id}/logs` | | El registro de trabajo de la tarea, en una lista |
| `POST /v1/tasks/{id}/logs` | token de escritura | La nueva entrada del registro (201) |
| `GET /v1/users` | | Los usuarios a los que el usuario del token puede asignar tareas |

### GET /v1/me { #get-v1me }

El usuario del token: `id`, `username`, `first_name`, `last_name`, `email`, `company_id`,
`locale`, `token_scope` (`read` o `write`) y `server_time` (la hora local actual del
servidor).

### GET /v1/projects { #get-v1projects }

Los proyectos que el usuario puede ver, por nombre. Filtros: `status` (un valor de la
lista ProjectStatus, por ejemplo 3 = En curso), `company` (id de la empresa) y `q`
(texto en el nombre o el nombre corto, como mucho 100 caracteres).

```json
{
  "id": 1, "name": "Website relaunch", "short_name": "WEB",
  "company": {"id": 2, "name": "Acme"},
  "status": 3, "status_name": "In Progress", "priority": 0, "owner_id": 1,
  "start_date": "2026-11-01T09:00:00", "end_date": "2027-01-31T18:00:00",
  "percent_complete": 35.5, "color": "#1b4f9c", "description": "..."
}
```

`percent_complete` se calcula a partir de las tareas del proyecto.

### POST /v1/projects { #post-v1projects }

Crea un proyecto, como el formulario de proyectos: el usuario del token es su creador.
Campos:

| Campo | Obligatorio | |
| --- | --- | --- |
| `name` | sí | Se corta a 255 caracteres |
| `short_name` | no | Se corta a 10 caracteres; de forma predeterminada, el comienzo del nombre |
| `company_id` | no | Una empresa que el usuario puede ver. De forma predeterminada, la empresa del usuario (obligatorio si no pertenece a ninguna) |
| `description` | no | Texto |
| `start_date`, `end_date` | no | Fechas como en los registros, más abajo. El inicio es, de forma predeterminada, hoy; una fecha sin hora empieza a las 00:00 y termina a las 23:59:59 |
| `owner_id` | no | Un id de usuario; de forma predeterminada, el usuario del token |
| `status` | no | Un valor de la lista ProjectStatus (predeterminado 0, Sin definir) |
| `priority` | no | -1, 0 o 1 |

Necesita un token de escritura y permiso para añadir proyectos. Devuelve 201 y el
proyecto.

### GET /v1/projects/{id} { #get-v1projectsid }

Un proyecto.

### GET /v1/projects/{id}/tasks { #get-v1projectsidtasks }

Las tareas del proyecto que el usuario puede ver, por orden de fecha de inicio. Mismo
formato que más abajo.

### GET /v1/tasks { #get-v1tasks }

Las tareas que el usuario puede ver, por proyecto y fecha de inicio. Filtros:

- `project`: un id de proyecto;
- `assigned`: `me` o un id de usuario;
- `open`: `1` para las tareas por debajo del 100 %, `0` para las terminadas;
- `overdue`: `1` para las tareas sin terminar cuya fecha de fin ya pasó;
- `q`: texto en el nombre de la tarea (como mucho 100 caracteres).

```json
{
  "id": 12, "name": "Design review", "project_id": 1, "parent_id": null,
  "milestone": false, "dynamic": false, "owner_id": 1,
  "start_date": "2026-11-03T09:00:00", "end_date": "2026-11-05T18:00:00",
  "duration": 3, "duration_unit": "days", "status": 0, "priority": 0,
  "percent_complete": 40, "hours_worked": 6.5,
  "assignees": [{"user_id": 2, "name": "Ana Lopez", "percent": 100}],
  "depends_on": [10, 11],
  "claimed_by": {"agent": "feature-login", "user_id": 1, "since": "2026-11-03T10:15:00"}
}
```

`depends_on` lista las tareas de las que depende esta. `claimed_by` es `null` salvo
que un agente haya reservado la tarea (consulte `POST /v1/tasks/{id}/claim`).
`parent_id` es `null` en las tareas de primer nivel. `duration_unit` es `days` o
`hours`. `status` es 0 (activa) o -1 (inactiva); `priority` es -1 (baja), 0 (normal)
o 1 (alta).

### GET /v1/tasks/{id} { #get-v1tasksid }

Una tarea, con su `description`.

### PATCH /v1/tasks/{id} { #patch-v1tasksid }

Cambia los campos enviados, al menos uno de:

| Campo | |
| --- | --- |
| `percent_complete` | Un entero, 0-100. Poner el 100 % en una tarea sin fecha de fin pone la fecha de fin en el momento actual, como hace el formulario web. Se rechaza (422 `dynamic_task`) en una tarea dinámica cuyo avance viene de sus subtareas. |
| `priority` | -1, 0 o 1 |
| `name` | Texto, se corta a 255 caracteres |
| `description` | Texto |
| `start_date`, `end_date` | Fechas como en los registros, más abajo; una fecha sin hora, como al crear una tarea. Se rechazan (422 `dynamic_task`) en una tarea cuyas fechas vienen de sus subtareas; cuando *Restringir edición de tiempo de tareas* está activo, solo el propietario de la tarea, el propietario del proyecto o un administrador pueden cambiar las fechas (403 en caso contrario). Las tareas que dependen de esta se mueven como en el formulario web. |
| `assignees` | Una lista de ids de usuario (consulte `GET /v1/users`); sustituye a los asignados, cada uno al 100 % |
| `depends_on` | Una lista de ids de tareas del mismo proyecto; sustituye a las dependencias de la tarea (`[]` las quita). Una tarea no puede depender de sí misma ni de una tarea que ya depende de ella (400). |
| `parent_id` | Una tarea del mismo proyecto bajo la que mover esta, con sus subtareas; `null` la mueve al primer nivel. Se rechaza (400) bajo sí misma, una de sus subtareas o una tarea de la que depende. |

Necesita un token de escritura y permiso de edición sobre la tarea. Devuelve la
tarea.

Cuando las fechas de la tarea chocan con sus dependencias (empieza antes de que
termine una tarea de la que depende, o una tarea que depende de ella empieza antes de
que termine), la respuesta lleva una lista `warnings` junto a `data`. Las fechas no se
mueven solas: cámbielas, o cambie las dependencias, si el choque es un error. Un hito
con fecha sin hora no choca con tareas que terminen o empiecen en su mismo día.

```sh
curl -X PATCH -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"percent_complete": 100}' https://pm.example.com/api.php/v1/tasks/12
```

### POST /v1/projects/{id}/tasks { #post-v1projectsidtasks }

Añade una tarea al proyecto, con el usuario del token como propietario y creador.
Campos:

| Campo | Obligatorio | |
| --- | --- | --- |
| `name` | sí | Se corta a 255 caracteres |
| `description` | no | Texto |
| `start_date`, `end_date` | no | Fechas como en los registros, más abajo. Una fecha sin hora significa el comienzo de la jornada en `start_date` y su final en `end_date` (*Hora Inicial en el Calendario* y *Hora Final en el Calendario* en Administración del sistema). El inicio es, de forma predeterminada, hoy, y el fin, el final de la jornada del inicio. |
| `duration`, `duration_unit` | no | Un número, en `hours` (predeterminado) o `days` |
| `priority` | no | -1, 0 o 1 |
| `milestone` | no | `true` para un hito |
| `percent_complete` | no | Un entero, 0-100 (predeterminado 0), para trabajo ya empezado o terminado |
| `parent_id` | no | Una tarea del mismo proyecto que el usuario puede ver |
| `assignees` | no | Ids de usuario (consulte `GET /v1/users`), cada uno al 100 %. De forma predeterminada, el usuario del token, como en el formulario web. |
| `depends_on` | no | Ids de tareas del mismo proyecto de las que depende esta |

Necesita un token de escritura, permiso de lectura sobre el proyecto y permiso para
añadir tareas. Devuelve 201 y la tarea, con `warnings` como en `PATCH`. Los correos de asignación, los recordatorios
de vencimiento y los webhooks del proyecto siguen la configuración del sitio, como en
el formulario web.

```sh
curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"name": "Write the release notes", "end_date": "2026-12-18"}' \
  https://pm.example.com/api.php/v1/projects/1/tasks
```

### DELETE /v1/tasks/{id} { #delete-v1tasksid }

Borra una tarea creada por error. Se rechaza una tarea con subtareas (409
`has_subtasks`) o con trabajo registrado (409 `has_work`): esas se borran en las
páginas web, que borran también las subtareas y los registros. Las tareas que
dependían de ella pierden esa dependencia.

Necesita un token de escritura y permiso de borrado sobre la tarea. Devuelve
`{"data": {"id", "name", "project_id", "deleted": true, "dependents_updated": [ids]}}`.

### POST /v1/tasks/{id}/claim { #post-v1tasksidclaim }

Para agentes que trabajan en paralelo en el mismo proyecto: marca la tarea como en
manos de un agente, para que los demás no la toquen. El cuerpo da el nombre del
agente: `{"agent": "feature-login"}` (de 1 a 100 caracteres, por ejemplo la rama o el
worktree de la sesión). Gana la primera reserva; otro agente recibe 409 `claimed`
hasta que se libere. Reservar de nuevo con el mismo nombre la renueva. Los asignados
no cambian.

Necesita un token de escritura y permiso de edición sobre la tarea. Devuelve 201 y la
tarea.

### DELETE /v1/tasks/{id}/claim { #delete-v1tasksidclaim }

Termina una reserva: `?agent=feature-login` para la del propio agente (409 si es de
otro), o `?force=1` para la de cualquiera, como una sesión que se detuvo sin liberar
su tarea. Necesita un token de escritura y permiso de edición sobre la tarea. Devuelve
la tarea.

### GET /v1/users { #get-v1users }

Los usuarios a los que el usuario del token puede asignar tareas, como los muestra el
formulario de tareas: `[{"id": 2, "name": "Lopez, Ana"}]`. Sin permiso de lectura
sobre los usuarios, solo el propio usuario del token.

### GET /v1/tasks/{id}/logs { #get-v1tasksidlogs }

El registro de trabajo de la tarea, de más reciente a más antiguo, en páginas como
las demás listas: `id`, `task_id`, `creator_id`, `date`, `hours`, `summary`,
`description`, `costcode`, `problem`. Necesita permiso de lectura sobre los registros
de tareas.

### POST /v1/tasks/{id}/logs { #post-v1tasksidlogs }

Registra trabajo en una tarea, como el usuario del token. Campos:

| Campo | Obligatorio | |
| --- | --- | --- |
| `hours` | sí | 0-999, se admiten decimales |
| `date` | no | `YYYY-MM-DD` o `YYYY-MM-DDTHH:MM:SS` (también se aceptan un espacio en lugar de `T` y la hora sin segundos); de forma predeterminada, el momento actual |
| `summary`, `description` | no | Texto. El resumen se corta a 255 caracteres. |
| `costcode` | no | Se corta a 8 caracteres |
| `problem` | no | `true` marca el registro como problema |
| `percent_complete` | no | Cambia también el avance de la tarea (un entero, 0-100). Se rechaza (422 `dynamic_task`) en una tarea dinámica cuyo avance viene de sus subtareas. |

Necesita un token de escritura, permiso de edición sobre la tarea y permiso para
añadir registros de tareas, como la pestaña **Historial**. Devuelve 201 y el
registro. Los módulos complementarios que amplían el registro del formulario web
(Unit cost) no se actualizan desde la API.

```sh
curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"hours": 1.5, "summary": "Review"}' https://pm.example.com/api.php/v1/tasks/12/logs
```

## Permisos { #permissions }

Cada petición pasa las mismas comprobaciones que las páginas web, para el usuario
del token (consulte [Permisos](secure-code.md#permissions)):

- proyectos: el permiso sobre el módulo y las reglas de permitir y denegar de la
  empresa y del proyecto;
- tareas: el permiso del proyecto más el nivel de acceso de la propia tarea
  (pública, protegida, de participantes, privada, privilegiada);
- cambios: el permiso de edición sobre la tarea y, para registrar trabajo, el
  permiso para añadir registros de tareas.

Cada cambio (POST y PATCH) se anota en el [registro de auditoría](../administration/audit-and-maintenance.md#audit-log)
como `api.write`, con el método, la ruta y el nombre del token: dé a cada herramienta
o agente de IA su propio token, con su nombre.

Un registro que el usuario no puede ver responde 404, igual que un registro que no
existe, así que no se pueden sondear los ids. Un usuario desactivado (sin ningún rol)
ya no puede usar sus tokens.

## Notas sobre el servidor web { #web-server-notes }

- **Apache** pasa la cabecera `Authorization` a `mod_php`. Con PHP-FPM o CGI la copia
  el `.htaccess` de la raíz (`SetEnvIf Authorization`); sin `.htaccess`, añada la
  misma línea, o `CGIPassAuth On`, a la configuración del sitio.
- **nginx** pasa de forma predeterminada la cabecera a PHP-FPM como `HTTP_AUTHORIZATION`. Para
  las direcciones `api.php/v1/...`, el `location` de PHP debe aceptar una ruta
  después del script:

  ```nginx
  location ~ ^/api\.php(/|$) {
      fastcgi_split_path_info ^(/api\.php)(/.*)$;
      fastcgi_param PATH_INFO $fastcgi_path_info;
      include fastcgi_params;
      fastcgi_param SCRIPT_FILENAME $document_root/api.php;
      fastcgi_pass php-fpm;
  }
  ```

  Si no, use `api.php?route=/v1/...`.
- Use **HTTPS**: el token viaja en cada petición.
- Las respuestas llevan `Cache-Control: no-store`, `X-Content-Type-Options: nosniff` y
  una `Content-Security-Policy` de `default-src 'none'`, y no crean cookies. Los
  navegadores de otros sitios no pueden llamar a la API: no se envían cabeceras CORS.
