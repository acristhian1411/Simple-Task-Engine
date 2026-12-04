# Plataforma unificada de gestión de proyectos

Consolidación de tres aplicaciones independientes en un único sistema, para
eliminar logins fragmentados y habilitar vínculos cruzados entre tareas,
bugs y componentes de software (con fines de métricas y reportes).

## Origen del proyecto

Este proyecto nace de la fusión de tres apps que antes vivían por separado:

| App original                            | Función                                                                                             | Stack original                              |
| --------------------------------------- | --------------------------------------------------------------------------------------------------- | ------------------------------------------- |
| **SimpleTask Engine (STE)**             | Gestión de proyectos estilo Kanban (tableros, listas, tareas, subtareas, dependencias entre tareas) | Base del proyecto actual                    |
| **Circular Docs**                       | Gestión de componentes de software y sus dependencias                                               | Express + React/Vite + SQLite               |
| **Use Cases – Manual Testing Flow App** | Gestión de casos de prueba manuales (QA)                                                            | SvelteKit + Tailwind + Drizzle ORM + SQLite |

**Motivación:** antes había que iniciar sesión en tres apps distintas para
ver información relacionada (por ejemplo, qué tarea está resolviendo un
bug, o en qué módulo se está trabajando). Unificar todo permite:

- Un solo login para todo el equipo.
- Vincular tareas con bugs y con componentes/módulos del sistema.
- Sacar métricas y estadísticas cruzando los tres dominios (Kanban, QA,
  Componentes).

## Stack

- **Backend:** Laravel (API)
- **Frontend:** SvelteKit + TailwindCSS
- **Base de datos:** PostgreSQL (infraestructura administrada por separado,
  fuera de este `docker-compose.yml`)
- **Contenedores:** Docker / Docker Compose

## Arquitectura de dominios

```
Identidad (users, extension_tokens)
   │
   ├── Kanban (boards, lists, tasks, subtasks, task_dependencies)
   │        │
   │        ├── task_component  ──┐
   │        └── task_bug       ──┼── vínculos cruzados
   │                              │
   ├── Componentes (components, component_dependencies) ◄┘
   │        │
   │        └── module_id (FK)
   │
   └── QA / Testing (test_cases, test_steps, test_case_actors, bugs, recordings)
```

- `components` unifica lo que antes eran `components` (Circular Docs) y
  `modules` (Use Cases), con jerarquía propia y dependencias con nivel de
  criticidad (`critical` / `optional`) — el mismo patrón que ya usaban las
  dependencias entre tareas de STE.
- `task_component` y `task_bug` son tablas puente que permiten asignar una
  tarea a un componente/módulo o a un bug específico.
- `comments`, `audits` y `recordings` son polimórficas y se pueden asociar
  a tareas, bugs, casos de prueba o componentes indistintamente.

## Estructura de servicios (Docker)

| Servicio       | Descripción                                                                 | Puerto  |
| -------------- | --------------------------------------------------------------------------- | ------- |
| `back-task`    | PHP-FPM con la app Laravel                                                  | interno |
| `back-nginx`   | Nginx sirviendo la API                                                      | `18081` |
| `front-dev`    | SvelteKit en modo desarrollo (Vite)                                         | `5174`  |
| `front-prod`   | SvelteKit compilado para producción                                         | `4173`  |
| `backend-init` | Job de una sola corrida: instala dependencias de Composer y ajusta permisos | —       |

La base de datos PostgreSQL se administra en infraestructura aparte y no
forma parte de este `docker-compose.yml`.

## Instalación

### Requisitos previos

- Docker y Docker Compose instalados
- `make`
- Acceso a la instancia de PostgreSQL (host, puerto, usuario, base y
  contraseña) ya provisionada

### Pasos

1. Cloná el repositorio y entrá a la carpeta del proyecto.

2. Copiá el archivo de variables de entorno y completalo con los datos de
   tu Postgres externo y demás configuración necesaria:

   ```bash
   cp .env.example .env
   ```

3. Construí las imágenes:

   ```bash
   make build
   ```

4. Instalá las dependencias de Composer y ajustá permisos (corre el
   servicio `backend-init` una sola vez):

   ```bash
   make init
   ```

5. Levantá todos los servicios:

   ```bash
   make up
   ```

6. Corré las migraciones contra la base Postgres externa:

   ```bash
   make migrate
   ```

7. La API queda disponible en `http://localhost:18081/api` y el frontend
   de desarrollo en `http://localhost:5174`. El frontend compilado queda en
   `http://localhost:4173`.

## Uso del Makefile

