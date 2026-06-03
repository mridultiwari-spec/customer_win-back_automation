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

// Only POST method allowed
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(array('success' => false, 'message' => 'Method not allowed'));
    exit;
}

try {
    set_time_limit(300);
    ini_set('memory_limit', '512M');
    
    // Load segmentation rules
    $stmt = $pdo->prepare("SELECT * FROM segmentation_rules WHERE shop = :shop");
    $stmt->execute(array(':shop' => $shop));
    $rules = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$rules) {
        echo json_encode(array('success' => false, 'message' => 'No segmentation rules found. Please save rules first.'));
        exit;
    }
    
    // Get all customers
    $stmt = $pdo->prepare("SELECT id, total_orders, total_spent, customer_type FROM customers WHERE shop = :shop");
    $stmt->execute(array(':shop' => $shop));
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (empty($customers)) {
        echo json_encode(array(
            'success' => true,
            'message' => 'No customers found',
            'updated' => 0
        ));
        exit;
    }
    
    // Get thresholds
    $vip_min_orders = intval($rules['vip_min_orders']);
    $regular_min_orders = intval($rules['regular_min_orders']);
    $vip_min_amount = floatval($rules['vip_min_amount']);
    $regular_min_amount = floatval($rules['regular_min_amount']);
    
    // Determine which metrics have valid thresholds
    $has_orders_threshold = ($vip_min_orders > 0 || $regular_min_orders > 0);
    $has_amount_threshold = ($vip_min_amount > 0 || $regular_min_amount > 0);
    
    $vip_updated = 0;
    $regular_updated = 0;
    $new_updated = 0;
    
    // Process each customer
    foreach ($customers as $customer) {
        $customer_id = $customer['id'];
        $total_orders = intval($customer['total_orders']);
        $total_spent = floatval($customer['total_spent']);
        $current_type = $customer['customer_type'];
        
        $new_type = 'new';
        
        // Case 1: Only orders data available or only orders threshold set
        if ($has_orders_threshold && !$has_amount_threshold) {
            if ($total_orders >= $vip_min_orders) {
                $new_type = 'vip';
            } elseif ($total_orders >= $regular_min_orders) {
                $new_type = 'regular';
            } else {
                $new_type = 'new';
            }
        } 
        // Case 2: Only amount data available or only amount threshold set
        elseif (!$has_orders_threshold && $has_amount_threshold) {
            if ($total_spent >= $vip_min_amount) {
                $new_type = 'vip';
            } elseif ($total_spent >= $regular_min_amount) {
                $new_type = 'regular';
            } else {
                $new_type = 'new';
            }
        } 
        // Case 3: BOTH orders AND amount thresholds are set (Hybrid approach)
        elseif ($has_orders_threshold && $has_amount_threshold) {
            // Use Weighted Score Method (50/50 split)
            $order_score = 0;
            $amount_score = 0;
            
            // Calculate order score (0-100)
            if ($total_orders >= $vip_min_orders) {
                $order_score = 100;
            } elseif ($total_orders >= $regular_min_orders) {
                $order_score = 50;
            } else {
                $order_score = 0;
            }
            
            // Calculate amount score (0-100)
            if ($total_spent >= $vip_min_amount) {
                $amount_score = 100;
            } elseif ($total_spent >= $regular_min_amount) {
                $amount_score = 50;
            } else {
                $amount_score = 0;
            }
            
            // Calculate weighted score (50% orders, 50% amount)
            $final_score = ($order_score * 0.5) + ($amount_score * 0.5);
            
            // Determine category based on final score
            if ($final_score >= 75) {
                $new_type = 'vip';
            } elseif ($final_score >= 25) {
                $new_type = 'regular';
            } else {
                $new_type = 'new';
            }
        }
        
        // Update if changed
        if ($new_type !== $current_type) {
            $update_stmt = $pdo->prepare("UPDATE customers SET customer_type = :type, updated_at = NOW() WHERE id = :id");
            $update_stmt->execute(array(':type' => $new_type, ':id' => $customer_id));
            
            if ($new_type == 'vip') {
                $vip_updated++;
            } elseif ($new_type == 'regular') {
                $regular_updated++;
            } else {
                $new_updated++;
            }
        }
    }
    
    $total_updated = $vip_updated + $regular_updated + $new_updated;
    
    echo json_encode(array(
        'success' => true,
        'message' => 'Customer categories recalculated successfully!',
        'updated' => $total_updated,
        'details' => array(
            'vip' => $vip_updated,
            'regular' => $regular_updated,
            'new' => $new_updated
        ),
        'method_used' => $has_orders_threshold && $has_amount_threshold ? 'hybrid_weighted' : ($has_orders_threshold ? 'orders_only' : 'amount_only')
    ));
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array(
        'success' => false,
        'message' => 'Recalculation failed: ' . $e->getMessage()
    ));
}
?>