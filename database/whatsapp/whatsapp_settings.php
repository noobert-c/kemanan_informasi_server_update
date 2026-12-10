<?php
require_once __DIR__ . "/../auth_middleware.php";

$authUser = requireAuth($pdo);



header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(200);
    exit;
}

function maskFonnteToken(string $t): string {
    if (strlen($t) <= 6) return str_repeat('*', strlen($t));
    return substr($t, 0, 4) . str_repeat('*', strlen($t) - 6) . substr($t, -2);
}

function respond(int $statusCode, array $response): void {
    http_response_code($statusCode);
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function getJsonInput(): array {
    $raw = file_get_contents("php://input");
    if ($raw === false || trim($raw) === "") {
        return [];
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

// Auto create table whatsapp_settings jika belum ada
function ensureTableExists(PDO $pdo): void {
    $sql = "CREATE TABLE IF NOT EXISTS `whatsapp_settings` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `token` VARCHAR(255) NULL,
        `business_number` VARCHAR(30) NULL,
        `business_name` VARCHAR(100) NULL,
        `device_status` VARCHAR(50) DEFAULT 'disconnect',
        `destination_number` VARCHAR(30) NULL,
        `special_info` TEXT NULL,
        `default_template` TEXT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    try { $pdo->exec($sql); } catch (Throwable $ignored) {}

    // Pastikan baris 1 tersedia
    $stmt = $pdo->query("SELECT COUNT(*) FROM `whatsapp_settings` WHERE `id` = 1");
    if ($stmt->fetchColumn() == 0) {
        $defaultTemplate = "Pesanan atas nama {nama}\n{paket}\n{total} ({status})";
        $ins = $pdo->prepare("INSERT INTO `whatsapp_settings` (`id`, `token`, `business_number`, `business_name`, `device_status`, `destination_number`, `special_info`, `default_template`) VALUES (1, '', '', '', 'disconnect', '', '', ?)");
        $ins->execute([$defaultTemplate]);
    }
}

// Fungsi cek status device ke Fonnte menggunakan endpoint resmi https://api.fonnte.com/device
function checkFonnteDevice(string $token): array {
    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => "https://api.fonnte.com/device",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            "Authorization: $token"
        ],
    ]);
    $res = curl_exec($curl);
    $err = curl_error($curl);
    curl_close($curl);

    if ($err || !$res) {
        return [
            "connected" => false,
            "status" => "error",
            "message" => "Gagal menghubungi server Fonnte: " . ($err ?: "tidak ada respon")
        ];
    }

    $json = json_decode($res, true);
    // Format respon resmi /device dari Fonnte:
    // { "device": "628xxx", "device_status": "connect", "name": "bpplaundry", "status": true, ... }
    if (isset($json["status"]) && $json["status"] === true) {
        $rawStatus = strtolower($json["device_status"] ?? "disconnect");
        $devNumber = $json["device"] ?? "";
        $devName = $json["name"] ?? "";
        $isConnected = ($rawStatus === "connect");

        return [
            "connected" => $isConnected,
            "status" => $rawStatus,
            "number" => $devNumber,
            "name" => $devName,
            "raw" => $json
        ];
    }

    return [
        "connected" => false,
        "status" => "disconnect",
        "message" => $json["reason"] ?? "Device tidak terhubung atau token salah",
        "raw" => $json
    ];
}

// Fungsi kirim pesan Fonnte (mendukung gambar/QR via $imageUrl -> diunduh jadi file PNG agar pasti terkirim)
function sendFonnteMessage(string $token, string $target, string $message, string $imageUrl = ""): array {
    $postFields = [
        "target" => $target,
        "message" => $message,
        "countryCode" => "62"
    ];
    $tmpFile = null;
    if ($imageUrl !== "") {
        $imgCurl = curl_init($imageUrl);
        curl_setopt_array($imgCurl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $imgData = curl_exec($imgCurl);
        $imgCode = curl_getinfo($imgCurl, CURLINFO_HTTP_CODE);
        curl_close($imgCurl);

        if ($imgData !== false && $imgCode === 200 && strlen($imgData) > 100) {
            $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "qr_" . uniqid() . ".png";
            file_put_contents($tmpFile, $imgData);
            $postFields["file"] = new CURLFile($tmpFile, "image/png", "qr_pesanan.png");
        } else {
            $postFields["url"] = $imageUrl;
        }
    }

    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => "https://api.fonnte.com/send",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postFields,
        CURLOPT_HTTPHEADER => [
            "Authorization: $token"
        ],
    ]);
    $res = curl_exec($curl);
    $err = curl_error($curl);
    curl_close($curl);

    if ($tmpFile !== null && file_exists($tmpFile)) {
        @unlink($tmpFile);
    }

    if ($err || !$res) {
        return [
            "success" => false,
            "message" => "Koneksi cURL gagal: " . ($err ?: "tidak ada respon")
        ];
    }

    $json = json_decode($res, true);
    if (isset($json["status"]) && $json["status"] === true) {
        return [
            "success" => true,
            "message" => "Pesan simulasi berhasil dikirim via Fonnte",
            "detail" => $json
        ];
    }

    return [
        "success" => false,
        "message" => $json["reason"] ?? "Gagal mengirim pesan via Fonnte",
        "detail" => $json
    ];
}