| Comando                                      | Qué hace                                                                           |
| -------------------------------------------- | ---------------------------------------------------------------------------------- |
| `make build`                                 | Construye todas las imágenes de los servicios                                      |
| `make up`                                    | Levanta todos los contenedores en segundo plano                                    |
| `make down`                                  | Detiene y elimina los contenedores                                                 |
| `make restart`                               | Equivale a `down` seguido de `up`                                                  |
| `make logs`                                  | Sigue los logs de todos los servicios (últimas 150 líneas)                         |
| `make nginx-logs`                            | Sigue los logs solo de `back-nginx`                                                |
| `make ps`                                    | Lista el estado de los contenedores                                                |
| `make shell`                                 | Abre una shell dentro del contenedor `back-task`                                   |
| `make composer CMD="require paquete/nombre"` | Corre un comando de Composer dentro de `back-task`                                 |
| `make artisan CMD="make:model Bug -m"`       | Corre un comando de `php artisan` dentro de `back-task`                            |
| `make migrate`                               | Corre `php artisan migrate --force`                                                |
| `make migrate-fresh`                         | Corre `php artisan migrate:fresh --force` (borra y recrea todo — usar con cuidado) |
| `make import-use-cases SQLITE_FILE=...`      | Importa datos estructurados desde un archivo SQLite de use_cases                   |
| `make init`                                  | Corre el servicio `backend-init` (composer install + permisos)                     |
| `make front-shell`                           | Abre una shell dentro del contenedor `front-dev`                                   |
| `make front-install`                         | Corre `pnpm install` dentro de `front-dev`                                         |
| `make front-build`                           | Reconstruye la imagen de `front-prod`                                              |

### Ejemplos

```bash
# Crear un nuevo modelo con su migración
make artisan CMD="make:model Component -m"

# Instalar una dependencia de PHP
make composer CMD="require spatie/laravel-activitylog"

# Ver el estado de los contenedores
make ps
```

### Importar Use Cases

Después de reconstruir la imagen y correr `make migrate`, el archivo SQLite puede importarse sin copiarlo al contenedor:

```bash
make build
make migrate
make import-use-cases SQLITE_FILE=../use_cases/sqlite.db DRY_RUN=1
make import-use-cases SQLITE_FILE=../use_cases/sqlite.db
```

El modo `DRY_RUN=1` valida y revierte la transacción. La importación conserva IDs de origen mediante una tabla de correspondencias y puede repetirse con el mismo `source-key`. Migra tablas, comentarios, auditorías y metadatos de grabaciones; no copia videos ni logs. Las auditorías que apunten a casos o bugs ya eliminados se omiten y se reportan por ID. Los tokens de extensión importados quedan revocados y las contraseñas de usuarios migrados deben asignarse/restablecerse administrativamente.

### Análisis estático (Psalm)

Los informes JSON de [Psalm](https://psalm.dev) se importan a la tabla de bugs y se ven en la sección **Psalm** de la app (`/psalm`).

Generá el informe con:

```bash
vendor/bin/psalm --report=psalm/psalm-report.json
```

Después subilo desde **Psalm → Subir informe** (o por API: `POST /api/psalm/import` con el archivo en el campo `file`).

- Los hallazgos importados quedan marcados con `is_psalm = true` y **no se mezclan con los bugs manuales**: el listado de `/bugs` muestra solo los manuales por defecto; se puede cambiar con el filtro de origen (`manual`, `psalm`, `all`).
- Cada hallazgo se identifica con un **fingerprint estable**: `sha1(tipo|archivo|mensaje|fragmento)#ordinal`, sin línea ni columna. Subir el mismo informe dos veces **no duplica nada**: los hallazgos existentes se actualizan y los que ya no aparecen se marcan como `resolved` (no se borra nada).
- El informe se procesa **por streaming** (se recorre el archivo por bloques y se procesa un hallazgo a la vez), así que el consumo de memoria no crece con el tamaño del informe. Se aceptan archivos de hasta **64 MB** (~40.000 hallazgos).
- Un hallazgo borrado a mano **se restaura** al reimportar, conservando su id: no se pierden los vínculos con las tareas.
- La severidad de Psalm (`error`/`warning`/`info`) se guarda en `psalm_severity`; además se mapea a `bugs.severity` (`critical`/`medium`/`low`) para el dashboard.
- Las categorías se calculan con las reglas de `backend/config/psalm-categories.php`.
- Desde un hallazgo se puede **crear una tarea** asignada a un miembro del tablero, que queda vinculada al bug (`relation_type: fixes`).

Endpoints: `POST /api/psalm/import`, `GET /api/psalm/summary`, `GET /api/psalm/files`, `GET /api/psalm/imports`, y `GET /api/bugs?source=manual|psalm|all` con los filtros `psalm_severity`, `psalm_category`, `psalm_type` y `psalm_file`.

## Migraciones

Las migraciones específicas del dominio unificado (`components`,
`component_dependencies`, `test_cases`, `test_steps`, `test_case_actors`,
`bugs`, `recordings`, `extension_tokens`, `comments`, `audits`,
`task_component`, `task_bug`, y el alter de `tasks` para sumar
`component_id`/`assigned_to`) viven en `database/migrations/` con prefijo
de fecha `2025_06_01_*`, pensadas para correr **después** de las
migraciones originales de STE (`users`, `boards`, `lists`, `tasks`,
`subtasks`, `task_dependencies`).

Si tus migraciones de STE tienen timestamps posteriores a esa fecha,
renombrá los prefijos para que el orden de ejecución sea correcto.
