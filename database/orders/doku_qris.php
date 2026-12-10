<?php
require_once __DIR__ . "/../auth_middleware.php";

$authUser = requireAuth($pdo);



header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(200);
    exit;
}

function respond(int $statusCode, array $response): void {
    http_response_code($statusCode);
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function loadEnvFile(string $path): array {
    $vars = [];
    if (!file_exists($path)) {
        return $vars;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return $vars;
    }
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === "" || str_starts_with($trimmed, "#")) {
            continue;
        }
        $pos = strpos($trimmed, "=");
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($trimmed, 0, $pos));
        $val = trim(substr($trimmed, $pos + 1));
        $val = trim($val, "\"'");
        $vars[$key] = $val;
    }
    return $vars;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(405, ["success" => false, "message" => "Method tidak diizinkan"]);
}

$env = loadEnvFile(__DIR__ . "/../../.env");
$dokuEnv = strtolower($env["DOKU_ENV"] ?? "production");
$clientId = trim($env["DOKU_CLIENT_ID"] ?? "");
$secretKey = trim($env["DOKU_SECRET_KEY"] ?? "");

if ($clientId === "" || $secretKey === "" || $secretKey === "ISI_SECRET_KEY_ANDA_DI_SINI") {
    respond(500, [
        "success" => false,
        "message" => "DOKU_CLIENT_ID atau DOKU_SECRET_KEY belum diisi di file .env"
    ]);
}

$raw = file_get_contents("php://input");
$input = json_decode($raw ?: "{}", true);
if (!is_array($input)) {
    respond(400, ["success" => false, "message" => "Format JSON tidak valid"]);
}

$orderCode = trim((string)($input["order_code"] ?? ("ORD-" . time())));
$amount = (int)($input["amount"] ?? 0);
$customerName = trim((string)($input["customer_name"] ?? "Pelanggan"));

if ($amount <= 0) {
    respond(400, ["success" => false, "message" => "Nominal pembayaran harus lebih dari 0"]);
}

$baseUrl = ($dokuEnv === "sandbox") ? "https://api-sandbox.doku.com" : "https://api.doku.com";
$requestId = uniqid("REQ-", true);
$requestTimestamp = gmdate("Y-m-d\TH:i:s\Z");
$requestTarget = "/checkout/v1/payment";
$invoiceNumber = $orderCode . "-" . substr((string)time(), -4);

$payload = [
    "order" => [
        "amount" => $amount,
        "invoice_number" => $invoiceNumber,
        "currency" => "IDR"
    ],
    "payment" => [
        "payment_due_date" => 60,
        "payment_method_types" => ["QRIS"]
    ],
    "customer" => [
        "name" => $customerName !== "" ? $customerName : "Pelanggan"
    ]
];

$jsonBody = json_encode($payload, JSON_UNESCAPED_SLASHES);
$digest = base64_encode(hash("sha256", $jsonBody, true));

$rawSignature = "Client-Id:" . $clientId . "\n"
    . "Request-Id:" . $requestId . "\n"
    . "Request-Timestamp:" . $requestTimestamp . "\n"
    . "Request-Target:" . $requestTarget . "\n"
    . "Digest:" . $digest;

$signature = "HMACSHA256=" . base64_encode(hash_hmac("sha256", $rawSignature, $secretKey, true));

$curl = curl_init();
curl_setopt_array($curl, [
    CURLOPT_URL => $baseUrl . $requestTarget,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $jsonBody,
    CURLOPT_HTTPHEADER => [
        "Content-Type: application/json",
        "Client-Id: " . $clientId,
        "Request-Id: " . $requestId,
        "Request-Timestamp: " . $requestTimestamp,
        "Signature: " . $signature
    ],
]);

$res = curl_exec($curl);
$httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
$err = curl_error($curl);
curl_close($curl);

if ($err || !$res) {
    respond(502, [
        "success" => false,
        "message" => "Gagal menghubungi DOKU: " . ($err ?: "tidak ada respon")
    ]);
}

$json = json_decode($res, true);
$paymentUrl = $json["response"]["payment"]["url"] ?? null;

if ($httpCode >= 200 && $httpCode < 300 && $paymentUrl) {
    respond(200, [
        "success" => true,
        "message" => "QRIS DOKU berhasil dibuat",
        "invoice_number" => $invoiceNumber,
        "amount" => $amount,
        "payment_url" => $paymentUrl,
        "qr_data" => $paymentUrl
    ]);
} else {
    respond(400, [
        "success" => false,
        "message" => $json["error"]["message"] ?? ($json["message"][0] ?? "Gagal membuat pembayaran DOKU"),
        "detail" => $json
    ]);
}
