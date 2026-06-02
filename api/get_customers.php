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
} else {
    $shop = '';
}

if (!$shop) {
    echo json_encode(array('success' => false, 'message' => 'Shop not found'));
    exit;
}

$pdo = getDatabaseConnection();

try {
    // Fetch ALL customers (no pagination, no limit)
    $sql = "SELECT * FROM customers WHERE shop = :shop ORDER BY total_spent DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array(':shop' => $shop));
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $total = count($customers);
    
    echo json_encode(array(
        'success' => true,
        'customers' => $customers,
        'total' => $total
    ));
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array('success' => false, 'message' => $e->getMessage()));
}
?>