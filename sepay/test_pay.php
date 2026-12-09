<?php
// CHỈ DÙNG TRÊN LOCALHOST. Test xong thì xóa file này.
if (!in_array($_SERVER['REMOTE_ADDR'], ['127.0.0.1', '::1'])) { die('Only localhost'); }
header('Content-Type: text/html; charset=utf-8');
ini_set('display_errors', 1);
error_reporting(E_ALL);

$logFile = __DIR__ . '/debug.log';
@unlink($logFile);
ini_set('log_errors', 1);
ini_set('error_log', $logFile);

include __DIR__ . '/../config/connect.php';
include __DIR__ . '/../includes/EmailService.php';

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) { die('Dùng: test_pay.php?id=106'); }

// Đặt lại về chờ xác nhận nếu thêm &reset=1
if (isset($_GET['reset'])) {
    $conn->query("UPDATE dondatban SET TrangThai='cho_xac_nhan' WHERE MaDon=$id");
    die("Đã đặt đơn #$id về cho_xac_nhan");
}

echo "<h3>Test đơn #$id</h3>";
echo "SMTP_HOST: " . (defined('SMTP_HOST') ? SMTP_HOST : '<b style=color:red>CHƯA CÓ</b>') . "<br>";
echo "SMTP_USERNAME: " . (defined('SMTP_USERNAME') ? SMTP_USERNAME : '<b style=color:red>CHƯA CÓ</b>') . "<br>";
echo "SMTP_PORT: " . (defined('SMTP_PORT') ? SMTP_PORT : '<b style=color:red>CHƯA CÓ</b>') . "<br><hr>";

$r = $conn->query(
    "SELECT d.*, kh.TenKH, kh.Email, cs.TenCoSo,
            GROUP_CONCAT(CONCAT(b.TenBan,' (',b.SucChua,' chỗ)') SEPARATOR ', ') AS DanhSachBan
     FROM dondatban d
     LEFT JOIN khachhang kh ON d.MaKH = kh.MaKH
     LEFT JOIN coso cs ON d.MaCoSo = cs.MaCoSo
     LEFT JOIN dondatban_ban ddb ON d.MaDon = ddb.MaDon
     LEFT JOIN ban b ON ddb.MaBan = b.MaBan
     WHERE d.MaDon = $id GROUP BY d.MaDon"
);
$don = $r ? $r->fetch_assoc() : null;
if (!$don) { die("<b style=color:red>Không tìm thấy đơn #$id</b> (lỗi SQL: " . $conn->error . ")"); }

echo "Khách: {$don['TenKH']}<br>Email khách: " . ($don['Email'] ?: '<b style=color:red>TRỐNG (sẽ không gửi được mail)</b>') . "<br>";
echo "Trạng thái hiện tại: {$don['TrangThai']}<br><hr>";

// 1. Đánh dấu đã thanh toán
$conn->query("UPDATE dondatban SET TrangThai='da_xac_nhan' WHERE MaDon=$id");
echo "✅ Đã chuyển đơn sang da_xac_nhan (trang thanh toán đang mở sẽ tự báo thành công)<br>";

// 2. Gửi email
if (!empty($don['Email'])) {
    $mon = [];
    $m = $conn->query("SELECT m.TenMon, ct.SoLuong, ct.DonGia FROM chitietdondatban ct JOIN monan m ON ct.MaMon=m.MaMon WHERE ct.MaDon=$id");
    if ($m) { $mon = $m->fetch_all(MYSQLI_ASSOC); }

    $ok = gui_email_thanh_toan_thanh_cong(
        $don['Email'], $don['TenKH'], $id, $don['TenCoSo'],
        date('d/m/Y H:i', strtotime($don['ThoiGianBatDau'])),
        $don['SoLuongKH'], $don['DanhSachBan'] ?: 'Sẽ sắp xếp khi đến',
        $mon, (float)$don['SoTienThanhToan'], $don['GhiChu'] ?: ''
    );
    echo $ok ? "✅ <b>GỬI EMAIL THÀNH CÔNG</b> đến {$don['Email']} (xem cả mục Spam)<br>"
             : "❌ <b>GỬI EMAIL THẤT BẠI</b><br>";
}

// 3. In lý do lỗi
echo "<hr><b>Log lỗi:</b><pre>" . htmlspecialchars(@file_get_contents($logFile) ?: '(không có lỗi)') . "</pre>";