
<?php

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

require_once __DIR__ . "/../auth_middleware.php";

$authUser = requireAuth($pdo);



$method = $_SERVER["REQUEST_METHOD"];

// Handle preflight request
if ($method === "OPTIONS") {
    http_response_code(200);
    exit;
}

// Baca JSON request body
$input = json_decode(file_get_contents("php://input"), true);

/**
 * Mengirim response JSON dan menghentikan eksekusi.
 */
function respond($statusCode, $response)
{
    http_response_code($statusCode);
    echo json_encode($response);
    exit;
}

/**
 * Validasi input paket.
 * price_per_kg dan price_per_clothes boleh NULL,
 * tetapi setidaknya salah satu harga harus diisi.
 */
function validatePackageInput($input)
{
    if (!is_array($input)) {
        respond(400, [
            "success" => false,
            "message" => "Body JSON tidak valid"
        ]);
    }

    $name = trim($input["name"] ?? "");
    $pricePerKg = $input["price_per_kg"] ?? null;
    $pricePerClothes = $input["price_per_clothes"] ?? null;
    $days = $input["est_days"] ?? null;

    // Validasi nama paket
    if ($name === "" || mb_strlen($name) > 100) {
        respond(400, [
            "success" => false,
            "message" => "Nama paket wajib diisi dan maksimal 100 karakter"
        ]);
    }

    // Ubah string kosong menjadi NULL
    if ($pricePerKg === "") {
        $pricePerKg = null;
    }

    if ($pricePerClothes === "") {
        $pricePerClothes = null;
    }

    // Minimal salah satu jenis harga yang diisi
    if ($pricePerKg === null && $pricePerClothes === null) {
        respond(400, [
            "success" => false,
            "message" => "Minimal salah satu harga harus diisi: per kg atau per pakaian"
        ]);
    }

    // Validasi harga per kg jika diisi
    if ($pricePerKg !== null) {
        if (
            !is_numeric($pricePerKg) ||
            !is_finite((float) $pricePerKg) ||
            (float) $pricePerKg < 0 ||
            (float) $pricePerKg > 99999999.99
        ) {
            respond(400, [
                "success" => false,
                "message" => "Harga per kg tidak valid"
            ]);
        }

        $pricePerKg = (float) $pricePerKg;
    }

    // Validasi harga per pakaian jika diisi
    if ($pricePerClothes !== null) {
        if (
            !is_numeric($pricePerClothes) ||
            !is_finite((float) $pricePerClothes) ||
            (float) $pricePerClothes < 0 ||
            (float) $pricePerClothes > 99999999.99
        ) {
            respond(400, [
                "success" => false,
                "message" => "Harga per pakaian tidak valid"
            ]);
        }

        $pricePerClothes = (float) $pricePerClothes;
    }

    // Validasi estimasi hari
    $days = filter_var($days, FILTER_VALIDATE_INT);

    if ($days === false || $days < 1) {
        respond(400, [
            "success" => false,
            "message" => "Estimasi hari harus berupa bilangan bulat minimal 1"
        ]);
    }

    // Kembalikan data yang sudah divalidasi
    return [
        "name" => $name,
        "price_per_kg" => $pricePerKg,
        "price_per_clothes" => $pricePerClothes,
        "est_days" => $days
    ];
}

