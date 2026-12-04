<?php
/**
 * Tarjetas, personas asignadas y objetivos (checklist). Los permisos
 * dependen del rol en el tablero:
 *   - Admin y miembros: crean, editan y mueven tarjetas, gestionan la
 *     checklist y asignan personas.
 *   - Borrar una tarjeta: el admin cualquiera, un miembro solo las que creó.
 *   - Observadores: solo lectura (todo esto les devuelve 403).
 *
 *   POST   api/cards.php                          {boardId, columnId, title, description}
 *   PATCH  api/cards.php?id=ID&action=move        {columnId}
 *   PATCH  api/cards.php?id=ID&action=edit        {title, description}
 *   DELETE api/cards.php?id=ID                                         (admin o creador)
 *   POST   api/cards.php?id=ID&action=assignee    {userId}
 *   DELETE api/cards.php?id=ID&action=assignee&userId=X
 *   POST   api/cards.php?id=ID&action=objective   {text}
 *   DELETE api/cards.php?id=ID&action=objective&objectiveId=X
 *   PATCH  api/cards.php?id=ID&action=toggle      {objectiveId}
 */
declare(strict_types=1);
require_once __DIR__ . "/../../src/bootstrap.php";

use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;

$userId = require_login();
$id = $_GET["id"] ?? null;
$action = $_GET["action"] ?? "";

/**
 * Siguiente posición libre al final de una columna.
 *
 * @param ObjectId $boardId Id del tablero.
 * @param string $columnId Id de la columna.
 * @return float Posición mayor de la columna + 1, o 1.0 si está vacía.
 */
function next_position(ObjectId $boardId, string $columnId): float
{
    $last = db()->cards->findOne(
        ["boardId" => $boardId, "columnId" => $columnId],
        ["sort" => ["position" => -1]],
    );
    return $last ? (float) $last["position"] + 1 : 1.0;
}

/**
 * Comprueba si una columna pertenece al tablero.
 *
 * @param array $board Tablero cargado.
 * @param string $columnId Id de la columna.
 * @return bool True si la columna existe en ese tablero.
 */
function column_exists(array $board, string $columnId): bool
{
    foreach ($board["columns"] as $col) {
        if ($col["id"] === $columnId) {
            return true;
        }
    }
    return false;
}

/**
 * Responde con la tarjeta actualizada, vista con el rol del usuario.
 *
 * @param ObjectId $cardId Id de la tarjeta.
 * @param string $role Rol del usuario en el tablero.
 * @param ObjectId $userId Id del usuario actual.
 * @return never
 */
function respond_card(ObjectId $cardId, string $role, ObjectId $userId): never
{
    $card = load_card($cardId);
    $users = users_by_ids([$card["creatorId"], ...$card["collaborators"]]);
    json_response(["card" => card_to_json($card, $role, $userId, $users)]);
}
// Crear tarjeta
if ($id === null) {
    if (method() !== "POST") {
        fail("Método no permitido", 405);
    }
    $in = body();
    $boardId = oid($in["boardId"] ?? null);
    $board = load_board_for($boardId, $userId);
    require_editor($board, $userId);
    $columnId = (string) ($in["columnId"] ?? "");
    $title = trim((string) ($in["title"] ?? ""));

    if (!column_exists($board, $columnId)) {
        fail("Columna no válida");
    }
    if ($title === "") {
        fail("La tarjeta necesita un título");
    }

    $result = db()->cards->insertOne([
        "boardId" => $boardId,
        "columnId" => $columnId,
        "title" => $title,
        "description" => trim((string) ($in["description"] ?? "")),
        "creatorId" => $userId,
        "collaborators" => [],
        "objectives" => [],
        "position" => next_position($boardId, $columnId),
        "createdAt" => new UTCDateTime(),
    ]);
    http_response_code(201);
    respond_card(
        $result->getInsertedId(),
        board_role($board, $userId),
        $userId,
    );
}
// Operaciones sobre una tarjeta: todas exigen ser admin o miembro
$cardId = oid($id);
$card = load_card($cardId);
$board = load_board_for($card["boardId"], $userId);
$role = board_role($board, $userId);
require_editor($board, $userId);

