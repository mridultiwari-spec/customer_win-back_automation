<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../app_config.php';
require_once __DIR__ . '/../config/session_token_auth.php';

header('Content-Type: application/json');

session_start();
$shop = '';

if (isset($_SESSION['shop'])) {
    $shop = $_SESSION['shop'];
} elseif (isset($_POST['shop'])) {
    $shop = $_POST['shop'];
} elseif (isset($_GET['shop'])) {
    $shop = $_GET['shop'];
}

if (!$shop) {
    echo json_encode(array('success' => false, 'message' => 'Shop not found'));
    exit;
}

$pdo = getDatabaseConnection();

// POST request - Save template
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    
    $template_type = isset($data['template_type']) ? $data['template_type'] : '';
    $is_enabled = isset($data['is_enabled']) ? intval($data['is_enabled']) : 1;
    $subject = isset($data['subject']) ? $data['subject'] : '';
    $message = isset($data['message']) ? $data['message'] : '';
    $discount_code = isset($data['discount_code']) ? $data['discount_code'] : '';
    
    if (empty($template_type) || empty($subject) || empty($message)) {
        echo json_encode(array('success' => false, 'message' => 'Subject and Message are required'));
        exit;
    }
    
    try {
        $sql = "INSERT INTO email_templates (shop, template_type, is_enabled, subject, message, discount_code) 
                VALUES (:shop, :template_type, :is_enabled, :subject, :message, :discount_code)
                ON DUPLICATE KEY UPDATE 
                is_enabled = VALUES(is_enabled),
                subject = VALUES(subject),
                message = VALUES(message),
                discount_code = VALUES(discount_code),
                updated_at = CURRENT_TIMESTAMP";
        
        $stmt = $pdo->prepare($sql);
        $result = $stmt->execute(array(
            ':shop' => $shop,
            ':template_type' => $template_type,
            ':is_enabled' => $is_enabled,
            ':subject' => $subject,
            ':message' => $message,
            ':discount_code' => $discount_code
        ));
        
        if ($result) {
            echo json_encode(array('success' => true, 'message' => 'Template saved successfully!'));
        } else {
            echo json_encode(array('success' => false, 'message' => 'Failed to save template'));
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(array('success' => false, 'message' => $e->getMessage()));
    }
    exit;
}

// GET request - Load template
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $template_type = isset($_GET['template_type']) ? $_GET['template_type'] : 'vip';
    
    try {
        $stmt = $pdo->prepare("SELECT * FROM email_templates WHERE shop = :shop AND template_type = :template_type");
        $stmt->execute(array(':shop' => $shop, ':template_type' => $template_type));
        $template = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($template) {
            echo json_encode(array(
                'success' => true,
                'template' => array(
                    'is_enabled' => $template['is_enabled'],
                    'subject' => $template['subject'],
                    'message' => $template['message'],
                    'discount_code' => $template['discount_code']
                )
            ));
        } else {
            // Return default values
            $defaults = array();
            if ($template_type == 'vip') {
                $defaults = array(
                    'is_enabled' => 1,
                    'subject' => 'Exclusive Offer for Our VIP Customer, {{customer_name}}!',
                    'message' => "Dear {{customer_name}},\n\nAs one of our most valued VIP customers, we wanted to personally invite you back with an exclusive offer.\n\nIt's been {{days_inactive}} days since your last visit, and we miss you! Enjoy {{offer_discount}} on your next purchase.\n\nUse code: {{discount_code}}\n\nShop now: {{shop_url}}\n\nBest regards,\nThe {{shop_name}} Team",
                    'discount_code' => 'VIP25'
                );
            } elseif ($template_type == 'regular') {
                $defaults = array(
                    'is_enabled' => 1,
                    'subject' => 'We Miss You, {{customer_name}}! Here\'s 20% Off',
                    'message' => "Hi {{customer_name}},\n\nWe noticed you haven't visited us in {{days_inactive}} days. We'd love to see you again!\n\nAs a valued customer, here's {{offer_discount}} off your next order.\n\nUse code: {{discount_code}}\n\nShop now: {{shop_url}}\n\nBest regards,\nThe {{shop_name}} Team",
                    'discount_code' => 'WELCOME20'
                );
            } else {
                $defaults = array(
                    'is_enabled' => 1,
                    'subject' => 'Welcome Back, {{customer_name}}! Get 15% Off',
                    'message' => "Hello {{customer_name}},\n\nThank you for being our customer! We'd love to welcome you back with a special offer.\n\nEnjoy {{offer_discount}} on your next purchase. It's been {{days_inactive}} days - time to treat yourself!\n\nUse code: {{discount_code}}\n\nShop now: {{shop_url}}\n\nBest regards,\nThe {{shop_name}} Team",
                    'discount_code' => 'SAVE15'
                );
            }
            
            echo json_encode(array(
                'success' => true,
                'template' => $defaults
            ));
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(array('success' => false, 'message' => $e->getMessage()));
    }
    exit;
}
?>