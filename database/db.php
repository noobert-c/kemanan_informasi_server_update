<?php

function loadAppEnv(string $envPath = __DIR__ . "/../.env"): array {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $vars = [];
    if (file_exists($envPath)) {
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === "" || str_starts_with($trimmed, "#")) {
                    continue;
                }
                $pos = strpos($trimmed, "=");
                if ($pos === false) {
                    continue;
                }
                $key = trim(substr($trimmed, 0, $pos));
                $val = trim(substr($trimmed, $pos + 1));
                $val = trim($val, "\"'");
                $vars[$key] = $val;
            }
        }
    }
    $cached = $vars;
    return $vars;
}

function appEnv(string $key, string $default = ""): string {
    $env = loadAppEnv();
    if (array_key_exists($key, $env)) {
        return $env[$key];
    }
    $sys = getenv($key);
    return $sys !== false ? (string) $sys : $default;
}

$host = appEnv("DB_HOST", "localhost");
$dbname = appEnv("DB_NAME", "keamanan_informasi");
$username = appEnv("DB_USER");
$password = appEnv("DB_PASS");

if ($username === "") {
    error_log("Konfigurasi DB_USER belum diatur di .env");
    http_response_code(500);
    header("Content-Type: application/json; charset=UTF-8");
    echo json_encode(["message" => "Konfigurasi database server belum lengkap"]);
    exit;
}

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    header("Content-Type: application/json; charset=UTF-8");
    echo json_encode(["message" => "Koneksi database gagal"]);
    exit;
}