switch (method() . ":$action") {
    case "PATCH:move":
        $columnId = (string) (body()["columnId"] ?? "");
        if (!column_exists($board, $columnId)) {
            fail("Columna no válida");
        }
        if ($columnId !== $card["columnId"]) {
            db()->cards->updateOne(
                ["_id" => $cardId],
                [
                    '$set' => [
                        "columnId" => $columnId,
                        "position" => next_position($card["boardId"], $columnId),
                    ],
                ],
            );
        }
        respond_card($cardId, $role, $userId);

    case "PATCH:edit":
        $in = body();
        $title = trim((string) ($in["title"] ?? $card["title"]));
        if ($title === "") {
            fail("La tarjeta necesita un título");
        }
        db()->cards->updateOne(
            ["_id" => $cardId],
            [
                '$set' => [
                    "title" => $title,
                    "description" => trim(
                        (string) ($in["description"] ?? $card["description"]),
                    ),
                ],
            ],
        );
        respond_card($cardId, $role, $userId);

    case "DELETE:":
        if (!can_delete_card($card, $role, $userId)) {
            fail("Solo el admin o quien creó la tarjeta puede borrarla", 403);
        }
        db()->cards->deleteOne(["_id" => $cardId]);
        json_response(["ok" => true]);

    // Las personas asignadas se guardan en "collaborators"
    case "POST:assignee":
        $personId = oid(body()["userId"] ?? null);
        if (
            !in_ids($personId, $board["members"]) ||
            board_role($board, $personId) === "observer"
        ) {
            fail("Solo se puede asignar al admin o a miembros del tablero");
        }
        db()->cards->updateOne(
            ["_id" => $cardId],
            ['$addToSet' => ["collaborators" => $personId]],
        );
        respond_card($cardId, $role, $userId);

    case "DELETE:assignee":
        $personId = oid($_GET["userId"] ?? null);
        db()->cards->updateOne(
            ["_id" => $cardId],
            ['$pull' => ["collaborators" => $personId]],
        );
        respond_card($cardId, $role, $userId);

    case "POST:objective":
        $text = trim((string) (body()["text"] ?? ""));
        if ($text === "") {
            fail("El objetivo no puede estar vacío");
        }
        db()->cards->updateOne(
            ["_id" => $cardId],
            [
                '$push' => [
                    "objectives" => [
                        "id" => bin2hex(random_bytes(6)),
                        "text" => $text,
                        "done" => false,
                    ],
                ],
            ],
        );
        respond_card($cardId, $role, $userId);

    case "DELETE:objective":
        $objectiveId = (string) ($_GET["objectiveId"] ?? "");
        db()->cards->updateOne(
            ["_id" => $cardId],
            ['$pull' => ["objectives" => ["id" => $objectiveId]]],
        );
        respond_card($cardId, $role, $userId);

    case "PATCH:toggle":
        $objectiveId = (string) (body()["objectiveId"] ?? "");
        $current = null;
        foreach ($card["objectives"] as $o) {
            if ($o["id"] === $objectiveId) {
                $current = (bool) $o["done"];
            }
        }
        if ($current === null) {
            fail("Objetivo no encontrado", 404);
        }
        // El $ de la ruta es el objetivo que coincidió en el filtro
        db()->cards->updateOne(
            ["_id" => $cardId, "objectives.id" => $objectiveId],
            [
                '$set' => [
                    'objectives.$.done' => !$current,
                    'objectives.$.doneBy' => $current ? null : $userId,
                ],
            ],
        );
        respond_card($cardId, $role, $userId);

    default:
        fail("Acción no válida", 404);
}