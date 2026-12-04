<?php
/**
 * Tableros (cada proyecto es un tablero) y sus roles:
 * Admin (quien crea el tablero) gestiona personas, columnas y el tablero;
 * Miembro trabaja con las tarjetas; Observador solo puede leer.
 *
 * GET    api/boards.php                                      Mis tableros, con mi rol
 * POST   api/boards.php                         {name}       Crea un tablero (yo soy el admin)
 * GET    api/boards.php?id=ID                                Tablero con columnas, personas y tarjetas
 * GET    api/boards.php?id=ID&action=search-users&q=TEXTO    Sugerencias para añadir personas (admin)
 * PATCH  api/boards.php?id=ID&action=rename     {name}       Renombra el tablero (admin)
 * DELETE api/boards.php?id=ID                                Borra el tablero (admin)
 * POST   api/boards.php?id=ID&action=member     {email, role}  Añade una persona (admin)
 * PATCH  api/boards.php?id=ID&action=member&userId=X {role}  Cambia su rol (admin)
 * DELETE api/boards.php?id=ID&action=member&userId=X         Quita a la persona (admin)
 * POST   api/boards.php?id=ID&action=leave                   Salir del tablero (miembro u observador)
 * POST   api/boards.php?id=ID&action=column     {name}       Añade una columna (admin)
 * PATCH  api/boards.php?id=ID&action=column&columnId=C {name}  Renombra una columna (admin)
 * DELETE api/boards.php?id=ID&action=column&columnId=C       Borra una columna vacía (admin)
 * PATCH  api/boards.php?id=ID&action=column-move&columnId=C {direction}  Mueve una columna (admin)
 */

// Activar el modo estricto de PHP
declare(strict_types=1);

// Cargar el kit de arranque
require_once __DIR__ . "/../../src/bootstrap.php";

use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;
use MongoDB\BSON\UTCDateTime;

// Todo este archivo exige sesión iniciada
$userId = require_login();
$id = $_GET["id"] ?? null;
$action = $_GET["action"] ?? "";

/**
 * Lee y valida un rol que se puede asignar a otra persona.
 *
 * @param mixed $role Valor recibido del cliente.
 * @return string "member" u "observer".
 */
function assignable_role(mixed $role): string
{
    if ($role !== "member" && $role !== "observer") {
        fail('El rol debe ser "member" u "observer"');
    }
    return $role;
}

/**
 * Lee un nombre obligatorio del cuerpo de la petición.
 *
 * @param string $what Qué se está nombrando, para el mensaje de error.
 * @return string
 */
function required_name(string $what): string
{
    $name = trim((string) (body()["name"] ?? ""));
    if ($name === "") {
        fail("$what necesita un nombre");
    }
    return $name;
}

/**
 * Posición de una columna dentro del tablero, o 404 si no existe.
 *
 * @param array $board Tablero cargado.
 * @param string $columnId Id de la columna.
 * @return int
 */
function column_index(array $board, string $columnId): int
{
    foreach ($board["columns"] as $i => $col) {
        if ($col["id"] === $columnId) {
            return $i;
        }
    }
    fail("Columna no encontrada", 404);
}

/**
 * Saca a una persona del tablero y de las tarjetas donde estaba asignada.
 * Las tarjetas que creó se quedan en el tablero.
 *
 * @param ObjectId $boardId Id del tablero.
 * @param ObjectId $personId Id de la persona.
 * @return void
 */
function remove_from_board(ObjectId $boardId, ObjectId $personId): void
{
    db()->boards->updateOne(
        ["_id" => $boardId],
        ['$pull' => ["members" => $personId, "observers" => $personId]],
    );
    db()->cards->updateMany(
        ["boardId" => $boardId],
        ['$pull' => ["collaborators" => $personId]],
    );
}

