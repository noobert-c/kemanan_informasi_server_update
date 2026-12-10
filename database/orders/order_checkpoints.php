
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
if (is_array($parsedBodyForAuth)) {
    if (isset($parsedBodyForAuth["order_id"]) && (int) $parsedBodyForAuth["order_id"] > 0) {
        enforceOrderOwnership($pdo, $authUser, (int) $parsedBodyForAuth["order_id"]);
    }
    if (array_key_exists("user_id", $parsedBodyForAuth) && $parsedBodyForAuth["user_id"] !== null && $parsedBodyForAuth["user_id"] !== "") {
        enforceUserOwnership($authUser, $parsedBodyForAuth["user_id"], "user_id");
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
 * Validasi data order checkpoint.
 * user_id boleh NULL atau ID user yang valid.
 */
function validateOrderCheckpointInput($input, $pdo)
{
    if (!is_array($input)) {
        respond(400, [
            "success" => false,
            "message" => "Body JSON tidak valid"
        ]);
    }

    $orderId = validateId($input["order_id"] ?? null);
    $checkpointId = validateId($input["checkpoint_id"] ?? null);

    $userIdInput = $input["user_id"] ?? null;

    // String kosong dianggap NULL
    if ($userIdInput === "") {
        $userIdInput = null;
    }

    $userId = null;

    if ($userIdInput !== null) {
        $userId = validateId($userIdInput);

        if ($userId === false) {
            respond(400, [
                "success" => false,
                "message" => "User ID tidak valid"
            ]);
        }
    }

    if ($orderId === false || $checkpointId === false) {
        respond(400, [
            "success" => false,
            "message" => "Order ID atau checkpoint ID tidak valid"
        ]);
    }

    // Pastikan pesanan tersedia
    $stmt = $pdo->prepare(
        "SELECT id FROM orders WHERE id = ?"
    );
    $stmt->execute([$orderId]);

    if (!$stmt->fetch()) {
        respond(404, [
            "success" => false,
            "message" => "Pesanan tidak ditemukan"
        ]);
    }

    // Pastikan checkpoint tersedia
    $stmt = $pdo->prepare(
        "SELECT id FROM checkpoints WHERE id = ?"
    );
    $stmt->execute([$checkpointId]);

    if (!$stmt->fetch()) {
        respond(404, [
            "success" => false,
            "message" => "Checkpoint tidak ditemukan"
        ]);
    }

    // Jika user_id diisi, pastikan user tersedia
    if ($userId !== null) {
        $stmt = $pdo->prepare(
            "SELECT id FROM users WHERE id = ?"
        );
        $stmt->execute([$userId]);

        if (!$stmt->fetch()) {
            respond(404, [
                "success" => false,
                "message" => "User tidak ditemukan"
            ]);
        }
    }

    return [
        "order_id" => $orderId,
        "checkpoint_id" => $checkpointId,
        "user_id" => $userId
    ];
}

try {
    switch ($method) {

        // ==========================================
        // GET: AMBIL DATA CHECKPOINT PESANAN
        // ==========================================
        case "GET":

            $where = [];
            $params = [];

            if (isset($_GET["id"])) {
                $id = validateId($_GET["id"]);

                if ($id === false) {
                    respond(400, [
                        "success" => false,
                        "message" => "ID data tidak valid"
                    ]);
                }

                $where[] = "oc.id = ?";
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

                $where[] = "oc.order_id = ?";
                $params[] = $orderId;
            }

            if (isset($_GET["checkpoint_id"])) {
                $checkpointId = validateId($_GET["checkpoint_id"]);

                if ($checkpointId === false) {
                    respond(400, [
                        "success" => false,
                        "message" => "Checkpoint ID tidak valid"
                    ]);
                }

                $where[] = "oc.checkpoint_id = ?";
                $params[] = $checkpointId;
            }

            if (isset($_GET["user_id"])) {
                if ($_GET["user_id"] === "null") {
                    $where[] = "oc.user_id IS NULL";
                } else {
                    $userId = validateId($_GET["user_id"]);

                    if ($userId === false) {
                        respond(400, [
                            "success" => false,
                            "message" => "User ID tidak valid"
                        ]);
                    }

                    $where[] = "oc.user_id = ?";
                    $params[] = $userId;
                }
            }

            $sql = "
                SELECT
                    oc.id,
                    oc.order_id,
                    o.order_code,
                    oc.checkpoint_id,
                    cp.name AS checkpoint_name,
                    cp.color AS color_value,
                    oc.user_id
                FROM order_checkpoints oc
                INNER JOIN orders o
                    ON o.id = oc.order_id
                INNER JOIN checkpoints cp
                    ON cp.id = oc.checkpoint_id
            ";

            if (!empty($where)) {
                $sql .= " WHERE " . implode(" AND ", $where);
            }

            $sql .= " ORDER BY oc.id DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $data = $stmt->fetchAll();

            if (isset($_GET["id"]) && empty($data)) {
                respond(404, [
                    "success" => false,
                    "message" => "Data checkpoint pesanan tidak ditemukan"
                ]);
            }

            respond(200, [
                "success" => true,
                "data" => isset($_GET["id"]) ? $data[0] : $data
            ]);

            break;

        // ==========================================
        // POST: TAMBAH CHECKPOINT PESANAN
        // ==========================================
        case "POST":

            $item = validateOrderCheckpointInput($input, $pdo);

            $stmt = $pdo->prepare(
                "INSERT INTO order_checkpoints (
                    order_id,
                    checkpoint_id,
                    user_id
                ) VALUES (?, ?, ?)"
            );

            $stmt->execute([
                $item["order_id"],
                $item["checkpoint_id"],
                $item["user_id"]
            ]);

            $id = (int) $pdo->lastInsertId();

            respond(201, [
                "success" => true,
                "message" => "Checkpoint pesanan berhasil ditambahkan",
                "data" => [
                    "id" => $id,
                    "order_id" => $item["order_id"],
                    "checkpoint_id" => $item["checkpoint_id"],
                    "user_id" => $item["user_id"]
                ]
            ]);

            break;

        // ==========================================
        // PUT: UBAH CHECKPOINT PESANAN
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
                    "message" => "ID data tidak valid"
                ]);
            }

            $stmt = $pdo->prepare(
                "SELECT id FROM order_checkpoints WHERE id = ?"
            );
            $stmt->execute([$id]);

            if (!$stmt->fetch()) {
                respond(404, [
                    "success" => false,
                    "message" => "Data checkpoint pesanan tidak ditemukan"
                ]);
            }

            $item = validateOrderCheckpointInput($input, $pdo);

            $stmt = $pdo->prepare(
                "UPDATE order_checkpoints
                 SET
                    order_id = ?,
                    checkpoint_id = ?,
                    user_id = ?
                 WHERE id = ?"
            );

            $stmt->execute([
                $item["order_id"],
                $item["checkpoint_id"],
                $item["user_id"],
                $id
            ]);

            respond(200, [
                "success" => true,
                "message" => "Checkpoint pesanan berhasil diperbarui",
                "data" => [
                    "id" => $id,
                    "order_id" => $item["order_id"],
                    "checkpoint_id" => $item["checkpoint_id"],
                    "user_id" => $item["user_id"]
                ]
            ]);

            break;

        // ==========================================
        // DELETE: HAPUS CHECKPOINT PESANAN
        // ==========================================
        case "DELETE":

            $id = validateId(
                $_GET["id"] ?? ($input["id"] ?? null)
            );

            if ($id === false) {
                respond(400, [
                    "success" => false,
                    "message" => "ID data tidak valid"
                ]);
            }

            $stmt = $pdo->prepare(
                "SELECT id FROM order_checkpoints WHERE id = ?"
            );
            $stmt->execute([$id]);

            if (!$stmt->fetch()) {
                respond(404, [
                    "success" => false,
                    "message" => "Data checkpoint pesanan tidak ditemukan"
                ]);
            }

            $stmt = $pdo->prepare(
                "DELETE FROM order_checkpoints WHERE id = ?"
            );
            $stmt->execute([$id]);

            respond(200, [
                "success" => true,
                "message" => "Checkpoint pesanan berhasil dihapus"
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

    // Duplicate entry untuk UNIQUE(order_id, checkpoint_id)
    if ($e->getCode() === "23000") {
        respond(409, [
            "success" => false,
            "message" => "Checkpoint ini sudah terdaftar pada pesanan tersebut, atau data melanggar aturan database"
        ]);
    }

    respond(500, [
        "success" => false,
        "message" => "Terjadi kesalahan database"
    ]);
}

