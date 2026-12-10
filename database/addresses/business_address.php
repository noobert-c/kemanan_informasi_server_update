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

function validateNullableText($value, string $field): ?string
{
    if ($value === null || $value === "") {
        return null;
    }

    if (!is_string($value) && !is_numeric($value)) {
        respond(422, [
            "success" => false,
            "message" => "$field harus berupa teks atau null"
        ]);
    }

    return (string) $value;
}

function validateCoordinate(
    $value,
    string $field,
    float $min,
    float $max,
    int $maxIntegerDigits
): ?string {
    if ($value === null || $value === "") {
        return null;
    }

    if (
        is_array($value) ||
        is_object($value) ||
        is_bool($value) ||
        !is_numeric($value)
    ) {
        respond(422, [
            "success" => false,
            "message" => "$field harus berupa angka atau null"
        ]);
    }

    $value = trim((string) $value);

    // DECIMAL(10,8): maksimal 2 digit integer.
    // DECIMAL(11,8): maksimal 3 digit integer.
    $pattern = '/^-?\d{1,' . $maxIntegerDigits . '}(?:\.\d{1,8})?$/';

    if (!preg_match($pattern, $value)) {
        respond(422, [
            "success" => false,
            "message" => "$field maksimal 8 angka desimal dan tidak melebihi kapasitas database"
        ]);
    }

    $number = (float) $value;

    if (!is_finite($number) || $number < $min || $number > $max) {
        respond(422, [
            "success" => false,
            "message" => "$field harus berada di antara $min dan $max"
        ]);
    }

    return number_format($number, 8, ".", "");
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

function getBusinessAddressById(PDO $pdo, int $id): array|false
{
    $stmt = $pdo->prepare(
        "SELECT id, user_id, address, latitude, longitude
         FROM business_address
         WHERE id = :id"
    );

    $stmt->execute(["id" => $id]);

    return $stmt->fetch();
}

function ensureBusinessAddressExists(PDO $pdo, int $id): void
{
    $stmt = $pdo->prepare(
        "SELECT id FROM business_address WHERE id = :id"
    );

    $stmt->execute(["id" => $id]);

    if (!$stmt->fetch()) {
        respond(404, [
            "success" => false,
            "message" => "Data business_address tidak ditemukan"
        ]);
    }
}

$method = $_SERVER["REQUEST_METHOD"];

try {
    switch ($method) {
        // GET: Ambil semua data atau filter.
        case "GET":
            $sql = "
                SELECT id, user_id, address, latitude, longitude
                FROM business_address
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
                    "message" => "Data business_address tidak ditemukan"
                ]);
            }

            respond(200, [
                "success" => true,
                "message" => "Data alamat bisnis berhasil diambil",
                "data" => $data
            ]);

        // POST: Tambah data.
        case "POST":
            $input = getJsonInput();

            if (!array_key_exists("user_id", $input)) {
                respond(422, [
                    "success" => false,
                    "message" => "Field user_id wajib diisi"
                ]);
            }

            $userId = validateId($input["user_id"], "user_id");
            $address = validateNullableText(
                $input["address"] ?? null,
                "address"
            );

            $latitude = validateCoordinate(
                $input["latitude"] ?? null,
                "latitude",
                -90,
                90,
                2
            );

            $longitude = validateCoordinate(
                $input["longitude"] ?? null,
                "longitude",
                -180,
                180,
                3
            );

            ensureUserExists($pdo, $userId);

            $stmt = $pdo->prepare(
                "INSERT INTO business_address (
                    user_id,
                    address,
                    latitude,
                    longitude
                ) VALUES (
                    :user_id,
                    :address,
                    :latitude,
                    :longitude
                )"
            );

            $stmt->execute([
                "user_id" => $userId,
                "address" => $address,
                "latitude" => $latitude,
                "longitude" => $longitude
            ]);

            $id = (int) $pdo->lastInsertId();

            respond(201, [
                "success" => true,
                "message" => "Alamat bisnis berhasil ditambahkan",
                "data" => getBusinessAddressById($pdo, $id)
            ]);

        // PUT: Perbarui field yang dikirim saja.
        case "PUT":
            $input = getJsonInput();

            $rawId = $_GET["id"] ?? ($input["id"] ?? null);
            $id = validateId($rawId, "id");

            ensureBusinessAddressExists($pdo, $id);

            $updates = [];
            $params = ["id" => $id];

            if (array_key_exists("user_id", $input)) {
                $userId = validateId(
                    $input["user_id"],
                    "user_id"
                );

                ensureUserExists($pdo, $userId);

                $updates[] = "user_id = :user_id";
                $params["user_id"] = $userId;
            }

            if (array_key_exists("address", $input)) {
                $address = validateNullableText(
                    $input["address"],
                    "address"
                );

                $updates[] = "address = :address";
                $params["address"] = $address;
            }

            if (array_key_exists("latitude", $input)) {
                $latitude = validateCoordinate(
                    $input["latitude"],
                    "latitude",
                    -90,
                    90,
                    2
                );

                $updates[] = "latitude = :latitude";
                $params["latitude"] = $latitude;
            }

            if (array_key_exists("longitude", $input)) {
                $longitude = validateCoordinate(
                    $input["longitude"],
                    "longitude",
                    -180,
                    180,
                    3
                );

                $updates[] = "longitude = :longitude";
                $params["longitude"] = $longitude;
            }

            if (!$updates) {
                respond(422, [
                    "success" => false,
                    "message" => "Tidak ada field yang diperbarui"
                ]);
            }

            $sql = "UPDATE business_address SET "
                . implode(", ", $updates)
                . " WHERE id = :id";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            respond(200, [
                "success" => true,
                "message" => "Alamat bisnis berhasil diperbarui",
                "data" => getBusinessAddressById($pdo, $id)
            ]);

        // DELETE: Hapus data.
        case "DELETE":
            $input = getJsonInput();

            $rawId = $_GET["id"] ?? ($input["id"] ?? null);
            $id = validateId($rawId, "id");

            $data = getBusinessAddressById($pdo, $id);

            if (!$data) {
                respond(404, [
                    "success" => false,
                    "message" => "Data business_address tidak ditemukan"
                ]);
            }

            $stmt = $pdo->prepare(
                "DELETE FROM business_address WHERE id = :id"
            );

            $stmt->execute(["id" => $id]);

            respond(200, [
                "success" => true,
                "message" => "Alamat bisnis berhasil dihapus",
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
    error_log("business_address.php: " . $e->getMessage());

    if ($e->getCode() === "23000") {
        respond(409, [
            "success" => false,
            "message" => "Operasi gagal karena konflik relasi atau constraint database"
        ]);
    }

    respond(500, [
        "success" => false,
        "message" => "Terjadi kesalahan database"
    ]);
} catch (Throwable $e) {
    error_log("business_address.php: " . $e->getMessage());

    respond(500, [
        "success" => false,
        "message" => "Terjadi kesalahan pada server"
    ]);
}