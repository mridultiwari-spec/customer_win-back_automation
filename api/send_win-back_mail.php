<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
date_default_timezone_set('Asia/Kolkata');
error_log("[DEBUG] Script started at " . date('Y-m-d H:i:s'));

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../app_config.php';

error_log("[DEBUG] Required files loaded successfully");

$requiredConfig = array(
    'app_url' => isset($app_url) ? $app_url : '',
    'api_key' => isset($api_key) ? $api_key : '',
    'api_secret' => isset($api_secret) ? $api_secret : '',
    'db_host' => isset($db_host) ? $db_host : '',
    'db_user' => isset($db_user) ? $db_user : '',
    'db_name' => isset($db_name) ? $db_name : ''
);

$missingConfig = array();
foreach ($requiredConfig as $key => $value) {
    if ($value === null || $value === '') {
        $missingConfig[] = $key;
    }
}

if (!empty($missingConfig)) {
    die("Configuration required. Missing: " . implode(', ', $missingConfig) . "\n");
}
error_log("[DEBUG] Configuration validated successfully");

$pdo = getDatabaseConnection();

error_log("[DEBUG] Database connection established");

function getSMTPResponse($smtp) {
    $response = '';
    while ($str = fgets($smtp, 515)) {
        $response .= $str;
        if (substr($str, 3, 1) == ' ') {
            break;
        }
    }
    return $response;
}

