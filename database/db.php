<?php
ini_set('display_errors', '0');

require_once __DIR__ . "/security_logger.php";
enforceRateLimit(120, 60);

function isHttpsRequest(): bool {
    if (!empty($_SERVER["HTTPS"]) && strtolower((string) $_SERVER["HTTPS"]) !== "off") {
        return true;
    }
    if (isset($_SERVER["SERVER_PORT"]) && (int) $_SERVER["SERVER_PORT"] === 443) {
        return true;
    }
    if (!empty($_SERVER["HTTP_X_FORWARDED_PROTO"]) && strtolower((string) $_SERVER["HTTP_X_FORWARDED_PROTO"]) === "https") {
        return true;
    }
    return false;
}

// Wajibkan komunikasi HTTPS saja (walaupun di jaringan lokal) kecuali dijalankan via CLI
if (PHP_SAPI !== "cli" && !isHttpsRequest()) {
    logAccessDenied("Akses ditolak: percobaan koneksi non-HTTPS (HTTP plaintext)", 403, null);
    http_response_code(403);
    header("Content-Type: application/json; charset=UTF-8");
    echo json_encode([
        "success" => false,
        "message" => "Akses ditolak: komunikasi wajib menggunakan HTTPS"
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (PHP_SAPI !== "cli") {
    header("Strict-Transport-Security: max-age=31536000; includeSubDomains");
    header("X-Content-Type-Options: nosniff");
}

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

$host = appEnv("DB_HOST", "127.0.0.1");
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