// Sin id: listar mis tableros o crear uno nuevo
if ($id === null) {
    // Listar los tableros donde estoy (con cualquier rol)
    if (method() === "GET") {
        $boards = [];
        $cursor = db()->boards->find(
            ["members" => $userId],
            [
                "sort" => ["createdAt" => -1],
                // board_role() necesita el tablero como array
                "typeMap" => [
                    "root" => "array",
                    "document" => "array",
                    "array" => "array",
                ],
            ],
        );
        foreach ($cursor as $b) {
            $boards[] = [
                "id" => (string) $b["_id"],
                "name" => $b["name"],
                "role" => board_role($b, $userId),
                "memberCount" => count($b["members"]),
            ];
        }
        json_response(["boards" => $boards]);
    }

    // Crear un tablero con tres columnas de inicio
    if (method() === "POST") {
        $name = trim((string) (body()["name"] ?? ""));
        if ($name === "") {
            fail("El tablero necesita un nombre");
        }
        $result = db()->boards->insertOne([
            "name" => $name,
            "ownerId" => $userId,
            "members" => [$userId],
            "observers" => [],
            "columns" => [
                ["id" => bin2hex(random_bytes(6)), "name" => "Por hacer"],
                ["id" => bin2hex(random_bytes(6)), "name" => "En curso"],
                ["id" => bin2hex(random_bytes(6)), "name" => "Hecho"],
            ],
            "createdAt" => new UTCDateTime(),
        ]);
        json_response(["id" => (string) $result->getInsertedId()], 201);
    }

    fail("Método no permitido", 405);
}

// Un tablero concreto
$boardId = oid($id);
$board = load_board_for($boardId, $userId);
$role = board_role($board, $userId);

