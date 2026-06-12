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
    error_log("Orders Create Webhook: Verification failed");
    exit;
}

$order = json_decode($data, true);
//$shop = isset($order['shop_url']) ? $order['shop_url'] : (isset($order['shop_domain']) ? $order['shop_domain'] : '');

$shop = isset($_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN']) ? $_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN'] : '';
if (empty($shop)) {
    error_log("Orders Create Webhook: No shop found");
    http_response_code(200);
    exit;
}

$pdo = getDatabaseConnection();

try {
    $customer_graphql_id = isset($order['customer']['admin_graphql_api_id']) ? $order['customer']['admin_graphql_api_id'] : null;
    
    if (!$customer_graphql_id) {
        error_log("Orders Create Webhook: No customer found");
        http_response_code(200);
        exit;
    }
    
    $customer_id = extractCustomerId($customer_graphql_id);
    $order_total = isset($order['total_price']) ? floatval($order['total_price']) : 0;
   
    $stmt = $pdo->prepare("SELECT id, total_orders, total_spent, customer_type FROM customers WHERE shop = :shop AND customer_id = :customer_id");
    $stmt->execute(array(':shop' => $shop, ':customer_id' => $customer_id));
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$customer) {

        $first_name = isset($order['customer']['first_name']) ? $order['customer']['first_name'] : '';
        $last_name = isset($order['customer']['last_name']) ? $order['customer']['last_name'] : '';
        $email = isset($order['customer']['email']) ? $order['customer']['email'] : '';
        
        $stmt = $pdo->prepare("INSERT INTO customers (shop, customer_id, email, first_name, last_name, total_orders, total_spent, last_order_date, customer_type, created_at) 
                               VALUES (:shop, :customer_id, :email, :first_name, :last_name, 1, :order_total, NOW(), 'new', NOW())");
        $stmt->execute(array(
            ':shop' => $shop,
            ':customer_id' => $customer_id,
            ':email' => $email,
            ':first_name' => $first_name,
            ':last_name' => $last_name,
            ':order_total' => $order_total
        ));
        
        error_log("Orders Create Webhook: Created new customer {$customer_id} with first order");
    } else {
        
        $new_total_orders = $customer['total_orders'] + 1;
        $new_total_spent = $customer['total_spent'] + $order_total;
        
        $stmt = $pdo->prepare("SELECT * FROM segmentation_rules WHERE shop = :shop");
        $stmt->execute(array(':shop' => $shop));
        $rules = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $new_type = calculateCustomerType($new_total_orders, $new_total_spent, $rules);
        
        $stmt = $pdo->prepare("UPDATE customers SET 
            total_orders = :total_orders,
            total_spent = :total_spent,
            last_order_date = NOW(),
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
        
        error_log("Orders Create Webhook: Updated customer {$customer_id} - Orders: {$new_total_orders}, Spent: {$new_total_spent}, Type: {$new_type}");
        
        if ($new_type != $customer['customer_type']) {
            error_log("Orders Create Webhook: Customer {$customer_id} changed from {$customer['customer_type']} to {$new_type}");
        }
    }
    
    http_response_code(200);
    
} catch (Exception $e) {
    error_log("Orders Create Webhook Error: " . $e->getMessage());
    http_response_code(200);
}
?>