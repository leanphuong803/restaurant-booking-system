<?php
// Đảm bảo hàm env() luôn tồn tại trước khi class Database được dùng.
// Ưu tiên nạp config.php (nơi đọc file .env); nếu vẫn chưa có thì dùng bản dự phòng bên dưới.
if (!function_exists('env') && file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
}
if (!function_exists('env')) {
    function env($key, $default = null) {
        if (isset($_ENV[$key])) {
            return $_ENV[$key];
        }
        $value = getenv($key);
        return $value !== false ? $value : $default;
    }
}

class Database {
    // Sử dụng biến môi trường hoặc giá trị mặc định cho local
    private $host;
    private $db_name;
    private $username;
    private $password;
    public $conn;

    public function __construct() {
        // Sử dụng hàm env() để đọc cấu hình (từ file .env nếu có)
        $this->host = env('DB_HOST', 'localhost');
        $this->db_name = env('DB_NAME', 'booking_restaurant');
        $this->username = env('DB_USER', 'root');
        $this->password = env('DB_PASS', '');
    }

    public function getConnection() {
        $this->conn = null;
        try {
            // Tạo kết nối MySQLi
            $this->conn = new mysqli(
                $this->host,
                $this->username,
                $this->password,
                $this->db_name
            );

            // Kiểm tra lỗi kết nối
            if ($this->conn->connect_error) {
                throw new Exception("Lỗi kết nối: " . $this->conn->connect_error);
            }

            // Đặt charset UTF-8
            if (!$this->conn->set_charset("utf8")) {
                throw new Exception("Không thể set charset UTF-8: " . $this->conn->error);
            }

        } catch (Exception $exception) {
            echo "Lỗi kết nối: " . $exception->getMessage();
        }

        return $this->conn;
    }
}