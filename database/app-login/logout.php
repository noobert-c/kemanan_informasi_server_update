<?php

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(200);
    exit;
}

require_once __DIR__ . "/../auth_middleware.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Allow: POST");
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Method tidak didukung"]);
    exit;
}

// Pastikan pemanggil memiliki token valid sebelum mencabutnya
$authUser = requireAuth($pdo);
revokeCurrentAuthToken($pdo);

http_response_code(200);
echo json_encode([
    "success" => true,
    "message" => "Logout berhasil, sesi token telah dicabut"
], JSON_UNESCAPED_UNICODE);