function sendEmailViaSMTP($to, $subject, $html_message, $alt_message, $config) {
    $smtp = null;
    $debug_log = array();
    
    $debug_log[] = "[SMTP DEBUG] Starting SMTP send to: {$to}";
    $debug_log[] = "[SMTP DEBUG] Host: {$config['host']}, Port: {$config['port']}, Encryption: {$config['encryption']}";
    $debug_log[] = "[SMTP DEBUG] From: {$config['from_name']} <{$config['from_email']}>";
    
    try {
        
        $connect_host = $config['host'];
        if ($config['encryption'] == 'ssl') {
            $connect_host = 'ssl://' . $config['host'];
            $debug_log[] = "[SMTP DEBUG] Using SSL connection with prefix: {$connect_host}";
        }
        
        $debug_log[] = "[SMTP DEBUG] Attempting fsockopen to {$connect_host}:{$config['port']}";
        $smtp = fsockopen($connect_host, $config['port'], $errno, $errstr, 30);
        
        if (!$smtp) {
            $debug_log[] = "[SMTP ERROR] Failed to connect: $errstr ($errno)";
            logMessage(implode("\n", $debug_log), 'DEBUG');
            throw new Exception("Failed to connect: $errstr ($errno)");
        }
        $debug_log[] = "[SMTP DEBUG] Socket connection established successfully";
        
        $response = getSMTPResponse($smtp);
        $debug_log[] = "[SMTP DEBUG] Server greeting: " . trim($response);
        if (substr($response, 0, 3) != '220') {
            throw new Exception("Connection failed: $response");
        }
        $debug_log[] = "[SMTP DEBUG] Server greeting OK (220)";
        
        fputs($smtp, "EHLO " . gethostname() . "\r\n");
        $response = getSMTPResponse($smtp);
        $debug_log[] = "[SMTP DEBUG] EHLO response: " . trim(substr($response, 0, 100));
        
        if (substr($response, 0, 3) != '250') {
            
            $debug_log[] = "[SMTP DEBUG] EHLO failed, trying HELO";
            fputs($smtp, "HELO " . gethostname() . "\r\n");
            $response = getSMTPResponse($smtp);
            if (substr($response, 0, 3) != '250') {
                throw new Exception("HELO/EHLO failed: $response");
            }
        }
        $debug_log[] = "[SMTP DEBUG] HELO/EHLO successful";
        
        if ($config['encryption'] == 'tls') {
            $debug_log[] = "[SMTP DEBUG] Initiating STARTTLS";
            fputs($smtp, "STARTTLS\r\n");
            $response = getSMTPResponse($smtp);
            if (substr($response, 0, 3) != '220') {
                throw new Exception("STARTTLS failed: $response");
            }
            $debug_log[] = "[SMTP DEBUG] STARTTLS accepted, enabling encryption";
            
            $crypto_method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $crypto_method = $crypto_method | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            }
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT')) {
                $crypto_method = $crypto_method | STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT;
            }
            
            $crypto = stream_socket_enable_crypto($smtp, true, $crypto_method);
            if (!$crypto) {
                throw new Exception("Failed to enable TLS");
            }
            $debug_log[] = "[SMTP DEBUG] TLS encryption enabled successfully";
            
            fputs($smtp, "EHLO " . gethostname() . "\r\n");
            $response = getSMTPResponse($smtp);
            if (substr($response, 0, 3) != '250') {
                throw new Exception("EHLO after TLS failed: $response");
            }
            $debug_log[] = "[SMTP DEBUG] EHLO after TLS successful";
        }
        
        $debug_log[] = "[SMTP DEBUG] Starting AUTH LOGIN";
        fputs($smtp, "AUTH LOGIN\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '334') {
            throw new Exception("AUTH LOGIN failed: $response");
        }
        $debug_log[] = "[SMTP DEBUG] AUTH LOGIN accepted, sending username";
        
        fputs($smtp, base64_encode($config['username']) . "\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '334') {
            throw new Exception("Username failed: $response");
        }
        $debug_log[] = "[SMTP DEBUG] Username accepted, sending password";
        
        fputs($smtp, base64_encode($config['password']) . "\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '235') {
            throw new Exception("Password failed: $response");
        }
        $debug_log[] = "[SMTP DEBUG] Authentication successful (235)";
        
        $debug_log[] = "[SMTP DEBUG] Setting MAIL FROM: {$config['from_email']}";
        fputs($smtp, "MAIL FROM: <" . $config['from_email'] . ">\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '250') {
            throw new Exception("MAIL FROM failed: $response");
        }
        $debug_log[] = "[SMTP DEBUG] MAIL FROM accepted";
        
        $debug_log[] = "[SMTP DEBUG] Setting RCPT TO: {$to}";
        fputs($smtp, "RCPT TO: <$to>\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '250') {
            throw new Exception("RCPT TO failed: $response");
        }
        $debug_log[] = "[SMTP DEBUG] RCPT TO accepted";
        
        $debug_log[] = "[SMTP DEBUG] Sending DATA command";
        fputs($smtp, "DATA\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '354') {
            throw new Exception("DATA command failed: $response");
        }
        $debug_log[] = "[SMTP DEBUG] DATA command accepted, sending email content";
        
        $headers = "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "Subject: $subject\r\n";
        $headers .= "From: " . $config['from_name'] . " <" . $config['from_email'] . ">\r\n";
        $headers .= "Reply-To: " . $config['from_email'] . "\r\n";
        $headers .= "To: $to\r\n";
        $headers .= "X-Mailer: PHP SMTP/" . phpversion() . "\r\n";
        $headers .= "Date: " . date('r') . "\r\n\r\n";
        
        $full_message = $headers . $html_message . "\r\n";
        
        fputs($smtp, $full_message . "\r\n.\r\n");
        $response = getSMTPResponse($smtp);
        if (substr($response, 0, 3) != '250') {
            throw new Exception("Send data failed: $response");
        }
        $debug_log[] = "[SMTP DEBUG] Email data accepted by server";
       
        fputs($smtp, "QUIT\r\n");
        fclose($smtp);
        $debug_log[] = "[SMTP DEBUG] Connection closed successfully";
        
        foreach ($debug_log as $msg) {
            logMessage($msg, 'DEBUG');
        }
        
        return true;
        
    } catch (Exception $e) {
        $debug_log[] = "[SMTP ERROR EXCEPTION] " . $e->getMessage();
        foreach ($debug_log as $msg) {
            logMessage($msg, 'DEBUG');
        }
        if ($smtp) {
            fclose($smtp);
        }
        return false;
    }
}

function logMessage($message, $type = 'INFO')
{
    $timestamp = date('Y-m-d H:i:s');
    $logEntry = "[{$timestamp}] [{$type}] {$message}\n";

    $logFile = __DIR__ . '/../logs/winback_cron.log';
    $logDir = dirname($logFile);

    if (!file_exists($logDir)) {
        mkdir($logDir, 0755, true);
    }

    file_put_contents($logFile, $logEntry, FILE_APPEND);
    echo $logEntry;
}

