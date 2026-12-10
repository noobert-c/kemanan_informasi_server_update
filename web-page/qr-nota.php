<?php
require_once __DIR__ . '/../database/db.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { http_response_code(405); header('Allow: GET'); exit; }
?>
<?php
$orderCode = trim((string)($_GET["code"] ?? ""));
$safeCode = htmlspecialchars($orderCode, ENT_QUOTES, "UTF-8");
$qrImgUrl = "https://api.qrserver.com/v1/create-qr-code/?size=320x320&data=" . urlencode($orderCode);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>QR Pesanan - BPP Laundry</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: #f1f5f9;
            color: #0f172a;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 20px;
            padding: 28px 24px;
            max-width: 380px;
            width: 100%;
            text-align: center;
            box-shadow: 0 10px 25px rgba(15, 23, 42, 0.06);
        }
        .brand {
            font-size: 13px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: #2563eb;
            margin-bottom: 6px;
        }
        h1 {
            font-size: 20px;
            font-weight: 700;
            margin-bottom: 18px;
        }
        .qr-box {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 16px;
            display: inline-block;
            margin-bottom: 16px;
        }
        .qr-box img {
            width: 240px;
            height: 240px;
            display: block;
        }
        .code-badge {
            display: inline-block;
            background: #eff6ff;
            color: #1d4ed8;
            font-weight: 700;
            font-size: 15px;
            padding: 8px 16px;
            border-radius: 999px;
            margin-bottom: 12px;
        }
        .hint {
            font-size: 13px;
            color: #64748b;
            line-height: 1.5;
        }
        .empty {
            color: #b45309;
            background: #fef3c7;
            padding: 14px;
            border-radius: 12px;
            font-size: 14px;
        }
    </style>
</head>
<body>
    <div class="card">
        <div class="brand">BPP Laundry</div>
        <h1>QR Code Pesanan</h1>
        <?php if ($orderCode === ""): ?>
            <div class="empty">Kode pesanan tidak ditemukan.</div>
        <?php else: ?>
            <div class="qr-box">
                <img src="<?= $qrImgUrl ?>" alt="QR <?= $safeCode ?>">
            </div>
            <div><span class="code-badge"><?= $safeCode ?></span></div>
            <p class="hint">Tunjukkan QR ini saat pengambilan atau scan melalui tombol scan di aplikasi.</p>
        <?php endif; ?>
    </div>
</body>
</html>
