<?php

header("Content-Type: application/json; charset=UTF-8");

require_once "../auth_middleware.php";

function respond($status, $data) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getInput() {
    $data = json_decode(file_get_contents("php://input"), true);

    if (!is_array($data)) {
        respond(400, ["message" => "JSON tidak valid"]);
    }

    return $data;
}

$method = $_SERVER["REQUEST_METHOD"];
if ($method === "OPTIONS") {
    http_response_code(200);
    exit;
}

$id = isset($_GET["id"]) ? filter_var(
    $_GET["id"],
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
) : null;

try {
    switch ($method) {

        case "GET":
            // Pencarian akun untuk lupa sandi (lookup identifier tanpa membuka daftar seluruh user)
            if (isset($_GET["lookup"])) {
                $lookup = trim((string) $_GET["lookup"]);
                if ($lookup === "") {
                    respond(400, ["message" => "Parameter lookup wajib diisi"]);
                }
                $phoneDigits = preg_replace('/^\+?62|^0/', '', $lookup);
                $stmt = $pdo->prepare(
                    "SELECT id, full_name, email, phone, created_at
                     FROM users
                     WHERE email = ? OR ( ? <> '' AND phone LIKE ? )
                     LIMIT 1"
                );
                $stmt->execute([$lookup, $phoneDigits, '%' . $phoneDigits]);
                $found = $stmt->fetch();
                respond(200, ["data" => $found ? [$found] : []]);
            }

            $authUser = requireAuth($pdo);
            $authId = (int) $authUser["user_id"];

            if (isset($_GET["id"])) {
                if ($id === false || $id === null) {
                    respond(400, ["message" => "ID tidak valid"]);
                }
                enforceUserOwnership($authUser, $id, "id");

                $stmt = $pdo->prepare(
                    "SELECT id, full_name, email, phone, created_at
                     FROM users WHERE id = ?"
                );
                $stmt->execute([$authId]);
                $user = $stmt->fetch();

                if (!$user) {
                    respond(404, ["message" => "Pengguna tidak ditemukan"]);
                }

                respond(200, ["data" => $user]);
            }

            // Hanya kembalikan profil milik user yang sedang terotentikasi
            $stmt = $pdo->prepare(
                "SELECT id, full_name, email, phone, created_at
                 FROM users WHERE id = ?"
            );
            $stmt->execute([$authId]);
            respond(200, ["data" => $stmt->fetchAll()]);

        case "POST":
            $countStmt = $pdo->query("SELECT COUNT(*) FROM users");
            if ((int) $countStmt->fetchColumn() > 0) {
                respond(409, ["message" => "Akun sudah ada. Aplikasi hanya mendukung 1 akun pengguna."]);
            }

            $data = getInput();

            $name = trim($data["full_name"] ?? "");
            $email = trim($data["email"] ?? "");
            $phone = trim($data["phone"] ?? "");
            $password = $data["password"] ?? "";

            if (
                $name === "" ||
                strlen($name) > 100 ||
                !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                strlen($email) > 150 ||
                strlen($phone) > 20 ||
                !is_string($password) ||
                strlen($password) < 8
            ) {
                respond(422, ["message" => "Data tidak valid"]);
            }

            $hashedPassword = password_hash($password, PASSWORD_BCRYPT);

            $stmt = $pdo->prepare(
                "INSERT INTO users
                 (full_name, email, phone, password)
                 VALUES (?, ?, ?, ?)"
            );

            $stmt->execute([
                $name,
                $email,
                $phone !== "" ? $phone : null,
                $hashedPassword
            ]);

            respond(201, [
                "message" => "Pengguna berhasil ditambahkan",
                "id" => (int) $pdo->lastInsertId()
            ]);

        case "PUT":
            if ($id === false || $id === null) {
                respond(400, ["message" => "ID wajib diisi"]);
            }

            $data = getInput();

            // Izinkan reset kata sandi tanpa Bearer token HANYA jika menyertakan otp_id + otp_code yang baru diverifikasi di server
            $rawToken = getBearerTokenFromRequest();
            if ($rawToken !== null) {
                $authUser = requireAuth($pdo);
                enforceUserOwnership($authUser, $id, "id");
            } else {
                $otpId = isset($data["otp_id"]) ? (int) $data["otp_id"] : 0;
                $otpCode = trim((string) ($data["otp_code"] ?? ""));
                if ($otpId <= 0 || $otpCode === "") {
                    denyUnauthorized(401, "Akses ditolak: butuh token autentikasi atau bukti verifikasi OTP yang sah", $id);
                }
                $otpStmt = $pdo->prepare(
                    "SELECT id FROM otp_codes
                     WHERE id = :otp_id
                       AND user_id = :user_id
                       AND code = :code
                       AND expires_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
                     LIMIT 1"
                );
                $otpStmt->execute([
                    ":otp_id" => $otpId,
                    ":user_id" => $id,
                    ":code" => $otpCode
                ]);
                if (!$otpStmt->fetch()) {
                    denyUnauthorized(403, "Akses ditolak: kode OTP reset kata sandi tidak valid atau kedaluwarsa", $id);
                }
            }

            $name = trim($data["full_name"] ?? "");
            $email = trim($data["email"] ?? "");
            $phone = trim($data["phone"] ?? "");
            $password = $data["password"] ?? "";

            if (
                $name === "" ||
                strlen($name) > 100 ||
                !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                strlen($email) > 150 ||
                strlen($phone) > 20 ||
                !is_string($password) ||
                ($password !== "" && strlen($password) < 8)
            ) {
                respond(422, ["message" => "Data tidak valid"]);
            }

            if ($password !== "") {
                $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
                $stmt = $pdo->prepare(
                    "UPDATE users
                     SET full_name = ?, email = ?, phone = ?, password = ?
                     WHERE id = ?"
                );

                $stmt->execute([
                    $name,
                    $email,
                    $phone !== "" ? $phone : null,
                    $hashedPassword,
                    $id
                ]);

                // Cabut seluruh sesi lama setelah kata sandi diganti
                $rev = $pdo->prepare("UPDATE auth_tokens SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL");
                $rev->execute([$id]);
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE users
                     SET full_name = ?, email = ?, phone = ?
                     WHERE id = ?"
                );

                $stmt->execute([
                    $name,
                    $email,
                    $phone !== "" ? $phone : null,
                    $id
                ]);
            }

            if ($stmt->rowCount() === 0) {
                $check = $pdo->prepare("SELECT id FROM users WHERE id = ?");
                $check->execute([$id]);

                if (!$check->fetch()) {
                    respond(404, ["message" => "Pengguna tidak ditemukan"]);
                }
            }

            respond(200, ["message" => "Pengguna berhasil diperbarui"]);

        case "DELETE":
            $authUser = requireAuth($pdo);
            if ($id === false || $id === null) {
                respond(400, ["message" => "ID wajib diisi"]);
            }
            enforceUserOwnership($authUser, $id, "id");

            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$id]);

            if ($stmt->rowCount() === 0) {
                respond(404, ["message" => "Pengguna tidak ditemukan"]);
            }

            respond(200, ["message" => "Pengguna berhasil dihapus"]);

        default:
            header("Allow: GET, POST, PUT, DELETE");
            respond(405, ["message" => "Method tidak didukung"]);
    }

} catch (PDOException $e) {
    error_log($e->getMessage());

    if ($e->getCode() === "23000") {
        respond(409, ["message" => "Email sudah digunakan"]);
    }

    respond(500, ["message" => "Terjadi kesalahan database"]);
}
