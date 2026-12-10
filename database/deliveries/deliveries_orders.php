<?php
require_once __DIR__ . "/../auth_middleware.php";

$authUser = requireAuth($pdo);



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

function validateClothesAmount($value): ?int
{
    if ($value === null || $value === "") {
        return null;
    }

    if (
        is_array($value) ||
        is_object($value) ||
        is_bool($value) ||
        filter_var($value, FILTER_VALIDATE_INT) === false ||
        (int) $value < 1 ||
        (int) $value > 2147483647
    ) {
        respond(422, [
            "success" => false,
            "message" => "clothes_amount harus berupa bilangan bulat positif atau null"
        ]);
    }

    return (int) $value;
}

function ensureExists(
    PDO $pdo,
    string $table,
    int $id,
    string $field
): void {
    $allowedTables = ["packages", "deliveries"];

    if (!in_array($table, $allowedTables, true)) {
        respond(500, [
            "success" => false,
            "message" => "Konfigurasi validasi relasi tidak valid"
        ]);
    }

    $stmt = $pdo->prepare(
        "SELECT id FROM `$table` WHERE id = :id"
    );

    $stmt->execute(["id" => $id]);

    if (!$stmt->fetch()) {
        respond(422, [
            "success" => false,
            "message" => "Data referensi $field tidak ditemukan"
        ]);
    }
}

function getDeliveryOrderById(PDO $pdo, int $id): array|false
{
    $stmt = $pdo->prepare(
        "SELECT
            do.id,
            do.package_id,
            do.deliveries_id,
            do.clothes_amount,
            p.name AS package_name,
            d.payment_status,
            d.address_id,
            d.courier_id,
            d.fee_id
        FROM deliveries_orders do
        LEFT JOIN packages p ON p.id = do.package_id
        LEFT JOIN deliveries d ON d.id = do.deliveries_id
        WHERE do.id = :id"
    );

    $stmt->execute(["id" => $id]);

    return $stmt->fetch();
}

function ensureDeliveryOrderExists(PDO $pdo, int $id): void
{
    $stmt = $pdo->prepare(
        "SELECT id FROM deliveries_orders WHERE id = :id"
    );

    $stmt->execute(["id" => $id]);

    if (!$stmt->fetch()) {
        respond(404, [
            "success" => false,
            "message" => "Data deliveries_orders tidak ditemukan"
        ]);
    }
}

$method = $_SERVER["REQUEST_METHOD"];

