<?php
/**
 * Arranque común de la API: carga .env, Composer, la conexión a MongoDB,
 * la sesión y funciones de ayuda.
 */

// Activar el modo estricto de PHP
declare(strict_types=1);

// Cargar dependencias de Composer
require_once __DIR__ . "/../vendor/autoload.php";

// Atajos
use MongoDB\BSON\ObjectId;
use MongoDB\Client;
use MongoDB\Database;

// Variables de entorno (plan B si no se usa Docker)
$envFile = __DIR__ . "/../.env";
if (is_file($envFile)) {
    foreach (
        file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
        as $line
    ) {
        $line = trim($line);
        // Saltar líneas vacías, comentarios y líneas sin "="
        if (
            $line === "" ||
            str_starts_with($line, "#") ||
            !str_contains($line, "=")
        ) {
            continue;
        }
        [$key, $value] = array_map("trim", explode("=", $line, 2));
        $value = trim($value, "\"'");
        // No pisar variables que ya existan
        if (getenv($key) === false) {
            putenv("$key=$value");
        }
    }
}

// Sesión
session_set_cookie_params(["httponly" => true, "samesite" => "Lax"]);
session_start();

// Todas las respuestas de la API son JSON
header("Content-Type: application/json; charset=utf-8");

// Red de seguridad para errores no capturados
set_exception_handler(function (Throwable $e) {
    error_log((string) $e);
    // Con APP_DEBUG=1 se muestra el motivo real (solo en desarrollo)
    $msg = getenv("APP_DEBUG")
        ? "Error interno: " . $e->getMessage()
        : "Error interno del servidor";
    json_response(["error" => $msg], 500);
});

// Base de datos

/**
 * Devuelve la base de datos, conectando a Atlas solo la primera vez.
 *
 * @return Database
 */
function db(): Database
{
    static $db = null;
    if ($db === null) {
        $uri = getenv("MONGODB_URI");
        if (!$uri) {
            json_response(
                ["error" => "Falta MONGODB_URI en el archivo .env"],
                500,
            );
        }
        $client = new Client($uri);
        $db = $client->selectDatabase(getenv("MONGODB_DB") ?: "taskem");
    }
    return $db;
}

// Respuestas y peticiones

/**
 * Envía una respuesta JSON y termina el script.
 *
 * @param mixed $data Datos que se convierten a JSON.
 * @param int $status Código HTTP de la respuesta.
 * @return never
 */
function json_response(mixed $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit();
}

/**
 * Responde con un error {"error": ...} y termina el script.
 *
 * @param string $message Mensaje de error para el cliente.
 * @param int $status Código HTTP del error.
 * @return never
 */
function fail(string $message, int $status = 400): never
{
    json_response(["error" => $message], $status);
}

/**
 * Lee el cuerpo JSON de la petición.
 *
 * @return array Los datos enviados, o un array vacío si no hay o no son válidos.
 */
function body(): array
{
    $data = json_decode(file_get_contents("php://input") ?: "[]", true);
    return is_array($data) ? $data : [];
}

/**
 * Devuelve el método HTTP de la petición.
 *
 * @return string GET, POST, PUT, PATCH o DELETE.
 */
function method(): string
{
    return $_SERVER["REQUEST_METHOD"];
}

/**
 * Convierte un texto en ObjectId o responde 400 si no es válido.
 *
 * @param string|null $id Identificador recibido del cliente.
 * @return ObjectId
 */
function oid(?string $id): ObjectId
{
    try {
        return new ObjectId((string) $id);
    } catch (Throwable) {
        fail("Identificador no válido");
    }
}

// Autenticación

/**
 * Devuelve el id del usuario con sesión iniciada.
 *
 * @return ObjectId|null El id, o null si no hay sesión.
 */
function current_user_id(): ?ObjectId
{
    return isset($_SESSION["user_id"])
        ? new ObjectId($_SESSION["user_id"])
        : null;
}

/**
 * Exige sesión iniciada; si no la hay, responde 401 y termina.
 *
 * @return ObjectId El id del usuario actual.
 */
function require_login(): ObjectId
{
    $id = current_user_id();
    if ($id === null) {
        fail("Debes iniciar sesión", 401);
    }
    return $id;
}

/**
 * Devuelve un usuario sin datos sensibles (sin passwordHash).
 *
 * @param array|object $u Usuario tal como sale de la base de datos.
 * @return array ["id", "name", "email"]
 */
