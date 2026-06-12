<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../app_config.php';

function verifyWebhook($data, $hmac_header, $secret) {
    $calculated_hmac = base64_encode(hash_hmac('sha256', $data, $secret, true));
    return hash_equals($calculated_hmac, $hmac_header);
}

function extractCustomerId($graphql_id) {
    $parts = explode('/', $graphql_id);
    return end($parts);
}

function calculateCustomerType($total_orders, $total_spent, $rules) {
    if (!$rules) {
        if ($total_orders >= 10) return 'vip';
        if ($total_orders >= 3) return 'regular';
        return 'new';
    }
    
    $vip_min_orders = intval($rules['vip_min_orders']);
    $regular_min_orders = intval($rules['regular_min_orders']);
    $vip_min_amount = floatval($rules['vip_min_amount']);
    $regular_min_amount = floatval($rules['regular_min_amount']);
    
    $has_orders_threshold = ($vip_min_orders > 0 || $regular_min_orders > 0);
    $has_amount_threshold = ($vip_min_amount > 0 || $regular_min_amount > 0);
    
    if ($has_orders_threshold && !$has_amount_threshold) {
        if ($total_orders >= $vip_min_orders) return 'vip';
        if ($total_orders >= $regular_min_orders) return 'regular';
        return 'new';
    }
    
    if (!$has_orders_threshold && $has_amount_threshold) {
        if ($total_spent >= $vip_min_amount) return 'vip';
        if ($total_spent >= $regular_min_amount) return 'regular';
        return 'new';
    }
    
    if ($has_orders_threshold && $has_amount_threshold) {
        $order_score = 0;
        $amount_score = 0;
        
        if ($total_orders >= $vip_min_orders) {
            $order_score = 100;
        } elseif ($total_orders >= $regular_min_orders) {
            $order_score = 50;
        } else {
            $order_score = 0;
        }
        
        if ($total_spent >= $vip_min_amount) {
            $amount_score = 100;
        } elseif ($total_spent >= $regular_min_amount) {
            $amount_score = 50;
        } else {
            $amount_score = 0;
        }
        
        $final_score = ($order_score * 0.5) + ($amount_score * 0.5);
        
        if ($final_score >= 75) return 'vip';
        if ($final_score >= 25) return 'regular';
        return 'new';
    }
    
    return 'new';
}

$hmac_header = isset($_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256']) ? $_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256'] : '';
$data = file_get_contents('php://input');
$verified = verifyWebhook($data, $hmac_header, $api_secret);

if (!$verified) {
    http_response_code(401);
    error_log("Orders Cancelled Webhook: Verification failed");
    exit;
}

$order = json_decode($data, true);
$shop = isset($order['shop_url']) ? $order['shop_url'] : (isset($order['shop_domain']) ? $order['shop_domain'] : '');

if (empty($shop)) {
    error_log("Orders Cancelled Webhook: No shop found");
    http_response_code(200);
    exit;
}

$pdo = getDatabaseConnection();

try {
    $customer_graphql_id = isset($order['customer']['admin_graphql_api_id']) ? $order['customer']['admin_graphql_api_id'] : null;
    
    if (!$customer_graphql_id) {
        error_log("Orders Cancelled Webhook: No customer found for shop {$shop}");
        http_response_code(200);
        exit;
    }
    
    $customer_id = extractCustomerId($customer_graphql_id);
    $order_total = isset($order['total_price']) ? floatval($order['total_price']) : 0;
    $order_id = isset($order['id']) ? $order['id'] : '';
    $cancelled_at = isset($order['cancelled_at']) ? $order['cancelled_at'] : date('Y-m-d H:i:s');
    
    error_log("Orders Cancelled Webhook: Processing cancelled order for customer {$customer_id} in shop {$shop}, Order Total: {$order_total}, Order ID: {$order_id}");
    
    $stmt = $pdo->prepare("SELECT id, total_orders, total_spent, customer_type FROM customers WHERE shop = :shop AND customer_id = :customer_id");
    $stmt->execute(array(':shop' => $shop, ':customer_id' => $customer_id));
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$customer) {
        error_log("Orders Cancelled Webhook: Customer {$customer_id} not found in database");
        http_response_code(200);
        exit;
    }
    
    $new_total_orders = max(0, $customer['total_orders'] - 1);
    $new_total_spent = max(0, $customer['total_spent'] - $order_total);
    
    $stmt = $pdo->prepare("SELECT * FROM segmentation_rules WHERE shop = :shop");
    $stmt->execute(array(':shop' => $shop));
    $rules = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $new_type = calculateCustomerType($new_total_orders, $new_total_spent, $rules);
    
    $stmt = $pdo->prepare("UPDATE customers SET 
        total_orders = :total_orders,
        total_spent = :total_spent,
        customer_type = :customer_type,
        updated_at = NOW()
        WHERE shop = :shop AND customer_id = :customer_id");
    
    $stmt->execute(array(
        ':total_orders' => $new_total_orders,
        ':total_spent' => $new_total_spent,
        ':customer_type' => $new_type,
        ':shop' => $shop,
        ':customer_id' => $customer_id
    ));
    
    error_log("Orders Cancelled Webhook: Updated customer {$customer_id} - Orders: {$customer['total_orders']} -> {$new_total_orders}, Spent: {$customer['total_spent']} -> {$new_total_spent}, Type: {$customer['customer_type']} -> {$new_type}");
    
    if ($new_type != $customer['customer_type']) {
        error_log("Orders Cancelled Webhook: Customer {$customer_id} changed from {$customer['customer_type']} to {$new_type}");
    }
    
    http_response_code(200);
    
} catch (Exception $e) {
    error_log("Orders Cancelled Webhook Error: " . $e->getMessage());
    http_response_code(200);
}
?>