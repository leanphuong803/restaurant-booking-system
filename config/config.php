<?php
/**
 * Cấu hình chung của ứng dụng
 */
define('SEPAY_WEBHOOK_KEY', 'abc123xyz789');

// Khởi động session
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}

// Cấu hình múi giờ
date_default_timezone_set('Asia/Ho_Chi_Minh');

// Cấu hình đường dẫn
define('ROOT_PATH', dirname(__DIR__));
define('APP_PATH', ROOT_PATH . '/app');
define('PUBLIC_PATH', ROOT_PATH . '/public');
define('CONFIG_PATH', ROOT_PATH . '/config');

// Đọc file .env nếu tồn tại
if (!function_exists('loadEnvFile')) {
    function loadEnvFile($path) {
        if (!file_exists($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            if (strpos(trim($line), '#') === 0) {
                continue; // Bỏ qua comment
            }

            if (strpos($line, '=') !== false) {
                list($name, $value) = explode('=', $line, 2);
                $name = trim($name);
                $value = trim($value, " \t\n\r\0\x0B\"'");

                if (!array_key_exists($name, $_ENV)) {
                    $_ENV[$name] = $value;
                }
            }
        }
    }
}

// Tải file .env
loadEnvFile(ROOT_PATH . '/.env');

// Function để lấy giá trị từ env với fallback
if (!function_exists('env')) {
    function env($key, $default = null) {
        return $_ENV[$key] ?? $default;
    }
}

// Cấu hình URL
define('BASE_URL', env('BASE_URL', 'http://localhost/booking-web-app-main'));
define('ASSETS_URL', BASE_URL . '/public');

// ==================== HÀM HỖ TRỢ (HELPERS) ====================

// Tạo URL cho file tĩnh (css, js, ảnh) trong thư mục public
// Ví dụ: asset('images/logo.png') => http://localhost/booking-web-app-main/public/images/logo.png
if (!function_exists('asset')) {
    function asset($path = '') {
        return ASSETS_URL . '/' . ltrim($path, '/');
    }
}

// Tạo URL nội bộ của ứng dụng
// Ví dụ: url('index.php?page=menu') => http://localhost/booking-web-app-main/index.php?page=menu
if (!function_exists('url')) {
    function url($path = '') {
        return BASE_URL . '/' . ltrim($path, '/');
    }
}

// Escape HTML để chống XSS khi in dữ liệu ra view
if (!function_exists('e')) {
    function e($value) {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

// Chuyển hướng sang URL khác
if (!function_exists('redirect')) {
    function redirect($path = '') {
        $target = preg_match('#^https?://#i', $path) ? $path : url($path);
        header('Location: ' . $target);
        exit;
    }
}

// Trả về 'active' nếu đang ở đúng trang (dùng để tô sáng menu)
// Ví dụ: isActivePage('menu') hoặc isActivePage('home') cho trang chủ
if (!function_exists('isActivePage')) {
    function isActivePage($page, $action = null) {
        $currentPage = $_GET['page'] ?? 'home';
        $currentAction = $_GET['action'] ?? null;

        if ($currentPage !== $page) {
            return '';
        }
        if ($action !== null && $currentAction !== $action) {
            return '';
        }
        return 'active';
    }
}

// ==============================================================

// Cấu hình ứng dụng
define('APP_NAME', 'Hệ thống đặt bàn nhà hàng');
define('APP_VERSION', '1.0.0');

// Cấu hình email - Sử dụng biến môi trường
define('SMTP_HOST', env('SMTP_HOST', 'smtp.gmail.com'));
define('SMTP_PORT', (int)env('SMTP_PORT', 465));
define('SMTP_USERNAME', env('SMTP_USERNAME', ''));
define('SMTP_PASSWORD', env('SMTP_PASSWORD', ''));

// Cấu hình Webhook SePay (chuỗi này phải khớp CHÍNH XÁC với API Key nhập trên trang Webhooks của SePay)
define('SEPAY_WEBHOOK_KEY', env('SEPAY_WEBHOOK_KEY', 'doi-chuoi-nay-thanh-bi-mat-cua-ban-2025'));

// Bao gồm file database
require_once CONFIG_PATH . '/database.php';