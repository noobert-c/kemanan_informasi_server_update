<?php

header("Content-Type: application/json; charset=UTF-8");

require_once "../auth_middleware.php";

function respond($status, $data) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Allow: POST");
    respond(405, ["message" => "Method tidak didukung"]);
}

$data = json_decode(file_get_contents("php://input"), true);

if (!is_array($data)) {
    respond(400, ["message" => "JSON tidak valid"]);
}

$identifier = trim($data["email"] ?? ($data["phone"] ?? ""));
$password = $data["password"] ?? "";

if ($identifier === "" || !is_string($password) || $password === "") {
    if (function_exists("logFailedLogin")) {
        logFailedLogin($identifier !== "" ? $identifier : "(empty)", "Identifier atau password kosong");
    }
    respond(422, ["message" => "Nomor handphone dan password wajib diisi"]);
}

try {
    $phoneDigits = preg_replace('/^\+?62|^0/', '', $identifier);
    $stmt = $pdo->prepare(
        "SELECT id, full_name, email, phone, password, created_at
         FROM users
         WHERE phone LIKE ? OR email = ?
         LIMIT 1"
    );

    $stmt->execute(['%' . $phoneDigits, $identifier]);
    $user = $stmt->fetch();

    $passwordValid = false;
    if ($user) {
        $info = password_get_info($user["password"]);
        if (!empty($info["algo"])) {
            $passwordValid = password_verify($password, $user["password"]);
        } else {
            $passwordValid = hash_equals((string) $user["password"], $password);
            if ($passwordValid) {
                $newHash = password_hash($password, PASSWORD_BCRYPT);
                $up = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
                $up->execute([$newHash, $user["id"]]);
            }
        }
    }

    if (!$user || !$passwordValid) {
        if (function_exists("logFailedLogin")) {
            logFailedLogin($identifier, !$user ? "Akun tidak ditemukan" : "Kata sandi salah");
        }
        respond(401, ["message" => "Nomor handphone atau password salah"]);
    }

    unset($user["password"]);
    $issued = issueAuthToken($pdo, (int) $user["id"]);

    respond(200, [
        "message" => "Login berhasil",
        "token" => $issued["token"],
        "expires_in" => $issued["expires_in"],
        "data" => $user
    ]);

} catch (PDOException $e) {
    error_log($e->getMessage());
    respond(500, ["message" => "Terjadi kesalahan database"]);
}
