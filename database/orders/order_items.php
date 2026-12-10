
<?php

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

require_once __DIR__ . "/../auth_middleware.php";

$authUser = requireAuth($pdo);
if (isset($_GET["order_id"]) && (int) $_GET["order_id"] > 0) {
    enforceOrderOwnership($pdo, $authUser, (int) $_GET["order_id"]);
}
$rawBodyForAuth = file_get_contents("php://input");
$parsedBodyForAuth = json_decode((string) $rawBodyForAuth, true);
if (is_array($parsedBodyForAuth) && isset($parsedBodyForAuth["order_id"]) && (int) $parsedBodyForAuth["order_id"] > 0) {
    enforceOrderOwnership($pdo, $authUser, (int) $parsedBodyForAuth["order_id"]);
}


$method = $_SERVER["REQUEST_METHOD"];
$input = json_decode(file_get_contents("php://input"), true);

// Handle preflight request
if ($method === "OPTIONS") {
    http_response_code(200);
    exit;
}

/**
 * Mengirim response JSON.
 */
function respond($statusCode, $response)
{
    http_response_code($statusCode);
    echo json_encode($response);
    exit;
}

/**
 * Memvalidasi ID integer positif.
 */
function validateId($value)
{
    $id = filter_var($value, FILTER_VALIDATE_INT);

    if ($id === false || $id === null || $id < 1) {
        return false;
    }

    return (int) $id;
}

/**
 * Validasi data order item.
 *
 * Aturan:
 * - Hanya boleh salah satu: berat kilogram (weight_kg) ATAU jumlah pakaian (clothes_amount).
 * - Tidak boleh keduanya kosong dan tidak boleh keduanya terisi bersamaan.
 */
function validateOrderItemInput($input, $pdo)
{
    if (!is_array($input)) {
        respond(400, [
            "success" => false,
            "message" => "Body JSON tidak valid"
        ]);
    }

    $orderId = validateId($input["order_id"] ?? null);
    $packageId = validateId($input["package_id"] ?? null);

    if ($orderId === false || $packageId === false) {
        respond(400, [
            "success" => false,
            "message" => "Order ID atau package ID tidak valid"
        ]);
    }

    $weightKg = $input["weight_kg"] ?? null;
    $clothesAmount = $input["clothes_amount"] ?? null;

    // Ubah string kosong menjadi NULL
    if ($weightKg === "") {
        $weightKg = null;
    }

    if ($clothesAmount === "") {
        $clothesAmount = null;
    }

    // Hanya boleh salah satu yang diisi (XOR)
    if ($weightKg === null && $clothesAmount === null) {
        respond(400, [
            "success" => false,
            "message" => "Pilih salah satu: masukkan berat cucian atau jumlah helai pakaian"
        ]);
    }

    if ($weightKg !== null && $clothesAmount !== null) {
        respond(400, [
            "success" => false,
            "message" => "Hanya boleh salah satu yang diisi: berat cucian ATAU jumlah helai pakaian"
        ]);
    }

    // Validasi berat kilogram jika diisi
    if ($weightKg !== null) {
        if (
            !is_numeric($weightKg) ||
            !is_finite((float) $weightKg) ||
            (float) $weightKg <= 0 ||
            (float) $weightKg > 99999999.99
        ) {
            respond(400, [
                "success" => false,
                "message" => "Berat kilogram harus berupa angka lebih dari 0"
            ]);
        }

        // DECIMAL(10,2): maksimal 2 angka di belakang koma
        if (preg_match('/^\d+(?:\.\d{1,2})?$/', (string) $weightKg) !== 1) {
            respond(400, [
                "success" => false,
                "message" => "Berat kilogram maksimal memiliki 2 angka di belakang koma"
            ]);
        }

        $weightKg = (float) $weightKg;
    }

    // Validasi jumlah pakaian jika diisi
    if ($clothesAmount !== null) {
        $clothesAmount = filter_var(
            $clothesAmount,
            FILTER_VALIDATE_INT
        );

        if ($clothesAmount === false || $clothesAmount < 1) {
            respond(400, [
                "success" => false,
                "message" => "Jumlah pakaian harus berupa bilangan bulat minimal 1"
            ]);
        }

        $clothesAmount = (int) $clothesAmount;
    }

    // Pastikan pesanan tersedia
    $checkOrder = $pdo->prepare(
        "SELECT id FROM orders WHERE id = ?"
    );
    $checkOrder->execute([$orderId]);

    if (!$checkOrder->fetch()) {
        respond(404, [
            "success" => false,
            "message" => "Pesanan tidak ditemukan"
        ]);
    }

    // Pastikan paket tersedia
    $checkPackage = $pdo->prepare(
        "SELECT id FROM packages WHERE id = ?"
    );
    $checkPackage->execute([$packageId]);

    if (!$checkPackage->fetch()) {
        respond(404, [
            "success" => false,
            "message" => "Paket tidak ditemukan"
        ]);
    }

    return [
        "order_id" => $orderId,
        "package_id" => $packageId,
        "weight_kg" => $weightKg,
        "clothes_amount" => $clothesAmount
    ];
}

