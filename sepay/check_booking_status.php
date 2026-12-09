<?php
/*
File check_booking_status.php
API endpoint để check trạng thái thanh toán booking
- Yêu cầu POST: booking_id + token (token lấy từ cột dondatban.Token)
- Trả về JSON: {"payment_status": "Paid" | "Unpaid" | "booking_not_found"}
*/

// Include config database
include __DIR__ . '/../config/connect.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// Chỉ cho phép POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Phuong thuc khong duoc phep']);
    die();
}

// Kiểm tra booking_id
if (!isset($_POST['booking_id']) || !ctype_digit((string)$_POST['booking_id'])) {
    echo json_encode(['error' => 'Thieu hoac booking_id khong hop le']);
    die();
}

// Kiểm tra token (32 ký tự hex)
$token = (string)($_POST['token'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
    echo json_encode(['payment_status' => 'booking_not_found']);
    die();
}

$bookingId = (int)$_POST['booking_id'];

// Lấy trạng thái booking (prepared statement, tránh SQL Injection)
$stmt = $conn->prepare("SELECT TrangThai, Token FROM dondatban WHERE MaDon = ?");
$stmt->bind_param('i', $bookingId);
$stmt->execute();
$result = $stmt->get_result();
$booking = $result ? $result->fetch_assoc() : null;
$stmt->close();

// Không có đơn hoặc token sai -> trả cùng một kết quả (chống dò ID)
if (!$booking || empty($booking['Token']) || !hash_equals((string)$booking['Token'], $token)) {
    echo json_encode(['payment_status' => 'booking_not_found']);
    die();
}

// Trả về trạng thái thanh toán
$paymentStatus = ($booking['TrangThai'] === 'da_xac_nhan') ? 'Paid' : 'Unpaid';
echo json_encode(['payment_status' => $paymentStatus]);