function public_user(array|object $u): array
{
    return [
        "id" => (string) $u["_id"],
        "name" => $u["name"],
        "email" => $u["email"],
    ];
}

/**
 * Carga varios usuarios en una sola consulta.
 *
 * @param array $ids Lista de ObjectId de usuarios.
 * @return array Mapa id => usuario público.
 */
function users_by_ids(array $ids): array
{
    if (!$ids) {
        return [];
    }
    $map = [];
    // '$in' va con comillas simples: con dobles, PHP buscaría una variable $in
    foreach (
        db()->users->find(["_id" => ['$in' => array_values($ids)]])
        as $u
    ) {
        $map[(string) $u["_id"]] = public_user($u);
    }
    return $map;
}

// Permisos sobre tableros y tarjetas

/**
 * Carga un tablero y comprueba que el usuario es miembro.
 * Responde 404 si no existe y 403 si no es miembro.
 *
 * @param ObjectId $boardId Id del tablero.
 * @param ObjectId $userId Id del usuario actual.
 * @return array El tablero como array.
 */
function load_board_for(ObjectId $boardId, ObjectId $userId): array
{
    $board = db()->boards->findOne(
        ["_id" => $boardId],
        ["typeMap" => ["root" => "array", "document" => "array", "array" => "array"]],
    );
    if (!$board) {
        fail("Tablero no encontrado", 404);
    }
    $isMember = false;
    foreach ($board["members"] as $m) {
        if ((string) $m === (string) $userId) {
            $isMember = true;
            break;
        }
    }
    if (!$isMember) {
        fail("No tienes acceso a este tablero", 403);
    }
    return $board;
}

/**
 * Carga una tarjeta o responde 404 si no existe.
 *
 * @param ObjectId $cardId Id de la tarjeta.
 * @return array La tarjeta como array.
 */
function load_card(ObjectId $cardId): array
{
    $card = db()->cards->findOne(
        ["_id" => $cardId],
        ["typeMap" => ["root" => "array", "document" => "array", "array" => "array"]],
    );
    if (!$card) {
        fail("Tarjeta no encontrada", 404);
    }
    return $card;
}

/**
 * Indica si el usuario es el creador de la tarjeta.
 *
 * @param array $card Tarjeta cargada con load_card().
 * @param ObjectId $userId Id del usuario actual.
 * @return bool
 */
function is_card_creator(array $card, ObjectId $userId): bool
{
    return (string) $card["creatorId"] === (string) $userId;
}

/**
 * Indica si el usuario es colaborador de la tarjeta.
 *
 * @param array $card Tarjeta cargada con load_card().
 * @param ObjectId $userId Id del usuario actual.
 * @return bool
 */
function is_card_collaborator(array $card, ObjectId $userId): bool
{
    foreach ($card["collaborators"] as $c) {
        if ((string) $c === (string) $userId) {
            return true;
        }
    }
    return false;
}

/**
 * Prepara una tarjeta para enviarla al cliente, con el rol del usuario actual.
 *
 * @param array $card Tarjeta cargada de la base de datos.
 * @param ObjectId $userId Id del usuario actual.
 * @param array $usersMap Mapa id => usuario público (de users_by_ids()).
 * @return array Tarjeta lista para convertir a JSON.
 */
function card_to_json(array $card, ObjectId $userId, array $usersMap): array
{
    $isCreator = is_card_creator($card, $userId);
    $isCollab = is_card_collaborator($card, $userId);
    return [
        "id" => (string) $card["_id"],
        "boardId" => (string) $card["boardId"],
        "columnId" => $card["columnId"],
        "title" => $card["title"],
        "description" => $card["description"] ?? "",
        "position" => $card["position"],
        "creator" => $usersMap[(string) $card["creatorId"]] ?? null,
        // Cambiar ids de colaboradores por sus datos públicos
        "collaborators" => array_values(
            array_filter(
                array_map(
                    fn($c) => $usersMap[(string) $c] ?? null,
                    $card["collaborators"],
                ),
            ),
        ),
        "objectives" => array_map(
            fn($o) => [
                "id" => $o["id"],
                "text" => $o["text"],
                "done" => (bool) $o["done"],
            ],
            $card["objectives"],
        ),
        // Rol y permisos del usuario actual sobre esta tarjeta
        "role" => $isCreator
            ? "creator"
            : ($isCollab ? "collaborator" : "viewer"),
        "canMove" => $isCreator,
        "canCheck" => $isCreator || $isCollab,
        "canEdit" => $isCreator,
    ];
}
