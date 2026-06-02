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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    
    $vip_days = isset($data['vip_days']) ? intval($data['vip_days']) : 90;
    $regular_days = isset($data['regular_days']) ? intval($data['regular_days']) : 45;
    $new_days = isset($data['new_days']) ? intval($data['new_days']) : 30;
    
    try {
        $sql = "INSERT INTO shop_settings (shop, vip_inactive_days, regular_inactive_days, new_inactive_days) 
                VALUES (:shop, :vip, :regular, :new)
                ON DUPLICATE KEY UPDATE 
                vip_inactive_days = VALUES(vip_inactive_days),
                regular_inactive_days = VALUES(regular_inactive_days),
                new_inactive_days = VALUES(new_inactive_days),
                updated_at = CURRENT_TIMESTAMP";
        
        $stmt = $pdo->prepare($sql);
        $result = $stmt->execute(array(
            ':shop' => $shop,
            ':vip' => $vip_days,
            ':regular' => $regular_days,
            ':new' => $new_days
        ));
        
        if ($result) {
            echo json_encode(array('success' => true, 'message' => 'Settings saved successfully!'));
        } else {
            echo json_encode(array('success' => false, 'message' => 'Failed to save settings'));
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(array('success' => false, 'message' => $e->getMessage()));
    }
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $stmt = $pdo->prepare("SELECT * FROM shop_settings WHERE shop = :shop");
        $stmt->execute(array(':shop' => $shop));
        $settings = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($settings) {
            echo json_encode(array(
                'success' => true,
                'settings' => array(
                    'vip_days' => $settings['vip_inactive_days'],
                    'regular_days' => $settings['regular_inactive_days'],
                    'new_days' => $settings['new_inactive_days']
                )
            ));
        } else {
            echo json_encode(array(
                'success' => true,
                'settings' => array(
                    'vip_days' => 90,
                    'regular_days' => 45,
                    'new_days' => 30
                )
            ));
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(array('success' => false, 'message' => $e->getMessage()));
    }
    exit;
}
?>