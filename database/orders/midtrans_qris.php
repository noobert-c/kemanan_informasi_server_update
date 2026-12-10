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
    if (!file_exists($path)) return $vars;
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) return $vars;
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === "" || str_starts_with($trimmed, "#")) continue;
        $pos = strpos($trimmed, "=");
        if ($pos === false) continue;
        $key = trim(substr($trimmed, 0, $pos));
        $val = trim(substr($trimmed, $pos + 1), " \t\n\r\0\x0B\"'");
        $vars[$key] = $val;
    }
    return $vars;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(405, ["success" => false, "message" => "Method tidak diizinkan"]);
}

$env = loadEnvFile(__DIR__ . "/../../.env");
$serverKey = trim($env["MIDTRANS_SERVER_KEY"] ?? "");
if ($serverKey === "") {
    respond(500, ["success" => false, "message" => "MIDTRANS_SERVER_KEY belum diisi di .env"]);
}

$raw = file_get_contents("php://input");
$input = json_decode($raw ?: "{}", true);
if (!is_array($input)) {
    respond(400, ["success" => false, "message" => "Format JSON tidak valid"]);
}

$orderCode = trim((string)($input["order_code"] ?? ("ORD-" . time())));
$amount = (int)($input["amount"] ?? 0);
if ($amount <= 0) {
    respond(400, ["success" => false, "message" => "Nominal pembayaran harus lebih dari 0"]);
}

$orderId = $orderCode . "-" . substr((string)time(), -4);
$payload = json_encode([
    "payment_type" => "qris",
    "transaction_details" => [
        "order_id" => $orderId,
        "gross_amount" => $amount
    ]
], JSON_UNESCAPED_SLASHES);

$curl = curl_init();
curl_setopt_array($curl, [
    CURLOPT_URL => "https://api.sandbox.midtrans.com/v2/charge",
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_USERPWD => $serverKey . ":",
    CURLOPT_HTTPHEADER => [
        "Content-Type: application/json",
        "Accept: application/json"
    ],
]);

$res = curl_exec($curl);
$httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
$err = curl_error($curl);
curl_close($curl);

if ($err || !$res) {
    respond(502, ["success" => false, "message" => "Gagal menghubungi Midtrans: " . ($err ?: "tidak ada respon")]);
}

$json = json_decode($res, true);
$qrString = $json["qr_string"] ?? null;
$qrUrl = $json["actions"][0]["url"] ?? null;

if ($httpCode >= 200 && $httpCode < 300 && ($qrString || $qrUrl)) {
    respond(200, [
        "success" => true,
        "message" => "QRIS Midtrans Sandbox berhasil dibuat",
        "invoice_number" => $orderId,
        "amount" => $amount,
        "qr_data" => $qrString ?: $qrUrl,
        "payment_url" => $qrUrl
    ]);
} else {
    respond(400, [
        "success" => false,
        "message" => $json["status_message"] ?? ($json["error_messages"][0] ?? "Gagal membuat QRIS Midtrans"),
        "detail" => $json
    ]);
}
