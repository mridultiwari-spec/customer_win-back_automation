<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../app_config.php';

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

$pdo = getDatabaseConnection();

function logMessage($message, $type = 'INFO') {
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
function sendWinBackEmail($to, $subject, $message, $fromEmail, $fromName, $shopName) {
    $headers = "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "From: {$fromName} <{$fromEmail}>\r\n";
    $headers .= "Reply-To: {$fromEmail}\r\n";
    $headers .= "X-Mailer: PHP/" . phpversion();
    
    $result = mail($to, $subject, $message, $headers);
    
    if ($result) {
        logMessage("Email sent successfully to: {$to}", 'SUCCESS');
    } else {
        logMessage("Failed to send email to: {$to}", 'ERROR');
    }
    
    return $result;
}

function replaceTemplateVariables($message, $customerData, $shopData, $discountCode, $offerDiscount) {
    $replacements = array(
        '{{customer_name}}' => $customerData['customer_name'],
        '{{customer_email}}' => $customerData['email'],
        '{{customer_type}}' => ucfirst($customerData['customer_type']),
        '{{days_inactive}}' => $customerData['days_inactive'],
        '{{last_order_date}}' => $customerData['last_order_date'],
        '{{total_orders}}' => $customerData['total_orders'],
        '{{total_spent}}' => '$' . number_format($customerData['total_spent'], 2),
        '{{offer_discount}}' => $offerDiscount,
        '{{discount_code}}' => $discountCode,
        '{{shop_name}}' => $shopData['name'],
        '{{shop_url}}' => $shopData['url'],
        '{{unsubscribe_link}}' => $shopData['url'] . '/account/unsubscribe?email=' . urlencode($customerData['email'])
    );
    
    return str_replace(array_keys($replacements), array_values($replacements), $message);
}
function getEmailTemplate($pdo, $shop, $customerType) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM email_templates WHERE shop = :shop AND template_type = :template_type LIMIT 1");
        $stmt->execute(array(':shop' => $shop, ':template_type' => $customerType));
        $template = $stmt->fetch(PDO::FETCH_ASSOC);
        
        return $template;
    } catch (Exception $e) {
        logMessage("Error fetching template for {$customerType}: " . $e->getMessage(), 'ERROR');
        return false;
    }
}
function getShopSettings($pdo, $shop) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM shop_settings WHERE shop = :shop LIMIT 1");
        $stmt->execute(array(':shop' => $shop));
        $settings = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$settings) {
            $settings = array(
                'vip_days' => 90,
                'regular_days' => 45,
                'new_days' => 30,
                'from_email' => 'noreply@' . parse_url($shop, PHP_URL_HOST),
                'from_name' => ucfirst(str_replace('.myshopify.com', '', $shop))
            );
        }
        
        return $settings;
    } catch (Exception $e) {
        logMessage("Error fetching settings for {$shop}: " . $e->getMessage(), 'ERROR');
        return false;
    }
}
function getShopInfo($pdo, $shop) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM shops WHERE shop = :shop LIMIT 1");
        $stmt->execute(array(':shop' => $shop));
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        logMessage("Error fetching shop info: " . $e->getMessage(), 'ERROR');
        return false;
    }
}
function updateCustomerEmailStatus($pdo, $shop, $customerId, $status = 'sent') {
    try {
        $stmt = $pdo->prepare("UPDATE customers SET winback_email_status = :status, winback_email_sent_at = NOW() 
                               WHERE id = :customer_id AND shop = :shop");
        return $stmt->execute(array(':status' => $status, ':customer_id' => $customerId, ':shop' => $shop));
    } catch (Exception $e) {
        logMessage("Error updating customer status: " . $e->getMessage(), 'ERROR');
        return false;
    }
}
function hasReceivedWinBackEmail($pdo, $shop, $customerId) {
    try {
        $stmt = $pdo->prepare("SELECT winback_email_status FROM customers 
                               WHERE id = :customer_id AND shop = :shop LIMIT 1");
        $stmt->execute(array(':customer_id' => $customerId, ':shop' => $shop));
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        return ($result && isset($result['winback_email_status']) && $result['winback_email_status'] === 'sent');
    } catch (Exception $e) {
        logMessage("Error checking email status: " . $e->getMessage(), 'ERROR');
        return true;
    }
}
function getCustomersForWinBack($pdo, $shop, $settings) {
    try {
        $vipDateThreshold = date('Y-m-d H:i:s', strtotime("-{$settings['vip_days']} days"));
        $regularDateThreshold = date('Y-m-d H:i:s', strtotime("-{$settings['regular_days']} days"));
        $newDateThreshold = date('Y-m-d H:i:s', strtotime("-{$settings['new_days']} days"));
        
        $sql = "SELECT 
                    c.*,
                    CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(c.last_name, '')) as customer_name,
                    DATEDIFF(NOW(), c.last_order_date) as days_inactive,
                    DATE_FORMAT(c.last_order_date, '%Y-%m-%d') as last_order_date_formatted
                FROM customers c
                WHERE c.shop = :shop 
                AND c.status = 'active'
                AND c.total_orders > 0
                AND c.last_order_date IS NOT NULL
                AND (c.winback_email_status IS NULL OR c.winback_email_status != 'sent')
                AND (
                    (c.customer_type = 'vip' AND c.last_order_date <= :vip_threshold) OR
                    (c.customer_type = 'regular' AND c.last_order_date <= :regular_threshold) OR
                    (c.customer_type = 'new' AND c.last_order_date <= :new_threshold)
                )
                ORDER BY c.last_order_date ASC";
        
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
        
        return $customers;
    } catch (Exception $e) {
        logMessage("Error fetching customers for {$shop}: " . $e->getMessage(), 'ERROR');
        return array();
    }
}

function getSegmentationRules($pdo, $shop) {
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
        }
        
        return $rules;
    } catch (Exception $e) {
        logMessage("Error fetching segmentation rules: " . $e->getMessage(), 'ERROR');
        return false;
    }
}

