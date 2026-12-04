# Task'em

Gestor de proyectos estilo kanban para la asignatura Cliente-Servidor. Cada proyecto es un **tablero** con columnas y tarjetas, y cada tarjeta tiene su **checklist** de objetivos y sus personas asignadas.

 **URL:** <https://taskem.onrender.com/>

- **Cliente:** HTML, Bootstrap 5 y JavaScript sin frameworks (`fetch` + JSON).
- **Servidor:** PHP 8.3 con sesiones, que guarda los datos en **MongoDB Atlas** y vuelve a comprobar todos los permisos.

## Roles por tablero

Cada persona tiene un rol en cada tablero:

| Acción | Admin | Miembro | Observador |
|---|---|---|---|
| Ver el tablero y sus tarjetas | ✅ | ✅ | ✅ |
| Crear, editar y mover tarjetas (arrastrar) | ✅ | ✅ | ❌ |
| Añadir, tachar y borrar objetivos | ✅ | ✅ | ❌ |
| Asignar personas a una tarjeta | ✅ | ✅ | ❌ |
| Borrar una tarjeta | ✅ cualquiera | ✅ solo las suyas | ❌ |
| Crear, renombrar, mover y borrar columnas | ✅ | ❌ | ❌ |
| Añadir personas, cambiar su rol o quitarlas | ✅ | ❌ | ❌ |
| Renombrar o borrar el tablero | ✅ | ❌ | ❌ |
| Salir del tablero | ❌ | ✅ | ✅ |

- El **admin** es quien crea el tablero, y solo hay uno.
- Las personas asignadas a una tarjeta solo indican quién trabaja en ella: no dan permisos extra.
- Una columna con tarjetas no se puede borrar.
- Si un miembro pasa a observador, deja de estar asignado a las tarjetas.

La interfaz esconde lo que tu rol no permite, pero **quien manda es el servidor**: aunque alguien llame a la API a mano, recibirá un `403`.

## Estructura

```
taskem/
├── Dockerfile             # PHP 8.3 + Apache + extensión mongodb + Composer
├── docker-compose.yml     # levanta la web en http://localhost:8000
├── composer.json          # dependencia mongodb/mongodb
├── .env.example           # plantilla de configuración (copiar a .env)
├── src/
│   └── bootstrap.php      # .env, conexión a Mongo, sesión, roles y permisos
└── public/                # raíz web
    ├── index.html         # login y registro
    ├── boards.html        # mis tableros
    ├── board.html         # tablero kanban
    ├── css/styles.css
    ├── js/
    │   ├── api.js         # cliente fetch común, avisos y logout
    │   ├── auth.js        # login y registro
    │   ├── boards.js      # lista de tableros
    │   └── board.js       # columnas, arrastrar y soltar, modal de tarjeta, personas
    └── api/
        ├── auth.php
        ├── boards.php
        └── cards.php
```

## Colecciones de MongoDB

**users**
```js
{ _id, name, email, passwordHash, createdAt }
```

**boards**
```js
{ _id, name, ownerId, members: [userId], observers: [userId],
  columns: [{ id, name }], createdAt }
```

- `ownerId` es el admin.
- `members` son todas las personas con acceso (admin incluido).
- `observers` son las que solo pueden mirar.

**cards**
```js
{ _id, boardId, columnId, title, description, position,
  creatorId, collaborators: [userId],
  objectives: [{ id, text, done, doneBy }], createdAt }
```

`collaborators` guarda las personas asignadas a la tarjeta.

Las columnas van dentro del tablero porque son pocas y siempre se leen juntas. Las tarjetas van en su propia colección porque crecen y se modifican por separado.

## API

Todas las rutas devuelven JSON y, salvo login y registro, requieren sesión iniciada.

### Usuarios

| Método | Ruta | Qué hace |
|---|---|---|
| POST | `api/auth.php?action=register` | Crea una cuenta `{name, email, password}` |
| POST | `api/auth.php?action=login` | Inicia sesión `{email, password}` |
| POST | `api/auth.php?action=logout` | Cierra sesión |
| GET | `api/auth.php?action=me` | Usuario actual |

### Tableros