ensureTableExists($pdo);
$method = $_SERVER["REQUEST_METHOD"];

if ($method === "GET") {
    $action = $_GET["action"] ?? "get";

    $stmt = $pdo->query("SELECT * FROM `whatsapp_settings` WHERE `id` = 1");
    $row = $stmt->fetch();

    if ($action === "check" && !empty($row["token"])) {
        $check = checkFonnteDevice($row["token"]);
        $newStatus = $check["connected"] ? "connect" : ($check["status"] ?? "disconnect");
        $newNumber = !empty($check["number"]) ? $check["number"] : $row["business_number"];
        $newName = !empty($check["name"]) ? $check["name"] : $row["business_name"];

        $up = $pdo->prepare("UPDATE `whatsapp_settings` SET `device_status` = ?, `business_number` = ?, `business_name` = ? WHERE `id` = 1");
        $up->execute([$newStatus, $newNumber, $newName]);

        $row["device_status"] = $newStatus;
        $row["business_number"] = $newNumber;
        $row["business_name"] = $newName;
        $row["fonnte_check"] = $check;
    }

    respond(200, [
        "success" => true,
        "data" => $row
    ]);
} elseif ($method === "POST") {
    $action = $_GET["action"] ?? "save";
    $input = getJsonInput();

    $stmt = $pdo->query("SELECT * FROM `whatsapp_settings` WHERE `id` = 1");
    $current = $stmt->fetch();

    if ($action === "connect") {
        $token = trim($input["token"] ?? "");
        if ($token === "") {
            respond(400, [
                "success" => false,
                "message" => "Token Fonnte wajib diisi"
            ]);
        }

        $check = checkFonnteDevice($token);
        $deviceStatus = $check["connected"] ? "connect" : ($check["status"] ?? "disconnect");
        $businessNumber = !empty($check["number"]) ? $check["number"] : ($current["business_number"] ?? "");
        $businessName = !empty($check["name"]) ? $check["name"] : ($current["business_name"] ?? "");

        $up = $pdo->prepare("UPDATE `whatsapp_settings` SET `token` = ?, `device_status` = ?, `business_number` = ?, `business_name` = ? WHERE `id` = 1");
        $up->execute([$token, $deviceStatus, $businessNumber, $businessName]);

        if ($check["connected"]) {
            respond(200, [
                "success" => true,
                "message" => "WhatsApp bisnis (" . ($businessName ?: $businessNumber) . ") berhasil terhubung dengan Fonnte!",
                "data" => [
                    "token" => $token,
                    "device_status" => "connect",
                    "business_number" => $businessNumber,
                    "business_name" => $businessName
                ]
            ]);
        } else {
            respond(200, [
                "success" => false,
                "message" => "Device Fonnte belum tersambung (Status: " . ($check["status"] ?? "disconnect") . "). Pastikan QR Fonnte sudah dipindai di dashboard Fonnte.",
                "data" => [
                    "token" => $token,
                    "device_status" => $deviceStatus,
                    "business_number" => $businessNumber,
                    "business_name" => $businessName,
                    "detail" => $check
                ]
            ]);
        }
    } elseif ($action === "simulate") {
        $destination = trim($input["destination_number"] ?? $current["destination_number"] ?? "");
        $specialInfo = trim($input["special_info"] ?? $current["special_info"] ?? "");
        $inTok = trim($input["token"] ?? ""); $token = ($inTok !== "" && !str_contains($inTok, "*")) ? $inTok : ($current["token"] ?? "");

        if ($token === "") {
            respond(400, [
                "success" => false,
                "message" => "Token Fonnte belum dikonfigurasi atau belum tersambung"
            ]);
        }

        if ($destination === "") {
            respond(400, [
                "success" => false,
                "message" => "Nomor tujuan untuk simulasi wajib diisi"
            ]);
        }

        $orderCode = "ORD-TEST-001";
        $scheme = "https";
        $host = $_SERVER["HTTP_HOST"] ?? "localhost";
        $qrPageUrl = $scheme . "://" . $host . "/keamanan_informasi/web-page/qr-nota.php?code=" . urlencode($orderCode);

        $simulatedMsg = "*" . $orderCode . "*\n"
            . "Pesanan atas nama Budi Santoso\n"
            . "Cuci Komplit - 5 kg\n"
            . "Estimasi pengerjaan: 2 hari\n"
            . "Rp 35.000 (Belum Lunas)\n\n"
            . "QR Pesanan:\n" . $qrPageUrl;

        if ($specialInfo !== "") {
            $simulatedMsg .= "\n\n" . $specialInfo;
        }

        $resText = sendFonnteMessage($token, $destination, $simulatedMsg);
        if ($resText["success"]) {
            respond(200, [
                "success" => true,
                "message" => "Simulasi pesan berhasil dikirim ke " . $destination,
                "sent_message" => $simulatedMsg,
                "qr_url" => $qrPageUrl,
                "detail" => $resText["detail"]
            ]);
        } else {
            respond(400, [
                "success" => false,
                "message" => "Simulasi gagal: " . $res["message"],
                "detail" => $res["detail"] ?? null
            ]);
        }
    } elseif ($action === "send_nota") {
        $destination = trim($input["destination_number"] ?? "");
        $orderCode = trim($input["order_code"] ?? "");
        $customerName = trim($input["customer_name"] ?? "");
        $packageInfo = trim($input["package_info"] ?? "");
        $totalText = trim($input["total_text"] ?? "");
        $paymentStatus = trim($input["payment_status"] ?? "Belum Lunas");
        $estimationText = trim($input["estimation_text"] ?? "");
        $token = trim($current["token"] ?? "");
        $specialInfo = trim($current["special_info"] ?? "");

        if ($token === "" || $destination === "" || $orderCode === "") {
            respond(400, [
                "success" => false,
                "message" => "Token WA, nomor tujuan, atau kode pesanan tidak lengkap"
            ]);
        }

        $scheme = "https";
        $host = $_SERVER["HTTP_HOST"] ?? "localhost";
        $qrPageUrl = $scheme . "://" . $host . "/keamanan_informasi/web-page/qr-nota.php?code=" . urlencode($orderCode);

        $notaMsg = "*" . $orderCode . "*\n"
            . "Pesanan atas nama " . $customerName . "\n"
            . $packageInfo . "\n"
            . ($estimationText !== "" ? $estimationText . "\n" : "")
            . $totalText . " (" . $paymentStatus . ")\n\n"
            . "QR Pesanan:\n" . $qrPageUrl;

        if ($specialInfo !== "") {
            $notaMsg .= "\n\n" . $specialInfo;
        }

        $resText = sendFonnteMessage($token, $destination, $notaMsg);
        if ($resText["success"]) {
            respond(200, [
                "success" => true,
                "message" => "Nota berhasil dikirim ke " . $destination,
                "qr_url" => $qrPageUrl
            ]);
        } else {
            respond(400, [
                "success" => false,
                "message" => "Gagal mengirim nota WA: " . $resText["message"]
            ]);
        }
    } else {
        $inTok = isset($input["token"]) ? trim($input["token"]) : ""; $token = ($inTok !== "" && !str_contains($inTok, "*")) ? $inTok : ($current["token"] ?? "");
        $destination = isset($input["destination_number"]) ? trim($input["destination_number"]) : ($current["destination_number"] ?? "");
        $specialInfo = isset($input["special_info"]) ? trim($input["special_info"]) : ($current["special_info"] ?? "");
        $defaultTemplate = isset($input["default_template"]) ? trim($input["default_template"]) : ($current["default_template"] ?? "");

        $up = $pdo->prepare("UPDATE `whatsapp_settings` SET `token` = ?, `destination_number` = ?, `special_info` = ?, `default_template` = ? WHERE `id` = 1");
        $up->execute([$token, $destination, $specialInfo, $defaultTemplate]);

        respond(200, [
            "success" => true,
            "message" => "Pengaturan WhatsApp berhasil disimpan",
            "data" => [
                "token" => $token,
                "destination_number" => $destination,
                "special_info" => $specialInfo,
                "default_template" => $defaultTemplate
            ]
        ]);
    }
} else {
    respond(405, [
        "success" => false,
        "message" => "Method tidak diizinkan"
    ]);
}
