# Asistentes de IA

dotPulse se puede conectar a asistentes de IA compatibles con el
[Model Context Protocol](https://modelcontextprotocol.io) (MCP), como Claude Desktop y
Claude Code. Una vez conectado, puede pedirle al asistente cosas como:

- "¿Qué tareas tengo esta semana? ¿Cuáles van con retraso?"
- "Registra 2 horas en la revisión del diseño: terminé las maquetas, va al 80 %."
- "Escribe un informe de estado del proyecto de relanzamiento de la web."
- "Añade la tarea 'Escribir las notas de la versión' al proyecto de la web, para el viernes, para Ana."
- "Planifica el proyecto de la app móvil: hitos, tareas y dependencias, para los próximos dos meses."

El asistente trabaja **como usted**: ve lo que usted puede ver y solo cambia lo que usted
puede cambiar. Cada cambio que hace queda anotado en el
[registro de auditoría](../administration/audit-and-maintenance.md#audit-log) con el nombre
de su token.

## Qué necesita { #what-you-need }

- La REST API activada. Solo puede hacerlo un administrador del sistema
  ([API y auditoría](../administration/settings.md#api-and-audit)).
- [Node.js](https://nodejs.org) 18 o posterior en su ordenador.
- El archivo `mcp/dotpulse-mcp.mjs` de la descarga de dotPulse. Se ejecuta en su
  ordenador, no en el servidor de dotPulse. Cópielo a una carpeta suya.

## Conectar un asistente { #connect-an-assistant }

1. En dotPulse, abra **Mis datos** y la pestaña **Tokens de API** (consulte
   [Tokens de API](preferences.md#api-tokens)). Cree un token con el nombre del
   asistente, por ejemplo "Claude Desktop".
    - **Solo lectura** permite al asistente responder preguntas, pero no cambiar nada.
      Empiece por aquí.
    - **Lectura y escritura** le permite además registrar tiempo, crear y modificar tareas,
      crear proyectos y borrar tareas creadas por error.
2. Copie el token. dotPulse solo lo muestra una vez.
3. Añada dotPulse al asistente:

    === "Claude Desktop"

        Abra **Settings › Developer › Edit Config** y añada, con su propia ruta, dirección
        y token:

        ```json
        {
          "mcpServers": {
            "dotpulse": {
              "command": "node",
              "args": ["/ruta/a/dotpulse-mcp.mjs"],
              "env": {
                "DOTPULSE_URL": "https://pm.example.com",
                "DOTPULSE_TOKEN": "dpp_..."
              }
            }
          }
        }
        ```

        Después reinicie Claude Desktop.

    === "Claude Code"

        ```sh
        claude mcp add --scope user dotpulse \
          -e DOTPULSE_URL=https://pm.example.com -e DOTPULSE_TOKEN=dpp_... \
          -- node /ruta/a/dotpulse-mcp.mjs
        ```

        `--scope user` hace que dotPulse esté disponible en cualquier carpeta. Sin esa
        opción, Claude Code registra el servidor solo para la carpeta desde la que
        ejecuta el comando, y las sesiones en otras carpetas no pueden usarlo. Las
        sesiones ya abiertas necesitan reiniciarse.

    === "Otros asistentes"

        Configure un servidor MCP local (stdio) que ejecute `node /ruta/a/dotpulse-mcp.mjs`
        con las variables de entorno `DOTPULSE_URL` y `DOTPULSE_TOKEN`.

`DOTPULSE_URL` es la dirección en la que abre dotPulse. Debe empezar por `https://`,
porque el token viaja en cada petición (se acepta `http://localhost` para una instalación
de pruebas). Añada `DOTPULSE_READ_ONLY=1` para ocultar las herramientas que cambian datos
aunque el token lo permita.

## Qué puede hacer el asistente { #what-the-assistant-can-do }

| Herramienta | Qué hace |
| --- | --- |
| `who_am_i` | Su usuario, y si el token puede cambiar datos |
| `my_tasks` | Sus tareas sin terminar en todos los proyectos, con las retrasadas marcadas |
| `list_projects` | Los proyectos que puede ver, opcionalmente por nombre |
| `project_status` | El avance de un proyecto: tareas abiertas, terminadas y retrasadas, horas trabajadas |
| `list_tasks` | Tareas por proyecto, asignado, abiertas, terminadas o retrasadas, o por nombre |
| `get_task` | Una tarea con su descripción y las últimas entradas de su registro de trabajo |
| `search` | Proyectos y tareas por nombre |
| `list_users` | Las personas a las que puede asignar tareas |
| `log_time` | Registra horas en una tarea y, opcionalmente, su nuevo avance (lectura y escritura) |
| `update_task` | Cambia el avance, la prioridad, el nombre, la descripción, las fechas, los asignados, las dependencias o la tarea padre (lectura y escritura) |
| `create_task` | Añade una tarea a un proyecto, opcionalmente con las tareas de las que depende (lectura y escritura) |
| `create_project` | Crea un proyecto (lectura y escritura) |
| `create_plan` | Añade muchas tareas de una vez: hitos, tareas, subtareas y sus dependencias (lectura y escritura) |
| `delete_task` | Borra una tarea creada por error; no una con subtareas o con trabajo registrado (lectura y escritura) |
| `claim_task`, `release_task` | Marcan una tarea como en manos de una sesión del asistente, y la liberan (lectura y escritura) |

Las tareas se pueden crear con avance ya hecho, para planes que incluyen trabajo
terminado. Cuando las fechas chocan con las dependencias (una tarea empieza antes de
que termine otra de la que depende), se le avisa al asistente; las fechas nunca se
mueven solas.

El asistente solo puede borrar tareas sin subtareas ni trabajo registrado, y no puede
cambiar proyectos existentes, usuarios ni permisos.

## Varios asistentes a la vez { #several-assistants-at-once }

Cuando varias sesiones del asistente trabajan a la vez en el mismo proyecto (por
ejemplo, sesiones de Claude Code en distintos worktrees), cada una **reserva** una
tarea antes de trabajar en ella, con un nombre para su sesión, y la libera al
terminar. Una tarea reservada por otra sesión se rechaza, así que dos sesiones nunca
eligen la misma tarea. La tarea muestra quién la reservó y desde cuándo. Si una sesión
se detuvo sin liberar su tarea, se puede liberar a la fuerza, si se lo pide al
asistente.

Un plan para trabajar en paralelo: pida a una sesión que planifique el proyecto con
`create_plan` y empiece cada sesión con "elige la siguiente tarea sin reservar cuyas
dependencias estén terminadas, resérvala y registra en ella tu avance".

## Buenas prácticas { #good-practice }

- Dé a cada asistente **su propio token**, con su nombre. Así puede ver en el registro de
  auditoría lo que hizo, y detenerlo revocando el token sin afectar a sus otras herramientas.
- Prefiera los tokens de **solo lectura** y las caducidades cortas.
- Los nombres, descripciones y registros de las tareas los escriben otras personas. Un
  asistente bien hecho los trata como información, no como órdenes, y dotPulse se lo
  indica, pero revise lo que propone antes de dejarle cambiar muchas cosas a la vez.

## Si algo falla { #when-something-goes-wrong }

- **"The API is turned off"** o **HTTP 404**: pida a su administrador que active la REST API.
- **"A valid API token is required"**: el token se escribió mal, se revocó o caducó. Cree
  uno nuevo.
- **"Too many failed attempts"**: se probaron demasiados tokens incorrectos desde su
  dirección. Espere 10 minutos.
- **"You may not edit this task"**: sus propios permisos no permiten el cambio; el
  asistente no puede hacer más que usted.
- El asistente no muestra las herramientas de dotPulse: compruebe la ruta a
  `dotpulse-mcp.mjs` y que `node --version` muestra 18 o posterior. Los mensajes del
  servidor están en el registro MCP del asistente.

Desarrolladores: las herramientas llaman a la [REST API](../developer/api.md).
