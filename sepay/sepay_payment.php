<?php
/*
File sepay_payment.php
Trang thanh toán SePay cho hệ thống đặt bàn
URL: sepay_payment.php?booking_id={booking_id}
*/

include __DIR__ . '/../config/connect.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

if (!function_exists('db_fetch_one')) {
    function db_fetch_one($conn, $sql, $types = '', ...$params) {
        $stmt = $conn->prepare($sql);
        if (!$stmt) { return null; }
        if ($types !== '') { $stmt->bind_param($types, ...$params); }
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();
        return $row ?: null;
    }
}

function mask_name($name) {
    $words = preg_split('/\s+/u', trim((string)$name), -1, PREG_SPLIT_NO_EMPTY);
    $out = [];
    foreach ($words as $w) { $out[] = mb_substr($w, 0, 1) . '***'; }
    return implode(' ', $out);
}
function mask_phone($phone) {
    $p = (string)$phone;
    $len = strlen($p);
    if ($len <= 5) { return str_repeat('*', $len); }
    return substr($p, 0, 3) . str_repeat('*', $len - 5) . substr($p, -2);
}

// ----- Thông tin nhận tiền (MB Bank) -----
$bankCode    = 'MB';
$bankName    = 'MB Bank';
$bankAccount = '2800301163448';
$bankOwner   = 'LE THI AN PHUONG';
$bankLogo    = 'https://qr.sepay.vn/assets/img/banklogo/MBBank.png';

$bookingId = $_GET['booking_id'] ?? '';
if (!ctype_digit((string)$bookingId) || (int)$bookingId <= 0) {
    http_response_code(400);
    die('Booking ID không hợp lệ!');
}
$bookingId = (int)$bookingId;

$booking = db_fetch_one($conn,
    "SELECT d.*, kh.TenKH, kh.SDT, cs.TenCoSo,
            GROUP_CONCAT(CONCAT(b.TenBan, ' (', b.SucChua, ' chỗ)') SEPARATOR ', ') AS DanhSachBan
     FROM dondatban d
     LEFT JOIN khachhang kh ON d.MaKH = kh.MaKH
     LEFT JOIN coso cs ON d.MaCoSo = cs.MaCoSo
     LEFT JOIN dondatban_ban ddb ON d.MaDon = ddb.MaDon
     LEFT JOIN ban b ON ddb.MaBan = b.MaBan
     WHERE d.MaDon = ? AND d.TrangThai = 'cho_xac_nhan'
     GROUP BY d.MaDon",
    'i', $bookingId
);

if (!$booking) {
    http_response_code(404);
    die('Không tìm thấy đơn đặt bàn hoặc đã được thanh toán!');
}

$amount = (int)($booking['SoTienThanhToan'] ?? 0);
$token  = (string)($booking['Token'] ?? '');

if ($amount <= 0 || $token === '') {
    $newAmount = random_int(5, 100) * 1000;
    $newToken  = bin2hex(random_bytes(16));

    $stmt = $conn->prepare(
        "UPDATE dondatban
         SET SoTienThanhToan = IF(SoTienThanhToan IS NULL OR SoTienThanhToan <= 0, ?, SoTienThanhToan),
             Token = IF(Token IS NULL OR Token = '', ?, Token)
         WHERE MaDon = ? AND TrangThai = 'cho_xac_nhan'"
    );
    $stmt->bind_param('isi', $newAmount, $newToken, $bookingId);
    $stmt->execute();
    $stmt->close();

    $fresh  = db_fetch_one($conn, "SELECT SoTienThanhToan, Token FROM dondatban WHERE MaDon = ?", 'i', $bookingId);
    $amount = (int)($fresh['SoTienThanhToan'] ?? 0);
    $token  = (string)($fresh['Token'] ?? '');
}

if ($amount <= 0 || $token === '') {
    http_response_code(500);
    die('Không thể khởi tạo thanh toán. Vui lòng thử lại.');
}

