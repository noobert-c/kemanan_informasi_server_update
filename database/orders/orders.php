
<?php

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

require_once __DIR__ . "/../auth_middleware.php";

$authUser = requireAuth($pdo);
if (isset($_GET["created_by"]) && $_GET["created_by"] !== "") {
    enforceUserOwnership($authUser, $_GET["created_by"], "created_by");
}
if (!isset($_GET["id"])) {
    $_GET["created_by"] = (string) $authUser["user_id"];
} else {
    enforceOrderOwnership($pdo, $authUser, (int) $_GET["id"]);
}
$rawBodyForAuth = file_get_contents("php://input");
$parsedBodyForAuth = json_decode((string) $rawBodyForAuth, true);
if (is_array($parsedBodyForAuth)) {
    if (array_key_exists("created_by", $parsedBodyForAuth)) {
        enforceUserOwnership($authUser, $parsedBodyForAuth["created_by"], "created_by");
    }
    if (isset($parsedBodyForAuth["id"]) && (int) $parsedBodyForAuth["id"] > 0) {
        enforceOrderOwnership($pdo, $authUser, (int) $parsedBodyForAuth["id"]);
    }
    if (isset($parsedBodyForAuth["customer_id"]) && (int) $parsedBodyForAuth["customer_id"] > 0) {
        enforceCustomerOwnership($pdo, $authUser, (int) $parsedBodyForAuth["customer_id"]);
    }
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
 * Validasi ID integer positif.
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
 * Validasi format DATETIME MySQL: YYYY-MM-DD HH:MM:SS.
 */
function validateDateTime($value)
{
    if (!is_string($value)) {
        return false;
    }

    $date = DateTime::createFromFormat(
        '!Y-m-d H:i:s',
        $value
    );

    return $date !== false
        && $date->format('Y-m-d H:i:s') === $value;
}

/**
 * Validasi input pesanan.
 */
function validateOrderInput($input, $pdo)
{
    if (!is_array($input)) {
        respond(400, [
            "success" => false,
            "message" => "Body JSON tidak valid"
        ]);
    }

    $orderCode = trim($input["order_code"] ?? "");
    $customerId = validateId($input["customer_id"] ?? null);
    $createdBy = validateId($input["created_by"] ?? null);

    $receivedAt = $input["received_at"] ?? null;
    $completedAt = $input["completed_at"] ?? null;

    $paymentStatus = $input["payment_status"] ?? "unpaid";
    $needsDelivery = $input["needs_delivery"] ?? false;

    // Validasi kode pesanan
    if ($orderCode === "" || mb_strlen($orderCode) > 50) {
        respond(400, [
            "success" => false,
            "message" => "Kode pesanan wajib diisi dan maksimal 50 karakter"
        ]);
    }

    // Validasi customer dan user
    if ($customerId === false || $createdBy === false) {
        respond(400, [
            "success" => false,
            "message" => "Customer ID atau created_by tidak valid"
        ]);
    }

    // Validasi status pembayaran
    $allowedPaymentStatuses = [
        "unpaid",
        "partial",
        "paid",
        "refunded"
    ];

    if (
        !is_string($paymentStatus) ||
        !in_array($paymentStatus, $allowedPaymentStatuses, true)
    ) {
        respond(400, [
            "success" => false,
            "message" => "Status pembayaran tidak valid"
        ]);
    }

    // Validasi needs_delivery
    if (
        !in_array($needsDelivery, [true, false, 0, 1, "0", "1"], true)
    ) {
        respond(400, [
            "success" => false,
            "message" => "needs_delivery harus berupa boolean"
        ]);
    }

    $needsDelivery = in_array(
        $needsDelivery,
        [true, 1, "1"],
        true
    );

    // received_at boleh tidak dikirim saat POST,
    // sehingga database menggunakan CURRENT_TIMESTAMP.
    if ($receivedAt === "") {
        $receivedAt = null;
    }

    if (
        $receivedAt !== null &&
        !validateDateTime($receivedAt)
    ) {
        respond(400, [
            "success" => false,
            "message" => "Format received_at harus YYYY-MM-DD HH:MM:SS"
        ]);
    }

    // completed_at boleh NULL
    if ($completedAt === "") {
        $completedAt = null;
    }

    if (
        $completedAt !== null &&
        !validateDateTime($completedAt)
    ) {
        respond(400, [
            "success" => false,
            "message" => "Format completed_at harus YYYY-MM-DD HH:MM:SS atau NULL"
        ]);
    }

    // Pastikan customer tersedia
    $stmt = $pdo->prepare(
        "SELECT id FROM customers WHERE id = ?"
    );
    $stmt->execute([$customerId]);

    if (!$stmt->fetch()) {
        respond(404, [
            "success" => false,
            "message" => "Customer tidak ditemukan"
        ]);
    }

    // Pastikan user tersedia
    $stmt = $pdo->prepare(
        "SELECT id FROM users WHERE id = ?"
    );
    $stmt->execute([$createdBy]);

    if (!$stmt->fetch()) {
        respond(404, [
            "success" => false,
            "message" => "User pembuat pesanan tidak ditemukan"
        ]);
    }

    return [
        "order_code" => $orderCode,
        "customer_id" => $customerId,
        "created_by" => $createdBy,
        "received_at" => $receivedAt,
        "completed_at" => $completedAt,
        "payment_status" => $paymentStatus,
        "needs_delivery" => $needsDelivery ? 1 : 0
    ];
}

try {
    switch ($method) {

        // ==========================================
        // GET: AMBIL SEMUA PESANAN / BERDASARKAN ID
        // ==========================================
        case "GET":

            $where = [];
            $params = [];

            if (isset($_GET["id"])) {
                $id = validateId($_GET["id"]);

                if ($id === false) {
                    respond(400, [
                        "success" => false,
                        "message" => "ID pesanan tidak valid"
                    ]);
                }

                $where[] = "o.id = ?";
                $params[] = $id;
            }

            if (isset($_GET["order_code"])) {
                $where[] = "o.order_code = ?";
                $params[] = trim($_GET["order_code"]);
            }

            if (isset($_GET["customer_id"])) {
                $customerId = validateId($_GET["customer_id"]);

                if ($customerId === false) {
                    respond(400, [
                        "success" => false,
                        "message" => "Customer ID tidak valid"
                    ]);
                }

                $where[] = "o.customer_id = ?";
                $params[] = $customerId;
            }

            if (isset($_GET["created_by"])) {
                $createdBy = validateId($_GET["created_by"]);

                if ($createdBy === false) {
                    respond(400, [
                        "success" => false,
                        "message" => "Created_by tidak valid"
                    ]);
                }

                $where[] = "o.created_by = ?";
                $params[] = $createdBy;
            }

            if (isset($_GET["payment_status"])) {
                $allowedPaymentStatuses = [
                    "unpaid",
                    "partial",
                    "paid",
                    "refunded"
                ];

                if (
                    !in_array(
                        $_GET["payment_status"],
                        $allowedPaymentStatuses,
                        true
                    )
                ) {
                    respond(400, [
                        "success" => false,
                        "message" => "Status pembayaran tidak valid"
                    ]);
                }

                $where[] = "o.payment_status = ?";
                $params[] = $_GET["payment_status"];
            }

            if (isset($_GET["needs_delivery"])) {
                if (!in_array($_GET["needs_delivery"], ["0", "1"], true)) {
                    respond(400, [
                        "success" => false,
                        "message" => "needs_delivery harus 0 atau 1"
                    ]);
                }

                $where[] = "o.needs_delivery = ?";
                $params[] = (int) $_GET["needs_delivery"];
            }

            $sql = "
                SELECT
                    o.id,
                    o.order_code,
                    o.customer_id,
                    c.name AS customer_name,
                    c.phone AS customer_phone,
                    o.created_by,
                    o.received_at,
                    o.completed_at,
                    o.payment_status,
                    o.needs_delivery
                FROM orders o
                INNER JOIN customers c
                    ON c.id = o.customer_id
                INNER JOIN users u
                    ON u.id = o.created_by
            ";

            if (!empty($where)) {
                $sql .= " WHERE " . implode(" AND ", $where);
            }

            $sql .= " ORDER BY o.id DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $orders = $stmt->fetchAll();
            $orders = array_map(function ($o) {
                $o["needs_delivery"] = (bool) $o["needs_delivery"];
                return $o;
            }, $orders);

            if (isset($_GET["id"]) && empty($orders)) {
                respond(404, [
                    "success" => false,
                    "message" => "Pesanan tidak ditemukan"
                ]);
            }

            respond(200, [
                "success" => true,
                "data" => isset($_GET["id"])
                    ? $orders[0]
                    : $orders
            ]);

            break;

        // ==========================================
        // POST: TAMBAH PESANAN
        // ==========================================
        case "POST":

            $order = validateOrderInput($input, $pdo);

            // Jika received_at NULL, gunakan default database.
            if ($order["received_at"] === null) {
                $stmt = $pdo->prepare(
                    "INSERT INTO orders (
                        order_code,
                        customer_id,
                        created_by,
                        completed_at,
                        payment_status,
                        needs_delivery
                    ) VALUES (?, ?, ?, ?, ?, ?)"
                );

                $stmt->execute([
                    $order["order_code"],
                    $order["customer_id"],
                    $order["created_by"],
                    $order["completed_at"],
                    $order["payment_status"],
                    $order["needs_delivery"]
                ]);
            } else {
                $stmt = $pdo->prepare(
                    "INSERT INTO orders (
                        order_code,
                        customer_id,
                        created_by,
                        received_at,
                        completed_at,
                        payment_status,
                        needs_delivery
                    ) VALUES (?, ?, ?, ?, ?, ?, ?)"
                );

                $stmt->execute([
                    $order["order_code"],
                    $order["customer_id"],
                    $order["created_by"],
                    $order["received_at"],
                    $order["completed_at"],
                    $order["payment_status"],
                    $order["needs_delivery"]
                ]);
            }

            $id = (int) $pdo->lastInsertId();

            respond(201, [
                "success" => true,
                "message" => "Pesanan berhasil ditambahkan",
                "data" => [
                    "id" => $id,
                    "order_code" => $order["order_code"],
                    "customer_id" => $order["customer_id"],
                    "created_by" => $order["created_by"],
                    "received_at" => $order["received_at"],
                    "completed_at" => $order["completed_at"],
                    "payment_status" => $order["payment_status"],
                    "needs_delivery" => (bool) $order["needs_delivery"]
                ]
            ]);

            break;

        // ==========================================
        // PUT: UBAH PESANAN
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
                    "message" => "ID pesanan tidak valid"
                ]);
            }

            $check = $pdo->prepare(
                "SELECT * FROM orders WHERE id = ?"
            );
            $check->execute([$id]);
            $existingOrder = $check->fetch();

            if (!$existingOrder) {
                respond(404, [
                    "success" => false,
                    "message" => "Pesanan tidak ditemukan"
                ]);
            }

            if (!isset($input["order_code"])) $input["order_code"] = $existingOrder["order_code"];
            if (!isset($input["customer_id"])) $input["customer_id"] = $existingOrder["customer_id"];
            if (!isset($input["created_by"])) $input["created_by"] = $existingOrder["created_by"];
            if (!isset($input["received_at"])) $input["received_at"] = $existingOrder["received_at"];
            if (!isset($input["payment_status"])) $input["payment_status"] = $existingOrder["payment_status"];
            if (!isset($input["needs_delivery"])) $input["needs_delivery"] = $existingOrder["needs_delivery"];
            if (!array_key_exists("completed_at", $input)) $input["completed_at"] = $existingOrder["completed_at"];

            $order = validateOrderInput($input, $pdo);

            // received_at wajib dipertahankan ketika PUT tidak menyertakannya.
            if (!array_key_exists("received_at", $input)) {
                $stmt = $pdo->prepare(
                    "SELECT received_at FROM orders WHERE id = ?"
                );
                $stmt->execute([$id]);
                $existingOrder = $stmt->fetch();

                $order["received_at"] = $existingOrder["received_at"];
            } elseif ($order["received_at"] === null) {
                respond(400, [
                    "success" => false,
                    "message" => "received_at tidak boleh NULL saat memperbarui pesanan"
                ]);
            }

            $stmt = $pdo->prepare(
                "UPDATE orders
                 SET
                    order_code = ?,
                    customer_id = ?,
                    created_by = ?,
                    received_at = ?,
                    completed_at = ?,
                    payment_status = ?,
                    needs_delivery = ?
                 WHERE id = ?"
            );

            $stmt->execute([
                $order["order_code"],
                $order["customer_id"],
                $order["created_by"],
                $order["received_at"],
                $order["completed_at"],
                $order["payment_status"],
                $order["needs_delivery"],
                $id
            ]);

            respond(200, [
                "success" => true,
                "message" => "Pesanan berhasil diperbarui",
                "data" => [
                    "id" => $id,
                    "order_code" => $order["order_code"],
                    "customer_id" => $order["customer_id"],
                    "created_by" => $order["created_by"],
                    "received_at" => $order["received_at"],
                    "completed_at" => $order["completed_at"],
                    "payment_status" => $order["payment_status"],
                    "needs_delivery" => (bool) $order["needs_delivery"]
                ]
            ]);

            break;

        // ==========================================
        // DELETE: HAPUS PESANAN
        // ==========================================
        case "DELETE":

            $id = validateId(
                $_GET["id"] ?? ($input["id"] ?? null)
            );

            if ($id === false) {
                respond(400, [
                    "success" => false,
                    "message" => "ID pesanan tidak valid"
                ]);
            }

            $check = $pdo->prepare(
                "SELECT id FROM orders WHERE id = ?"
            );
            $check->execute([$id]);

            if (!$check->fetch()) {
                respond(404, [
                    "success" => false,
                    "message" => "Pesanan tidak ditemukan"
                ]);
            }

            $stmt = $pdo->prepare(
                "DELETE FROM orders WHERE id = ?"
            );
            $stmt->execute([$id]);

            respond(200, [
                "success" => true,
                "message" => "Pesanan berhasil dihapus"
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

    // Kode SQLSTATE 23000 umumnya menandakan UNIQUE/FK constraint.
    if ($e->getCode() === "23000") {
        respond(409, [
            "success" => false,
            "message" => "Kode pesanan duplikat atau data melanggar aturan relasi database"
        ]);
    }

    respond(500, [
        "success" => false,
        "message" => "Terjadi kesalahan database"
    ]);
}

