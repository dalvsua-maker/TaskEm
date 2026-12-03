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

use MongoDB\BSON\UTCDateTime;

// Todo este archivo exige sesión iniciada
$userId = require_login();
$id = $_GET["id"] ?? null;
$action = $_GET["action"] ?? "";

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

    default:
        fail("Acción no válida", 404);
}
