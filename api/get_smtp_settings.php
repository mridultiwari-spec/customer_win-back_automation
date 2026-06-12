<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../app_config.php';

header('Content-Type: application/json');

$shop = isset($_GET['shop']) ? $_GET['shop'] : '';
if (!$shop) {
    echo json_encode(array('success' => false, 'message' => 'Shop parameter missing'));
    exit;
}

$pdo = getDatabaseConnection();

try {
    $stmt = $pdo->prepare("SELECT * FROM shop_smtp_settings WHERE shop = :shop");
    $stmt->execute(array(':shop' => $shop));
    $settings = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($settings) {
        
        $decrypted_password = openssl_decrypt(
            base64_decode($settings['password']),
            'aes-256-cbc',
            $api_secret,
            OPENSSL_RAW_DATA,
            substr(md5($api_secret), 0, 16)
        );
        
        $settings['password'] = $decrypted_password;
        
        
        echo json_encode(array('success' => true, 'settings' => $settings));
    } else {
        
        echo json_encode(array('success' => true, 'settings' => null));
    }
    
} catch (Exception $e) {
    echo json_encode(array('success' => false, 'message' => 'Error: ' . $e->getMessage()));
}
?>