try {
    switch ($method) {
        // GET: Ambil semua data atau filter.
        case "GET":
            $sql = "
                SELECT
                    do.id,
                    do.package_id,
                    do.deliveries_id,
                    do.clothes_amount,
                    p.name AS package_name,
                    d.payment_status,
                    d.address_id,
                    d.courier_id,
                    d.fee_id
                FROM deliveries_orders do
                LEFT JOIN packages p ON p.id = do.package_id
                LEFT JOIN deliveries d ON d.id = do.deliveries_id
            ";

            $conditions = [];
            $params = [];

            $filterColumns = [
                "id" => "do.id",
                "package_id" => "do.package_id",
                "deliveries_id" => "do.deliveries_id",
                "clothes_amount" => "do.clothes_amount"
            ];

            foreach ($filterColumns as $key => $column) {
                if (!array_key_exists($key, $_GET)) {
                    continue;
                }

                if (
                    $key === "clothes_amount" &&
                    $_GET[$key] === "null"
                ) {
                    $conditions[] = "$column IS NULL";
                    continue;
                }

                if ($key === "clothes_amount") {
                    $value = validateClothesAmount($_GET[$key]);

                    if ($value === null) {
                        $conditions[] = "$column IS NULL";
                    } else {
                        $conditions[] = "$column = :$key";
                        $params[$key] = $value;
                    }

                    continue;
                }

                $conditions[] = "$column = :$key";
                $params[$key] = validateId($_GET[$key], $key);
            }

            if ($conditions) {
                $sql .= " WHERE " . implode(" AND ", $conditions);
            }

            $sql .= " ORDER BY do.id DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $data = $stmt->fetchAll();

            if (isset($_GET["id"]) && !$data) {
                respond(404, [
                    "success" => false,
                    "message" => "Data deliveries_orders tidak ditemukan"
                ]);
            }

            respond(200, [
                "success" => true,
                "message" => "Data berhasil diambil",
                "data" => $data
            ]);

        // POST: Tambah data.
        case "POST":
            $input = getJsonInput();

            foreach (["package_id", "deliveries_id"] as $field) {
                if (!array_key_exists($field, $input)) {
                    respond(422, [
                        "success" => false,
                        "message" => "Field $field wajib diisi"
                    ]);
                }
            }

            $packageId = validateId(
                $input["package_id"],
                "package_id"
            );

            $deliveriesId = validateId(
                $input["deliveries_id"],
                "deliveries_id"
            );

            $clothesAmount = validateClothesAmount(
                $input["clothes_amount"] ?? null
            );

            ensureExists(
                $pdo,
                "packages",
                $packageId,
                "package_id"
            );

            ensureExists(
                $pdo,
                "deliveries",
                $deliveriesId,
                "deliveries_id"
            );

            $stmt = $pdo->prepare(
                "INSERT INTO deliveries_orders (
                    package_id,
                    deliveries_id,
                    clothes_amount
                ) VALUES (
                    :package_id,
                    :deliveries_id,
                    :clothes_amount
                )"
            );

            $stmt->execute([
                "package_id" => $packageId,
                "deliveries_id" => $deliveriesId,
                "clothes_amount" => $clothesAmount
            ]);

            $id = (int) $pdo->lastInsertId();

            respond(201, [
                "success" => true,
                "message" => "Data deliveries_orders berhasil ditambahkan",
                "data" => getDeliveryOrderById($pdo, $id)
            ]);

        // PUT: Perbarui field yang dikirim saja.
        case "PUT":
            $input = getJsonInput();

            $rawId = $_GET["id"] ?? ($input["id"] ?? null);
            $id = validateId($rawId, "id");

            ensureDeliveryOrderExists($pdo, $id);

            $updates = [];
            $params = ["id" => $id];

            if (array_key_exists("package_id", $input)) {
                $packageId = validateId(
                    $input["package_id"],
                    "package_id"
                );

                ensureExists(
                    $pdo,
                    "packages",
                    $packageId,
                    "package_id"
                );

                $updates[] = "package_id = :package_id";
                $params["package_id"] = $packageId;
            }

            if (array_key_exists("deliveries_id", $input)) {
                $deliveriesId = validateId(
                    $input["deliveries_id"],
                    "deliveries_id"
                );

                ensureExists(
                    $pdo,
                    "deliveries",
                    $deliveriesId,
                    "deliveries_id"
                );

                $updates[] = "deliveries_id = :deliveries_id";
                $params["deliveries_id"] = $deliveriesId;
            }

            if (array_key_exists("clothes_amount", $input)) {
                $clothesAmount = validateClothesAmount(
                    $input["clothes_amount"]
                );

                $updates[] = "clothes_amount = :clothes_amount";
                $params["clothes_amount"] = $clothesAmount;
            }

            if (!$updates) {
                respond(422, [
                    "success" => false,
                    "message" => "Tidak ada field yang diperbarui"
                ]);
            }

            $sql = "UPDATE deliveries_orders SET "
                . implode(", ", $updates)
                . " WHERE id = :id";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            respond(200, [
                "success" => true,
                "message" => "Data deliveries_orders berhasil diperbarui",
                "data" => getDeliveryOrderById($pdo, $id)
            ]);

        // DELETE: Hapus data.
        case "DELETE":
            $input = getJsonInput();

            $rawId = $_GET["id"] ?? ($input["id"] ?? null);
            $id = validateId($rawId, "id");

            $data = getDeliveryOrderById($pdo, $id);

            if (!$data) {
                respond(404, [
                    "success" => false,
                    "message" => "Data deliveries_orders tidak ditemukan"
                ]);
            }

            $stmt = $pdo->prepare(
                "DELETE FROM deliveries_orders WHERE id = :id"
            );

            $stmt->execute(["id" => $id]);

            respond(200, [
                "success" => true,
                "message" => "Data deliveries_orders berhasil dihapus",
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
    error_log("deliveries_orders.php: " . $e->getMessage());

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
    error_log("deliveries_orders.php: " . $e->getMessage());

    respond(500, [
        "success" => false,
        "message" => "Terjadi kesalahan pada server"
    ]);
}