| Método | Ruta | Qué hace |
|---|---|---|
| GET | `api/boards.php` | Mis tableros, con mi rol en cada uno |
| POST | `api/boards.php` | Crea tablero `{name}` (yo soy el admin) |
| GET | `api/boards.php?id=ID` | Tablero con columnas, personas y tarjetas |
| PATCH | `api/boards.php?id=ID&action=rename` | Renombra `{name}` (admin) |
| DELETE | `api/boards.php?id=ID` | Borra el tablero y sus tarjetas (admin) |
| GET | `api/boards.php?id=ID&action=search-users&q=TEXTO` | Sugerencias para añadir personas (admin) |
| POST | `api/boards.php?id=ID&action=member` | Añade persona `{email, role}` (admin) |
| PATCH | `api/boards.php?id=ID&action=member&userId=X` | Cambia su rol `{role}` (admin) |
| DELETE | `api/boards.php?id=ID&action=member&userId=X` | Quita a la persona (admin) |
| POST | `api/boards.php?id=ID&action=leave` | Salir del tablero (miembro u observador) |
| POST | `api/boards.php?id=ID&action=column` | Añade columna `{name}` (admin) |
| PATCH | `api/boards.php?id=ID&action=column&columnId=C` | Renombra columna `{name}` (admin) |
| DELETE | `api/boards.php?id=ID&action=column&columnId=C` | Borra columna vacía (admin) |
| PATCH | `api/boards.php?id=ID&action=column-move&columnId=C` | Mueve columna `{direction: "left" o "right"}` (admin) |

### Tarjetas (admin y miembros)

| Método | Ruta | Qué hace |
|---|---|---|
| POST | `api/cards.php` | Crea tarjeta `{boardId, columnId, title, description}` |
| PATCH | `api/cards.php?id=ID&action=move` | Mueve a otra columna `{columnId}` |
| PATCH | `api/cards.php?id=ID&action=edit` | Edita `{title, description}` |
| DELETE | `api/cards.php?id=ID` | Borra (admin, o el miembro que la creó) |
| POST | `api/cards.php?id=ID&action=assignee` | Asigna persona `{userId}` |
| DELETE | `api/cards.php?id=ID&action=assignee&userId=X` | Quita persona asignada |
| POST | `api/cards.php?id=ID&action=objective` | Añade objetivo `{text}` |
| DELETE | `api/cards.php?id=ID&action=objective&objectiveId=X` | Borra objetivo |
| PATCH | `api/cards.php?id=ID&action=toggle` | Tacha o destacha `{objectiveId}` |

## Cómo ejecutarlo con Docker

Solo necesitas Docker Desktop. La imagen ya trae PHP 8.3, Apache, la extensión de MongoDB y Composer.

```bash
cd taskem
cp .env.example .env        # en Windows: copy .env.example .env
# edita .env y pega tu MONGODB_URI de Atlas
docker compose up --build
```

Abre <http://localhost:8000>. Los cambios en `public/` y `src/` se ven al recargar, sin reconstruir. Si cambias `composer.json`, vuelve a ejecutar `docker compose up --build`.

### MongoDB Atlas

1. Crea un clúster gratuito (M0) en [cloud.mongodb.com](https://cloud.mongodb.com).
2. En **Database Access**, crea un usuario con contraseña.
3. En **Network Access**, añade tu IP (o `0.0.0.0/0` si la vas a desplegar en Render).
4. En **Connect → Drivers**, copia la cadena `mongodb+srv://…` y pégala en `MONGODB_URI` del `.env`.

> ⚠️ Nunca subas el archivo `.env` al repositorio: contiene la contraseña de Atlas. Ya está en `.gitignore`.

## Despliegue en Render

La versión en línea está en <https://taskem.onrender.com/>, desplegada en [Render](https://render.com) como **Web Service** con el mismo `Dockerfile`.

- Apache escucha en el puerto de la variable `PORT` (Render usa 10000; en local se queda en 80).
- La cookie de sesión se marca como `secure` cuando la petición llega por HTTPS.
- En Render solo hay que definir las variables `MONGODB_URI` y `MONGODB_DB`. `APP_DEBUG` no se pone en producción.
- En Atlas, **Network Access** permite `0.0.0.0/0`, porque el plan gratuito de Render no tiene IP fija.
- Cada `git push` a `main` vuelve a desplegar la web automáticamente.

> El plan gratuito se duerme tras un rato sin visitas, así que la primera carga puede tardar casi un minuto.

## Cómo probar los roles

1. Crea una cuenta y un tablero: eres su admin.
2. Registra otra cuenta en una ventana de incógnito.
3. Desde la primera, en "Personas", busca la segunda cuenta y añádela como miembro.
4. Con la segunda cuenta (recargando la página) puedes crear y mover tarjetas, pero no ves los botones de columna.
5. Cámbiala a observador: todo pasa a solo lectura.

## Limitaciones conocidas

- El tablero no se actualiza solo: para ver los cambios de otra persona hay que recargar.
- Las tarjetas no se reordenan dentro de una columna; al moverlas se añaden al final.
