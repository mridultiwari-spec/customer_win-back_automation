<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../app_config.php';

header('Content-Type: application/json');

$input = json_decode(file_get_contents('php://input'), true);

if (!$input) {
    echo json_encode(array('success' => false, 'message' => 'Invalid request'));
    exit;
}

$shop = isset($_GET['shop']) ? $_GET['shop'] : '';
$customerId = isset($input['customer_id']) ? $input['customer_id'] : '';
$newType = isset($input['new_type']) ? $input['new_type'] : '';
$oldType = isset($input['old_type']) ? $input['old_type'] : '';

if (!$shop || !$customerId || !$newType) {
    echo json_encode(array('success' => false, 'message' => 'Missing required parameters'));
    exit;
}

$validTypes = array('vip', 'regular', 'new');
if (!in_array($newType, $validTypes)) {
    echo json_encode(array('success' => false, 'message' => 'Invalid customer type'));
    exit;
}

try {
    $pdo = getDatabaseConnection();
    
    $stmt = $pdo->prepare("SELECT id, first_name, last_name, email, customer_type FROM customers WHERE id = :id AND shop = :shop");
    $stmt->execute(array(':id' => $customerId, ':shop' => $shop));
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$customer) {
        echo json_encode(array('success' => false, 'message' => 'Customer not found'));
        exit;
    }
    
    if ($customer['customer_type'] === $newType) {
        echo json_encode(array('success' => false, 'message' => 'Customer is already ' . strtoupper($newType) . ' category'));
        exit;
    }
    
    $stmt = $pdo->prepare("UPDATE customers SET customer_type = :new_type, updated_at = NOW() WHERE id = :id AND shop = :shop");
    $result = $stmt->execute(array(':new_type' => $newType, ':id' => $customerId, ':shop' => $shop));
    
    if ($result) {
        try {
            $logStmt = $pdo->prepare("INSERT INTO customer_category_logs (customer_id, shop, old_type, new_type, changed_by, changed_at) 
                                       VALUES (:customer_id, :shop, :old_type, :new_type, 'manual', NOW())");
            $logStmt->execute(array(
                ':customer_id' => $customerId,
                ':shop' => $shop,
                ':old_type' => $customer['customer_type'],
                ':new_type' => $newType
            ));
        } catch (Exception $e) {
        }
        
        $message = "Customer " . $customer['first_name'] . " " . $customer['last_name'] . 
                   " successfully changed from " . strtoupper($customer['customer_type']) . 
                   " to " . strtoupper($newType);
        
        echo json_encode(array('success' => true, 'message' => $message));
    } else {
        echo json_encode(array('success' => false, 'message' => 'Failed to update customer category'));
    }
} catch (Exception $e) {
    echo json_encode(array('success' => false, 'message' => 'Database error: ' . $e->getMessage()));
}
?>