try {
    switch ($method) {

        // ==========================================
        // GET: AMBIL SEMUA PAKET / BERDASARKAN ID
        // ==========================================
        case "GET":

            if (isset($_GET["id"])) {
                $id = filter_var($_GET["id"], FILTER_VALIDATE_INT);

                if ($id === false || $id < 1) {
                    respond(400, [
                        "success" => false,
                        "message" => "ID paket tidak valid"
                    ]);
                }

                $stmt = $pdo->prepare(
                    "SELECT
                        id,
                        name,
                        price_per_kg,
                        price_per_clothes,
                        est_days
                     FROM packages
                     WHERE id = ?"
                );

                $stmt->execute([$id]);
                $package = $stmt->fetch();

                if (!$package) {
                    respond(404, [
                        "success" => false,
                        "message" => "Paket tidak ditemukan"
                    ]);
                }

                respond(200, [
                    "success" => true,
                    "data" => $package
                ]);
            }

            $stmt = $pdo->query(
                "SELECT
                    id,
                    name,
                    price_per_kg,
                    price_per_clothes,
                    est_days
                 FROM packages
                 ORDER BY id DESC"
            );

            respond(200, [
                "success" => true,
                "data" => $stmt->fetchAll()
            ]);

            break;

        // ==========================================
        // POST: TAMBAH PAKET
        // ==========================================
        case "POST":

            $package = validatePackageInput($input);

            $stmt = $pdo->prepare(
                "INSERT INTO packages (
                    name,
                    price_per_kg,
                    price_per_clothes,
                    est_days
                ) VALUES (?, ?, ?, ?)"
            );

            $stmt->execute([
                $package["name"],
                $package["price_per_kg"],
                $package["price_per_clothes"],
                $package["est_days"]
            ]);

            $id = (int) $pdo->lastInsertId();

            respond(201, [
                "success" => true,
                "message" => "Paket berhasil ditambahkan",
                "data" => [
                    "id" => $id,
                    "name" => $package["name"],
                    "price_per_kg" => $package["price_per_kg"],
                    "price_per_clothes" => $package["price_per_clothes"],
                    "est_days" => $package["est_days"]
                ]
            ]);

            break;

        // ==========================================
        // PUT: UBAH PAKET
        // ==========================================
        case "PUT":

            if (!is_array($input)) {
                respond(400, [
                    "success" => false,
                    "message" => "Body JSON tidak valid"
                ]);
            }

            $id = filter_var(
                $input["id"] ?? null,
                FILTER_VALIDATE_INT
            );

            if ($id === false || $id === null || $id < 1) {
                respond(400, [
                    "success" => false,
                    "message" => "ID paket tidak valid"
                ]);
            }

            $package = validatePackageInput($input);

            $check = $pdo->prepare(
                "SELECT id FROM packages WHERE id = ?"
            );

            $check->execute([$id]);

            if (!$check->fetch()) {
                respond(404, [
                    "success" => false,
                    "message" => "Paket tidak ditemukan"
                ]);
            }

            $stmt = $pdo->prepare(
                "UPDATE packages
                 SET
                    name = ?,
                    price_per_kg = ?,
                    price_per_clothes = ?,
                    est_days = ?
                 WHERE id = ?"
            );

            $stmt->execute([
                $package["name"],
                $package["price_per_kg"],
                $package["price_per_clothes"],
                $package["est_days"],
                $id
            ]);

            respond(200, [
                "success" => true,
                "message" => "Paket berhasil diperbarui",
                "data" => [
                    "id" => (int) $id,
                    "name" => $package["name"],
                    "price_per_kg" => $package["price_per_kg"],
                    "price_per_clothes" => $package["price_per_clothes"],
                    "est_days" => $package["est_days"]
                ]
            ]);

            break;

        // ==========================================
        // DELETE: HAPUS PAKET
        // ==========================================
        case "DELETE":

            $id = filter_var(
                $_GET["id"] ?? ($input["id"] ?? null),
                FILTER_VALIDATE_INT
            );

            if ($id === false || $id === null || $id < 1) {
                respond(400, [
                    "success" => false,
                    "message" => "ID paket tidak valid"
                ]);
            }

            $check = $pdo->prepare(
                "SELECT id FROM packages WHERE id = ?"
            );

            $check->execute([$id]);

            if (!$check->fetch()) {
                respond(404, [
                    "success" => false,
                    "message" => "Paket tidak ditemukan"
                ]);
            }

            $stmt = $pdo->prepare(
                "DELETE FROM packages WHERE id = ?"
            );

            $stmt->execute([$id]);

            respond(200, [
                "success" => true,
                "message" => "Paket berhasil dihapus"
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

    // Tangani pelanggaran foreign key, jika tabel lain
    // memiliki relasi ke packages.
    if ($e->getCode() === "23000") {
        respond(409, [
            "success" => false,
            "message" => "Paket tidak dapat dihapus atau data melanggar aturan database"
        ]);
    }

    respond(500, [
        "success" => false,
        "message" => "Terjadi kesalahan database"
    ]);
}

