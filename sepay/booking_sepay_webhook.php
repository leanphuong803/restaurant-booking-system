<?php
/*
File booking_sepay_webhook.php
Webhook SePay cho hệ thống đặt bàn
Endpoint: https://<ngrok-hoac-domain>/booking-web-app-main/sepay/booking_sepay_webhook.php

CẤU HÌNH BẮT BUỘC trong config/config.php:
    define('SEPAY_WEBHOOK_KEY', 'abc123xyz789');
Trên SePay: Webhooks -> Kiểu chứng thực = API Key -> nhập đúng chuỗi trên.

BẢNG PHỤ (chạy 1 lần trong phpMyAdmin):
    CREATE TABLE IF NOT EXISTS giaodich_sepay (
        MaGD VARCHAR(100) NOT NULL PRIMARY KEY,
        MaDon INT NOT NULL,
        SoTien BIGINT NOT NULL,
        NoiDung VARCHAR(255) NULL,
        ThoiGian TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    );
*/

include __DIR__ . '/../config/connect.php';
include __DIR__ . '/../includes/EmailService.php';

header('Content-Type: application/json; charset=utf-8');

// Tài khoản nhận tiền hợp lệ (phải khớp với sepay_payment.php)
$EXPECTED_ACCOUNT = '2800301163448';

function json_out($arr, $code = 200) {
    http_response_code($code);
    echo json_encode($arr);
    exit;
}

function db_fetch_all($conn, $sql, $types = '', ...$params) {
    $stmt = $conn->prepare($sql);
    if (!$stmt) { return []; }
    if ($types !== '') { $stmt->bind_param($types, ...$params); }
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

// ===== 1. XÁC THỰC WEBHOOK (API Key) =====
$expectedKey = defined('SEPAY_WEBHOOK_KEY') ? SEPAY_WEBHOOK_KEY : '';
if ($expectedKey === '') {
    error_log('SePay webhook: chua cau hinh SEPAY_WEBHOOK_KEY');
    json_out(['success' => false, 'message' => 'Server chua cau hinh'], 500);
}

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if ($authHeader === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $headerName => $headerValue) {
        if (strcasecmp($headerName, 'Authorization') === 0) {
            $authHeader = $headerValue;
            break;
        }
    }
}

if (!hash_equals('Apikey ' . $expectedKey, $authHeader)) {
    error_log('SePay webhook: xac thuc that bai tu IP ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
    json_out(['success' => false, 'message' => 'Unauthorized'], 401);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_out(['success' => false, 'message' => 'Method not allowed'], 405);
}

// ===== 2. ĐỌC DỮ LIỆU =====
$raw = file_get_contents('php://input');
if (strlen($raw) > 100000) {
    json_out(['success' => false, 'message' => 'Payload qua lon'], 413);
}
$data = json_decode($raw);
if (!is_object($data)) {
    json_out(['success' => false, 'message' => 'Khong co du lieu'], 400);
}

$gateway             = $data->gateway ?? '';
$transaction_date    = $data->transactionDate ?? '';
$account_number      = (string)($data->accountNumber ?? '');
$transfer_type       = $data->transferType ?? '';
$transfer_amount     = $data->transferAmount ?? 0;
$transaction_content = (string)($data->content ?? '');
$reference_number    = (string)($data->referenceCode ?? '');
$sepay_id            = (string)($data->id ?? '');

$amount_in = ($transfer_type === 'in') ? (float)$transfer_amount : 0;

$transactionKey = $sepay_id !== '' ? 'SP' . $sepay_id
                : ($reference_number !== '' ? 'RF' . $reference_number
                : 'H' . md5($transaction_date . '|' . $account_number . '|' . $amount_in . '|' . $transaction_content));

error_log('SePay Transaction: ' . json_encode([
    'key' => $transactionKey,
    'gateway' => $gateway,
    'date' => $transaction_date,
    'amount_in' => $amount_in,
    'content' => $transaction_content,
]));

// ===== 3. KIỂM TRA CƠ BẢN =====
if ($transfer_type !== 'in' || $amount_in <= 0) {
    json_out(['success' => false, 'message' => 'Khong phai la giao dich vao (in)']);
}

if ($account_number !== $EXPECTED_ACCOUNT) {
    error_log("SePay webhook: sai tai khoan nhan ($account_number)");
    json_out(['success' => false, 'message' => 'Sai tai khoan nhan']);
}

// Tách mã đặt bàn: DH123 hoặc DB123
if (!preg_match('/(?:DH|DB)(\d+)/i', $transaction_content, $matches)) {
    json_out(['success' => false, 'message' => 'Khong tim thay Booking ID trong noi dung giao dich']);
}
$bookingId = (int)$matches[1];
if ($bookingId <= 0) {
    json_out(['success' => false, 'message' => 'Booking ID khong hop le']);
}

// ===== 4. KIỂM TRA ĐƠN =====
$rows = db_fetch_all($conn,
    "SELECT MaDon, SoTienThanhToan FROM dondatban WHERE MaDon = ? AND TrangThai = 'cho_xac_nhan'",
    'i', $bookingId
);
$booking = $rows[0] ?? null;

if (!$booking) {
    json_out([
        'success' => false,
        'message' => 'Khong tim thay don dat ban hoac da duoc xu ly',
        'booking_id' => $bookingId
    ]);
}

$expectedAmount = (float)($booking['SoTienThanhToan'] ?? 0);

if ($expectedAmount <= 0 || $amount_in < $expectedAmount) {
    json_out([
        'success' => false,
        'message' => 'So tien thanh toan khong du',
        'expected' => $expectedAmount,
        'received' => $amount_in,
        'booking_id' => $bookingId
    ]);
}

// ===== 5. CHỐNG XỬ LÝ TRÙNG GIAO DỊCH =====
$amountInt = (int)round($amount_in);
$noiDung   = mb_substr($transaction_content, 0, 255);
$stmt = $conn->prepare("INSERT IGNORE INTO giaodich_sepay (MaGD, MaDon, SoTien, NoiDung) VALUES (?, ?, ?, ?)");
$stmt->bind_param('siis', $transactionKey, $bookingId, $amountInt, $noiDung);
$stmt->execute();
$inserted = $stmt->affected_rows;
$stmt->close();

if ($inserted === 0) {
    json_out(['success' => true, 'message' => 'Giao dich da duoc xu ly truoc do', 'booking_id' => $bookingId]);
}

// ===== 6. CẬP NHẬT TRẠNG THÁI (atomic) =====
$paymentNote = "\n[Thanh toán - " . date('d/m/Y H:i') . "]: Đã thanh toán " . number_format($amount_in) . "đ qua quét mã QR";

$stmt = $conn->prepare(
    "UPDATE dondatban
     SET TrangThai = 'da_xac_nhan', GhiChu = CONCAT(IFNULL(GhiChu, ''), ?)
     WHERE MaDon = ? AND TrangThai = 'cho_xac_nhan'"
);
$stmt->bind_param('si', $paymentNote, $bookingId);
$ok = $stmt->execute();
$updated = $stmt->affected_rows;
$stmt->close();

if (!$ok) {
    error_log("SePay webhook: loi cap nhat don #$bookingId");
    $del = $conn->prepare("DELETE FROM giaodich_sepay WHERE MaGD = ?");
    if ($del) {
        $del->bind_param('s', $transactionKey);
        $del->execute();
        $del->close();
    }
    json_out(['success' => false, 'message' => 'Loi khi cap nhat trang thai don dat ban', 'booking_id' => $bookingId], 500);
}

if ($updated === 0) {
    json_out(['success' => true, 'message' => 'Don da duoc xu ly boi tien trinh khac', 'booking_id' => $bookingId]);
}

// ===== 6.5 TRẢ LỜI SEPAY NGAY, PHẦN GỬI EMAIL CHẠY TIẾP Ở NỀN =====
ignore_user_abort(true);
set_time_limit(60);
$resp = json_encode([
    'success' => true,
    'message' => 'Thanh toan don dat ban thanh cong',
    'booking_id' => $bookingId,
    'amount_paid' => $amount_in
]);
header('Content-Length: ' . strlen($resp));
header('Connection: close');
echo $resp;
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    while (ob_get_level() > 0) { ob_end_flush(); }
    flush();
}