function getDiscountOffer($customerType, $segmentationRules) {
    switch ($customerType) {
        case 'vip':
            return '25% OFF'; 
        case 'regular':
            return '15% OFF';
        case 'new':
            return '10% OFF';
        default:
            return '10% OFF';
    }
}

logMessage("========== Win-Back Email Cron Job Started ==========");

try {
    $stmt = $pdo->query("SELECT DISTINCT shop FROM shops WHERE status = 'active'");
    $shops = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (empty($shops)) {
        logMessage("No active shops found", 'WARNING');
        exit(0);
    }
    
    $totalEmailsSent = 0;
    $totalErrors = 0;
    
    foreach ($shops as $shopData) {
        $shop = $shopData['shop'];
        logMessage("Processing shop: {$shop}");
        
        $settings = getShopSettings($pdo, $shop);
        if (!$settings) {
            logMessage("Skipping {$shop} - unable to load settings", 'ERROR');
            continue;
        }
        
        $segmentationRules = getSegmentationRules($pdo, $shop);
        
        $shopInfo = getShopInfo($pdo, $shop);
        $shopUrl = "https://{$shop}";
        $shopName = ucfirst(str_replace('.myshopify.com', '', $shop));
        
        $customers = getCustomersForWinBack($pdo, $shop, $settings);
        
        logMessage("Found " . count($customers) . " customers eligible for win-back emails for {$shop}");
        
        foreach ($customers as $customer) {
            if (hasReceivedWinBackEmail($pdo, $shop, $customer['id'])) {
                logMessage("Skipping customer {$customer['email']} - already received win-back email", 'INFO');
                continue;
            }
            
            $template = getEmailTemplate($pdo, $shop, $customer['customer_type']);
            
            if (!$template) {
                logMessage("No template found for {$customer['customer_type']} in shop {$shop}", 'WARNING');
                continue;
            }
            
            if ($template['is_enabled'] != 1) {
                logMessage("Template for {$customer['customer_type']} is disabled for shop {$shop}", 'INFO');
                continue;
            }
            
            $offerDiscount = getDiscountOffer($customer['customer_type'], $segmentationRules);
            $discountCode = isset($template['discount_code']) && !empty($template['discount_code']) 
                          ? $template['discount_code'] 
                          : '';
            $customerData = array(
                'customer_name' => $customer['customer_name'],
                'email' => $customer['email'],
                'customer_type' => $customer['customer_type'],
                'days_inactive' => $customer['days_inactive'],
                'last_order_date' => date('F j, Y', strtotime($customer['last_order_date'])),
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
            
            $emailSent = sendWinBackEmail(
                $customer['email'],
                $emailSubject,
                $htmlMessage,
                $fromEmail,
                $fromName,
                $shopName
            );
            
            if ($emailSent) {
               
                updateCustomerEmailStatus($pdo, $shop, $customer['id'], 'sent');
                $totalEmailsSent++;
                logMessage("Win-back email sent to: {$customer['email']} (Type: {$customer['customer_type']}, Inactive: {$customer['days_inactive']} days)", 'SUCCESS');
                
               
                usleep(100000);
            } else {
                $totalErrors++;
                logMessage("Failed to send email to: {$customer['email']}", 'ERROR');
            }
        }
    }
    
    logMessage("========== Win-Back Email Cron Job Completed ==========");
    logMessage("Total emails sent: {$totalEmailsSent}");
    logMessage("Total errors: {$totalErrors}");
    
} catch (Exception $e) {
    logMessage("CRITICAL ERROR: " . $e->getMessage(), 'ERROR');
    logMessage("Stack trace: " . $e->getTraceAsString(), 'ERROR');
    exit(1);
}

exit(0);
?>