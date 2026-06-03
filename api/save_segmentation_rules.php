<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/session_token_auth.php';

header('Content-Type: application/json');

// Handle preflight OPTIONS request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Get authorization token
$sessionToken = get_bearer_token_php53();
if (!$sessionToken) {
    http_response_code(401);
    echo json_encode(array('success' => false, 'message' => 'No authorization token provided'));
    exit;
}

$validatedToken = validate_shopify_session_token_php53($sessionToken, $api_secret, $api_key);
if (!isset($validatedToken['success']) || !$validatedToken['success']) {
    http_response_code(401);
    echo json_encode(array('success' => false, 'message' => isset($validatedToken['error']) ? $validatedToken['error'] : 'Invalid session token'));
    exit;
}

$shop = $validatedToken['shop'];

try {
    $pdo = getDatabaseConnection();
    
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        // Get existing segmentation rules
        $stmt = $pdo->prepare("SELECT * FROM segmentation_rules WHERE shop = :shop LIMIT 1");
        $stmt->execute(array(':shop' => $shop));
        $rules = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($rules) {
            echo json_encode(array(
                'success' => true,
                'rules' => $rules
            ));
        } else {
            // Return default values
            echo json_encode(array(
                'success' => true,
                'rules' => array(
                    'segmentation_type' => 'orders',
                    'vip_min_orders' => 0,
                    'regular_min_orders' => 0,
                    'vip_min_amount' => 0.00,
                    'regular_min_amount' => 0.00
                )
            ));
        }
    } 
    elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Save segmentation rules
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input) {
            http_response_code(400);
            echo json_encode(array('success' => false, 'message' => 'Invalid input data'));
            exit;
        }
        
        $segmentationType = isset($input['segmentation_type']) ? $input['segmentation_type'] : 'orders';
        $vipMinOrders = isset($input['vip_min_orders']) ? intval($input['vip_min_orders']) : null;
        $regularMinOrders = isset($input['regular_min_orders']) ? intval($input['regular_min_orders']) : null;
        $vipMinAmount = isset($input['vip_min_amount']) ? floatval($input['vip_min_amount']) : null;
        $regularMinAmount = isset($input['regular_min_amount']) ? floatval($input['regular_min_amount']) : null;
        
        // Validate
        // if ($vipMinOrders < 1 || $regularMinOrders < 1) {
        //     echo json_encode(array('success' => false, 'message' => 'Minimum orders must be at least 1'));
        //     exit;
        // }
        
        // if ($vipMinAmount < 0 || $regularMinAmount < 0) {
        //     echo json_encode(array('success' => false, 'message' => 'Minimum amount cannot be negative'));
        //     exit;
        // }
        
        // Check if rules exist for this shop
        $stmt = $pdo->prepare("SELECT id FROM segmentation_rules WHERE shop = :shop");
        $stmt->execute(array(':shop' => $shop));
        $exists = $stmt->fetch();
        
        if ($exists) {
            // Update existing
            $stmt = $pdo->prepare("UPDATE segmentation_rules SET 
                segmentation_type = :segmentation_type,
                vip_min_orders = :vip_min_orders,
                regular_min_orders = :regular_min_orders,
                vip_min_amount = :vip_min_amount,
                regular_min_amount = :regular_min_amount,
                updated_at = NOW()
                WHERE shop = :shop");
        } else {
            // Insert new
            $stmt = $pdo->prepare("INSERT INTO segmentation_rules (
                shop, segmentation_type, vip_min_orders, regular_min_orders, 
                vip_min_amount, regular_min_amount, created_at, updated_at
            ) VALUES (
                :shop, :segmentation_type, :vip_min_orders, :regular_min_orders,
                :vip_min_amount, :regular_min_amount, NOW(), NOW()
            )");
        }
        
        $result = $stmt->execute(array(
            ':shop' => $shop,
            ':segmentation_type' => $segmentationType,
            ':vip_min_orders' => $vipMinOrders,
            ':regular_min_orders' => $regularMinOrders,
            ':vip_min_amount' => $vipMinAmount,
            ':regular_min_amount' => $regularMinAmount
        ));
        
        if ($result) {
            echo json_encode(array('success' => true, 'message' => 'Segmentation rules saved successfully'));
        } else {
            echo json_encode(array('success' => false, 'message' => 'Failed to save segmentation rules'));
        }
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array('success' => false, 'message' => 'Database error: ' . $e->getMessage()));
}
?>