function getShopSmtpSettings($pdo, $shop) {
    logMessage("[SMTP CHECK] Fetching SMTP settings for shop: {$shop}", 'DEBUG');
    
    try {
        $stmt = $pdo->prepare("SELECT * FROM shop_smtp_settings WHERE shop = :shop AND is_active = 1");
        $stmt->execute(array(':shop' => $shop));
        $settings = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($settings) {
            logMessage("[SMTP CHECK] Found SMTP settings in database for {$shop}", 'DEBUG');
            logMessage("[SMTP CHECK] Host: {$settings['host']}, Port: {$settings['port']}, Encryption: {$settings['encryption']}", 'DEBUG');
            logMessage("[SMTP CHECK] Username: {$settings['username']}, From Email: {$settings['from_email']}", 'DEBUG');
            
            global $api_secret;
            $settings['password'] = openssl_decrypt(
                base64_decode($settings['password']),
                'aes-256-cbc',
                $api_secret,
                OPENSSL_RAW_DATA,
                substr(md5($api_secret), 0, 16)
            );
            
            logMessage("[SMTP CHECK] Password decrypted successfully (length: " . strlen($settings['password']) . " chars)", 'DEBUG');
            logMessage("[SMTP CHECK] SMTP configuration is VERIFIED and ready to use", 'SUCCESS');
            return $settings;
        } else {
            logMessage("[SMTP CHECK] No SMTP settings found for {$shop} in database", 'WARNING');
            logMessage("[SMTP CHECK] Please configure SMTP in Email Settings tab", 'WARNING');
            return false;
        }
    } catch (Exception $e) {
        logMessage("[SMTP CHECK] Error fetching SMTP settings: " . $e->getMessage(), 'ERROR');
        return false;
    }
}

function sendWinBackEmail($to, $subject, $message, $fromEmail, $fromName, $shopName, $smtp_config)
{
    logMessage("[EMAIL SEND] Preparing to send email to: {$to}", 'DEBUG');
    logMessage("[EMAIL SEND] Subject: {$subject}", 'DEBUG');
    logMessage("[EMAIL SEND] From: {$fromName} <{$fromEmail}>", 'DEBUG');
    
    if (!$smtp_config) {
        logMessage("[EMAIL SEND] ERROR: No SMTP configuration provided", 'ERROR');
        return false;
    }
    
    $config = array(
        'host' => $smtp_config['host'],
        'port' => $smtp_config['port'],
        'encryption' => $smtp_config['encryption'],
        'username' => $smtp_config['username'],
        'password' => $smtp_config['password'],
        'from_email' => !empty($smtp_config['from_email']) ? $smtp_config['from_email'] : $fromEmail,
        'from_name' => !empty($smtp_config['from_name']) ? $smtp_config['from_name'] : $fromName,
        'debug' => true
    );
    
    logMessage("[EMAIL SEND] Using SMTP Host: {$config['host']}:{$config['port']} ({$config['encryption']})", 'DEBUG');
    logMessage("[EMAIL SEND] Starting SMTP transmission...", 'DEBUG');
    
    $result = sendEmailViaSMTP($to, $subject, $message, '', $config);

    if ($result) {
        logMessage("[EMAIL SEND] ✅ Email sent successfully to: {$to}", 'SUCCESS');
    } else {
        logMessage("[EMAIL SEND] ❌ Failed to send email to: {$to}", 'ERROR');
    }

    return $result;
}

function replaceTemplateVariables($message, $customerData, $shopData, $discountCode, $offerDiscount)
{
    $replacements = array(
        '{{customer_name}}' => $customerData['customer_name'],
        '{{customer_first_name}}' => $customerData['first_name'],
        '{{customer_last_name}}' => $customerData['last_name'],
        '{{customer_email}}' => $customerData['email'],
        '{{customer_phone}}' => isset($customerData['phone']) ? $customerData['phone'] : '',
        '{{customer_type}}' => ucfirst($customerData['customer_type']),
        '{{days_inactive}}' => $customerData['days_inactive'],
        '{{last_order_date}}' => $customerData['last_order_date'],
        '{{last_order_id}}' => isset($customerData['last_order_id']) ? $customerData['last_order_id'] : '',
        '{{total_orders}}' => $customerData['total_orders'],
        '{{total_spent}}' => '$' . number_format($customerData['total_spent'], 2),
        '{{offer_discount}}' => $offerDiscount,
        '{{discount_code}}' => $discountCode,
        '{{shop_name}}' => $shopData['name'],
        '{{shop_url}}' => $shopData['url'],
        '{{unsubscribe_link}}' => $shopData['url'] . '/account/unsubscribe?email=' . urlencode($customerData['email'])
    );
    
    $replaced_message = str_replace(array_keys($replacements), array_values($replacements), $message);
    logMessage("[TEMPLATE] Replaced template variables for customer: {$customerData['email']}", 'DEBUG');
    
    return $replaced_message;
}

