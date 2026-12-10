<?php

require_once __DIR__ . "/db.php";

function getBearerTokenFromRequest(): ?string {
    $headers = [];
    if (function_exists("apache_request_headers")) {
        $apacheHeaders = apache_request_headers();
        if (is_array($apacheHeaders)) {
            foreach ($apacheHeaders as $k => $v) {
                $headers[strtolower((string) $k)] = (string) $v;
            }
        }
    }

    $authHeader = $headers["authorization"]
        ?? ($_SERVER["HTTP_AUTHORIZATION"] ?? ($_SERVER["REDIRECT_HTTP_AUTHORIZATION"] ?? ""));

    if (!is_string($authHeader) || trim($authHeader) === "") {
        return null;
    }

    if (preg_match('/^Bearer\s+([A-Za-z0-9._\-~+\/=]+)$/i', trim($authHeader), $matches)) {
        return $matches[1];
    }

    return null;
}

function hashAuthToken(string $rawToken): string {
    $secret = appEnv("APP_TOKEN_SECRET", "default_fallback_change_in_env");
    return hash_hmac("sha256", $rawToken, $secret);
}

function issueAuthToken(PDO $pdo, int $userId, int $ttlSeconds = 604800): array {
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hashAuthToken($rawToken);

    $stmt = $pdo->prepare(
        "INSERT INTO auth_tokens (user_id, token_hash, expires_at)
         VALUES (:user_id, :token_hash, DATE_ADD(NOW(), INTERVAL :ttl SECOND))"
    );
    $stmt->bindValue(":user_id", $userId, PDO::PARAM_INT);
    $stmt->bindValue(":token_hash", $tokenHash, PDO::PARAM_STR);
    $stmt->bindValue(":ttl", $ttlSeconds, PDO::PARAM_INT);
    $stmt->execute();

    return [
        "token" => $rawToken,
        "expires_in" => $ttlSeconds
    ];
}

function revokeCurrentAuthToken(PDO $pdo): bool {
    $rawToken = getBearerTokenFromRequest();
    if ($rawToken === null) {
        return false;
    }
    $tokenHash = hashAuthToken($rawToken);
    $stmt = $pdo->prepare(
        "UPDATE auth_tokens
         SET revoked_at = NOW()
         WHERE token_hash = :token_hash AND revoked_at IS NULL"
    );
    $stmt->execute([":token_hash" => $tokenHash]);
    return $stmt->rowCount() > 0;
}

function denyUnauthorized(int $statusCode, string $reason, ?int $userId = null): void {
    if (function_exists("logAccessDenied")) {
        logAccessDenied($reason, $statusCode, $userId);
    }
    http_response_code($statusCode);
    header("Content-Type: application/json; charset=UTF-8");
    echo json_encode([
        "success" => false,
        "message" => $reason
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function requireAuth(PDO $pdo): array {
    if (($_SERVER["REQUEST_METHOD"] ?? "") === "OPTIONS") {
        http_response_code(200);
        exit;
    }

    $rawToken = getBearerTokenFromRequest();
    if ($rawToken === null) {
        denyUnauthorized(401, "Akses ditolak: token autentikasi tidak ditemukan");
    }

    $tokenHash = hashAuthToken($rawToken);
    $stmt = $pdo->prepare(
        "SELECT t.id AS token_id, t.user_id, u.full_name, u.email, u.phone
         FROM auth_tokens t
         INNER JOIN users u ON u.id = t.user_id
         WHERE t.token_hash = :token_hash
           AND t.revoked_at IS NULL
           AND t.expires_at > NOW()
         LIMIT 1"
    );
    $stmt->execute([":token_hash" => $tokenHash]);
    $auth = $stmt->fetch();

    if (!$auth) {
        denyUnauthorized(401, "Akses ditolak: token tidak valid atau telah kedaluwarsa");
    }

    $reqMethod = strtoupper((string) ($_SERVER["REQUEST_METHOD"] ?? "GET"));
    if (in_array($reqMethod, ["POST", "PUT", "DELETE"], true) && function_exists("writeSecurityAuditLog")) {
        writeSecurityAuditLog($pdo, "WRITE_OPERATION", 200, "Authenticated write operation", null, (int) $auth["user_id"]);
    }

    return [
        "token_id" => (int) $auth["token_id"],
        "user_id" => (int) $auth["user_id"],
        "email" => (string) $auth["email"],
        "full_name" => (string) $auth["full_name"],
        "phone" => $auth["phone"]
    ];
}

function enforceUserOwnership(array $authUser, $requestedUserId, string $fieldName = "user_id"): int {
    $authId = (int) $authUser["user_id"];
    if ($requestedUserId !== null && $requestedUserId !== "" && (int) $requestedUserId !== 0) {
        if ((int) $requestedUserId !== $authId) {
            denyUnauthorized(
                403,
                "Akses ditolak: Anda tidak berhak mengakses data $fieldName milik pengguna lain",
                $authId
            );
        }
    }
    return $authId;
}

function enforceCustomerOwnership(PDO $pdo, array $authUser, int $customerId): void {
    if ($customerId <= 0) {
        return;
    }
    $stmt = $pdo->prepare("SELECT user_id FROM customers WHERE id = :id LIMIT 1");
    $stmt->execute([":id" => $customerId]);
    $row = $stmt->fetch();
    if ($row && (int) $row["user_id"] !== (int) $authUser["user_id"]) {
        denyUnauthorized(
            403,
            "Akses ditolak: pelanggan bukan milik akun Anda",
            (int) $authUser["user_id"]
        );
    }
}

function enforceOrderOwnership(PDO $pdo, array $authUser, int $orderId): void {
    if ($orderId <= 0) {
        return;
    }
    $stmt = $pdo->prepare("SELECT created_by FROM orders WHERE id = :id LIMIT 1");
    $stmt->execute([":id" => $orderId]);
    $row = $stmt->fetch();
    if ($row && (int) $row["created_by"] !== (int) $authUser["user_id"]) {
        denyUnauthorized(
            403,
            "Akses ditolak: pesanan bukan milik akun Anda",
            (int) $authUser["user_id"]
        );
    }
}