try {
    switch ($method) {

        // ==========================================
        // GET: AMBIL SEMUA ITEM / BERDASARKAN ID
        // ==========================================
        case "GET":

            $where = [];
            $params = [];

            if (isset($_GET["id"])) {
                $id = validateId($_GET["id"]);

                if ($id === false) {
                    respond(400, [
                        "success" => false,
                        "message" => "ID item tidak valid"
                    ]);
                }

                $where[] = "oi.id = ?";
                $params[] = $id;
            }

            if (isset($_GET["order_id"])) {
                $orderId = validateId($_GET["order_id"]);

                if ($orderId === false) {
                    respond(400, [
                        "success" => false,
                        "message" => "Order ID tidak valid"
                    ]);
                }

                $where[] = "oi.order_id = ?";
                $params[] = $orderId;
            }

            $sql = "
                SELECT
                    oi.id,
                    oi.order_id,
                    o.order_code,
                    oi.package_id,
                    p.name AS package_name,
                    p.price_per_kg,
                    p.price_per_clothes,
                    oi.weight_kg,
                    oi.clothes_amount
                FROM order_items oi
                INNER JOIN orders o
                    ON o.id = oi.order_id
                INNER JOIN packages p
                    ON p.id = oi.package_id
            ";

            if (!empty($where)) {
                $sql .= " WHERE " . implode(" AND ", $where);
            }

            $sql .= " ORDER BY oi.id DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $items = $stmt->fetchAll();

            if (isset($_GET["id"]) && empty($items)) {
                respond(404, [
                    "success" => false,
                    "message" => "Item pesanan tidak ditemukan"
                ]);
            }

            respond(200, [
                "success" => true,
                "data" => isset($_GET["id"])
                    ? $items[0]
                    : $items
            ]);

            break;

        // ==========================================
        // POST: TAMBAH ITEM
        // ==========================================
        case "POST":

            $item = validateOrderItemInput($input, $pdo);

            $stmt = $pdo->prepare(
                "INSERT INTO order_items (
                    order_id,
                    package_id,
                    weight_kg,
                    clothes_amount
                ) VALUES (?, ?, ?, ?)"
            );

            $stmt->execute([
                $item["order_id"],
                $item["package_id"],
                $item["weight_kg"],
                $item["clothes_amount"]
            ]);

            $id = (int) $pdo->lastInsertId();

            respond(201, [
                "success" => true,
                "message" => "Item pesanan berhasil ditambahkan",
                "data" => [
                    "id" => $id,
                    "order_id" => $item["order_id"],
                    "package_id" => $item["package_id"],
                    "weight_kg" => $item["weight_kg"],
                    "clothes_amount" => $item["clothes_amount"]
                ]
            ]);

            break;

        // ==========================================
        // PUT: UBAH ITEM
        // ==========================================
        case "PUT":

            if (!is_array($input)) {
                respond(400, [
                    "success" => false,
                    "message" => "Body JSON tidak valid"
                ]);
            }

            $id = validateId($input["id"] ?? null);

            if ($id === false) {
                respond(400, [
                    "success" => false,
                    "message" => "ID item tidak valid"
                ]);
            }

            $check = $pdo->prepare(
                "SELECT id FROM order_items WHERE id = ?"
            );
            $check->execute([$id]);

            if (!$check->fetch()) {
                respond(404, [
                    "success" => false,
                    "message" => "Item pesanan tidak ditemukan"
                ]);
            }

            $item = validateOrderItemInput($input, $pdo);

            $stmt = $pdo->prepare(
                "UPDATE order_items
                 SET
                    order_id = ?,
                    package_id = ?,
                    weight_kg = ?,
                    clothes_amount = ?
                 WHERE id = ?"
            );

            $stmt->execute([
                $item["order_id"],
                $item["package_id"],
                $item["weight_kg"],
                $item["clothes_amount"],
                $id
            ]);

            respond(200, [
                "success" => true,
                "message" => "Item pesanan berhasil diperbarui",
                "data" => [
                    "id" => $id,
                    "order_id" => $item["order_id"],
                    "package_id" => $item["package_id"],
                    "weight_kg" => $item["weight_kg"],
                    "clothes_amount" => $item["clothes_amount"]
                ]
            ]);

            break;

        // ==========================================
        // DELETE: HAPUS ITEM
        // ==========================================
        case "DELETE":

            $id = validateId(
                $_GET["id"] ?? ($input["id"] ?? null)
            );

            if ($id === false) {
                respond(400, [
                    "success" => false,
                    "message" => "ID item tidak valid"
                ]);
            }

            $check = $pdo->prepare(
                "SELECT id FROM order_items WHERE id = ?"
            );
            $check->execute([$id]);

            if (!$check->fetch()) {
                respond(404, [
                    "success" => false,
                    "message" => "Item pesanan tidak ditemukan"
                ]);
            }

            $stmt = $pdo->prepare(
                "DELETE FROM order_items WHERE id = ?"
            );
            $stmt->execute([$id]);

            respond(200, [
                "success" => true,
                "message" => "Item pesanan berhasil dihapus"
            ]);

            break;

        // ==========================================
        // METHOD TIDAK DIDUKUNG
        // ==========================================
        default:

            header("Allow: GET, POST, PUT, DELETE, OPTIONS");

            respond(405, [
                "success" => false,
                "message" => "Method tidak didukung"
            ]);
    }

} catch (PDOException $e) {
    error_log($e->getMessage());

    respond(500, [
        "success" => false,
        "message" => "Terjadi kesalahan database"
    ]);
}