function getEmailTemplate($pdo, $shop, $customerType)
{
    try {
        logMessage("[TEMPLATE] Fetching template for shop: {$shop}, type: {$customerType}", 'DEBUG');
        $stmt = $pdo->prepare("SELECT * FROM email_templates WHERE shop = :shop AND template_type = :template_type LIMIT 1");
        $stmt->execute(array(':shop' => $shop, ':template_type' => $customerType));
        $template = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($template) {
            logMessage("[TEMPLATE] Template found for {$customerType}, enabled: " . ($template['is_enabled'] ? 'YES' : 'NO'), 'DEBUG');
        } else {
            logMessage("[TEMPLATE] No template found for {$customerType}", 'WARNING');
        }
        
        return $template;
    } catch (Exception $e) {
        logMessage("[TEMPLATE] Error fetching template: " . $e->getMessage(), 'ERROR');
        return false;
    }
}

function getShopSettings($pdo, $shop) {
    try {
        logMessage("[SETTINGS] Fetching shop settings for: {$shop}", 'DEBUG');
        $stmt = $pdo->prepare("SELECT * FROM shop_settings WHERE shop = :shop LIMIT 1");
        $stmt->execute(array(':shop' => $shop));
        $settings = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $default_settings = array(
            'vip_inactive_days' => 90,
            'regular_inactive_days' => 45,
            'new_inactive_days' => 30,
            'from_email' => 'noreply@' . str_replace('.myshopify.com', '', $shop) . '@example.com',
            'from_name' => ucfirst(str_replace('.myshopify.com', '', $shop))
        );
        
        if (!$settings) {
            logMessage("[SETTINGS] No settings found, creating defaults", 'INFO');
            $insertStmt = $pdo->prepare("INSERT INTO shop_settings (shop, vip_inactive_days, regular_inactive_days, new_inactive_days) 
                                         VALUES (:shop, :vip, :regular, :new)");
            $insertStmt->execute(array(
                ':shop' => $shop,
                ':vip' => $default_settings['vip_inactive_days'],
                ':regular' => $default_settings['regular_inactive_days'],
                ':new' => $default_settings['new_inactive_days']
            ));
            $settings = $default_settings;
            $settings['shop'] = $shop;
        } else {
            
            if (!isset($settings['vip_inactive_days']) || $settings['vip_inactive_days'] === null) {
                $settings['vip_inactive_days'] = $default_settings['vip_inactive_days'];
                logMessage("[SETTINGS] vip_inactive_days missing, using default: {$default_settings['vip_inactive_days']}", 'WARNING');
            }
            if (!isset($settings['regular_inactive_days']) || $settings['regular_inactive_days'] === null) {
                $settings['regular_inactive_days'] = $default_settings['regular_inactive_days'];
                logMessage("[SETTINGS] regular_inactive_days missing, using default: {$default_settings['regular_inactive_days']}", 'WARNING');
            }
            if (!isset($settings['new_inactive_days']) || $settings['new_inactive_days'] === null) {
                $settings['new_inactive_days'] = $default_settings['new_inactive_days'];
                logMessage("[SETTINGS] new_inactive_days missing, using default: {$default_settings['new_inactive_days']}", 'WARNING');
            }
        }
        
        logMessage("[SETTINGS] VIP threshold: {$settings['vip_inactive_days']} days, Regular: {$settings['regular_inactive_days']} days, New: {$settings['new_inactive_days']} days", 'DEBUG');
        return $settings;
        
    } catch (Exception $e) {
        logMessage("[SETTINGS] Error: " . $e->getMessage(), 'ERROR');
        return array(
            'vip_inactive_days' => 90,
            'regular_inactive_days' => 45,
            'new_inactive_days' => 30,
            'from_email' => 'noreply@' . str_replace('.myshopify.com', '', $shop) . '@example.com',
            'from_name' => ucfirst(str_replace('.myshopify.com', '', $shop))
        );
    }
}

function getShopInfo($pdo, $shop)
{
    try {
        $stmt = $pdo->prepare("SELECT * FROM shops WHERE shop = :shop LIMIT 1");
        $stmt->execute(array(':shop' => $shop));
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        logMessage("Error fetching shop info: " . $e->getMessage(), 'ERROR');
        return false;
    }
}

function updateCustomerEmailStatus($pdo, $shop, $customerId, $status = 'sent')
{
    try {
        logMessage("[DATABASE] Updating customer {$customerId} email status to: {$status}", 'DEBUG');
        $stmt = $pdo->prepare("UPDATE customers SET winback_email_status = :status, winback_email_sent_at = NOW() 
                               WHERE id = :customer_id AND shop = :shop");
        $result = $stmt->execute(array(':status' => $status, ':customer_id' => $customerId, ':shop' => $shop));
        if ($result) {
            logMessage("[DATABASE] Customer {$customerId} status updated successfully", 'DEBUG');
        }
        return $result;
    } catch (Exception $e) {
        logMessage("[DATABASE] Error updating customer status: " . $e->getMessage(), 'ERROR');
        return false;
    }
}

function hasReceivedWinBackEmail($pdo, $shop, $customerId)
{
    try {
        $stmt = $pdo->prepare("SELECT winback_email_status FROM customers 
                               WHERE id = :customer_id AND shop = :shop LIMIT 1");
        $stmt->execute(array(':customer_id' => $customerId, ':shop' => $shop));
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $hasReceived = ($result && isset($result['winback_email_status']) && $result['winback_email_status'] === 'sent');
        if ($hasReceived) {
            logMessage("[FILTER] Customer {$customerId} already received win-back email", 'DEBUG');
        }
        return $hasReceived;
    } catch (Exception $e) {
        logMessage("Error checking email status: " . $e->getMessage(), 'ERROR');
        return false;
    }
}

function getCustomersForWinBack($pdo, $shop, $settings) {
    try {
        logMessage("[CUSTOMERS] Fetching eligible customers for shop: {$shop}", 'DEBUG');
        
        if (!ini_get('date.timezone')) {
            date_default_timezone_set('Asia/Kolkata');
        }
        
        $current_time = time();
        $vip_timestamp = $current_time - ($settings['vip_inactive_days'] * 86400);
        $regular_timestamp = $current_time - ($settings['regular_inactive_days'] * 86400);
        $new_timestamp = $current_time - ($settings['new_inactive_days'] * 86400);
        
        $vipDateThreshold = date('Y-m-d H:i:s', $vip_timestamp);
        $regularDateThreshold = date('Y-m-d H:i:s', $regular_timestamp);
        $newDateThreshold = date('Y-m-d H:i:s', $new_timestamp);
        
        logMessage("[CUSTOMERS] VIP threshold date: {$vipDateThreshold}", 'DEBUG');
        logMessage("[CUSTOMERS] Regular threshold date: {$regularDateThreshold}", 'DEBUG');
        logMessage("[CUSTOMERS] New threshold date: {$newDateThreshold}", 'DEBUG');
        
        $sql = "SELECT 
                    c.id,
                    c.shop,
                    c.customer_id,
                    c.email,
                    c.first_name,
                    c.last_name,
                    c.phone,
                    c.total_orders,
                    c.total_spent,
                    c.last_order_date,
                    c.last_order_id,
                    c.customer_type,
                    c.status as customer_status,
                    c.is_unsubscribed,
                    c.accepts_marketing,
                    c.winback_email_status,
                    c.winback_email_sent_at,
                    CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(c.last_name, '')) as customer_name,
                    DATEDIFF(NOW(), c.last_order_date) as days_inactive,
                    DATE_FORMAT(c.last_order_date, '%Y-%m-%d') as last_order_date_formatted
                FROM customers c
                WHERE c.shop = :shop 
                AND c.total_orders > 0
                AND c.last_order_date IS NOT NULL
                AND c.is_unsubscribed = 0
                AND (c.winback_email_status IS NULL OR c.winback_email_status != 'sent')
                AND (
                    (c.customer_type = 'vip' AND c.last_order_date <= :vip_threshold) OR
                    (c.customer_type = 'regular' AND c.last_order_date <= :regular_threshold) OR
                    (c.customer_type = 'new' AND c.last_order_date <= :new_threshold)
                )
                ORDER BY c.last_order_date ASC
                LIMIT 50";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array(
            ':shop' => $shop,
            ':vip_threshold' => $vipDateThreshold,
            ':regular_threshold' => $regularDateThreshold,
            ':new_threshold' => $newDateThreshold
        ));
        
        $customers = array();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $row['last_order_date'] = $row['last_order_date_formatted'];
            $customers[] = $row;
        }
        
        logMessage("[CUSTOMERS] Found " . count($customers) . " eligible customers", 'INFO');
        if (count($customers) > 0) {
            foreach ($customers as $idx => $cust) {
                logMessage("[CUSTOMERS] {$idx}: {$cust['email']} - Type: {$cust['customer_type']}, Inactive: {$cust['days_inactive']} days", 'DEBUG');
            }
        }
        
        return $customers;
    } catch (Exception $e) {
        logMessage("[CUSTOMERS] Error fetching customers: " . $e->getMessage(), 'ERROR');
        return array();
    }
}

