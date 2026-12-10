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

function validateNullableId($value, string $field): ?int
{
    if ($value === null || $value === "") {
        return null;
    }

    return validateId($value, $field);
}

function validatePaymentStatus($value): string
{
    if (!is_string($value)) {
        respond(422, [
            "success" => false,
            "message" => "payment_status harus berupa teks"
        ]);
    }

    $value = trim($value);

    if ($value === "" || strlen($value) > 30) {
        respond(422, [
            "success" => false,
            "message" => "payment_status wajib diisi dan maksimal 30 karakter"
        ]);
    }

    return $value;
}

function validateDescription($value): ?string
{
    if ($value === null || $value === "") {
        return null;
    }

    if (!is_string($value)) {
        respond(422, [
            "success" => false,
            "message" => "description harus berupa teks atau null"
        ]);
    }

    return $value;
}

function ensureExists(
    PDO $pdo,
    string $table,
    int $id,
    string $field
): void {
    $allowedTables = [
        "addresses",
        "users",
        "deliveries_fee"
    ];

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

function getDeliveryById(PDO $pdo, int $id): array|false
{
    $stmt = $pdo->prepare(
        "SELECT
            d.id,
            d.address_id,
            d.courier_id,
            d.payment_status,
            d.description,
            d.fee_id,
            df.fee AS delivery_fee
        FROM deliveries d
        LEFT JOIN deliveries_fee df ON df.id = d.fee_id
        WHERE d.id = :id"
    );

    $stmt->execute(["id" => $id]);

    return $stmt->fetch();
}

function ensureDeliveryExists(PDO $pdo, int $id): void
{
    $stmt = $pdo->prepare(
        "SELECT id FROM deliveries WHERE id = :id"
    );

    $stmt->execute(["id" => $id]);

    if (!$stmt->fetch()) {
        respond(404, [
            "success" => false,
            "message" => "Data pengantaran tidak ditemukan"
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
                    d.id,
                    d.address_id,
                    d.courier_id,
                    d.payment_status,
                    d.description,
                    d.fee_id,
                    df.fee AS delivery_fee,
                    a.customer_id,
                    a.address,
                    a.latitude,
                    a.longitude,
                    c.name AS customer_name,
                    c.phone AS customer_phone
                FROM deliveries d
                LEFT JOIN addresses a ON a.id = d.address_id
                LEFT JOIN customers c ON c.id = a.customer_id
                LEFT JOIN deliveries_fee df ON df.id = d.fee_id
            ";

            $conditions = [];
            $params = [];

            $filterColumns = [
                "id" => "d.id",
                "address_id" => "d.address_id",
                "courier_id" => "d.courier_id",
                "payment_status" => "d.payment_status",
                "fee_id" => "d.fee_id",
                "customer_id" => "a.customer_id"
            ];

            foreach ($filterColumns as $key => $column) {
                if (!array_key_exists($key, $_GET)) {
                    continue;
                }

                if ($key === "courier_id" && $_GET[$key] === "null") {
                    $conditions[] = "$column IS NULL";
                    continue;
                }

                if ($key === "payment_status") {
                    $params[$key] = validatePaymentStatus($_GET[$key]);
                } else {
                    $params[$key] = validateId($_GET[$key], $key);
                }

                $conditions[] = "$column = :$key";
            }

            if ($conditions) {
                $sql .= " WHERE " . implode(" AND ", $conditions);
            }

            $sql .= " ORDER BY d.id DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $data = $stmt->fetchAll();

            // Sertakan deliveries_orders (list paket) untuk setiap delivery
            if (!empty($data)) {
                $delivIds = array_column($data, 'id');
                $placeholders = implode(',', array_fill(0, count($delivIds), '?'));
                $itemStmt = $pdo->prepare("
                    SELECT 
                        do.id,
                        do.deliveries_id,
                        do.package_id,
                        do.clothes_amount,
                        p.name AS package_name
                    FROM deliveries_orders do
                    LEFT JOIN packages p ON p.id = do.package_id
                    WHERE do.deliveries_id IN ($placeholders)
                    ORDER BY do.id ASC
                ");
                $itemStmt->execute($delivIds);
                $allItems = $itemStmt->fetchAll();

                $itemsByDeliv = [];
                foreach ($allItems as $it) {
                    $itemsByDeliv[$it['deliveries_id']][] = $it;
                }

                foreach ($data as &$row) {
                    $row['orders'] = $itemsByDeliv[$row['id']] ?? [];
                }
                unset($row);
            }

            if (isset($_GET["id"]) && !$data) {
                respond(404, [
                    "success" => false,
                    "message" => "Data pengantaran tidak ditemukan"
                ]);
            }

            respond(200, [
                "success" => true,
                "message" => "Data pengantaran berhasil diambil",
                "data" => $data
            ]);

        // POST: Tambah data.
        case "POST":
            $input = getJsonInput();

            foreach (["address_id", "fee_id"] as $field) {
                if (!array_key_exists($field, $input)) {
                    respond(422, [
                        "success" => false,
                        "message" => "Field $field wajib diisi"
                    ]);
                }
            }

            $addressId = validateId(
                $input["address_id"],
                "address_id"
            );

            $feeId = validateId(
                $input["fee_id"],
                "fee_id"
            );

            $courierId = validateNullableId(
                $input["courier_id"] ?? null,
                "courier_id"
            );

            $paymentStatus = validatePaymentStatus(
                $input["payment_status"] ?? "unpaid"
            );

            $description = validateDescription(
                $input["description"] ?? null
            );

            ensureExists(
                $pdo,
                "addresses",
                $addressId,
                "address_id"
            );

            ensureExists(
                $pdo,
                "deliveries_fee",
                $feeId,
                "fee_id"
            );

            if ($courierId !== null) {
                ensureExists(
                    $pdo,
                    "users",
                    $courierId,
                    "courier_id"
                );
            }

            $stmt = $pdo->prepare(
                "INSERT INTO deliveries (
                    address_id,
                    courier_id,
                    payment_status,
                    description,
                    fee_id
                ) VALUES (
                    :address_id,
                    :courier_id,
                    :payment_status,
                    :description,
                    :fee_id
                )"
            );

            $stmt->execute([
                "address_id" => $addressId,
                "courier_id" => $courierId,
                "payment_status" => $paymentStatus,
                "description" => $description,
                "fee_id" => $feeId
            ]);

            $id = (int) $pdo->lastInsertId();

            respond(201, [
                "success" => true,
                "message" => "Data pengantaran berhasil ditambahkan",
                "data" => getDeliveryById($pdo, $id)
            ]);

        // PUT: Perbarui field yang dikirim saja.
        case "PUT":
            $input = getJsonInput();

            $rawId = $_GET["id"] ?? ($input["id"] ?? null);
            $id = validateId($rawId, "id");

            ensureDeliveryExists($pdo, $id);

            $updates = [];
            $params = ["id" => $id];

            if (array_key_exists("address_id", $input)) {
                $value = validateId(
                    $input["address_id"],
                    "address_id"
                );

                ensureExists($pdo, "addresses", $value, "address_id");

                $updates[] = "address_id = :address_id";
                $params["address_id"] = $value;
            }

            if (array_key_exists("courier_id", $input)) {
                $value = validateNullableId(
                    $input["courier_id"],
                    "courier_id"
                );

                if ($value !== null) {
                    ensureExists($pdo, "users", $value, "courier_id");
                }

                $updates[] = "courier_id = :courier_id";
                $params["courier_id"] = $value;
            }

            if (array_key_exists("payment_status", $input)) {
                $value = validatePaymentStatus(
                    $input["payment_status"]
                );

                $updates[] = "payment_status = :payment_status";
                $params["payment_status"] = $value;
            }

            if (array_key_exists("description", $input)) {
                $value = validateDescription($input["description"]);

                $updates[] = "description = :description";
                $params["description"] = $value;
            }

            if (array_key_exists("fee_id", $input)) {
                $value = validateId($input["fee_id"], "fee_id");

                ensureExists($pdo, "deliveries_fee", $value, "fee_id");

                $updates[] = "fee_id = :fee_id";
                $params["fee_id"] = $value;
            }

            if (!$updates) {
                respond(422, [
                    "success" => false,
                    "message" => "Tidak ada field yang diperbarui"
                ]);
            }

            $sql = "UPDATE deliveries SET "
                . implode(", ", $updates)
                . " WHERE id = :id";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            respond(200, [
                "success" => true,
                "message" => "Data pengantaran berhasil diperbarui",
                "data" => getDeliveryById($pdo, $id)
            ]);

        // DELETE: Hapus data.
        case "DELETE":
            $input = getJsonInput();

            $rawId = $_GET["id"] ?? ($input["id"] ?? null);
            $id = validateId($rawId, "id");

            $data = getDeliveryById($pdo, $id);

            if (!$data) {
                respond(404, [
                    "success" => false,
                    "message" => "Data pengantaran tidak ditemukan"
                ]);
            }

            $stmt = $pdo->prepare(
                "DELETE FROM deliveries WHERE id = :id"
            );

            $stmt->execute(["id" => $id]);

            respond(200, [
                "success" => true,
                "message" => "Data pengantaran berhasil dihapus",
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
    error_log("deliveries.php: " . $e->getMessage());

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
    error_log("deliveries.php: " . $e->getMessage());

    respond(500, [
        "success" => false,
        "message" => "Terjadi kesalahan pada server"
    ]);
}