switch (method() . ":$action") {
    // Ver un tablero: columnas, personas con su rol y tarjetas
    case "GET:":
        $cards = iterator_to_array(
            db()->cards->find(
                ["boardId" => $boardId],
                [
                    "sort" => ["position" => 1],
                    "typeMap" => [
                        "root" => "array",
                        "document" => "array",
                        "array" => "array",
                    ],
                ],
            ),
            false,
        );

        // Juntar los ids de todas las personas que salen en pantalla
        $userIds = $board["members"];
        foreach ($cards as $c) {
            $userIds[] = $c["creatorId"];
            array_push($userIds, ...$c["collaborators"]);
        }

        // Una sola consulta a users para todos
        $users = users_by_ids($userIds);

        // Personas del tablero, cada una con su rol
        $people = [];
        foreach ($board["members"] as $m) {
            if (isset($users[(string) $m])) {
                $people[] = $users[(string) $m] + [
                    "role" => board_role($board, $m),
                ];
            }
        }

        json_response([
            "board" => [
                "id" => (string) $board["_id"],
                "name" => $board["name"],
                "role" => $role,
                "columns" => $board["columns"],
                "members" => $people,
            ],
            "cards" => array_map(
                fn($c) => card_to_json($c, $role, $userId, $users),
                $cards,
            ),
            "me" => (string) $userId,
        ]);

    // Renombrar el tablero
    case "PATCH:rename":
        require_admin($board, $userId);
        $name = required_name("El tablero");
        db()->boards->updateOne(
            ["_id" => $boardId],
            ['$set' => ["name" => $name]],
        );
        json_response(["name" => $name]);

    // Borrar el tablero con todas sus tarjetas
    case "DELETE:":
        require_admin($board, $userId);
        db()->cards->deleteMany(["boardId" => $boardId]);
        db()->boards->deleteOne(["_id" => $boardId]);
        json_response(["ok" => true]);

    // Personas: sugerencias para añadir
    case "GET:search-users":
        require_admin($board, $userId);
        $q = trim((string) ($_GET["q"] ?? ""));
        if (mb_strlen($q) < 2) {
            json_response(["users" => []]);
        }
        // preg_quote evita que caracteres como "." o "*" cambien la búsqueda
        $pattern = new Regex(preg_quote($q), "i");
        $cursor = db()->users->find(
            [
                "_id" => ['$nin' => $board["members"]],
                '$or' => [["name" => $pattern], ["email" => $pattern]],
            ],
            ["sort" => ["name" => 1], "limit" => 8],
        );
        $found = [];
        foreach ($cursor as $u) {
            $found[] = public_user($u);
        }
        json_response(["users" => $found]);

    // Personas: añadir con un rol
    case "POST:member":
        require_admin($board, $userId);
        $in = body();
        $newRole = assignable_role($in["role"] ?? "member");
        $email = strtolower(trim((string) ($in["email"] ?? "")));
        $user = db()->users->findOne(["email" => $email]);
        if (!$user) {
            fail("No hay ningún usuario registrado con ese email", 404);
        }
        if (in_ids($user["_id"], $board["members"])) {
            fail("Esa persona ya está en el tablero");
        }
        $update = ['$addToSet' => ["members" => $user["_id"]]];
        if ($newRole === "observer") {
            $update['$addToSet']["observers"] = $user["_id"];
        }
        db()->boards->updateOne(["_id" => $boardId], $update);
        json_response(
            ["member" => public_user($user) + ["role" => $newRole]],
            201,
        );

    // Personas: cambiar el rol
    case "PATCH:member":
        require_admin($board, $userId);
        $personId = oid($_GET["userId"] ?? null);
        $newRole = assignable_role(body()["role"] ?? null);
        if (!in_ids($personId, $board["members"])) {
            fail("Esa persona no está en el tablero", 404);
        }
        if ((string) $personId === (string) $userId) {
            fail("El admin no puede cambiar su propio rol");
        }
        if ($newRole === "observer") {
            // Un observador no puede estar asignado a tarjetas
            db()->boards->updateOne(
                ["_id" => $boardId],
                ['$addToSet' => ["observers" => $personId]],
            );
            db()->cards->updateMany(
                ["boardId" => $boardId],
                ['$pull' => ["collaborators" => $personId]],
            );
        } else {
            db()->boards->updateOne(
                ["_id" => $boardId],
                ['$pull' => ["observers" => $personId]],
            );
        }
        json_response([
            "userId" => (string) $personId,
            "role" => $newRole,
        ]);

    // Personas: quitar a alguien
    case "DELETE:member":
        require_admin($board, $userId);
        $personId = oid($_GET["userId"] ?? null);
        if ((string) $personId === (string) $userId) {
            fail(
                "El admin no puede quitarse a sí mismo; si ya no quiere el tablero, puede borrarlo",
            );
        }
        remove_from_board($boardId, $personId);
        json_response(["ok" => true]);

    // Personas: salir del tablero
    case "POST:leave":
        if ($role === "admin") {
            fail(
                "El admin no puede salir del tablero; si ya no lo quiere, puede borrarlo",
            );
        }
        remove_from_board($boardId, $userId);
        json_response(["ok" => true]);

    // Columnas: crear
    case "POST:column":
        require_admin($board, $userId);
        $column = [
            "id" => bin2hex(random_bytes(6)),
            "name" => required_name("La columna"),
        ];
        db()->boards->updateOne(
            ["_id" => $boardId],
            ['$push' => ["columns" => $column]],
        );
        json_response(["column" => $column], 201);

    // Columnas: renombrar
    case "PATCH:column":
        require_admin($board, $userId);
        $columnId = (string) ($_GET["columnId"] ?? "");
        column_index($board, $columnId);
        $name = required_name("La columna");
        db()->boards->updateOne(
            ["_id" => $boardId, "columns.id" => $columnId],
            ['$set' => ['columns.$.name' => $name]],
        );
        json_response(["column" => ["id" => $columnId, "name" => $name]]);

    // Columnas: borrar (solo si está vacía)
    case "DELETE:column":
        require_admin($board, $userId);
        $columnId = (string) ($_GET["columnId"] ?? "");
        column_index($board, $columnId);
        $count = db()->cards->countDocuments([
            "boardId" => $boardId,
            "columnId" => $columnId,
        ]);
        if ($count > 0) {
            fail("La columna tiene tarjetas: muévelas o bórralas antes");
        }
        db()->boards->updateOne(
            ["_id" => $boardId],
            ['$pull' => ["columns" => ["id" => $columnId]]],
        );
        json_response(["ok" => true]);

    // Columnas: mover a izquierda o derecha
    case "PATCH:column-move":
        require_admin($board, $userId);
        $from = column_index($board, (string) ($_GET["columnId"] ?? ""));
        $step = (body()["direction"] ?? "") === "left" ? -1 : 1;
        $to = $from + $step;
        $columns = $board["columns"];
        if ($to < 0 || $to >= count($columns)) {
            fail("La columna ya está en el extremo");
        }
        // Intercambiar la columna con su vecina
        [$columns[$from], $columns[$to]] = [$columns[$to], $columns[$from]];
        db()->boards->updateOne(
            ["_id" => $boardId],
            ['$set' => ["columns" => $columns]],
        );
        json_response(["columns" => $columns]);

    default:
        fail("Acción no válida", 404);
}
