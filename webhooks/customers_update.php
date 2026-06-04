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

function getAcceptMarketingStatus($customer_data) {
    if (isset($customer_data['accepts_marketing'])) {
        return $customer_data['accepts_marketing'] ? 1 : 0;
    }
    if (isset($customer_data['email_marketing_consent']['state'])) {
        return $customer_data['email_marketing_consent']['state'] == 'SUBSCRIBED' ? 1 : 0;
    }
    return 0;
}

function getUnsubscribeStatus($customer_data) {
    if (isset($customer_data['email_marketing_consent']['state'])) {
        return ($customer_data['email_marketing_consent']['state'] == 'UNSUBSCRIBED') ? 1 : 0;
    }
    return 0;
}

$hmac_header = isset($_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256']) ? $_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256'] : '';
$data = file_get_contents('php://input');
$verified = verifyWebhook($data, $hmac_header, $api_secret);

if (!$verified) {
    http_response_code(401);
    error_log("Customers Update Webhook: Verification failed");
    exit;
}

$customer_data = json_decode($data, true);
//$shop = isset($customer_data['shop_url']) ? $customer_data['shop_url'] : (isset($customer_data['shop_domain']) ? $customer_data['shop_domain'] : '');

$shop = isset($_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN']) ? $_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN'] : '';
if (empty($shop)) {
    error_log("Customers Update Webhook: No shop found");
    http_response_code(200);
    exit;
}

$pdo = getDatabaseConnection();

try {
    $customer_graphql_id = isset($customer_data['admin_graphql_api_id']) ? $customer_data['admin_graphql_api_id'] : null;
    
    if (!$customer_graphql_id) {
        error_log("Customers Update Webhook: No customer ID found for shop {$shop}");
        http_response_code(200);
        exit;
    }
    
    $customer_id = extractCustomerId($customer_graphql_id);
    
    $stmt = $pdo->prepare("SELECT id FROM customers WHERE shop = :shop AND customer_id = :customer_id");
    $stmt->execute(array(':shop' => $shop, ':customer_id' => $customer_id));
    
    if (!$stmt->fetch()) {
        error_log("Customers Update Webhook: Customer {$customer_id} not found, attempting to create...");
        
        $email = isset($customer_data['email']) ? $customer_data['email'] : null;
        $first_name = isset($customer_data['first_name']) ? $customer_data['first_name'] : '';
        $last_name = isset($customer_data['last_name']) ? $customer_data['last_name'] : '';
        $phone = isset($customer_data['phone']) ? $customer_data['phone'] : null;
        
        if (empty($phone) && isset($customer_data['default_address']['phone'])) {
            $phone = $customer_data['default_address']['phone'];
        }
        
        $created_at = null;
        if (isset($customer_data['created_at'])) {
            $created_at = date('Y-m-d H:i:s', strtotime($customer_data['created_at']));
        }
        
        $stmt = $pdo->prepare("INSERT INTO customers (
            shop, customer_id, email, first_name, last_name, phone, 
            total_orders, total_spent, customer_type, status, 
            is_unsubscribed, accepts_marketing, created_at
        ) VALUES (
            :shop, :customer_id, :email, :first_name, :last_name, :phone,
            0, 0.00, 'new', 'not_sent', 0, 0, :created_at
        )");
        
        $stmt->execute(array(
            ':shop' => $shop,
            ':customer_id' => $customer_id,
            ':email' => $email,
            ':first_name' => $first_name,
            ':last_name' => $last_name,
            ':phone' => $phone,
            ':created_at' => $created_at
        ));
        
        error_log("Customers Update Webhook: Created new customer {$customer_id} during update");
        http_response_code(200);
        exit;
    }
    
    $email = isset($customer_data['email']) ? $customer_data['email'] : null;
    $first_name = isset($customer_data['first_name']) ? $customer_data['first_name'] : '';
    $last_name = isset($customer_data['last_name']) ? $customer_data['last_name'] : '';
    $phone = isset($customer_data['phone']) ? $customer_data['phone'] : null;
    
    if (empty($phone) && isset($customer_data['default_address']['phone'])) {
        $phone = $customer_data['default_address']['phone'];
    }
    
    $accepts_marketing = getAcceptMarketingStatus($customer_data);
    $is_unsubscribed = getUnsubscribeStatus($customer_data);
    
    $stmt = $pdo->prepare("UPDATE customers SET 
        email = :email,
        first_name = :first_name,
        last_name = :last_name,
        phone = :phone,
        accepts_marketing = :accepts_marketing,
        is_unsubscribed = :is_unsubscribed,
        updated_at = NOW()
        WHERE shop = :shop AND customer_id = :customer_id");
    
    $stmt->execute(array(
        ':email' => $email,
        ':first_name' => $first_name,
        ':last_name' => $last_name,
        ':phone' => $phone,
        ':accepts_marketing' => $accepts_marketing,
        ':is_unsubscribed' => $is_unsubscribed,
        ':shop' => $shop,
        ':customer_id' => $customer_id
    ));
    
    error_log("Customers Update Webhook: Successfully updated customer {$customer_id} for shop {$shop}");
    
    http_response_code(200);
    
} catch (Exception $e) {
    error_log("Customers Update Webhook Error: " . $e->getMessage());
    http_response_code(200);
}
?>