// ===== 7. GỬI EMAIL XÁC NHẬN CHO KHÁCH HÀNG =====
try {
    $infoRows = db_fetch_all($conn,
        "SELECT d.*, kh.TenKH, kh.SDT, kh.Email, cs.TenCoSo,
                GROUP_CONCAT(CONCAT(b.TenBan, ' (', b.SucChua, ' chỗ)') SEPARATOR ', ') AS DanhSachBan
         FROM dondatban d
         LEFT JOIN khachhang kh ON d.MaKH = kh.MaKH
         LEFT JOIN coso cs ON d.MaCoSo = cs.MaCoSo
         LEFT JOIN dondatban_ban ddb ON d.MaDon = ddb.MaDon
         LEFT JOIN ban b ON ddb.MaBan = b.MaBan
         WHERE d.MaDon = ?
         GROUP BY d.MaDon",
        'i', $bookingId
    );
    $thongTinDon = $infoRows[0] ?? null;

    if ($thongTinDon && !empty($thongTinDon['Email'])) {
        $danhSachMon = db_fetch_all($conn,
            "SELECT m.TenMon, ct.SoLuong, ct.DonGia
             FROM chitietdondatban ct
             JOIN monan m ON ct.MaMon = m.MaMon
             WHERE ct.MaDon = ?",
            'i', $bookingId
        );

        $emailThanhCong = gui_email_thanh_toan_thanh_cong(
            $thongTinDon['Email'],
            $thongTinDon['TenKH'],
            $bookingId,
            $thongTinDon['TenCoSo'],
            date('d/m/Y H:i', strtotime($thongTinDon['ThoiGianBatDau'])),
            $thongTinDon['SoLuongKH'],
            $thongTinDon['DanhSachBan'] ?: 'Sẽ sắp xếp khi đến',
            $danhSachMon,
            $amount_in,
            $thongTinDon['GhiChu'] ?: ''
        );

        error_log($emailThanhCong
            ? "Gửi email thành công cho đơn #{$bookingId}"
            : "Gửi email thất bại cho đơn #{$bookingId}");
    } else {
        error_log("Đơn #{$bookingId} không có email khách hàng nên không gửi hóa đơn");
    }
} catch (Throwable $e) {
    error_log("Lỗi gửi email đơn #{$bookingId}: " . $e->getMessage());
}