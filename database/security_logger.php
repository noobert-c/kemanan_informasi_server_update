<?php

function getClientIpAddress(): string {
    $ip = $_SERVER["REMOTE_ADDR"] ?? "0.0.0.0";
    return substr((string) $ip, 0, 45);
}

function writeSecurityAuditLog(
    ?PDO $pdo,
    string $eventType,
    int $statusCode,
    string $reason,
    ?string $identifier = null,
    ?int $userId = null
): void {
    $endpoint = substr((string) ($_SERVER["REQUEST_URI"] ?? ($_SERVER["SCRIPT_NAME"] ?? "cli")), 0, 255);
    $method = substr((string) ($_SERVER["REQUEST_METHOD"] ?? "CLI"), 0, 16);
    $ipAddress = getClientIpAddress();
    $userAgent = substr((string) ($_SERVER["HTTP_USER_AGENT"] ?? ""), 0, 255);
    $cleanIdentifier = $identifier !== null ? substr($identifier, 0, 150) : null;
    $cleanReason = substr($reason, 0, 255);

    // 1. Tulis ke file log terstruktur di folder logs/security_audit.log (dilindungi .htaccess)
    $logDir = __DIR__ . "/../logs";
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0750, true);
    }
    $record = [
        "timestamp" => date("c"),
        "event_type" => $eventType,
        "status_code" => $statusCode,
        "endpoint" => $endpoint,
        "http_method" => $method,
        "ip_address" => $ipAddress,
        "user_id" => $userId,
        "identifier" => $cleanIdentifier,
        "reason" => $cleanReason,
        "user_agent" => $userAgent
    ];
    @file_put_contents(
        $logDir . "/security_audit.log",
        json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );

    // 2. Simpan ke tabel audit database security_logs jika koneksi PDO tersedia
    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO security_logs
                 (event_type, endpoint, http_method, ip_address, user_agent, identifier, user_id, status_code, reason)
                 VALUES
                 (:event_type, :endpoint, :http_method, :ip_address, :user_agent, :identifier, :user_id, :status_code, :reason)"
            );
            $stmt->execute([
                ":event_type" => $eventType,
                ":endpoint" => $endpoint,
                ":http_method" => $method,
                ":ip_address" => $ipAddress,
                ":user_agent" => $userAgent,
                ":identifier" => $cleanIdentifier,
                ":user_id" => $userId,
                ":status_code" => $statusCode,
                ":reason" => $cleanReason
            ]);
        } catch (Throwable $e) {
            error_log("Gagal menulis security_logs ke DB: " . $e->getMessage());
        }
    }
}

function logFailedLogin(string $identifier, string $reason, int $statusCode = 401): void {
    global $pdo;
    $db = (isset($pdo) && $pdo instanceof PDO) ? $pdo : null;
    writeSecurityAuditLog($db, "LOGIN_FAILED", $statusCode, $reason, $identifier, null);
}

function logAccessDenied(string $reason, int $statusCode = 403, ?int $userId = null): void {
    global $pdo;
    $db = (isset($pdo) && $pdo instanceof PDO) ? $pdo : null;
    writeSecurityAuditLog($db, "ACCESS_DENIED", $statusCode, $reason, null, $userId);
}


function enforceRateLimit(int $maxRequests = 120, int $windowSeconds = 60): void {
    if (PHP_SAPI === "cli") {
        return;
    }
    $ip = getClientIpAddress();
    $rateDir = __DIR__ . "/../logs/ratelimit";
    if (!is_dir($rateDir)) {
        @mkdir($rateDir, 0750, true);
    }
    $file = $rateDir . "/" . hash("sha256", $ip) . ".json";
    $now = time();
    $data = ["window_start" => $now, "count" => 0];
    if (file_exists($file)) {
        $decoded = json_decode((string) @file_get_contents($file), true);
        if (is_array($decoded) && isset($decoded["window_start"], $decoded["count"])) {
            if (($now - (int) $decoded["window_start"]) < $windowSeconds) {
                $data = $decoded;
            }
        }
    }
    $data["count"] = (int) $data["count"] + 1;
    @file_put_contents($file, json_encode($data), LOCK_EX);
    if ($data["count"] > $maxRequests) {
        logAccessDenied("Rate limit exceeded", 429, null);
        http_response_code(429);
        header("Content-Type: application/json; charset=UTF-8");
        header("Retry-After: " . $windowSeconds);
        echo json_encode([
            "success" => false,
            "message" => "Terlalu banyak permintaan. Silakan coba lagi nanti."
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
