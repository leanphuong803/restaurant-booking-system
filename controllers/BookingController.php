<?php
/*
app/controllers/BookingController.php  (BẢN TEST - có tăng cường bảo mật)
- Khi tạo đơn: random số tiền 5.000đ-100.000đ (SoTienThanhToan) + tạo Token xem đơn
- Trang thanh toán / kiểm tra trạng thái / trang thành công đều phải có token đúng
- Có CSRF token cho form đặt bàn, validate dữ liệu đầu vào
- Email là BẮT BUỘC (để gửi hóa đơn sau khi thanh toán)
*/
require_once __DIR__ . '/../models/BookingModel.php';

class BookingController extends BaseController
{
    private $bookingModel;
    private $db;

    // Khi đang chạy thử: true = hiện thêm chi tiết lỗi hệ thống trên form.
    // Khi nộp bài / đưa lên hosting: đổi thành false.
    private $debug = true;

    public function __construct()
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        require_once __DIR__ . '/../../config/database.php';
        $database = new Database();
        $this->db = $database->getConnection();
        $this->bookingModel = new BookingModel($this->db);
    }

    // ---------- Helpers ----------

    private function csrfToken()
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    // So sánh token an toàn thời gian
    private function tokenMatches($stored, $given)
    {
        return is_string($given) && (string)$stored !== '' && hash_equals((string)$stored, $given);
    }

    private function branchExists($maCoSo)
    {
        $stmt = $this->db->prepare("SELECT 1 FROM coso WHERE MaCoSo = ? LIMIT 1");
        if (!$stmt) { return false; }
        $stmt->bind_param('i', $maCoSo);
        $stmt->execute();
        $exists = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $exists;
    }

    // ---------- Pages ----------

    public function index()
    {
        $this->csrfToken();
        $this->render('booking/index');
    }

    public function create()
    {
        $this->csrfToken();
        $this->render('booking/create');
    }

    public function store()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('?page=booking');
            return;
        }

        try {
            $this->csrfToken();

            // 1. CSRF
            $csrf = $_POST['csrf_token'] ?? '';
            if (!hash_equals($_SESSION['csrf_token'], (string)$csrf)) {
                throw new Exception('Phiên làm việc không hợp lệ. Vui lòng tải lại trang và thử lại.');
            }

            // 2. Lấy và làm sạch dữ liệu
            $customerName  = trim((string)($_POST['customer_name'] ?? ''));
            $customerPhone = trim((string)($_POST['customer_phone'] ?? ''));
            $customerEmail = trim((string)($_POST['customer_email'] ?? ''));
            $maCoSo        = (int)($_POST['branch_id'] ?? 0);
            $soLuongKH     = (int)($_POST['guest_count'] ?? 0);
            $bookingDate   = trim((string)($_POST['booking_date'] ?? ''));
            $bookingTime   = trim((string)($_POST['booking_time'] ?? ''));
            $ghiChu        = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 500);

            // 3. Validate
            $nameLen = mb_strlen($customerName);
            if ($nameLen < 2 || $nameLen > 100) {
                throw new Exception('Họ tên phải từ 2 đến 100 ký tự.');
            }
            if (!preg_match('/^[0-9]{10,11}$/', $customerPhone)) {
                throw new Exception('Số điện thoại không hợp lệ (10-11 chữ số).');
            }
            // Email BẮT BUỘC để gửi hóa đơn
            if ($customerEmail === '') {
                throw new Exception('Vui lòng nhập email để nhận hóa đơn.');
            }
            if (!filter_var($customerEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($customerEmail) > 100) {
                throw new Exception('Email không hợp lệ.');
            }
            if ($maCoSo <= 0 || !$this->branchExists($maCoSo)) {
                throw new Exception('Chi nhánh không hợp lệ.');
            }
            if ($soLuongKH < 1 || $soLuongKH > 50) {
                throw new Exception('Số người không hợp lệ.');
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bookingDate)) {
                throw new Exception('Ngày đặt không hợp lệ.');
            }
            [$y, $m, $d] = array_map('intval', explode('-', $bookingDate));
            if (!checkdate($m, $d, $y)) {
                throw new Exception('Ngày đặt không hợp lệ.');
            }
            // Chấp nhận cả "19:00" và "19:00:00"
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $bookingTime)) {
                throw new Exception('Giờ đặt không hợp lệ.');
            }
            $bookingTime = substr($bookingTime, 0, 5);

            $thoiGianBatDau = $bookingDate . ' ' . $bookingTime . ':00';
            if (strtotime($thoiGianBatDau) < time()) {
                throw new Exception('Thời gian đặt bàn không thể trong quá khứ.');
            }

            // 4. Tạo khách hàng + đơn
            $maKH = $this->createOrGetCustomer($customerName, $customerPhone, $customerEmail);
            $booking = $this->createBooking($maKH, $maCoSo, $soLuongKH, $thoiGianBatDau, $ghiChu);

            if (!$booking) {
                throw new Exception('Không thể tạo booking. Vui lòng thử lại.');
            }

            // Đổi CSRF token sau khi gửi form thành công
            unset($_SESSION['csrf_token']);

            $this->redirect('?page=booking&action=payment&id=' . $booking['id'] . '&token=' . urlencode($booking['token']));

        } catch (Throwable $e) {
            // Ghi log chi tiết để dễ tìm lỗi (xem trong xampp/apache/logs/error.log)
            error_log('BookingController::store - ' . get_class($e) . ': ' . $e->getMessage());

            // Lỗi kiểm tra dữ liệu (do mình chủ động ném) -> hiện nguyên văn.
            // Lỗi hệ thống (database...) -> hiện thông báo chung, chi tiết chỉ hiện khi $debug = true.
            if (get_class($e) === 'Exception') {
                $message = $e->getMessage();
            } else {
                $message = 'Lỗi hệ thống, vui lòng thử lại sau.';
                if ($this->debug) {
                    $message .= ' [Chi tiết: ' . $e->getMessage() . ']';
                }
            }

            // Giữ lại dữ liệu đã nhập để khách không phải gõ lại
            $old = [];
            foreach (['customer_name', 'customer_phone', 'customer_email', 'branch_id',
                      'guest_count', 'booking_date', 'booking_time', 'notes'] as $field) {
                $old[$field] = (string)($_POST[$field] ?? '');
            }

            $this->render('booking/create', ['error' => $message, 'old' => $old]);
        }
    }

    public function payment()
    {
        $bookingId = $_GET['id'] ?? '';
        $token     = $_GET['token'] ?? '';

        if (!ctype_digit((string)$bookingId) || (int)$bookingId <= 0) {
            $this->redirect('?page=booking');
            return;
        }

        $booking = $this->bookingModel->getBookingDetail((int)$bookingId);

        // Không có đơn hoặc sai token -> về trang đặt bàn (không tiết lộ đơn có tồn tại hay không)
        if (!$booking || !$this->tokenMatches($booking['Token'] ?? '', $token)) {
            $this->redirect('?page=booking');
            return;
        }

        // Đã thanh toán rồi -> chuyển sang trang thành công
        if ($booking['TrangThai'] === 'da_xac_nhan') {
            $this->redirect('?page=booking&action=success&id=' . (int)$booking['MaDon'] . '&token=' . urlencode($token));
            return;
        }

        if ($booking['TrangThai'] !== 'cho_xac_nhan' || (int)($booking['SoTienThanhToan'] ?? 0) <= 0) {
            $this->redirect('?page=booking');
            return;
        }

        $this->render('booking/payment', ['booking' => $booking]);
    }

    public function checkPaymentStatus()
    {
        // Xóa mọi output thừa (cảnh báo PHP...) và tắt hiển thị lỗi để JSON không bị hỏng
        while (ob_get_level() > 0) { ob_end_clean(); }
        ini_set('display_errors', 0);

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            return;
        }

        $bookingId = $_POST['booking_id'] ?? '';
        $token     = $_POST['token'] ?? '';

        if (!ctype_digit((string)$bookingId) || (int)$bookingId <= 0 || !is_string($token) || $token === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid request']);
            return;
        }

        // Truy vấn trực tiếp (BookingModel::getById chỉ trả true/false nên không dùng được ở đây)
        $stmt = $this->db->prepare("SELECT TrangThai, Token FROM dondatban WHERE MaDon = ?");
        $id = (int)$bookingId;
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row || !$this->tokenMatches($row['Token'] ?? '', $token)) {
            http_response_code(403);
            echo json_encode(['error' => 'Forbidden']);
            return;
        }

        echo json_encode([
            'payment_status' => ($row['TrangThai'] === 'da_xac_nhan') ? 'Paid' : 'Unpaid'
        ]);
    }

    public function success()
    {
        $bookingId = $_GET['id'] ?? '';
        $token     = $_GET['token'] ?? '';

        if (!ctype_digit((string)$bookingId) || (int)$bookingId <= 0) {
            $this->redirect('?page=booking');
            return;
        }

        $booking = $this->bookingModel->getBookingDetail((int)$bookingId);

        if (!$booking || !$this->tokenMatches($booking['Token'] ?? '', $token)) {
            $this->redirect('?page=booking');
            return;
        }

        $this->render('booking/success', ['booking' => $booking]);
    }

    // ---------- Private DB helpers ----------

    private function createOrGetCustomer($name, $phone, $email)
    {
        // SDT là UNIQUE nên chỉ nhận diện khách theo SĐT
        // (không ghép theo email để tránh gắn đơn vào hồ sơ của người khác)
        $stmt = $this->db->prepare("SELECT MaKH, Email FROM khachhang WHERE SDT = ? LIMIT 1");
        if (!$stmt) {
            throw new Exception('Lỗi hệ thống, vui lòng thử lại.');
        }
        $stmt->bind_param('s', $phone);
        $stmt->execute();
        $customer = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($customer) {
            $maKH = (int)$customer['MaKH'];

            // Khách cũ: cập nhật email mới nhất, nếu không hóa đơn sẽ gửi tới email cũ / không có email
            if ($email !== '' && strcasecmp(trim((string)($customer['Email'] ?? '')), $email) !== 0) {
                $upd = $this->db->prepare("UPDATE khachhang SET Email = ? WHERE MaKH = ?");
                if ($upd) {
                    $upd->bind_param('si', $email, $maKH);
                    $upd->execute();
                    $upd->close();
                }
            }
            return $maKH;
        }

        $stmt = $this->db->prepare("INSERT INTO khachhang (TenKH, SDT, Email) VALUES (?, ?, ?)");
        if (!$stmt) {
            throw new Exception('Lỗi hệ thống, vui lòng thử lại.');
        }
        $stmt->bind_param('sss', $name, $phone, $email);

        if ($stmt->execute()) {
            $customerId = $this->db->insert_id;
            $stmt->close();
            return (int)$customerId;
        }

        error_log('createOrGetCustomer error: ' . $stmt->error);
        $stmt->close();
        throw new Exception('Không thể tạo thông tin khách hàng.');
    }

    // Trả về ['id' => ..., 'token' => ...] hoặc false
    private function createBooking($maKH, $maCoSo, $soLuongKH, $thoiGianBatDau, $ghiChu)
    {
        $amount = random_int(5, 100) * 1000;   // 5.000đ - 100.000đ (bội số 1.000đ)
        $token  = bin2hex(random_bytes(16));   // 32 ký tự hex

        $query = "INSERT INTO dondatban
                    (MaKH, MaCoSo, SoLuongKH, ThoiGianBatDau, GhiChu, TrangThai, ThoiGianTao, SoTienThanhToan, Token)
                  VALUES (?, ?, ?, ?, ?, 'cho_xac_nhan', NOW(), ?, ?)";

        $stmt = $this->db->prepare($query);
        if (!$stmt) {
            error_log('createBooking prepare error: ' . $this->db->error);
            return false;
        }
        $stmt->bind_param('iiissis', $maKH, $maCoSo, $soLuongKH, $thoiGianBatDau, $ghiChu, $amount, $token);

        if ($stmt->execute()) {
            $bookingId = $this->db->insert_id;
            $stmt->close();
            return ['id' => (int)$bookingId, 'token' => $token];
        }

        error_log('createBooking error: ' . $stmt->error);
        $stmt->close();
        return false;
    }
}