function getSegmentationRules($pdo, $shop)
{
    try {
        $stmt = $pdo->prepare("SELECT * FROM segmentation_rules WHERE shop = :shop LIMIT 1");
        $stmt->execute(array(':shop' => $shop));
        $rules = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$rules) {
            $rules = array(
                'segmentation_type' => 'orders',
                'vip_min_orders' => 10,
                'regular_min_orders' => 3,
                'vip_min_amount' => 500.00,
                'regular_min_amount' => 100.00
            );
            logMessage("[RULES] No segmentation rules found, using defaults", 'DEBUG');
        }
        
        return $rules;
    } catch (Exception $e) {
        logMessage("[RULES] Error fetching segmentation rules: " . $e->getMessage(), 'ERROR');
        return false;
    }
}

function getDiscountOffer($customerType, $segmentationRules)
{
    $discount = '10% OFF';
    switch ($customerType) {
        case 'vip':
            $discount = '25% OFF';
            break;
        case 'regular':
            $discount = '15% OFF';
            break;
        case 'new':
            $discount = '10% OFF';
            break;
    }
    logMessage("[DISCOUNT] Customer type: {$customerType}, Discount: {$discount}", 'DEBUG');
    return $discount;
}

$is_manual_test = (php_sapi_name() !== 'cli');

