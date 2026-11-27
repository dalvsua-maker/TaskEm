<?php
/**
 * Autenticación de usuarios.
 *
 * POST api/auth.php?action=register  {name, email, password}
 * POST api/auth.php?action=login     {email, password}
 * POST api/auth.php?action=logout
 * GET  api/auth.php?action=me
 */

// Activar el modo estricto de PHP
declare(strict_types=1);

// Cargar el kit de arranque
require_once __DIR__ . "/../../src/bootstrap.php";

use MongoDB\BSON\UTCDateTime;

// Acción pedida en la URL (?action=...)
$action = $_GET["action"] ?? "";

switch ("$action:" . method()) {
    // Registro
    case "register:POST":
        $in = body();
        $name = trim((string) ($in["name"] ?? ""));
        $email = strtolower(trim((string) ($in["email"] ?? "")));
        $password = (string) ($in["password"] ?? "");

        // Validar datos
        if ($name === "" || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            fail("Nombre o email no válidos");
        }
        if (strlen($password) < 6) {
            fail("La contraseña debe tener al menos 6 caracteres");
        }
        if (db()->users->findOne(["email" => $email])) {
            fail("Ya existe una cuenta con ese email", 409);
        }

        // Guardar el usuario con la contraseña cifrada
        $result = db()->users->insertOne([
            "name" => $name,
            "email" => $email,
            "passwordHash" => password_hash($password, PASSWORD_DEFAULT),
            "createdAt" => new UTCDateTime(),
        ]);

        // Iniciar sesión directamente tras registrarse
        session_regenerate_id(true);
        $_SESSION["user_id"] = (string) $result->getInsertedId();
        json_response(
            [
                "user" => [
                    "id" => $_SESSION["user_id"],
                    "name" => $name,
                    "email" => $email,
                ],
            ],
            201,
        );
    // Inicio de sesión
    case "login:POST":
        $in = body();
        $email = strtolower(trim((string) ($in["email"] ?? "")));
        $user = db()->users->findOne(["email" => $email]);
        // Mismo error si falla el email o la contraseña
        if (
            !$user ||
            !password_verify(
                (string) ($in["password"] ?? ""),
                $user["passwordHash"],
            )
        ) {
            fail("Email o contraseña incorrectos", 401);
        }
        session_regenerate_id(true);
        $_SESSION["user_id"] = (string) $user["_id"];
        json_response(["user" => public_user($user)]);

    // Cierre de sesión
    case "logout:POST":
        $_SESSION = [];
        session_destroy();
        json_response(["ok" => true]);

    // Usuario con la sesión actual
    case "me:GET":
        $id = require_login();
        $user = db()->users->findOne(["_id" => $id]);
        if (!$user) {
            fail("Debes iniciar sesión", 401);
        }
        json_response(["user" => public_user($user)]);

    // Cualquier otra combinación de acción y método
    default:
        fail("Acción no válida", 404);
}
