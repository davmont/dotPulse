# GitHub

Los equipos que guardan su código en GitHub pueden ver el trabajo de código en las
tareas de dotPulse a las que pertenece. Mencione una tarea como **DP-** seguido de su
número (el número de la dirección de la tarea, `task_id=123`) en el título, la
descripción o el nombre de la rama de un pull request:

- `Corregir la caducidad del inicio de sesión (DP-123)`
- una rama llamada `feature/DP-123-login`

Cuando el pull request se abre, se fusiona o se cierra, una GitHub Action añade un
registro en la tarea 123:

| Resumen | Descripción |
| --- | --- |
| PR acme/web#45 merged: Corregir la caducidad del inicio de sesión (DP-123) | Pull request acme/web#45 merged into main by octocat, su título y su dirección |

Los registros se escriben en inglés y tienen **0 horas**: anotan lo que ha pasado, y
cada persona sigue registrando su propio tiempo. La Action nunca cambia el avance ni el
estado de una tarea. Un pull request que menciona varias tareas se registra en cada una
(20 como máximo), y volver a ejecutar el mismo workflow no añade nada dos veces.

Los registros se escriben como un usuario de dotPulse, normalmente uno creado para
esto, llamado "GitHub". Aparecen en la pestaña **Historial** de la tarea y en los
informes como cualquier otro registro, y cada uno queda anotado en el
[registro de auditoría](../administration/audit-and-maintenance.md#audit-log).

## Configurarlo { #set-it-up }

Necesita la REST API activada
([API y auditoría](../administration/settings.md#api-and-audit)) y poder cambiar la
configuración del repositorio de GitHub.

1. En dotPulse, cree un usuario llamado **GitHub** (consulte
   [Usuarios](../administration/users.md)) con un rol que pueda registrar trabajo en los
   proyectos de que se trate. No necesita ningún otro permiso.
2. Entre como ese usuario, abra **Mis datos** y la pestaña **Tokens de API** (consulte
   [Tokens de API](preferences.md#api-tokens)) y cree un token de **Lectura y escritura**
   con el nombre del repositorio. Cópielo: dotPulse solo lo muestra una vez.
3. En el repositorio de GitHub, abra **Settings › Secrets and variables › Actions**:
    - en la pestaña **Secrets**, añada `DOTPULSE_TOKEN` con el token;
    - en la pestaña **Variables**, añada `DOTPULSE_URL` con la dirección de su sitio
      dotPulse, por ejemplo `https://pm.example.com`. Debe empezar por `https://`.
4. Añada el archivo `.github/workflows/dotpulse.yml` al repositorio (hay una copia en
   `integrations/github/example/` de la descarga de dotPulse):

    ```yaml
    name: dotPulse
    on:
      pull_request:
        types: [opened, reopened, ready_for_review, edited, closed]
    permissions: {}
    jobs:
      log:
        runs-on: ubuntu-latest
        timeout-minutes: 5
        steps:
          - uses: davmont/dotPulse/integrations/github@v3.3.4
            with:
              url: ${{ vars.DOTPULSE_URL }}
              token: ${{ secrets.DOTPULSE_TOKEN }}
    ```

    Fije una etiqueta de versión acorde con su sitio (o un SHA de commit) cuando pase un
    token de escritura; `@master` sigue la última versión publicada.

5. Abra un pull request con `DP-` y el número de una tarea de prueba en el título. Su
   pestaña **Checks** muestra el workflow *dotPulse*, y la tarea tiene un registro nuevo.

## Qué se registra { #what-is-logged }

| En GitHub | Resumen del registro |
| --- | --- |
| Se abre un pull request (o se abre como borrador, o se reabre) | PR *repositorio*#*número* opened: *título* |
| Un borrador se marca como listo para revisión | PR … ready for review: … |
| Se edita el título o la descripción para mencionar una tarea nueva | PR … linked: … (solo en la tarea nueva) |
| Se fusiona el pull request | PR … merged: … |
| Se cierra el pull request sin fusionarlo | PR … closed: … |

### Commits enviados sin pull request { #commits-pushed-without-a-pull-request }

Los equipos que envían directamente a una rama pueden registrar también los commits que
mencionan una tarea. Añada a la sección `on:` del workflow:

```yaml
  push:
    branches: [main]
```

Cada envío añade entonces un registro por tarea con los commits que la mencionan (20
como máximo, con sus direcciones). Los commits ya enviados a otra rama no se registran
de nuevo. Si su equipo también fusiona pull requests en `main`, el commit combinado de
un pull request se registra además del pull request: use `push` solo si su equipo no
trabaja con pull requests.

### Otro prefijo { #another-prefix }

El prefijo es `DP` por defecto, en mayúsculas o no (`dp-123` vale). Para usar otro,
añada `prefix: WEB` bajo `with:`; las referencias son entonces `WEB-123`. El prefijo es
una letra seguida de hasta 9 letras o cifras.

## Si algo falla { #when-something-goes-wrong }

El log del workflow en GitHub (la pestaña **Actions** y luego la ejecución) dice qué ha
hecho con cada tarea. Sus mensajes están en inglés.

- **Un aviso amarillo "no such task, or the token's user may not log work on it"**: el
  número es incorrecto, o el usuario GitHub no puede registrar trabajo en el proyecto de
  esa tarea. El workflow termina bien de todos modos.
- **El workflow falla con "This token can only read"**: cree un token de **Lectura y
  escritura**.
- **El workflow falla con "A valid API token is required" o "This user may not log
  in"**: el token se revocó o ha caducado, o el usuario GitHub ya no puede entrar. Cree
  un token nuevo y actualice el secreto.
- **El workflow falla con "is the API turned on?"**: active la REST API o revise
  `DOTPULSE_URL`.
- **Los pull requests de forks no se registran**: GitHub no da los secretos a los
  workflows de los pull requests que vienen de forks (tampoco si el fork ya se borró). El
  workflow lo indica y termina
  bien. Para registrarlos, escriba `pull_request_target` en lugar de `pull_request` en el
  workflow: entonces se ejecuta con los secretos del repositorio. La Action no ejecuta el
  código del fork, pero cualquiera que abra un pull request podrá añadir registros en las
  tareas en las que el usuario GitHub puede registrar trabajo. Hágalo solo si lo acepta.
- **Los pull requests de Dependabot fallan con token vacío**: los pull requests de
  Dependabot solo reciben los secretos añadidos en
  **Settings › Secrets and variables › Dependabot**.

Para desarrolladores, la Action está en `integrations/github/` del repositorio; usa la
[REST API](../developer/api.md) y nada más.
