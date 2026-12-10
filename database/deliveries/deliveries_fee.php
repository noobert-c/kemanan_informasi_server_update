<?php
require_once __DIR__ . "/../auth_middleware.php";

$authUser = requireAuth($pdo);
if (isset($_GET["user_id"]) && $_GET["user_id"] !== "") {
    enforceUserOwnership($authUser, $_GET["user_id"], "user_id");
}
$_GET["user_id"] = (string) $authUser["user_id"];

$rawBodyForAuth = file_get_contents("php://input");
$parsedBodyForAuth = json_decode((string) $rawBodyForAuth, true);
if (is_array($parsedBodyForAuth) && array_key_exists("user_id", $parsedBodyForAuth)) {
    enforceUserOwnership($authUser, $parsedBodyForAuth["user_id"], "user_id");
}
if (isset($_GET["customer_id"]) && (int) $_GET["customer_id"] > 0) {
    enforceCustomerOwnership($pdo, $authUser, (int) $_GET["customer_id"]);
}
if (is_array($parsedBodyForAuth) && isset($parsedBodyForAuth["customer_id"]) && (int) $parsedBodyForAuth["customer_id"] > 0) {
    enforceCustomerOwnership($pdo, $authUser, (int) $parsedBodyForAuth["customer_id"]);
}


header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(200);
    exit;
}

function respond(int $statusCode, array $response): void
{
    http_response_code($statusCode);
    echo json_encode(
        $response,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function getJsonInput(): array
{
    $raw = file_get_contents("php://input");

    if ($raw === false || trim($raw) === "") {
        respond(400, [
            "success" => false,
            "message" => "Request body JSON wajib diisi"
        ]);
    }

    $data = json_decode($raw, true);

    if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
        respond(400, [
            "success" => false,
            "message" => "Format JSON tidak valid"
        ]);
    }

    return $data;
}

function validateId($value, string $field): int
{
    if (
        is_array($value) ||
        is_object($value) ||
        is_bool($value) ||
        filter_var($value, FILTER_VALIDATE_INT) === false ||
        (int) $value < 1
    ) {
        respond(422, [
            "success" => false,
            "message" => "$field harus berupa bilangan bulat positif"
        ]);
    }

    return (int) $value;
}

function validateFee($value): string
{
    if (
        $value === null ||
        is_array($value) ||
        is_object($value) ||
        is_bool($value)
    ) {
        respond(422, [
            "success" => false,
            "message" => "fee wajib diisi dengan angka yang valid"
        ]);
    }

    $fee = trim((string) $value);

    // DECIMAL(10,2): maksimal 8 digit sebelum desimal
    // dan maksimal 2 digit setelah desimal.
    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $fee)) {
        respond(422, [
            "success" => false,
            "message" => "fee harus berupa angka nonnegatif dengan maksimal 2 angka desimal"
        ]);
    }

    return number_format((float) $fee, 2, ".", "");
}

function ensureUserExists(PDO $pdo, int $userId): void
{
    $stmt = $pdo->prepare(
        "SELECT id FROM users WHERE id = :id"
    );

    $stmt->execute(["id" => $userId]);

    if (!$stmt->fetch()) {
        respond(422, [
            "success" => false,
            "message" => "user_id tidak ditemukan pada tabel users"
        ]);
    }
}

function getDeliveryFeeById(PDO $pdo, int $id): array|false
{
    $stmt = $pdo->prepare(
        "SELECT id, user_id, fee
         FROM deliveries_fee
         WHERE id = :id"
    );

    $stmt->execute(["id" => $id]);

    return $stmt->fetch();
}

function ensureDeliveryFeeExists(PDO $pdo, int $id): void
{
    $stmt = $pdo->prepare(
        "SELECT id FROM deliveries_fee WHERE id = :id"
    );

    $stmt->execute(["id" => $id]);

    if (!$stmt->fetch()) {
        respond(404, [
            "success" => false,
            "message" => "Data biaya pengantaran tidak ditemukan"
        ]);
    }
}

$method = $_SERVER["REQUEST_METHOD"];