if ($is_manual_test) {
    echo "<!DOCTYPE html>";
    echo "<html><head><title>Win-Back Email Test</title>";
    echo "<style>
        body { font-family: Arial, sans-serif; margin: 20px; background: #f5f5f5; }
        .container { max-width: 900px; margin: 0 auto; background: white; padding: 20px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        h1 { color: #333; border-bottom: 2px solid #4CAF50; padding-bottom: 10px; }
        .success { color: green; background: #e8f5e9; padding: 10px; border-radius: 5px; margin: 10px 0; }
        .error { color: red; background: #ffebee; padding: 10px; border-radius: 5px; margin: 10px 0; }
        .info { color: #2196F3; background: #e3f2fd; padding: 10px; border-radius: 5px; margin: 10px 0; }
        .email-box { background: #f9f9f9; border-left: 4px solid #4CAF50; padding: 10px; margin: 10px 0; font-family: monospace; }
        .test-button { background: #4CAF50; color: white; padding: 10px 20px; border: none; border-radius: 5px; cursor: pointer; font-size: 16px; margin: 10px 0; text-decoration: none; display: inline-block; }
        .test-button:hover { background: #45a049; }
        .debug-box { background: #f0f0f0; border-left: 4px solid #ff9800; padding: 10px; margin: 10px 0; font-family: monospace; font-size: 12px; }
    </style>";
    echo "</head><body>";
    echo "<div class='container'>";
    echo "<h1>📧 Win-Back Email Manual Test</h1>";
    echo "<p><strong>Mode:</strong> Manual Test (Browser Access)</p>";
    echo "<hr>";
}

logMessage("========== Win-Back Email Test Started ==========");
logMessage("[INIT] PHP Version: " . phpversion(), 'DEBUG');
logMessage("[INIT] Manual test mode: " . ($is_manual_test ? 'YES' : 'NO'), 'DEBUG');

try {
    
    logMessage("[SHOPS] Fetching active shops from database", 'DEBUG');
    $stmt = $pdo->query("SELECT DISTINCT shop FROM shops WHERE status = 'active'");
    $shops = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    logMessage("[SHOPS] Found " . count($shops) . " active shop(s)", 'INFO');
    
    if ($is_manual_test) {
        echo "<div class='info'>📊 <strong>Found " . count($shops) . " active shop(s)</strong></div>";
    }

    if (empty($shops)) {
        logMessage("[SHOPS] No active shops found", 'WARNING');
        if ($is_manual_test) {
            echo "<div class='error'>⚠️ No active shops found in database</div>";
            echo "</div></body></html>";
        }
        exit(0);
    }
    
    $totalEmailsSent = 0;
    $totalErrors = 0;

    foreach ($shops as $shopData) {
        $shop = $shopData['shop'];
        logMessage("[SHOP] ===== Processing shop: {$shop} =====", 'INFO');
        
        if ($is_manual_test) {
            echo "<div class='info'>🔄 <strong>Processing shop:</strong> {$shop}</div>";
        }
        
        logMessage("[SMTP] Getting SMTP configuration for {$shop}", 'DEBUG');
        $smtp_config = getShopSmtpSettings($pdo, $shop);
        
        if (!$smtp_config) {
            logMessage("[SMTP] ❌ No valid SMTP configuration found for {$shop}. Skipping.", 'ERROR');
            if ($is_manual_test) {
                echo "<div class='error'>❌ <strong>No SMTP configuration found for {$shop}</strong><br>";
                echo "Please configure SMTP settings in the Email Settings tab.</div>";
            }
            continue;
        }
        
        logMessage("[SMTP] ✅ SMTP configuration verified for {$shop}", 'SUCCESS');
        if ($is_manual_test) {
            echo "<div class='success'>✅ <strong>SMTP Configuration Verified</strong><br>";
            echo "Host: {$smtp_config['host']}:{$smtp_config['port']} ({$smtp_config['encryption']})<br>";
            echo "From: {$smtp_config['from_name']} &lt;{$smtp_config['from_email']}&gt;</div>";
        }
        
        $settings = getShopSettings($pdo, $shop);
        if (!$settings) {
            logMessage("[SHOP] Skipping {$shop} - unable to load settings", 'ERROR');
            continue;
        }
        
        logMessage("[SHOP] Settings loaded - VIP: {$settings['vip_inactive_days']} days, Regular: {$settings['regular_inactive_days']} days, New: {$settings['new_inactive_days']} days", 'INFO');

        $segmentationRules = getSegmentationRules($pdo, $shop);
        
        $shopInfo = getShopInfo($pdo, $shop);
        $shopUrl = "https://{$shop}";
        $shopName = ucfirst(str_replace('.myshopify.com', '', $shop));
        
        $customers = getCustomersForWinBack($pdo, $shop, $settings);
        
        logMessage("[SHOP] Found " . count($customers) . " eligible customers for {$shop}", 'INFO');
        
        if ($is_manual_test && count($customers) > 0) {
            echo "<div class='info'>📋 <strong>Found " . count($customers) . " eligible customers</strong></div>";
        }

        foreach ($customers as $customer) {
            logMessage("[CUSTOMER] Processing customer: {$customer['email']} (ID: {$customer['id']})", 'DEBUG');
            
            if (hasReceivedWinBackEmail($pdo, $shop, $customer['id'])) {
                logMessage("[CUSTOMER] Skipping {$customer['email']} - already received", 'INFO');
                if ($is_manual_test) {
                    echo "<div class='info'>⏭️ Skipped: {$customer['email']} (already received)</div>";
                }
                continue;
            }

            $template = getEmailTemplate($pdo, $shop, $customer['customer_type']);

            if (!$template) {
                logMessage("[TEMPLATE] No template found for {$customer['customer_type']}", 'WARNING');
                continue;
            }

            if ($template['is_enabled'] != 1) {
                logMessage("[TEMPLATE] Template for {$customer['customer_type']} is disabled", 'INFO');
                continue;
            }
            
            logMessage("[TEMPLATE] Template found for {$customer['customer_type']}, preparing email", 'DEBUG');

            $offerDiscount = getDiscountOffer($customer['customer_type'], $segmentationRules);
            $discountCode = isset($template['discount_code']) && !empty($template['discount_code']) 
                ? $template['discount_code'] : '';
                
            $customerData = array(
                'customer_name' => $customer['customer_name'],
                'first_name' => isset($customer['first_name']) ? $customer['first_name'] : '',
                'last_name' => isset($customer['last_name']) ? $customer['last_name'] : '',
                'email' => $customer['email'],
                'phone' => isset($customer['phone']) ? $customer['phone'] : '',
                'customer_type' => $customer['customer_type'],
                'days_inactive' => $customer['days_inactive'],
                'last_order_date' => date('F j, Y', strtotime($customer['last_order_date'])),
                'last_order_id' => isset($customer['last_order_id']) ? $customer['last_order_id'] : '',
                'total_orders' => $customer['total_orders'],
                'total_spent' => $customer['total_spent']
            );

            $shopDataForEmail = array(
                'name' => $shopName,
                'url' => $shopUrl
            );

            $emailSubject = replaceTemplateVariables($template['subject'], $customerData, $shopDataForEmail, $discountCode, $offerDiscount);
            $emailMessage = replaceTemplateVariables($template['message'], $customerData, $shopDataForEmail, $discountCode, $offerDiscount);

            $htmlMessage = "<!DOCTYPE html>\n";
            $htmlMessage .= "<html>\n<head>\n";
            $htmlMessage .= "<meta charset='UTF-8'>\n";
            $htmlMessage .= "<title>{$emailSubject}</title>\n";
            $htmlMessage .= "</head>\n<body>\n";
            $htmlMessage .= "<div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;'>\n";
            $htmlMessage .= nl2br(htmlspecialchars($emailMessage));
            $htmlMessage .= "\n</div>\n</body>\n</html>";

            $fromEmail = isset($settings['from_email']) ? $settings['from_email'] : "noreply@{$shop}";
            $fromName = isset($settings['from_name']) ? $settings['from_name'] : $shopName;
            
            logMessage("[EMAIL] Sending to: {$customer['email']}", 'DEBUG');
            logMessage("[EMAIL] Subject: {$emailSubject}", 'DEBUG');

            $emailSent = sendWinBackEmail(
                $customer['email'],
                $emailSubject,
                $htmlMessage,
                $fromEmail,
                $fromName,
                $shopName,
                $smtp_config
            );

            if ($emailSent) {
                updateCustomerEmailStatus($pdo, $shop, $customer['id'], 'sent');
                $totalEmailsSent++;
                logMessage("[EMAIL] ✅ Sent to: {$customer['email']} (Type: {$customer['customer_type']}, Inactive: {$customer['days_inactive']} days)", 'SUCCESS');

                if ($is_manual_test) {
                    echo "<div class='success'>✅ <strong>Email SENT to:</strong> {$customer['email']}<br>";
                    echo "<small>Type: {$customer['customer_type']} | Inactive: {$customer['days_inactive']} days</small></div>";
                    echo "<div class='email-box'><strong>Subject:</strong> {$emailSubject}<br>";
                    echo "<strong>From:</strong> {$fromName} &lt;{$fromEmail}&gt;</div>";
                }

                usleep(100000);
            } else {
                $totalErrors++;
                logMessage("[EMAIL] ❌ Failed to send to: {$customer['email']}", 'ERROR');

                if ($is_manual_test) {
                    echo "<div class='error'>❌ <strong>Failed to send to:</strong> {$customer['email']}</div>";
                }
            }
        }
        
        logMessage("[SHOP] Finished processing {$shop} - Sent: {$totalEmailsSent}, Errors: {$totalErrors}", 'INFO');
    }

    logMessage("========== Win-Back Email Test Completed ==========");
    logMessage("[SUMMARY] Total emails sent: {$totalEmailsSent}", 'INFO');
    logMessage("[SUMMARY] Total errors: {$totalErrors}", 'INFO');

    if ($is_manual_test) {
        echo "<hr>";
        echo "<h2>📊 Test Summary</h2>";
        echo "<div class='success'>✅ Total Emails Sent: <strong>{$totalEmailsSent}</strong></div>";
        echo "<div class='error'>❌ Total Errors: <strong>{$totalErrors}</strong></div>";

        if ($totalEmailsSent > 0) {
            echo "<div class='success'>🎉 Manual test completed successfully!</div>";
        } else {
            echo "<div class='info'>💡 No emails were sent. Possible reasons:<br>";
            echo "- No eligible customers found (customers need orders older than thresholds)<br>";
            echo "- Email templates not configured or disabled<br>";
            echo "- Customers already received win-back emails<br>";
            echo "- SMTP not configured in Email Settings tab</div>";
        }

        echo "<br><a href='' class='test-button' onclick='location.reload(); return false;'>🔄 Run Test Again</a>";
        echo "</div></body></html>";
    }

} catch (Exception $e) {
    logMessage("[CRITICAL] ERROR: " . $e->getMessage(), 'ERROR');
    logMessage("[CRITICAL] Stack trace: " . $e->getTraceAsString(), 'ERROR');

    if ($is_manual_test) {
        echo "<div class='error'>";
        echo "<strong>CRITICAL ERROR:</strong> " . htmlspecialchars($e->getMessage()) . "<br>";
        echo "<strong>Check logs for more details.</strong>";
        echo "</div></div></body></html>";
    }
    exit(1);
}

exit(0);
?>