<?php
/**
 * Tableros (cada proyecto es un tablero).
 *
 * GET    api/boards.php                              Tableros donde soy miembro
 * POST   api/boards.php                     {name}   Crea un tablero (yo soy el dueño)
 * GET    api/boards.php?id=ID                        Tablero con columnas, miembros y tarjetas
 * POST   api/boards.php?id=ID&action=member {email}  Añade un miembro (solo dueño)
 * POST   api/boards.php?id=ID&action=column {name}   Añade una columna (solo dueño)
 * DELETE api/boards.php?id=ID                        Borra el tablero (solo dueño)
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

/**
 * Indica si el usuario es el dueño del tablero.
 *
 * @param array|object $board Tablero cargado de la base de datos.
 * @param ObjectId $userId Id del usuario actual.
 * @return bool
 */
function is_owner(array|object $board, $userId): bool
{
    return (string) $board["ownerId"] === (string) $userId;
}

// Sin id: listar mis tableros o crear uno nuevo
if ($id === null) {
    // Listar los tableros donde soy miembro
    if (method() === "GET") {
        $boards = [];
        $cursor = db()->boards->find(
            ["members" => $userId],
            ["sort" => ["createdAt" => -1]],
        );
        foreach ($cursor as $b) {
            $boards[] = [
                "id" => (string) $b["_id"],
                "name" => $b["name"],
                "isOwner" => is_owner($b, $userId),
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

// Ver un tablero: columnas, miembros y tarjetas
if (method() === "GET" && $action === "") {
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

    json_response([
        "board" => [
            "id" => (string) $board["_id"],
            "name" => $board["name"],
            "isOwner" => is_owner($board, $userId),
            "columns" => $board["columns"],
            "members" => array_values(
                array_filter(
                    array_map(
                        fn($m) => $users[(string) $m] ?? null,
                        $board["members"],
                    ),
                ),
            ),
        ],
        "cards" => array_map(
            fn($c) => card_to_json($c, $userId, $users),
            $cards,
        ),
        "me" => (string) $userId,
    ]);
}