try {
    switch ($method) {
        // GET: Ambil semua data atau filter.
        case "GET":
            $sql = "
                SELECT id, user_id, fee
                FROM deliveries_fee
            ";

            $conditions = [];
            $params = [];

            if (isset($_GET["id"])) {
                $conditions[] = "id = :id";
                $params["id"] = validateId($_GET["id"], "id");
            }

            if (isset($_GET["user_id"])) {
                $conditions[] = "user_id = :user_id";
                $params["user_id"] = validateId(
                    $_GET["user_id"],
                    "user_id"
                );
            }

            if ($conditions) {
                $sql .= " WHERE " . implode(" AND ", $conditions);
            }

            $sql .= " ORDER BY id DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $data = $stmt->fetchAll();

            if (isset($_GET["id"]) && !$data) {
                respond(404, [
                    "success" => false,
                    "message" => "Data biaya pengantaran tidak ditemukan"
                ]);
            }

            respond(200, [
                "success" => true,
                "message" => "Data biaya pengantaran berhasil diambil",
                "data" => $data
            ]);

        // POST: Tambah data.
        case "POST":
            $input = getJsonInput();

            foreach (["user_id", "fee"] as $field) {
                if (!array_key_exists($field, $input)) {
                    respond(422, [
                        "success" => false,
                        "message" => "Field $field wajib diisi"
                    ]);
                }
            }

            $userId = validateId($input["user_id"], "user_id");
            $fee = validateFee($input["fee"]);

            ensureUserExists($pdo, $userId);

            $stmt = $pdo->prepare(
                "INSERT INTO deliveries_fee (user_id, fee)
                 VALUES (:user_id, :fee)"
            );

            $stmt->execute([
                "user_id" => $userId,
                "fee" => $fee
            ]);

            $id = (int) $pdo->lastInsertId();

            respond(201, [
                "success" => true,
                "message" => "Biaya pengantaran berhasil ditambahkan",
                "data" => getDeliveryFeeById($pdo, $id)
            ]);

        // PUT: Perbarui field yang dikirim saja.
        case "PUT":
            $input = getJsonInput();

            $rawId = $_GET["id"] ?? ($input["id"] ?? null);
            $id = validateId($rawId, "id");

            ensureDeliveryFeeExists($pdo, $id);

            $updates = [];
            $params = ["id" => $id];

            if (array_key_exists("user_id", $input)) {
                $userId = validateId($input["user_id"], "user_id");

                ensureUserExists($pdo, $userId);

                $updates[] = "user_id = :user_id";
                $params["user_id"] = $userId;
            }

            if (array_key_exists("fee", $input)) {
                $fee = validateFee($input["fee"]);

                $updates[] = "fee = :fee";
                $params["fee"] = $fee;
            }

            if (!$updates) {
                respond(422, [
                    "success" => false,
                    "message" => "Tidak ada field yang diperbarui"
                ]);
            }

            $sql = "UPDATE deliveries_fee SET "
                . implode(", ", $updates)
                . " WHERE id = :id";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            respond(200, [
                "success" => true,
                "message" => "Biaya pengantaran berhasil diperbarui",
                "data" => getDeliveryFeeById($pdo, $id)
            ]);

        // DELETE: Hapus data.
        case "DELETE":
            $input = getJsonInput();

            $rawId = $_GET["id"] ?? ($input["id"] ?? null);
            $id = validateId($rawId, "id");

            $data = getDeliveryFeeById($pdo, $id);

            if (!$data) {
                respond(404, [
                    "success" => false,
                    "message" => "Data biaya pengantaran tidak ditemukan"
                ]);
            }

            $stmt = $pdo->prepare(
                "DELETE FROM deliveries_fee WHERE id = :id"
            );

            $stmt->execute(["id" => $id]);

            respond(200, [
                "success" => true,
                "message" => "Biaya pengantaran berhasil dihapus",
                "data" => $data
            ]);

        default:
            header("Allow: GET, POST, PUT, DELETE, OPTIONS");

            respond(405, [
                "success" => false,
                "message" => "Method tidak diizinkan"
            ]);
    }
} catch (PDOException $e) {
    error_log("deliveries_fee.php: " . $e->getMessage());

    if ($e->getCode() === "23000") {
        respond(409, [
            "success" => false,
            "message" => "Operasi gagal karena data masih digunakan oleh relasi lain atau melanggar constraint database"
        ]);
    }

    respond(500, [
        "success" => false,
        "message" => "Terjadi kesalahan database"
    ]);
} catch (Throwable $e) {
    error_log("deliveries_fee.php: " . $e->getMessage());

    respond(500, [
        "success" => false,
        "message" => "Terjadi kesalahan pada server"
    ]);
}