$invoiceUrl = 'invoice.php?booking_id=' . $bookingId . '&token=' . urlencode($token);
$maCoSo     = (int)$booking['MaCoSo'];
$noiDungCK  = 'DH' . (int)$booking['MaDon'];
?>
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Thanh toán đặt bàn - SePay</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/css/constants.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/css/layout/header.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/css/layout/footer.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/public/css/components/buttons.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        .payment-container { max-width: 1000px; margin: 0 auto; padding: 100px 20px 40px; }
        .qr-container { text-align: center; padding: 30px; border: 2px solid #e9ecef; border-radius: 15px; background: #f8f9fa; }
        .qr-container img { max-width: 300px; width: 100%; height: auto; border: 3px solid #fff; border-radius: 10px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); }
        .info-card { background: #fff; border-radius: 15px; padding: 25px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .success-box { background: linear-gradient(135deg, #28a745, #20c997); color: white; text-align: center; padding: 30px; border-radius: 15px; display: none; }
        .bank-logo { max-height: 60px; margin: 10px 0; }
        .amount-highlight { font-size: 1.5rem; font-weight: bold; color: #d96f12; }
        .payment-container .text-primary { color: #3d9660 !important; }
    </style>
</head>
<body class="bg-light">
    <?php include __DIR__ . '/../app/views/layouts/header.php'; ?>

    <div class="payment-container">

        <div class="info-card text-center">
            <h1 class="text-success mb-3">
                <i class="fas fa-credit-card"></i>
                Thanh toán đơn đặt bàn
            </h1>
            <h4 class="text-muted mb-0">Mã đặt bàn: #<?= htmlspecialchars($noiDungCK) ?></h4>
        </div>

        <!-- Thanh toán thành công -->
        <div id="success_pay_box" class="success-box">
            <h2><i class="fas fa-check-circle"></i> Thanh toán thành công!</h2>
            <p class="mb-3">Chúng tôi đã nhận được thanh toán. Bàn của bạn đã được xác nhận!</p>
            <div class="mb-3">
                <a href="<?= htmlspecialchars($invoiceUrl) ?>" class="btn btn-light btn-lg me-2">
                    <i class="fas fa-receipt me-2"></i>Xem hóa đơn
                </a>
                <a href="../index.php?page=menu&coso=<?= $maCoSo ?>" class="btn btn-outline-light btn-lg">
                    Về trang menu
                </a>
            </div>
            <p class="small mb-0"><i class="fas fa-envelope me-1"></i>Email xác nhận sẽ được gửi đến hộp thư của bạn</p>
            <p class="small mt-2 mb-0">Tự động chuyển đến hóa đơn sau <strong id="redirect_count">5</strong> giây...</p>
        </div>

        <!-- Giao diện thanh toán -->
        <div id="checkout_box" class="row">
            <div class="col-lg-8">
                <div class="info-card">
                    <h5 class="text-center mb-4">Thanh toán qua chuyển khoản ngân hàng</h5>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="qr-container">
                                <p class="fw-bold mb-3">Cách 1: Quét mã QR</p>
                                <img src="https://qr.sepay.vn/img?bank=<?= urlencode($bankCode) ?>&acc=<?= urlencode($bankAccount) ?>&template=compact&amount=<?= $amount ?>&des=<?= urlencode($noiDungCK) ?>&v=<?= urlencode($bankAccount . '-' . $booking['MaDon'] . '-' . $amount) ?>"
                                     class="img-fluid" alt="QR Thanh toán">

                                <div class="mt-3">
                                    <span class="text-warning">
                                        <i class="fas fa-clock"></i>
                                        Trạng thái: Chờ thanh toán...
                                        <div class="spinner-border spinner-border-sm text-warning ms-2" role="status">
                                            <span class="visually-hidden">Loading...</span>
                                        </div>
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="text-center mb-3">
                                <p class="fw-bold">Cách 2: Chuyển khoản thủ công</p>
                                <img src="<?= htmlspecialchars($bankLogo) ?>" class="bank-logo" alt="<?= htmlspecialchars($bankName) ?>" onerror="this.style.display='none'">
                                <h5 class="text-primary">Ngân hàng <?= htmlspecialchars($bankName) ?></h5>
                            </div>

                            <table class="table table-borderless">
                                <tbody>
                                    <tr>
                                        <td><strong>Chủ tài khoản:</strong></td>
                                        <td><strong class="text-primary"><?= htmlspecialchars($bankOwner) ?></strong></td>
                                    </tr>
                                    <tr>
                                        <td><strong>Số tài khoản:</strong></td>
                                        <td><strong class="text-primary"><?= htmlspecialchars($bankAccount) ?></strong></td>
                                    </tr>
                                    <tr>
                                        <td><strong>Số tiền:</strong></td>
                                        <td><span class="amount-highlight"><?= number_format($amount) ?>đ</span></td>
                                    </tr>
                                    <tr>
                                        <td><strong>Nội dung CK:</strong></td>
                                        <td><strong class="text-danger"><?= htmlspecialchars($noiDungCK) ?></strong></td>
                                    </tr>
                                </tbody>
                            </table>

                            <div class="alert alert-warning">
                                <i class="fas fa-exclamation-triangle"></i>
                                <strong>Lưu ý:</strong> Vui lòng giữ nguyên nội dung chuyển khoản <strong><?= htmlspecialchars($noiDungCK) ?></strong> và chuyển <strong>đúng số tiền</strong> để hệ thống tự động xác nhận thanh toán.
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Thông tin đặt bàn -->
            <div class="col-lg-4">
                <div class="info-card">
                    <h5 class="text-primary mb-3">
                        <i class="fas fa-info-circle"></i>
                        Thông tin đặt bàn
                    </h5>

                    <table class="table table-borderless small">
                        <tbody>
                            <tr>
                                <td><i class="fas fa-user text-muted me-2"></i>Khách hàng:</td>
                                <td><strong><?= htmlspecialchars(mask_name($booking['TenKH'])) ?></strong></td>
                            </tr>
                            <tr>
                                <td><i class="fas fa-phone text-muted me-2"></i>SĐT:</td>
                                <td><strong><?= htmlspecialchars(mask_phone($booking['SDT'])) ?></strong></td>
                            </tr>
                            <tr>
                                <td><i class="fas fa-map-marker-alt text-muted me-2"></i>Chi nhánh:</td>
                                <td><strong><?= htmlspecialchars($booking['TenCoSo']) ?></strong></td>
                            </tr>
                            <tr>
                                <td><i class="fas fa-calendar text-muted me-2"></i>Thời gian:</td>
                                <td><strong><?= date('d/m/Y H:i', strtotime($booking['ThoiGianBatDau'])) ?></strong></td>
                            </tr>
                            <tr>
                                <td><i class="fas fa-users text-muted me-2"></i>Số người:</td>
                                <td><strong><?= (int)$booking['SoLuongKH'] ?> người</strong></td>
                            </tr>
                            <tr>
                                <td><i class="fas fa-chair text-muted me-2"></i>Bàn:</td>
                                <td><strong><?= htmlspecialchars($booking['DanhSachBan'] ?: 'Đang xử lý...') ?></strong></td>
                            </tr>
                            <tr class="border-top pt-3">
                                <td><strong>Tổng tiền:</strong></td>
                                <td><span class="amount-highlight"><?= number_format($amount) ?>đ</span></td>
                            </tr>
                        </tbody>
                    </table>
                    <small class="text-muted d-block"><i class="fas fa-shield-alt me-1"></i>Thông tin cá nhân được che một phần để bảo mật.</small>

                    <?php if (!empty($booking['GhiChu'])): ?>
                    <div class="mt-3">
                        <small class="text-muted">
                            <i class="fas fa-comment me-2"></i>
                            <strong>Ghi chú:</strong><br>
                            <?= nl2br(htmlspecialchars($booking['GhiChu'])) ?>
                        </small>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="info-card">
                    <h6 class="text-muted mb-3">
                        <i class="fas fa-headset"></i>
                        Hỗ trợ khách hàng
                    </h6>
                    <p class="small mb-2">
                        <i class="fas fa-phone me-2"></i>
                        Hotline: <strong>0922.782.387</strong>
                    </p>
                    <p class="small mb-0">
                        <i class="fas fa-clock me-2"></i>
                        Hỗ trợ 24/7
                    </p>
                </div>
            </div>
        </div>

        <div class="text-center mt-4">
            <a href="../index.php?page=menu&coso=<?= $maCoSo ?>" class="text-decoration-none">
                <i class="fa-solid fa-arrow-left"></i>
                Quay lại menu
            </a>
        </div>
    </div>

    <?php include __DIR__ . '/../app/views/layouts/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>

    <script>
        var paymentStatus = 'Unpaid';
        var invoiceUrl = <?= json_encode($invoiceUrl) ?>;
        var pollTimer = null;

        function onPaid() {
            paymentStatus = 'Paid';
            if (pollTimer) { clearInterval(pollTimer); }

            $("#checkout_box").fadeOut(300, function() {
                $("#success_pay_box").fadeIn(300);
            });

            var seconds = 5;
            var countdown = setInterval(function() {
                seconds--;
                $("#redirect_count").text(seconds);
                if (seconds <= 0) {
                    clearInterval(countdown);
                    window.location.href = invoiceUrl;
                }
            }, 1000);
        }

        function checkPaymentStatus() {
            if (paymentStatus === 'Unpaid') {
                $.ajax({
                    type: "POST",
                    data: {booking_id: <?= (int)$booking['MaDon'] ?>, token: <?= json_encode($token) ?>},
                    url: "check_booking_status.php",
                    cache: false,
                    dataType: "json",
                    success: function(data) {
                        if (data.payment_status === "Paid" && paymentStatus === 'Unpaid') {
                            onPaid();
                        }
                    },
                    error: function(xhr, status, error) {
                        console.log('Error checking payment status:', error);
                    }
                });
            }
        }

        pollTimer = setInterval(checkPaymentStatus, 2000);
        $(document).ready(function() {
            setTimeout(checkPaymentStatus, 1000);
        });
    </script>
</body>
</html>