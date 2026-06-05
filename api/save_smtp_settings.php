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

$input = json_decode(file_get_contents('php://input'), true);

if (!$input) {
    echo json_encode(array('success' => false, 'message' => 'Invalid input data'));
    exit;
}

try {

    $encrypted_password = base64_encode(openssl_encrypt(
        $input['password'],
        'aes-256-cbc',
        $api_secret,
        OPENSSL_RAW_DATA,
        substr(md5($api_secret), 0, 16)
    ));
    
    $stmt = $pdo->prepare("SELECT id FROM shop_smtp_settings WHERE shop = :shop");
    $stmt->execute(array(':shop' => $shop));
    $existing = $stmt->fetch();
    
    if ($existing) {
        $sql = "UPDATE shop_smtp_settings SET 
                    host = :host,
                    port = :port,
                    encryption = :encryption,
                    username = :username,
                    password = :password,
                    from_email = :from_email,
                    from_name = :from_name,
                    updated_at = NOW()
                WHERE shop = :shop";
    } else {
        $sql = "INSERT INTO shop_smtp_settings 
                (shop, host, port, encryption, username, password, from_email, from_name) 
                VALUES 
                (:shop, :host, :port, :encryption, :username, :password, :from_email, :from_name)";
    }
    
    $stmt = $pdo->prepare($sql);
    $result = $stmt->execute(array(
        ':shop' => $shop,
        ':host' => $input['host'],
        ':port' => $input['port'],
        ':encryption' => $input['encryption'],
        ':username' => $input['username'],
        ':password' => $encrypted_password,
        ':from_email' => $input['from_email'],
        ':from_name' => $input['from_name']
    ));
    
    if ($result) {
        echo json_encode(array('success' => true, 'message' => 'SMTP settings saved successfully'));
    } else {
        echo json_encode(array('success' => false, 'message' => 'Failed to save settings'));
    }
    
} catch (Exception $e) {
    echo json_encode(array('success' => false, 'message' => 'Error: ' . $e->getMessage()));
}
?>