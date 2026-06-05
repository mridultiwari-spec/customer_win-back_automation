<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/app_config.php';
require_once __DIR__ . '/config/session_token_auth.php';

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
    die('Configuration required. Please check app_config.php');
}

session_start();
$shop = isset($_GET['shop']) ? $_GET['shop'] : (isset($_SESSION['shop']) ? $_SESSION['shop'] : '');

$sessionToken = get_bearer_token_php53();
if ($sessionToken) {
    $validatedToken = validate_shopify_session_token_php53($sessionToken, $api_secret, $api_key);
    if (isset($validatedToken['success']) && $validatedToken['success']) {
        $shop = $validatedToken['shop'];
    }
}

if (!$shop) {
    die("Shop missing");
}

$_SESSION['shop'] = $shop;
session_write_close();

$pdo = getDatabaseConnection();
$table = "shops";
$stmt = $pdo->prepare("SELECT shop FROM $table WHERE shop = :shop");
$stmt->execute(array(':shop' => $shop));
$data = $stmt->fetch();

if (!$data) {
    $insertStmt = $pdo->prepare("INSERT INTO $table (shop, install_date, status) VALUES (:shop, :install_date, :status)");
    $insertStmt->execute(array(
        ':shop' => $shop,
        ':install_date' => date('Y-m-d H:i:s'),
        ':status' => 'active'
    ));
}
function areWebhooksRegistered($pdo, $shop)
{
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM shop_webhooks WHERE shop = :shop AND status = 'active'");
        $stmt->execute(array(':shop' => $shop));
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result['count'] >= 5;
    } catch (Exception $e) {
        return false;
    }
}
function registerShopifyWebhook($shop, $access_token, $topic, $address)
{
    $query = array(
        'webhook' => array(
            'topic' => $topic,
            'address' => $address,
            'format' => 'json'
        )
    );

    $data = json_encode($query);
    $url = "https://{$shop}/admin/api/2024-01/webhooks.json";

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        "Content-Type: application/json",
        "X-Shopify-Access-Token: " . $access_token
    ));

    $result = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http_code == 201) {
        $response = json_decode($result, true);
        return array('success' => true, 'webhook_id' => $response['webhook']['id']);
    }

    return array('success' => false, 'error' => "HTTP Code: " . $http_code);
}
if (isset($_GET['bootstrap_token']) && $_GET['bootstrap_token'] == '1') {
    header('Content-Type: application/json');
    try {
        $bootstrapToken = get_bearer_token_php53();
        if (!$bootstrapToken && isset($_GET['id_token'])) {
            $bootstrapToken = $_GET['id_token'];
        }
        if ($bootstrapToken) {
            $bootstrapToken = preg_replace('/\s+/', '', trim($bootstrapToken));
        }
        $validatedBootstrap = validate_shopify_session_token_php53($bootstrapToken, $api_secret, $api_key);
        if (!isset($validatedBootstrap['success']) || !$validatedBootstrap['success']) {
            http_response_code(401);
            echo json_encode(array('success' => false, 'message' => isset($validatedBootstrap['error']) ? $validatedBootstrap['error'] : 'Missing session token'));
            exit;
        }

        $shop = $validatedBootstrap['shop'];
        $_SESSION['shop'] = $shop;

        $tokenState = get_valid_shop_access_token_php53($pdo, $table, $shop, $api_key, $api_secret, $bootstrapToken);
        if (!isset($tokenState['success']) || !$tokenState['success']) {
            http_response_code(500);
            echo json_encode(array(
                'success' => false,
                'message' => isset($tokenState['error']) ? $tokenState['error'] : 'Unable to bootstrap shop token',
                'shop' => $shop
            ));
            exit;
        }

        echo json_encode(array('success' => true, 'source' => isset($tokenState['source']) ? $tokenState['source'] : 'bootstrap'));
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(array(
            'success' => false,
            'message' => 'Bootstrap exception',
            'error' => $e->getMessage()
        ));
    }
    exit;
}
try {
    if (!areWebhooksRegistered($pdo, $shop)) {

        $webhookSessionToken = get_bearer_token_php53();
        $tokenResult = get_valid_shop_access_token_php53(
            $pdo,
            'shops',
            $shop,
            $api_key,
            $api_secret,
            $webhookSessionToken,
            false
        );

        if ($tokenResult['success']) {
            $access_token = $tokenResult['access_token'];
            $webhook_base_url = rtrim($app_url, '/');

            $webhooks = array(
                'orders/create' => $webhook_base_url . '/webhooks/orders_create.php',
                'customers/create' => $webhook_base_url . '/webhooks/customers_create.php',
                'customers/update' => $webhook_base_url . '/webhooks/customers_update.php',
                //'orders/update' => $webhook_base_url . '/webhooks/orders_update.php',
                'orders/cancelled' => $webhook_base_url . '/webhooks/orders_cancelled.php'
            );

            foreach ($webhooks as $topic => $address) {

                $stmt = $pdo->prepare("SELECT id FROM shop_webhooks WHERE shop = :shop AND topic = :topic AND status = 'active'");
                $stmt->execute(array(':shop' => $shop, ':topic' => $topic));

                if (!$stmt->fetch()) {

                    $result = registerShopifyWebhook($shop, $access_token, $topic, $address);

                    if ($result['success']) {

                        $stmt = $pdo->prepare("INSERT INTO shop_webhooks (shop, topic, webhook_id, address, status, registered_at) 
                                               VALUES (:shop, :topic, :webhook_id, :address, 'active', NOW())");
                        $stmt->execute(array(
                            ':shop' => $shop,
                            ':topic' => $topic,
                            ':webhook_id' => $result['webhook_id'],
                            ':address' => $address
                        ));
                        error_log("Webhook registered: {$topic} for {$shop}");
                    } else {
                        error_log("Failed to register webhook {$topic} for {$shop}: " . $result['error']);
                    }
                }
            }
        }
    }
} catch (Exception $e) {
    error_log("Webhook registration error: " . $e->getMessage());
}
$totalCustomers = 0;
$vipCount = 0;
$regularCount = 0;
$newCount = 0;

try {
    $tableCheck = $pdo->query("SHOW TABLES LIKE 'customers'");
    if ($tableCheck->rowCount() > 0) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM customers WHERE shop = ?");
        $stmt->execute(array($shop));
        $totalCustomers = $stmt->fetchColumn();

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM customers WHERE shop = ? AND customer_type = 'vip'");
        $stmt->execute(array($shop));
        $vipCount = $stmt->fetchColumn();

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM customers WHERE shop = ? AND customer_type = 'regular'");
        $stmt->execute(array($shop));
        $regularCount = $stmt->fetchColumn();

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM customers WHERE shop = ? AND customer_type = 'new'");
        $stmt->execute(array($shop));
        $newCount = $stmt->fetchColumn();
    }
} catch (Exception $e) {
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="shopify-api-key" content="<?php echo htmlspecialchars($api_key, ENT_QUOTES, 'UTF-8'); ?>">
    <script src="https://cdn.shopify.com/shopifycloud/app-bridge.js"></script>
    <title>Customer Win-Back Automation</title>
    <link rel="stylesheet" href="<?php echo htmlspecialchars($app_url, ENT_QUOTES, 'UTF-8'); ?>/assets/css/index.css">
</head>

<body>
    <div class="app-header">
        <div class="app-title">Customer Win-Back Automation</div>
        <div class="shop-name"><?php echo htmlspecialchars($shop); ?></div>
    </div>

    <div class="nav-tabs">
        <button class="nav-tab active" data-tab="dashboard">Dashboard</button>
        <button class="nav-tab" data-tab="customers">Customers</button>
        <button class="nav-tab" data-tab="templates">Email Templates</button>
        <button class="nav-tab" data-tab="email-settings">Email Settings</button>
        <button class="nav-tab" data-tab="settings">Settings</button>
    </div>

    <div class="main-content">
        <div id="dashboard" class="section active">
            <div class="section-header">
                <h1 class="section-title">Dashboard</h1>
                <p class="section-description">Campaign performance overview</p>
            </div>

            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-label">Total Customers</div>
                    <div class="stat-number"><?php echo number_format($totalCustomers); ?></div>
                </div>
                <div class="stat-card">
                    <div class="stat-label">VIP</div>
                    <div class="stat-number"><?php echo number_format($vipCount); ?></div>
                </div>
                <div class="stat-card">
                    <div class="stat-label">Regular</div>
                    <div class="stat-number"><?php echo number_format($regularCount); ?></div>
                </div>
                <div class="stat-card">
                    <div class="stat-label">New</div>
                    <div class="stat-number"><?php echo number_format($newCount); ?></div>
                </div>
            </div>
            <div class="info-card">
                <div class="info-card-header">
                    <h3 class="info-card-title">How Win-Back Automation Works</h3>
                    <p class="info-card-description">Automatically re-engage inactive customers with personalized emails
                    </p>
                </div>
                <div class="steps-container">
                    <div class="step-item">
                        <div class="step-number">1</div>
                        <div class="step-content">
                            <h4>Customer Sync</h4>
                            <p>Automatically sync customers from your Shopify store. Customers are categorized as VIP,
                                Regular, or New based on your segmentation rules.</p>
                        </div>
                    </div>
                    <div class="step-item">
                        <div class="step-number">2</div>
                        <div class="step-content">
                            <h4>Track Inactivity</h4>
                            <p>Monitor customer purchase activity. When a customer hasn't made a purchase for the
                                configured number of days, they become eligible for win-back emails.</p>
                        </div>
                    </div>
                    <div class="step-item">
                        <div class="step-number">3</div>
                        <div class="step-content">
                            <h4>Personalized Templates</h4>
                            <p>Create custom email templates for each customer segment. Use dynamic variables like
                                {{customer_name}}, {{discount_code}}, and more.</p>
                        </div>
                    </div>
                    <div class="step-item">
                        <div class="step-number">4</div>
                        <div class="step-content">
                            <h4>Automated Sending</h4>
                            <p>The system checks daily for eligible customers and automatically sends personalized
                                win-back emails using your SMTP configuration.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div id="customers" class="section">
            <div class="section-header">
                <h1 class="section-title">Customers</h1>
                <p class="section-description">View and manage your customer segments</p>
            </div>

            <div class="customer-card">
                <div class="customer-filters">
                    <button class="filter-btn active" data-filter="all">All</button>
                    <button class="filter-btn" data-filter="vip">VIP</button>
                    <button class="filter-btn" data-filter="regular">Regular</button>
                    <button class="filter-btn" data-filter="new">New</button>
                </div>
                <div id="customerTable">
                    <?php if ($totalCustomers == 0): ?>
                        <div class="empty-state">
                            <p>Click "Start Sync" to load your customers</p>
                            <button class="btn-primary" id="startSync" style="margin-top: 16px;">Start Customer
                                Sync</button>
                        </div>
                    <?php else: ?>
                        <div style="text-align: center; padding: 40px;">Loading customers...</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div id="templates" class="section">
            <div class="section-header">
                <h1 class="section-title">Email Templates</h1>
                <p class="section-description">Customize your win-back emails for different customer segments</p>
            </div>

            <div class="template-container" style="display: grid; grid-template-columns: 1fr 300px; gap: 24px;">
                <div class="customer-card">
                    <div style="padding: 20px;">
                        <div id="templateMessage"
                            style="display: none; margin-bottom: 20px; padding: 12px; border-radius: 6px;"></div>
                        <div
                            style="margin-bottom: 24px; display: flex; gap: 12px; align-items: center; justify-content: space-between; flex-wrap: wrap;">
                            <div style="display: flex; gap: 12px;">
                                <button class="template-type-btn active" data-template-type="vip"
                                    style="padding: 8px 20px; background: #5c6ac4; color: white; border: none; border-radius: 6px; cursor: pointer;">
                                    VIP Template</button>
                                <button class="template-type-btn" data-template-type="regular"
                                    style="padding: 8px 20px; background: white; color: #202223; border: 1px solid #c9cccf; border-radius: 6px; cursor: pointer;">
                                    Regular Template</button>
                                <button class="template-type-btn" data-template-type="new"
                                    style="padding: 8px 20px; background: white; color: #202223; border: 1px solid #c9cccf; border-radius: 6px; cursor: pointer;">
                                    New Template</button>
                            </div>
                            <div class="template-status" style="display: flex; align-items: center; gap: 12px;">
                                <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                    <input type="checkbox" id="templateEnabled"
                                        style="width: 18px; height: 18px; cursor: pointer;">
                                    <span style="font-size: 14px; font-weight: 500;">Enable this template</span>
                                </label>
                            </div>
                        </div>
                        <div class="editor-group" style="margin-bottom: 20px;">
                            <label
                                style="display: block; font-size: 13px; font-weight: 500; margin-bottom: 8px;">Subject
                                Line</label>
                            <input type="text" id="templateSubject"
                                style="width: 100%; padding: 10px; border: 1px solid #c9cccf; border-radius: 4px; font-size: 14px;"
                                placeholder="Enter email subject line">
                        </div>

                        <div class="editor-group" style="margin-bottom: 20px;">
                            <label
                                style="display: block; font-size: 13px; font-weight: 500; margin-bottom: 8px;">Discount
                                Code (Optional)</label>
                            <input type="text" id="discountCode"
                                style="width: 100%; padding: 10px; border: 1px solid #c9cccf; border-radius: 4px; font-size: 14px;"
                                placeholder="e.g., WELCOME20, VIP25">
                        </div>

                        <div class="editor-group" style="margin-bottom: 20px;">
                            <label style="display: block; font-size: 13px; font-weight: 500; margin-bottom: 8px;">Email
                                Message</label>
                            <textarea id="templateMessageBody" rows="12"
                                style="width: 100%; padding: 10px; border: 1px solid #c9cccf; border-radius: 4px; font-family: monospace; font-size: 13px; resize: vertical;"
                                placeholder="Write your email message here..."></textarea>
                        </div>

                        <div style="display: flex; gap: 12px; margin-top: 24px;">
                            <button class="btn-primary" id="saveTemplateBtn">Save Template</button>
                            <button class="btn-secondary" id="previewTemplateBtn">Preview Email</button>
                        </div>
                    </div>
                </div>
                <div class="customer-card">
                    <div style="padding: 20px;">
                        <h3 style="font-size: 16px; font-weight: 600; margin-bottom: 16px;">Available Variables</h3>
                        <div style="display: flex; flex-direction: column; gap: 8px;">
                            <p style="font-size: 12px; color: #2c6e9e; margin: 0;">
                                <strong>Tip:</strong> Click on any variable above to insert it at the cursor position
                                in the message field.
                            </p>
                        </div>
                        <div>
                            <p></p>
                        </div>
                        <div style="display: flex; flex-direction: column; gap: 8px;">
                            <div class="variable-item" data-variable="{{customer_name}}"
                                style="padding: 10px; background: #f1f2f4; border-radius: 6px; cursor: pointer; font-family: monospace; font-size: 13px; transition: background 0.2s;">
                                {{customer_name}} - Customer's full name
                            </div>
                            <div class="variable-item" data-variable="{{customer_email}}"
                                style="padding: 10px; background: #f1f2f4; border-radius: 6px; cursor: pointer; font-family: monospace; font-size: 13px;">
                                {{customer_email}} - Customer's email address
                            </div>
                            <div class="variable-item" data-variable="{{customer_type}}"
                                style="padding: 10px; background: #f1f2f4; border-radius: 6px; cursor: pointer; font-family: monospace; font-size: 13px;">
                                {{customer_type}} - Customer segment (VIP/Regular/New)
                            </div>
                            <div class="variable-item" data-variable="{{days_inactive}}"
                                style="padding: 10px; background: #f1f2f4; border-radius: 6px; cursor: pointer; font-family: monospace; font-size: 13px;">
                                {{days_inactive}} - Days since last purchase
                            </div>
                            <div class="variable-item" data-variable="{{last_order_date}}"
                                style="padding: 10px; background: #f1f2f4; border-radius: 6px; cursor: pointer; font-family: monospace; font-size: 13px;">
                                {{last_order_date}} - Date of last order
                            </div>
                            <div class="variable-item" data-variable="{{total_orders}}"
                                style="padding: 10px; background: #f1f2f4; border-radius: 6px; cursor: pointer; font-family: monospace; font-size: 13px;">
                                {{total_orders}} - Total number of orders
                            </div>
                            <div class="variable-item" data-variable="{{total_spent}}"
                                style="padding: 10px; background: #f1f2f4; border-radius: 6px; cursor: pointer; font-family: monospace; font-size: 13px;">
                                {{total_spent}} - Total amount spent
                            </div>
                            <div class="variable-item" data-variable="{{offer_discount}}"
                                style="padding: 10px; background: #f1f2f4; border-radius: 6px; cursor: pointer; font-family: monospace; font-size: 13px;">
                                {{offer_discount}} - Discount percentage for the segment
                            </div>
                            <div class="variable-item" data-variable="{{discount_code}}"
                                style="padding: 10px; background: #f1f2f4; border-radius: 6px; cursor: pointer; font-family: monospace; font-size: 13px;">
                                {{discount_code}} - Your discount code
                            </div>
                            <div class="variable-item" data-variable="{{shop_name}}"
                                style="padding: 10px; background: #f1f2f4; border-radius: 6px; cursor: pointer; font-family: monospace; font-size: 13px;">
                                {{shop_name}} - Your store name
                            </div>
                            <div class="variable-item" data-variable="{{shop_url}}"
                                style="padding: 10px; background: #f1f2f4; border-radius: 6px; cursor: pointer; font-family: monospace; font-size: 13px;">
                                {{shop_url}} - Your store URL
                            </div>
                            <div class="variable-item" data-variable="{{unsubscribe_link}}"
                                style="padding: 10px; background: #f1f2f4; border-radius: 6px; cursor: pointer; font-family: monospace; font-size: 13px;">
                                {{unsubscribe_link}} - Unsubscribe link
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div id="email-settings" class="section">
            <div class="section-header">
                <h1 class="section-title">Email Configuration</h1>
                <p class="section-description">Configure your SMTP settings for sending win-back emails</p>
            </div>

            <div class="customer-card">
                <div style="padding: 20px;">
                    <div id="emailSettingsMessage"
                        style="display: none; margin-bottom: 20px; padding: 12px; border-radius: 6px;"></div>

                    <form id="smtpConfigForm">
                        <div class="editor-group" style="margin-bottom: 20px;">
                            <label style="display: block; font-size: 13px; font-weight: 500; margin-bottom: 8px;">SMTP
                                Host</label>
                            <input type="text" id="smtp_host" name="host"
                                style="width: 100%; padding: 10px; border: 1px solid #c9cccf; border-radius: 4px; font-size: 14px;"
                                placeholder="smtp.gmail.com" value="smtp.gmail.com">
                            <p style="font-size: 11px; color: #5c5f62; margin-top: 5px;">Common: smtp.gmail.com,
                                smtp.office365.com, smtp.sendgrid.net</p>
                        </div>

                        <div class="editor-group" style="margin-bottom: 20px;">
                            <label style="display: block; font-size: 13px; font-weight: 500; margin-bottom: 8px;">SMTP
                                Port</label>
                            <input type="number" id="smtp_port" name="port"
                                style="width: 100%; padding: 10px; border: 1px solid #c9cccf; border-radius: 4px; font-size: 14px;"
                                placeholder="587" value="587">
                            <p style="font-size: 11px; color: #5c5f62; margin-top: 5px;">587 (TLS), 465 (SSL), or 25</p>
                        </div>

                        <div class="editor-group" style="margin-bottom: 20px;">
                            <label
                                style="display: block; font-size: 13px; font-weight: 500; margin-bottom: 8px;">Encryption</label>
                            <select id="smtp_encryption" name="encryption"
                                style="width: 100%; padding: 10px; border: 1px solid #c9cccf; border-radius: 4px; font-size: 14px;">
                                <option value="tls">TLS</option>
                            </select>
                        </div>

                        <div class="editor-group" style="margin-bottom: 20px;">
                            <label style="display: block; font-size: 13px; font-weight: 500; margin-bottom: 8px;">Email
                                Username</label>
                            <input type="email" id="smtp_username" name="username"
                                style="width: 100%; padding: 10px; border: 1px solid #c9cccf; border-radius: 4px; font-size: 14px;"
                                placeholder="your-email@gmail.com">
                        </div>

                        <div class="editor-group" style="margin-bottom: 20px;">
                            <label style="display: block; font-size: 13px; font-weight: 500; margin-bottom: 8px;">Email
                                Password</label>
                            <input type="password" id="smtp_password" name="password"
                                style="width: 100%; padding: 10px; border: 1px solid #c9cccf; border-radius: 4px; font-size: 14px;"
                                placeholder="App password or regular password">
                            <p style="font-size: 11px; color: #5c5f62; margin-top: 5px;">For Gmail, use App Password (16
                                chars without spaces)</p>
                        </div>

                        <div class="editor-group" style="margin-bottom: 20px;">
                            <label style="display: block; font-size: 13px; font-weight: 500; margin-bottom: 8px;">From
                                Email Address</label>
                            <input type="email" id="smtp_from_email" name="from_email"
                                style="width: 100%; padding: 10px; border: 1px solid #c9cccf; border-radius: 4px; font-size: 14px;"
                                placeholder="sender@yourdomain.com">
                        </div>

                        <div class="editor-group" style="margin-bottom: 20px;">
                            <label style="display: block; font-size: 13px; font-weight: 500; margin-bottom: 8px;">From
                                Name</label>
                            <input type="text" id="smtp_from_name" name="from_name"
                                style="width: 100%; padding: 10px; border: 1px solid #c9cccf; border-radius: 4px; font-size: 14px;"
                                placeholder="Your Store Name">
                        </div>

                        <div style="display: flex; gap: 12px; margin-top: 24px;">
                            <button type="button" class="btn-primary" id="testSmtpBtn">Test Connection</button>
                            <button type="button" class="btn-primary" id="saveSmtpBtn" style="background: #2c6e9e;">Save
                                Settings</button>
                            <button type="button" class="btn-secondary" id="testSendEmailBtn">Send Test Email</button>
                        </div>
                    </form>

                    <div
                        style="margin-top: 30px; padding: 16px; background: #fafafb; border-radius: 8px; border: 1px solid #e1e3e5;">
                        <h4 style="margin-bottom: 8px;">📧 Gmail Setup Instructions</h4>
                        <ol style="font-size: 13px; color: #5c5f62; margin: 0; padding-left: 20px;">
                            <li>Enable 2-Factor Authentication on your Gmail account</li>
                            <li>Go to Google Account → Security → App passwords</li>
                            <li>Select "Mail" as the app and "Other" as the device</li>
                            <li>Copy the 16-character password (without spaces)</li>
                            <li>Use your full Gmail address as username</li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>

        <div id="settings" class="section">
            <div class="section-header">
                <h1 class="section-title">Campaign Settings</h1>
                <p class="section-description">Configure when to send win-back emails to different customer segments</p>
            </div>
            <div class="customer-card" style="margin-bottom: 24px;">
                <div style="padding: 20px;">
                    <h3 style="font-size: 16px; font-weight: 600; margin-bottom: 16px;">Customer Segmentation Rules
                    </h3>
                    <p style="font-size: 13px; color: #5c5f62; margin-bottom: 20px;">Define how customers are classified
                        into VIP, Regular, and New segments</p>

                    <div id="segmentationMessage"
                        style="display: none; margin-bottom: 20px; padding: 12px; border-radius: 6px;"></div>
                    <div id="reSyncNotification"
                        style="display: none; margin-bottom: 20px; padding: 15px; border-radius: 6px; background: #eaf4ff; border: 1px solid #2c6e9e;">
                        <div
                            style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
                            <div>
                                <strong style="color: #2c6e9e;">Segmentation Rules Updated!</strong>
                                <p style="margin: 5px 0 0 0; font-size: 13px; color: #5c5f62;">Customer categories need
                                    to be recalculated based on new rules.</p>
                            </div>
                            <button class="btn-primary" id="reSyncBtn" style="background: #2c6e9e;">
                                Re-sync Customers Now
                            </button>
                        </div>
                    </div>
                    <div style="display: flex; gap: 12px; margin-bottom: 24px; border-bottom: 1px solid #e1e3e5;">
                        <button class="segmentation-tab-btn active" data-segmentation-type="orders"
                            style="padding: 10px 20px; background: none; border: none; cursor: pointer; font-size: 14px; font-weight: 500; color: #2c6e9e; border-bottom: 2px solid #2c6e9e;">
                            Based on Number of Orders
                        </button>
                        <button class="segmentation-tab-btn" data-segmentation-type="amount"
                            style="padding: 10px 20px; background: none; border: none; cursor: pointer; font-size: 14px; font-weight: 500; color: #5c5f62; border-bottom: 2px solid transparent;">
                            Based on Total Spent Amount
                        </button>
                    </div>
                    <div id="ordersBasedForm" class="segmentation-form">
                        <div class="setting-row"
                            style="display: flex; justify-content: space-between; align-items: center; padding: 16px 0; border-bottom: 1px solid #e1e3e5;">
                            <div>
                                <h4 style="margin-bottom: 4px;">VIP Customers</h4>
                                <p style="font-size: 12px; color: #5c5f62;">Customers with minimum orders</p>
                            </div>
                            <div class="setting-value">
                                <input type="number" id="vipMinOrders" min="1" max="100" value="0"
                                    style="width: 100px; padding: 6px; border: 1px solid #c9cccf; border-radius: 4px;">
                                <span>+ orders</span>
                            </div>
                        </div>

                        <div class="setting-row"
                            style="display: flex; justify-content: space-between; align-items: center; padding: 16px 0;">
                            <div>
                                <h4 style="margin-bottom: 4px;">Regular Customers</h4>
                                <p style="font-size: 12px; color: #5c5f62;">Customers with minimum orders (VIP threshold
                                    - 1)</p>
                            </div>
                            <div class="setting-value">
                                <input type="number" id="regularMinOrders" min="1" max="99" value="0"
                                    style="width: 100px; padding: 6px; border: 1px solid #c9cccf; border-radius: 4px;">
                                <span>+ orders</span>
                            </div>
                        </div>

                        <div style="margin-top: 24px; text-align: right;">
                            <button class="btn-primary" id="saveOrdersSegmentationBtn">Save Order-Based Rules</button>
                        </div>
                    </div>
                    <div id="amountBasedForm" class="segmentation-form" style="display: none;">
                        <div class="setting-row"
                            style="display: flex; justify-content: space-between; align-items: center; padding: 16px 0; border-bottom: 1px solid #e1e3e5;">
                            <div>
                                <h4 style="margin-bottom: 4px;">VIP Customers</h4>
                                <p style="font-size: 12px; color: #5c5f62;">Customers with minimum total spent</p>
                            </div>
                            <div class="setting-value">
                                <span>$</span>
                                <input type="number" id="vipMinAmount" min="0" step="0.01" value="0.00"
                                    style="width: 120px; padding: 6px; border: 1px solid #c9cccf; border-radius: 4px;">
                            </div>
                        </div>

                        <div class="setting-row"
                            style="display: flex; justify-content: space-between; align-items: center; padding: 16px 0;">
                            <div>
                                <h4 style="margin-bottom: 4px;">Regular Customers</h4>
                                <p style="font-size: 12px; color: #5c5f62;">Customers with minimum total spent (VIP
                                    threshold - 1)</p>
                            </div>
                            <div class="setting-value">
                                <span>$</span>
                                <input type="number" id="regularMinAmount" min="0" step="0.01" value="100.00"
                                    style="width: 120px; padding: 6px; border: 1px solid #c9cccf; border-radius: 4px;">
                            </div>
                        </div>

                        <div style="margin-top: 24px; text-align: right;">
                            <button class="btn-primary" id="saveAmountSegmentationBtn">Save Amount-Based Rules</button>
                        </div>
                    </div>

                    <div
                        style="margin-top: 16px; padding: 12px; background: #fafafb; border-radius: 8px; border: 1px solid #e1e3e5;">
                        <p style="font-size: 12px; color: #5c5f62; margin: 0;">
                            <strong>Note:</strong> New customers are automatically defined as customers who don't
                            meet the Regular threshold.
                            Changes to segmentation rules will update customer classifications on the next sync.
                        </p>
                    </div>
                </div>
            </div>
            <div class="customer-card">
                <div style="padding: 20px;">
                    <h3 style="font-size: 16px; font-weight: 600; margin-bottom: 16px;"> Win-Back Email Timing</h3>

                    <div id="settingsMessage"
                        style="display: none; margin-bottom: 20px; padding: 12px; border-radius: 6px;"></div>

                    <div class="setting-row"
                        style="display: flex; justify-content: space-between; align-items: center; padding: 16px 0; border-bottom: 1px solid #e1e3e5;">
                        <div>
                            <h4 style="margin-bottom: 4px;">VIP Customers</h4>
                            <p style="font-size: 12px; color: #5c5f62;">Customers with high purchase frequency/amount
                            </p>
                        </div>
                        <div class="setting-value">
                            <span>Send email after</span>
                            <input type="number" id="vipDays" min="1" max="365" value="90"
                                style="width: 80px; padding: 6px; border: 1px solid #c9cccf; border-radius: 4px;">
                            <span>days of inactivity</span>
                        </div>
                    </div>

                    <div class="setting-row"
                        style="display: flex; justify-content: space-between; align-items: center; padding: 16px 0; border-bottom: 1px solid #e1e3e5;">
                        <div>
                            <h4 style="margin-bottom: 4px;">Regular Customers</h4>
                            <p style="font-size: 12px; color: #5c5f62;">Customers with moderate purchase history</p>
                        </div>
                        <div class="setting-value">
                            <span>Send email after</span>
                            <input type="number" id="regularDays" min="1" max="365" value="45"
                                style="width: 80px; padding: 6px; border: 1px solid #c9cccf; border-radius: 4px;">
                            <span>days of inactivity</span>
                        </div>
                    </div>

                    <div class="setting-row"
                        style="display: flex; justify-content: space-between; align-items: center; padding: 16px 0;">
                        <div>
                            <h4 style="margin-bottom: 4px;">New Customers</h4>
                            <p style="font-size: 12px; color: #5c5f62;">Customers with limited purchase history</p>
                        </div>
                        <div class="setting-value">
                            <span>Send email after</span>
                            <input type="number" id="newDays" min="1" max="365" value="30"
                                style="width: 80px; padding: 6px; border: 1px solid #c9cccf; border-radius: 4px;">
                            <span>days of inactivity</span>
                        </div>
                    </div>

                    <div style="margin-top: 24px; text-align: right;">
                        <button class="btn-primary" id="saveSettingsBtn">Save Campaign Settings</button>
                        <button class="btn-secondary" id="resetSettingsBtn" style="margin-left: 10px;">Reset to
                            Default</button>
                    </div>

                    <div
                        style="margin-top: 30px; padding: 16px; background: #fafafb; border-radius: 8px; border: 1px solid #e1e3e5;">
                        <h4 style="margin-bottom: 8px;">ℹ️ How it works</h4>
                        <p style="font-size: 13px; color: #5c5f62; margin: 0;">
                            When a customer hasn't made a purchase for the specified number of days, the win-back email
                            will be triggered.
                            The system checks daily for customers who have passed their inactivity threshold and sends
                            them a personalized email.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div id="changeCategoryModal" class="modal" style="display: none;">
        <div class="modal-overlay"></div>
        <div class="modal-container">
            <div class="modal-header">
                <h3 class="modal-title">Change Customer Category</h3>
                <button class="modal-close" onclick="closeCategoryModal()">×</button>
            </div>
            <div class="modal-body">
                <div id="modalWarningMessage" class="modal-warning" style="display: none;"></div>

                <div class="customer-info-section">
                    <h4>Customer Information</h4>
                    <div class="info-row">
                        <span class="info-label">Name:</span>
                        <span class="info-value" id="modalCustomerNameDisplay"></span>
                    </div>
                    <div class="info-row">
                        <span class="info-label">Email:</span>
                        <span class="info-value" id="modalCustomerEmailDisplay"></span>
                    </div>
                    <div class="info-row">
                        <span class="info-label">Current Category:</span>
                        <span class="info-value" id="modalCurrentCategory"></span>
                    </div>
                    <div class="info-row">
                        <span class="info-label">Total Orders:</span>
                        <span class="info-value" id="modalTotalOrders"></span>
                    </div>
                    <div class="info-row">
                        <span class="info-label">Total Spent:</span>
                        <span class="info-value" id="modalTotalSpent"></span>
                    </div>
                </div>

                <div class="category-change-section">
                    <h4>Select New Category</h4>
                    <div id="categoryButtons" class="category-buttons-container">
                        
                    </div>
                </div>

                <div class="warning-box">
                    <strong>Important Notice:</strong>
                    <p id="warningText">Changing customer category will affect which win-back emails they receive in the
                        future.</p>
                </div>
            </div>
            <div class="modal-footer">
                <button class="btn-secondary" onclick="closeCategoryModal()">Cancel</button>
            </div>
        </div>
    </div>
    <script>
        var currentTemplateType = 'vip';
        var rulesChanged = false;
        var templateModified = false;
        var originalTemplate = {
            is_enabled: 1,
            subject: '',
            message: '',
            discount_code: ''
        };
        function loadSmtpSettings() {
            var url = basePath + '/api/get_smtp_settings.php?shop=' + encodeURIComponent(shopName);

            fetch(url)
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success && data.settings) {
                        document.getElementById('smtp_host').value = data.settings.host || 'smtp.gmail.com';
                        document.getElementById('smtp_port').value = data.settings.port || 587;
                        document.getElementById('smtp_encryption').value = data.settings.encryption || 'tls';
                        document.getElementById('smtp_username').value = data.settings.username || '';
                        document.getElementById('smtp_from_email').value = data.settings.from_email || '';
                        document.getElementById('smtp_from_name').value = data.settings.from_name || '';
                    }
                })
                .catch(function (error) {
                    console.error('Error loading SMTP settings:', error);
                });
        }

        function saveSmtpSettings() {
            var settingsData = {
                host: document.getElementById('smtp_host').value,
                port: parseInt(document.getElementById('smtp_port').value),
                encryption: document.getElementById('smtp_encryption').value,
                username: document.getElementById('smtp_username').value,
                password: document.getElementById('smtp_password').value,
                from_email: document.getElementById('smtp_from_email').value,
                from_name: document.getElementById('smtp_from_name').value
            };

            if (!settingsData.username || !settingsData.password || !settingsData.from_email) {
                showEmailSettingsMessage('Username, password, and from email are required', true);
                return;
            }

            var url = basePath + '/api/save_smtp_settings.php?shop=' + encodeURIComponent(shopName);

            fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(settingsData)
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success) {
                        showEmailSettingsMessage(data.message, false);
                        document.getElementById('smtp_password').value = ''; // Clear password field
                    } else {
                        showEmailSettingsMessage(data.message, true);
                    }
                })
                .catch(function (error) {
                    showEmailSettingsMessage('Error saving settings: ' + error.message, true);
                });
        }

        function testSmtpConnection() {
            var testData = {
                host: document.getElementById('smtp_host').value,
                port: parseInt(document.getElementById('smtp_port').value),
                encryption: document.getElementById('smtp_encryption').value,
                username: document.getElementById('smtp_username').value,
                password: document.getElementById('smtp_password').value,
                from_email: document.getElementById('smtp_from_email').value,
                from_name: document.getElementById('smtp_from_name').value
            };

            if (!testData.username || !testData.password) {
                showEmailSettingsMessage('Please enter username and password to test', true);
                return;
            }

            showEmailSettingsMessage('Testing connection... Please wait.', false);

            var url = basePath + '/api/test_smtp_connection.php';

            fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(testData)
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    showEmailSettingsMessage(data.message, !data.success);
                })
                .catch(function (error) {
                    showEmailSettingsMessage('Test failed: ' + error.message, true);
                });
        }

        function showEmailSettingsMessage(message, isError) {
            var messageDiv = document.getElementById('emailSettingsMessage');
            if (messageDiv) {
                messageDiv.style.display = 'block';
                messageDiv.style.background = isError ? '#fef3e9' : '#e9f5ef';
                messageDiv.style.border = isError ? '1px solid #f6b26b' : '1px solid #56ad6a';
                messageDiv.style.color = isError ? '#946600' : '#2c6e2f';
                messageDiv.innerHTML = (isError ? '❌ ' : '✅ ') + message;

                setTimeout(function () {
                    messageDiv.style.display = 'none';
                }, 5000);
            }
        }
        var saveSmtpBtn = document.getElementById('saveSmtpBtn');
        if (saveSmtpBtn) {
            saveSmtpBtn.addEventListener('click', saveSmtpSettings);
        }

        var testSmtpBtn = document.getElementById('testSmtpBtn');
        if (testSmtpBtn) {
            testSmtpBtn.addEventListener('click', testSmtpConnection);
        }
        var emailSettingsTab = document.querySelector('.nav-tab[data-tab="email-settings"]');
        if (emailSettingsTab) {
            emailSettingsTab.addEventListener('click', function () {
                loadSmtpSettings();
            });
        }
        function loadTemplate(templateType) {
            var url = basePath + '/api/save_template.php?shop=' + encodeURIComponent(shopName) + '&template_type=' + templateType;
            fetch(url)
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success && data.template) {
                        originalTemplate = data.template;
                        document.getElementById('templateEnabled').checked = data.template.is_enabled == 1;
                        document.getElementById('templateSubject').value = data.template.subject;
                        document.getElementById('templateMessageBody').value = data.template.message;
                        document.getElementById('discountCode').value = data.template.discount_code || '';
                        templateModified = false;
                    }
                })
                .catch(function (error) {
                    console.error('Error loading template:', error);
                });
        }
        function showToast(message, isError) {
            if (typeof Shopify !== 'undefined' && Shopify.toast) {
                Shopify.toast.show(message, isError);
            } else {
                var toast = document.createElement('div');
                toast.className = 'shopify-toast';
                toast.style.background = isError ? '#d82c0d' : '#1a1c1e';
                toast.innerHTML = message;
                document.body.appendChild(toast);
                setTimeout(function () {
                    toast.remove();
                }, 3000);
            }
        }
        function insertVariable(variable) {
            var messageField = document.getElementById('templateMessageBody');
            var start = messageField.selectionStart;
            var end = messageField.selectionEnd;
            var text = messageField.value;
            var newText = text.substring(0, start) + variable + text.substring(end);
            messageField.value = newText;
            messageField.focus();
            messageField.setSelectionRange(start + variable.length, start + variable.length);
            templateModified = true;
            var tempInput = document.createElement('input');
            tempInput.value = variable;
            document.body.appendChild(tempInput);
            tempInput.select();
            document.execCommand('copy');
            document.body.removeChild(tempInput);

            showToast('✓ ' + variable + ' copied successfully!', false);
        }
        function saveTemplate() {
            var isEnabled = document.getElementById('templateEnabled').checked ? 1 : 0;
            var subject = document.getElementById('templateSubject').value.trim();
            var message = document.getElementById('templateMessageBody').value.trim();
            var discountCode = document.getElementById('discountCode').value.trim();

            if (subject === '') {
                showToast('Subject line is required', true);
                return;
            }
            if (message === '') {
                showToast('Email message is required', true);
                return;
            }

            var templateData = {
                template_type: currentTemplateType,
                is_enabled: isEnabled,
                subject: subject,
                message: message,
                discount_code: discountCode
            };

            var url = basePath + '/api/save_template.php?shop=' + encodeURIComponent(shopName);

            fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(templateData)
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success) {
                        originalTemplate = templateData;
                        templateModified = false;
                        showToast(data.message, false);
                    } else {
                        showToast(data.message, true);
                    }
                })
                .catch(function (error) {
                    showToast('Error saving template: ' + error.message, true);
                });
        }
        function previewTemplate() {
            var subject = document.getElementById('templateSubject').value;
            var message = document.getElementById('templateMessageBody').value;
            var discountCode = document.getElementById('discountCode').value;
            var modalHtml = '<div id="previewModal" style="position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.5); z-index: 1000; display: flex; align-items: center; justify-content: center;">' +
                '<div style="background: white; border-radius: 12px; width: 90%; max-width: 600px; max-height: 80vh; overflow: auto;">' +
                '<div style="padding: 20px; border-bottom: 1px solid #e1e3e5; display: flex; justify-content: space-between; align-items: center;">' +
                '<h3 style="margin: 0;">Email Preview</h3>' +
                '<button id="closePreview" style="background: none; border: none; font-size: 24px; cursor: pointer;">&times;</button>' +
                '</div>' +
                '<div style="padding: 20px;">' +
                '<div style="margin-bottom: 16px;"><strong>Subject:</strong> ' + escapeHtml(subject) + '</div>' +
                '<div style="margin-bottom: 16px;"><strong>Discount Code:</strong> ' + (discountCode || 'None') + '</div>' +
                '<div style="border-top: 1px solid #e1e3e5; margin: 16px 0;"></div>' +
                '<div style="white-space: pre-wrap; font-family: monospace; font-size: 13px; background: #fafafb; padding: 16px; border-radius: 8px;">' + escapeHtml(message) + '</div>' +
                '</div>' +
                '</div>' +
                '</div>';

            document.body.insertAdjacentHTML('beforeend', modalHtml);

            document.getElementById('closePreview').addEventListener('click', function () {
                document.getElementById('previewModal').remove();
            });

            document.getElementById('previewModal').addEventListener('click', function (e) {
                if (e.target === this) {
                    this.remove();
                }
            });
        }
        function trackTemplateChanges() {
            var enabledCheckbox = document.getElementById('templateEnabled');
            var subjectInput = document.getElementById('templateSubject');
            var messageTextarea = document.getElementById('templateMessageBody');
            var discountInput = document.getElementById('discountCode');

            if (!enabledCheckbox) return;

            function checkChanges() {
                if (enabledCheckbox.checked != (originalTemplate.is_enabled == 1) ||
                    subjectInput.value !== originalTemplate.subject ||
                    messageTextarea.value !== originalTemplate.message ||
                    discountInput.value !== (originalTemplate.discount_code || '')) {
                    templateModified = true;
                } else {
                    templateModified = false;
                }
            }

            enabledCheckbox.addEventListener('change', checkChanges);
            subjectInput.addEventListener('input', checkChanges);
            messageTextarea.addEventListener('input', checkChanges);
            discountInput.addEventListener('input', checkChanges);
        }
        function attachTemplateTypeSwitcher() {
            var typeBtns = document.querySelectorAll('.template-type-btn');
            for (var i = 0; i < typeBtns.length; i++) {
                var btn = typeBtns[i];
                btn.addEventListener('click', function () {
                    var allBtns = document.querySelectorAll('.template-type-btn');
                    for (var j = 0; j < allBtns.length; j++) {
                        allBtns[j].classList.remove('active');
                        allBtns[j].style.background = 'white';
                        allBtns[j].style.color = '#202223';
                        allBtns[j].style.border = '1px solid #c9cccf';
                    }
                    this.classList.add('active');
                    this.style.background = '#5c6ac4';
                    this.style.color = 'white';
                    this.style.border = 'none';

                    currentTemplateType = this.dataset.templateType;
                    loadTemplate(currentTemplateType);
                });
            }
        }
        function attachVariableHandlers() {
            var variables = document.querySelectorAll('.variable-item');
            for (var i = 0; i < variables.length; i++) {
                var variable = variables[i];
                variable.addEventListener('click', function () {
                    var varText = this.dataset.variable;
                    insertVariable(varText);
                });
            }
        }
        var saveTemplateBtn = document.getElementById('saveTemplateBtn');
        if (saveTemplateBtn) {
            saveTemplateBtn.addEventListener('click', saveTemplate);
        }

        var previewTemplateBtn = document.getElementById('previewTemplateBtn');
        if (previewTemplateBtn) {
            previewTemplateBtn.addEventListener('click', previewTemplate);
        }
        var shopName = '<?php echo htmlspecialchars($shop); ?>';
        var basePath = '/customer_win-back%20_automation';

        var allCustomers = [];
        var filteredCustomers = [];
        var currentFilter = 'all';
        var currentSearch = '';
        var currentPage = 1;
        var itemsPerPage = 50;
        var totalPages = 1;
        var searchTimeout = null;
        var searchHasFocus = false;
        var searchResultsCount = 0;
        var settingsModified = false;
        var originalSettings = {
            vip_days: 90,
            regular_days: 45,
            new_days: 30
        };
        var navTabs = document.querySelectorAll('.nav-tab');
        for (var i = 0; i < navTabs.length; i++) {
            navTabs[i].addEventListener('click', function () {
                var tabId = this.dataset.tab;
                var allTabs = document.querySelectorAll('.nav-tab');
                for (var j = 0; j < allTabs.length; j++) {
                    allTabs[j].classList.remove('active');
                }
                this.classList.add('active');
                var allSections = document.querySelectorAll('.section');
                for (var k = 0; k < allSections.length; k++) {
                    allSections[k].classList.remove('active');
                }
                document.getElementById(tabId).classList.add('active');

                if (tabId === 'customers' && allCustomers.length === 0) {
                    loadAllCustomers();
                }
                if (tabId === 'settings') {
                    loadSettings();
                }
            });
        }
        var segmentationModified = false;
        var currentSegmentationType = 'orders';
        var originalSegmentation = {
            segmentation_type: 'orders',
            vip_min_orders: 10,
            regular_min_orders: 3,
            vip_min_amount: 500.00,
            regular_min_amount: 100.00
        };
        function loadSegmentationRules() {
            var url = basePath + '/api/save_segmentation_rules.php?shop=' + encodeURIComponent(shopName);

            fetch(url)
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success && data.rules) {
                        originalSegmentation = data.rules;
                        currentSegmentationType = data.rules.segmentation_type;
                        document.getElementById('vipMinOrders').value = data.rules.vip_min_orders;
                        document.getElementById('regularMinOrders').value = data.rules.regular_min_orders;
                        document.getElementById('vipMinAmount').value = data.rules.vip_min_amount;
                        document.getElementById('regularMinAmount').value = data.rules.regular_min_amount;
                        showSegmentationTab(currentSegmentationType);
                        segmentationModified = false;
                    }
                })
                .catch(function (error) {
                    console.error('Error loading segmentation rules:', error);
                });
        }
        function showSegmentationTab(segmentationType) {
            var ordersForm = document.getElementById('ordersBasedForm');
            var amountForm = document.getElementById('amountBasedForm');
            var tabs = document.querySelectorAll('.segmentation-tab-btn');

            if (segmentationType === 'orders') {
                if (ordersForm) ordersForm.style.display = 'block';
                if (amountForm) amountForm.style.display = 'none';
                currentSegmentationType = 'orders';
                for (var i = 0; i < tabs.length; i++) {
                    if (tabs[i].dataset.segmentationType === 'orders') {
                        tabs[i].classList.add('active');
                        tabs[i].style.color = '#2c6e9e';
                        tabs[i].style.borderBottom = '2px solid #2c6e9e';
                    } else {
                        tabs[i].classList.remove('active');
                        tabs[i].style.color = '#5c5f62';
                        tabs[i].style.borderBottom = '2px solid transparent';
                    }
                }
            } else {
                if (ordersForm) ordersForm.style.display = 'none';
                if (amountForm) amountForm.style.display = 'block';
                currentSegmentationType = 'amount';
                for (var i = 0; i < tabs.length; i++) {
                    if (tabs[i].dataset.segmentationType === 'amount') {
                        tabs[i].classList.add('active');
                        tabs[i].style.color = '#2c6e9e';
                        tabs[i].style.borderBottom = '2px solid #2c6e9e';
                    } else {
                        tabs[i].classList.remove('active');
                        tabs[i].style.color = '#5c5f62';
                        tabs[i].style.borderBottom = '2px solid transparent';
                    }
                }
            }
        }
        function showSegmentationMessage(message, isError) {
            var messageDiv = document.getElementById('segmentationMessage');
            if (messageDiv) {
                messageDiv.style.display = 'block';
                messageDiv.style.background = isError ? '#fef3e9' : '#e9f5ef';
                messageDiv.style.border = isError ? '1px solid #f6b26b' : '1px solid #56ad6a';
                messageDiv.style.color = isError ? '#946600' : '#2c6e2f';
                messageDiv.innerHTML = (isError ? '❌ ' : '✅ ') + message;

                setTimeout(function () {
                    messageDiv.style.display = 'none';
                }, 3000);
            }
        }
        function saveOrdersSegmentation() {
            var vipMinOrders = parseInt(document.getElementById('vipMinOrders').value);
            var regularMinOrders = parseInt(document.getElementById('regularMinOrders').value);
            if (vipMinOrders <= regularMinOrders) {
                showSegmentationMessage('VIP minimum orders must be greater than Regular minimum orders', true);
                return;
            }
            if (vipMinOrders < 1 || regularMinOrders < 1) {
                showSegmentationMessage('Minimum orders must be at least 1', true);
                return;
            }
            var rulesData = {
                segmentation_type: 'orders',
                vip_min_orders: vipMinOrders,
                regular_min_orders: regularMinOrders,
                vip_min_amount: parseFloat(document.getElementById('vipMinAmount').value),
                regular_min_amount: parseFloat(document.getElementById('regularMinAmount').value)
            };
            saveSegmentationRulesToServer(rulesData, 'orders');
        }
        function saveAmountSegmentation() {
            var vipMinAmount = parseFloat(document.getElementById('vipMinAmount').value);
            var regularMinAmount = parseFloat(document.getElementById('regularMinAmount').value);
            if (vipMinAmount <= regularMinAmount) {
                showSegmentationMessage('VIP minimum amount must be greater than Regular minimum amount', true);
                return;
            }
            if (vipMinAmount < 0 || regularMinAmount < 0) {
                showSegmentationMessage('Minimum amount cannot be negative', true);
                return;
            }
            var rulesData = {
                segmentation_type: 'amount',
                vip_min_orders: parseInt(document.getElementById('vipMinOrders').value),
                regular_min_orders: parseInt(document.getElementById('regularMinOrders').value),
                vip_min_amount: vipMinAmount,
                regular_min_amount: regularMinAmount
            };
            saveSegmentationRulesToServer(rulesData, 'amount');
        }
        function saveSegmentationRulesToServer(rulesData, type) {
            var url = basePath + '/api/save_segmentation_rules.php?shop=' + encodeURIComponent(shopName);
            var saveBtn = (type === 'orders') ? document.getElementById('saveOrdersSegmentationBtn') : document.getElementById('saveAmountSegmentationBtn');
            var originalText = saveBtn.innerHTML;
            saveBtn.innerHTML = 'Saving...';
            saveBtn.disabled = true;

            fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(rulesData)
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    saveBtn.innerHTML = originalText;
                    saveBtn.disabled = false;

                    if (data.success) {
                        originalSegmentation = rulesData;
                        currentSegmentationType = type;
                        segmentationModified = false;
                        showSegmentationMessage(data.message, false);

                        var rulesChangedFlag = false;

                        if (type === 'orders') {
                            if (parseInt(rulesData.vip_min_orders) !== originalSegmentation.vip_min_orders ||
                                parseInt(rulesData.regular_min_orders) !== originalSegmentation.regular_min_orders) {
                                rulesChangedFlag = true;
                            }
                        } else {
                            if (parseFloat(rulesData.vip_min_amount) !== parseFloat(originalSegmentation.vip_min_amount) ||
                                parseFloat(rulesData.regular_min_amount) !== parseFloat(originalSegmentation.regular_min_amount)) {
                                rulesChangedFlag = true;
                            }
                        }
                        if (rulesData.segmentation_type !== originalSegmentation.segmentation_type) {
                            rulesChangedFlag = true;
                        }
                        if (rulesChangedFlag) {
                            showReSyncNotification(true);
                            rulesChanged = true;
                        }
                    } else {
                        showSegmentationMessage(data.message, true);
                    }
                })
                .catch(function (error) {
                    saveBtn.innerHTML = originalText;
                    saveBtn.disabled = false;
                    showSegmentationMessage('Error saving segmentation rules: ' + error.message, true);
                });
        }
        var reSyncBtn = document.getElementById('reSyncBtn');
        if (reSyncBtn) {
            reSyncBtn.addEventListener('click', reSyncCustomers);
        }
        function checkIfReSyncNeeded() {
            var url = basePath + '/api/check_segmentation_sync.php?shop=' + encodeURIComponent(shopName);

            fetch(url)
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.needs_resync) {
                        showReSyncNotification(true);
                        rulesChanged = true;
                    }
                })
                .catch(function (error) {
                    console.error('Error checking sync status:', error);
                });
        }

        function attachSegmentationTabHandlers() {
            var tabs = document.querySelectorAll('.segmentation-tab-btn');
            for (var i = 0; i < tabs.length; i++) {
                var tab = tabs[i];
                tab.addEventListener('click', function () {
                    var segmentationType = this.dataset.segmentationType;
                    showSegmentationTab(segmentationType);
                });
            }
        }
        function trackSegmentationChanges() {
            var vipMinOrders = document.getElementById('vipMinOrders');
            var regularMinOrders = document.getElementById('regularMinOrders');
            var vipMinAmount = document.getElementById('vipMinAmount');
            var regularMinAmount = document.getElementById('regularMinAmount');

            if (!vipMinOrders) return;

            function checkSegmentationChanges() {
                if (currentSegmentationType !== originalSegmentation.segmentation_type ||
                    parseInt(vipMinOrders.value) !== originalSegmentation.vip_min_orders ||
                    parseInt(regularMinOrders.value) !== originalSegmentation.regular_min_orders ||
                    parseFloat(vipMinAmount.value) !== parseFloat(originalSegmentation.vip_min_amount) ||
                    parseFloat(regularMinAmount.value) !== parseFloat(originalSegmentation.regular_min_amount)) {
                    segmentationModified = true;
                } else {
                    segmentationModified = false;
                }
            }

            vipMinOrders.addEventListener('input', checkSegmentationChanges);
            regularMinOrders.addEventListener('input', checkSegmentationChanges);
            vipMinAmount.addEventListener('input', checkSegmentationChanges);
            regularMinAmount.addEventListener('input', checkSegmentationChanges);
        }
        var rulesChanged = false;
        function showReSyncNotification(show) {
            var notificationDiv = document.getElementById('reSyncNotification');
            if (notificationDiv) {
                notificationDiv.style.display = show ? 'block' : 'none';
            }
        }
        function reSyncCustomers() {
            var reSyncBtn = document.getElementById('reSyncBtn');
            var originalText = reSyncBtn.innerHTML;

            reSyncBtn.innerHTML = 'Recalculating...';
            reSyncBtn.classList.add('loading');
            reSyncBtn.disabled = true;

            var url = basePath + '/api/recalculate_categories.php?shop=' + encodeURIComponent(shopName);

            fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' }
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {

                    reSyncBtn.innerHTML = originalText;
                    reSyncBtn.classList.remove('loading');
                    reSyncBtn.disabled = false;

                    if (data.success) {
                        showSegmentationMessage(
                            '✅ ' + data.message + ' Updated: VIP: ' + data.details.vip +
                            ', Regular: ' + data.details.regular + ', New: ' + data.details.new,
                            false
                        );

                        showReSyncNotification(false);
                        rulesChanged = false;
                        updateDashboardCounts();
                        if (document.getElementById('customers').classList.contains('active')) {
                            loadAllCustomers();
                        }
                    } else {
                        showSegmentationMessage('Recalculation failed: ' + data.message, true);
                    }
                })
                .catch(function (error) {
                    reSyncBtn.innerHTML = originalText;
                    reSyncBtn.classList.remove('loading');
                    reSyncBtn.disabled = false;
                    showSegmentationMessage('Error: ' + error.message, true);
                });
        }

        function updateDashboardCounts() {
            setTimeout(function () {
                window.location.reload();
            }, 2000);
        }
        function attachFilterButtons() {
            var filterBtns = document.querySelectorAll('#customers .filter-btn');
            for (var i = 0; i < filterBtns.length; i++) {
                var btn = filterBtns[i];
                btn.removeEventListener('click', btn._listener);
                btn._listener = function () {
                    var allBtns = document.querySelectorAll('#customers .filter-btn');
                    for (var j = 0; j < allBtns.length; j++) {
                        allBtns[j].classList.remove('active');
                    }
                    this.classList.add('active');
                    currentFilter = this.dataset.filter;
                    currentPage = 1;
                    applyFiltersAndDisplay();
                };
                btn.addEventListener('click', btn._listener);
            }
        }
        function loadSettings() {
            var url = basePath + '/api/save_settings.php?shop=' + encodeURIComponent(shopName);

            fetch(url)
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success && data.settings) {
                        originalSettings = data.settings;
                        var vipInput = document.getElementById('vipDays');
                        var regularInput = document.getElementById('regularDays');
                        var newInput = document.getElementById('newDays');
                        if (vipInput) vipInput.value = data.settings.vip_days;
                        if (regularInput) regularInput.value = data.settings.regular_days;
                        if (newInput) newInput.value = data.settings.new_days;
                    }
                })
                .catch(function (error) {
                    console.error('Error loading settings:', error);
                });
        }
        function showSettingsMessage(message, isError) {
            var messageDiv = document.getElementById('settingsMessage');
            if (messageDiv) {
                messageDiv.style.display = 'block';
                messageDiv.style.background = isError ? '#fef3e9' : '#e9f5ef';
                messageDiv.style.border = isError ? '1px solid #f6b26b' : '1px solid #56ad6a';
                messageDiv.style.color = isError ? '#946600' : '#2c6e2f';
                messageDiv.innerHTML = (isError ? '❌ ' : '✅ ') + message;

                setTimeout(function () {
                    messageDiv.style.display = 'none';
                }, 3000);
            }
        }
        function saveSettings() {
            var vipDays = document.getElementById('vipDays').value;
            var regularDays = document.getElementById('regularDays').value;
            var newDays = document.getElementById('newDays').value;

            if (vipDays < 1 || vipDays > 365) {
                showSettingsMessage('VIP days must be between 1 and 365', true);
                return;
            }
            if (regularDays < 1 || regularDays > 365) {
                showSettingsMessage('Regular days must be between 1 and 365', true);
                return;
            }
            if (newDays < 1 || newDays > 365) {
                showSettingsMessage('New days must be between 1 and 365', true);
                return;
            }

            var settingsData = {
                vip_days: parseInt(vipDays),
                regular_days: parseInt(regularDays),
                new_days: parseInt(newDays)
            };

            var url = basePath + '/api/save_settings.php?shop=' + encodeURIComponent(shopName);

            fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(settingsData)
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success) {
                        originalSettings = settingsData;
                        settingsModified = false;
                        showSettingsMessage(data.message, false);
                    } else {
                        showSettingsMessage(data.message, true);
                    }
                })
                .catch(function (error) {
                    showSettingsMessage('Error saving settings: ' + error.message, true);
                });
        }
        function resetToDefault() {
            document.getElementById('vipDays').value = 90;
            document.getElementById('regularDays').value = 45;
            document.getElementById('newDays').value = 30;
            showSettingsMessage('Reset to default values. Click "Save Settings" to save these values.', false);
        }
        function trackSettingsChanges() {
            var vipDays = document.getElementById('vipDays');
            var regularDays = document.getElementById('regularDays');
            var newDays = document.getElementById('newDays');
            if (!vipDays) return;
            function checkChanges() {
                if (parseInt(vipDays.value) !== originalSettings.vip_days ||
                    parseInt(regularDays.value) !== originalSettings.regular_days ||
                    parseInt(newDays.value) !== originalSettings.new_days) {
                    settingsModified = true;
                } else {
                    settingsModified = false;
                }
            }

            vipDays.addEventListener('change', checkChanges);
            vipDays.addEventListener('input', checkChanges);
            regularDays.addEventListener('change', checkChanges);
            regularDays.addEventListener('input', checkChanges);
            newDays.addEventListener('change', checkChanges);
            newDays.addEventListener('input', checkChanges);
        }

        window.addEventListener('beforeunload', function (e) {
            if (settingsModified || segmentationModified) {
                var message = 'You have unsaved changes. Are you sure you want to leave?';
                e.returnValue = message;
                return message;
            }
        });
        function attachChangeCategoryButtons() {
            var changeBtns = document.querySelectorAll('.change-category-btn');
            for (var i = 0; i < changeBtns.length; i++) {
                changeBtns[i].addEventListener('click', function () {
                    var customerData = this.dataset.customer;
                    if (customerData) {
                        var customer = JSON.parse(customerData);
                        openCategoryModal(customer);
                    }
                });
            }
        }
        function openCategoryModal(customer) {
            var modal = document.getElementById('changeCategoryModal');

            document.getElementById('modalCustomerNameDisplay').innerHTML = escapeHtml(customer.first_name + ' ' + customer.last_name);
            document.getElementById('modalCustomerEmailDisplay').innerHTML = escapeHtml(customer.email || 'N/A');
            document.getElementById('modalCurrentCategory').innerHTML = '<span class="badge ' + getBadgeClass(customer.customer_type) + '">' + customer.customer_type.toUpperCase() + '</span>';
            document.getElementById('modalTotalOrders').innerHTML = customer.total_orders || 0;
            document.getElementById('modalTotalSpent').innerHTML = '$' + parseFloat(customer.total_spent || 0).toFixed(2);

            modal.dataset.customerId = customer.id;
            modal.dataset.currentType = customer.customer_type;

            generateCategoryButtons(customer.customer_type);

            modal.style.display = 'flex';
        }
        function getBadgeClass(customerType) {
            if (customerType === 'vip') return 'badge-vip';
            if (customerType === 'regular') return 'badge-regular';
            return 'badge-new';
        }
        function generateCategoryButtons(currentType) {
            var container = document.getElementById('categoryButtons');
            var warningBox = document.querySelector('.warning-box p');
            var buttonsHtml = '';

            if (currentType === 'vip') {
                buttonsHtml += '<button class="category-change-btn regular" data-new-type="regular"> Demote to Regular Customer</button>';
                buttonsHtml += '<button class="category-change-btn new" data-new-type="new">Demote to New Customer</button>';
                warningBox.innerHTML = 'Demoting this customer will change their win-back email timing from VIP (higher threshold) to Regular or New (lower threshold). They will receive emails sooner after becoming inactive.';
            }
            else if (currentType === 'regular') {
                buttonsHtml += '<button class="category-change-btn vip" data-new-type="vip">Promote to VIP Customer</button>';
                buttonsHtml += '<button class="category-change-btn new" data-new-type="new">Demote to New Customer</button>';
                warningBox.innerHTML = 'Promoting to VIP gives them higher inactivity threshold (more days before win-back email). Demoting to New makes them receive win-back emails sooner.';
            }
            else if (currentType === 'new') {
                buttonsHtml += '<button class="category-change-btn vip" data-new-type="vip">Promote to VIP Customer</button>';
                buttonsHtml += '<button class="category-change-btn regular" data-new-type="regular">Promote to Regular Customer</button>';
                warningBox.innerHTML = ' Promoting this customer will increase their win-back email threshold (they will wait longer before receiving win-back emails).';
            }

            container.innerHTML = buttonsHtml;
            var btns = document.querySelectorAll('.category-change-btn');
            for (var i = 0; i < btns.length; i++) {
                btns[i].addEventListener('click', function () {
                    var newType = this.dataset.newType;
                    var customerId = document.getElementById('changeCategoryModal').dataset.customerId;
                    updateCustomerCategory(customerId, newType, currentType);
                });
            }
        }
        function updateCustomerCategory(customerId, newType, oldType) {
            var modal = document.getElementById('changeCategoryModal');
            var warningDiv = document.getElementById('modalWarningMessage');
            warningDiv.style.display = 'block';
            warningDiv.innerHTML = '⏳ Updating customer category...';
            warningDiv.style.background = '#eaf4ff';
            warningDiv.style.borderColor = '#2c6e9e';
            warningDiv.style.color = '#2c6e9e';
            var btns = document.querySelectorAll('.category-change-btn');
            for (var i = 0; i < btns.length; i++) {
                btns[i].disabled = true;
                btns[i].style.opacity = '0.5';
                btns[i].style.cursor = 'not-allowed';
            }

            var url = basePath + '/api/update_customer_category.php?shop=' + encodeURIComponent(shopName);

            var requestData = {
                customer_id: customerId,
                new_type: newType,
                old_type: oldType
            };

            fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(requestData)
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success) {
                        warningDiv.style.display = 'block';
                        warningDiv.innerHTML = '✅ ' + data.message;
                        warningDiv.style.background = '#e9f5ef';
                        warningDiv.style.borderColor = '#56ad6a';
                        warningDiv.style.color = '#2c6e2f';
                        setTimeout(function () {
                            closeCategoryModal();
                            showToast('Customer category updated successfully!', false);
                            loadAllCustomers();
                            updateDashboardCounts();
                        }, 1500);
                    } else {
                        warningDiv.style.display = 'block';
                        warningDiv.innerHTML = '❌ ' + data.message;
                        warningDiv.style.background = '#fef3e9';
                        warningDiv.style.borderColor = '#f6b26b';
                        warningDiv.style.color = '#946600';
                        for (var i = 0; i < btns.length; i++) {
                            btns[i].disabled = false;
                            btns[i].style.opacity = '1';
                        }
                    }
                })
                .catch(function (error) {
                    warningDiv.style.display = 'block';
                    warningDiv.innerHTML = '❌ Error: ' + error.message;
                    warningDiv.style.background = '#fef3e9';
                    warningDiv.style.borderColor = '#f6b26b';
                    warningDiv.style.color = '#946600';
                    for (var i = 0; i < btns.length; i++) {
                        btns[i].disabled = false;
                        btns[i].style.opacity = '1';
                    }
                });
        }
        function closeCategoryModal() {
            var modal = document.getElementById('changeCategoryModal');
            modal.style.display = 'none';
            var warningDiv = document.getElementById('modalWarningMessage');
            warningDiv.style.display = 'none';
            warningDiv.innerHTML = '';
            delete modal.dataset.customerId;
            delete modal.dataset.currentType;
        }
        function attachSearchHandlers() {
            var searchInput = document.getElementById('searchInput');
            var clearSearchBtn = document.getElementById('clearSearchBtn');

            if (searchInput) {
                var newSearchInput = searchInput.cloneNode(true);
                searchInput.parentNode.replaceChild(newSearchInput, searchInput);
                searchInput = newSearchInput;

                searchInput.value = currentSearch;

                if (searchHasFocus) {
                    searchInput.focus();
                }

                searchInput.addEventListener('input', function (e) {
                    var searchValue = this.value;

                    if (searchTimeout) {
                        clearTimeout(searchTimeout);
                    }

                    var clearBtn = document.getElementById('clearSearchBtn');
                    if (clearBtn) {
                        clearBtn.innerHTML = '⌛';
                        clearBtn.style.opacity = '0.7';
                    }

                    searchTimeout = setTimeout(function () {
                        currentSearch = searchValue;
                        currentPage = 1;
                        searchHasFocus = true;
                        applyFiltersAndDisplay();

                        if (clearBtn) {
                            clearBtn.innerHTML = '✕';
                            clearBtn.style.opacity = '1';
                        }
                    }, 400);
                });

                searchInput.addEventListener('keypress', function (e) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        if (searchTimeout) clearTimeout(searchTimeout);
                        currentSearch = this.value;
                        currentPage = 1;
                        applyFiltersAndDisplay();
                    }
                });

                searchInput.addEventListener('focus', function () {
                    searchHasFocus = true;
                    this.style.borderColor = '#2c6e9e';
                    this.style.boxShadow = '0 0 0 3px rgba(44, 110, 158, 0.1)';
                });

                searchInput.addEventListener('blur', function () {
                    searchHasFocus = false;
                    this.style.borderColor = '#c9cccf';
                    this.style.boxShadow = 'none';
                });
            }

            if (clearSearchBtn) {
                var newClearBtn = clearSearchBtn.cloneNode(true);
                clearSearchBtn.parentNode.replaceChild(newClearBtn, clearSearchBtn);
                clearSearchBtn = newClearBtn;

                clearSearchBtn.addEventListener('click', function () {
                    var searchInput = document.getElementById('searchInput');
                    if (searchInput) {
                        searchInput.value = '';
                        currentSearch = '';
                        currentPage = 1;
                        searchHasFocus = true;
                        applyFiltersAndDisplay();
                        showToast('Search cleared', false);
                    }
                });
            }
        }
        function loadAllCustomers() {
            var customerTableDiv = document.getElementById('customerTable');
            customerTableDiv.innerHTML = '<div style="text-align: center; padding: 40px;">Loading all customers...</div>';

            var url = basePath + '/api/get_customers.php?shop=' + encodeURIComponent(shopName);

            fetch(url)
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success && data.customers) {
                        allCustomers = data.customers;
                        applyFiltersAndDisplay();
                    } else {
                        showEmptyState(customerTableDiv);
                    }
                })
                .catch(function (error) {
                    console.error('Error loading customers:', error);
                    customerTableDiv.innerHTML = '<div class="empty-state">' +
                        '<p>Error loading customers: ' + error.message + '</p>' +
                        '<button class="btn-primary" id="retryBtn" style="margin-top: 16px;">Retry</button>' +
                        '</div>';
                    var retryBtn = document.getElementById('retryBtn');
                    if (retryBtn) {
                        retryBtn.addEventListener('click', function () { loadAllCustomers(); });
                    }
                });
        }
        function applyFiltersAndDisplay() {
            var typeFiltered = [];
            for (var i = 0; i < allCustomers.length; i++) {
                var customer = allCustomers[i];
                if (currentFilter === 'all' || customer.customer_type === currentFilter) {
                    typeFiltered.push(customer);
                }
            }
            if (currentSearch !== '') {
                var searchLower = currentSearch.toLowerCase().trim();
                filteredCustomers = [];
                searchResultsCount = 0;

                for (var i = 0; i < typeFiltered.length; i++) {
                    var customer = typeFiltered[i];
                    var name = ((customer.first_name || '') + ' ' + (customer.last_name || '')).toLowerCase().trim();
                    var email = (customer.email || '').toLowerCase();
                    var phone = (customer.phone || '').toLowerCase();
                    var customerId = (customer.id || '').toString();
                    var totalOrders = (customer.total_orders || '').toString();
                    var totalSpent = (customer.total_spent || '').toString();

                    var matches = false;

                    if (name === searchLower || email === searchLower || phone === searchLower) {
                        matches = true;
                    }

                    else if (name.indexOf(searchLower) !== -1 ||
                        email.indexOf(searchLower) !== -1 ||
                        phone.indexOf(searchLower) !== -1 ||
                        customerId.indexOf(searchLower) !== -1 ||
                        totalOrders.indexOf(searchLower) !== -1 ||
                        totalSpent.indexOf(searchLower) !== -1) {
                        matches = true;
                    }

                    else if (searchLower.indexOf(' ') === -1) {
                        var firstName = (customer.first_name || '').toLowerCase();
                        var lastName = (customer.last_name || '').toLowerCase();
                        if (firstName.indexOf(searchLower) !== -1 || lastName.indexOf(searchLower) !== -1) {
                            matches = true;
                        }
                    }

                    if (matches) {
                        filteredCustomers.push(customer);
                        searchResultsCount++;
                    }
                }
            } else {
                filteredCustomers = typeFiltered;
                searchResultsCount = filteredCustomers.length;
            }

            totalPages = Math.ceil(filteredCustomers.length / itemsPerPage);
            if (totalPages === 0) totalPages = 1;
            if (currentPage > totalPages) currentPage = totalPages;

            displayCustomers();
        }
        function displayCustomers() {
            var customerTableDiv = document.getElementById('customerTable');

            if (filteredCustomers.length === 0) {
                showEmptyState(customerTableDiv);
                return;
            }

            var startIndex = (currentPage - 1) * itemsPerPage;
            var endIndex = Math.min(startIndex + itemsPerPage, filteredCustomers.length);
            var pageCustomers = filteredCustomers.slice(startIndex, endIndex);

            var html = '<div class="customers-header">' +
                '<div class="search-box">' +
                '<input type="text" id="searchInput" placeholder="Search by name, email, phone, orders or amount..." value="' + escapeHtml(currentSearch) + '" autocomplete="off">' +
                '<button id="clearSearchBtn" class="clear-search" title="Clear search">✕</button>' +
                '</div>' +
                '<div class="customer-count-info">' +
                (currentSearch !== '' ?
                    'Found ' + searchResultsCount + ' customer' + (searchResultsCount !== 1 ? 's' : '') + ' matching "' + escapeHtml(currentSearch) + '"' :
                    'Showing ' + (startIndex + 1) + ' - ' + endIndex + ' of ' + filteredCustomers.length + ' customers'
                ) +
                '</div>' +
                '</div>' +
                '<div style="overflow-x: auto;">' +
                '<table class="customer-table">' +
                '<thead>' +
                '<tr>' +
                '<th>Customer Name</th>' +
                '<th>Email</th>' +
                '<th>Phone</th>' +
                '<th>Orders</th>' +
                '<th>Total Spent</th>' +
                '<th>Last Order</th>' +
                '<th>Type</th>' +
                '<th>Status</th>' +
                '<th>Action</th>' +
                '</tr>' +
                '</thead>' +
                '<tbody>';

            for (var i = 0; i < pageCustomers.length; i++) {
                var customer = pageCustomers[i];
                var name = (customer.first_name || '') + ' ' + (customer.last_name || '');
                name = name.trim() || 'N/A';

                var badgeClass = '';
                if (customer.customer_type === 'vip') badgeClass = 'badge-vip';
                else if (customer.customer_type === 'regular') badgeClass = 'badge-regular';
                else badgeClass = 'badge-new';

                var lastOrder = customer.last_order_date ? new Date(customer.last_order_date).toLocaleDateString() : 'Never';
                var totalSpent = '$' + parseFloat(customer.total_spent || 0).toFixed(2);

                html += '<tr>' +
                    '<td>' + escapeHtml(name) + '</td>' +
                    '<td>' + escapeHtml(customer.email || 'N/A') + '</td>' +
                    '<td>' + escapeHtml(customer.phone || 'N/A') + '</td>' +
                    '<td>' + (customer.total_orders || 0) + '</td>' +
                    '<td>' + totalSpent + '</td>' +
                    '<td>' + lastOrder + '</td>' +
                    '<td><span class="badge ' + badgeClass + '">' + customer.customer_type.toUpperCase() + '</span></td>' +
                    '<td>' + (customer.winback_email_status || 'not_sent') + '</td>' +
                    '<td class="action-cell"><button class="change-category-btn" data-customer=\'' + JSON.stringify(customer).replace(/'/g, "&#39;") + '\'>Change Category</button></td>' +
                    '</tr>';
            }

            html += '</tbody>' +
                '</table>' +
                '</div>';
            html += '<div class="pagination">';

            if (currentPage > 1) {
                html += '<button class="btn-secondary" onclick="goToPage(1)">First</button>';
                html += '<button class="btn-secondary" onclick="goToPage(' + (currentPage - 1) + ')">Previous</button>';
            } else {
                html += '<button class="btn-secondary" disabled>First</button>';
                html += '<button class="btn-secondary" disabled>Previous</button>';
            }

            html += '<span>Page ' + currentPage + ' of ' + totalPages + '</span>';

            if (currentPage < totalPages) {
                html += '<button class="btn-secondary" onclick="goToPage(' + (currentPage + 1) + ')">Next</button>';
                html += '<button class="btn-secondary" onclick="goToPage(' + totalPages + ')">Last</button>';
            } else {
                html += '<button class="btn-secondary" disabled>Next</button>';
                html += '<button class="btn-secondary" disabled>Last</button>';
            }

            html += '</div>';

            customerTableDiv.innerHTML = html;
            attachFilterButtons();
            attachChangeCategoryButtons();
            attachSearchHandlers();
        }

        function goToPage(page) {
            currentPage = page;
            displayCustomers();
        }

        function showEmptyState(container) {
            var html = '<div class="empty-state"><p>';
            if (currentSearch !== '') {
                html += 'No customers found matching "<strong>' + escapeHtml(currentSearch) + '</strong>".<br><br>';
                html += '<span style="font-size: 12px; color: #8c9196;">Try searching by name, email, phone number, order count, or total spent amount.</span>';
            } else if (currentFilter !== 'all') {
                html += 'No ' + currentFilter.toUpperCase() + ' customers found.';
            } else {
                html += 'No customers found. Click "Start Sync" to load your customers.';
            }
            html += '</p>';

            if (allCustomers.length === 0 && currentSearch === '') {
                html += '<button class="btn-primary" id="startSyncBtn" style="margin-top: 16px;">Start Customer Sync</button>';
            }

            if (currentSearch !== '') {
                html += '<button class="btn-primary" id="clearSearchEmptyBtn" style="margin-top: 16px; margin-left: 10px;">Clear Search</button>';
            }

            if (currentFilter !== 'all' && currentSearch === '') {
                html += '<button class="btn-primary" id="showAllCustomersBtn" style="margin-top: 16px; margin-left: 10px;">Show All Customers</button>';
            }

            html += '</div>';
            container.innerHTML = html;

            var startSyncBtn = document.getElementById('startSyncBtn');
            if (startSyncBtn) {
                startSyncBtn.addEventListener('click', startSync);
            }

            var clearSearchEmptyBtn = document.getElementById('clearSearchEmptyBtn');
            if (clearSearchEmptyBtn) {
                clearSearchEmptyBtn.addEventListener('click', function () {
                    currentSearch = '';
                    currentPage = 1;
                    searchHasFocus = true;
                    applyFiltersAndDisplay();
                });
            }

            var showAllCustomersBtn = document.getElementById('showAllCustomersBtn');
            if (showAllCustomersBtn) {
                showAllCustomersBtn.addEventListener('click', function () {
                    var allFilterBtn = document.querySelector('#customers .filter-btn[data-filter="all"]');
                    if (allFilterBtn) {
                        allFilterBtn.click();
                    }
                });
            }
        }

        function escapeHtml(text) {
            if (!text) return '';
            var div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }

        function escapeRegex(str) {
            return str.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }

        function startSync() {
            var customerTableDiv = document.getElementById('customerTable');
            customerTableDiv.innerHTML = '<div style="text-align: center; padding: 40px;">' +
                '<div>🔄 <strong>Syncing customers...</strong></div>' +
                '<div style="margin-top: 10px; font-size: 12px; color: #5c5f62;">This may take a few minutes</div>' +
                '<div style="margin-top: 20px; width: 80%; max-width: 400px; margin-left: auto; margin-right: auto;">' +
                '<div style="background: #e1e3e5; border-radius: 4px; overflow: hidden;">' +
                '<div id="syncProgressBar" style="width: 0%; height: 4px; background: #2c6e9e; transition: width 0.3s;"></div>' +
                '</div></div></div>';

            var progress = 0;
            var interval = setInterval(function () {
                progress += 10;
                var progressBar = document.getElementById('syncProgressBar');
                if (progressBar && progress < 90) {
                    progressBar.style.width = progress + '%';
                }
            }, 500);

            var url = basePath + '/api/sync_customers.php?shop=' + encodeURIComponent(shopName);

            fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' }
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    clearInterval(interval);

                    if (data.success) {
                        customerTableDiv.innerHTML = '<div class="empty-state" style="color: #2c6e2f;">' +
                            '<p><strong>Sync Complete!</strong></p>' +
                            '<p>' + data.message + '</p>' +
                            '<div style="margin-top: 20px; display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; max-width: 400px; margin-left: auto; margin-right: auto;">' +
                            '<div><strong>Fetched:</strong> ' + data.stats.fetched + '</div>' +
                            '<div><strong>Saved:</strong> ' + data.stats.saved + '</div>' +
                            '</div>' +
                            '<div style="margin-top: 10px; display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; max-width: 400px; margin-left: auto; margin-right: auto;">' +
                            '<div><strong>VIP:</strong> ' + data.stats.vip + '</div>' +
                            '<div><strong>Regular:</strong> ' + data.stats.regular + '</div>' +
                            '<div><strong>New:</strong> ' + data.stats.new + '</div>' +
                            '</div>' +
                            '<button class="btn-primary" id="viewCustomers" style="margin-top: 20px;">View Customers</button>' +
                            '</div>';

                        var viewBtn = document.getElementById('viewCustomers');
                        if (viewBtn) {
                            viewBtn.addEventListener('click', function () { window.location.reload(); });
                        }
                        setTimeout(function () { window.location.reload(); }, 2000);
                    } else {
                        throw new Error(data.message);
                    }
                })
                .catch(function (error) {
                    clearInterval(interval);
                    customerTableDiv.innerHTML = '<div class="empty-state">' +
                        '<p>Error: ' + error.message + '</p>' +
                        '<button class="btn-primary" id="retrySync" style="margin-top: 16px;">Retry Sync</button>' +
                        '</div>';
                    var retrySync = document.getElementById('retrySync');
                    if (retrySync) {
                        retrySync.addEventListener('click', startSync);
                    }
                });
        }
        var saveSettingsBtn = document.getElementById('saveSettingsBtn');
        if (saveSettingsBtn) {
            saveSettingsBtn.addEventListener('click', saveSettings);
        }

        var resetSettingsBtn = document.getElementById('resetSettingsBtn');
        if (resetSettingsBtn) {
            resetSettingsBtn.addEventListener('click', resetToDefault);
        }
        <?php if ($totalCustomers > 0): ?>
            loadAllCustomers();
        <?php else: ?>
            var existingButton = document.getElementById('startSync');
            if (existingButton) {
                existingButton.addEventListener('click', startSync);
            }
        <?php endif; ?>
        attachTemplateTypeSwitcher();
        attachVariableHandlers();
        loadTemplate('vip');
        trackTemplateChanges();
        attachFilterButtons();
        loadSettings();
        trackSettingsChanges();
        attachSegmentationTabHandlers();
        loadSegmentationRules();
        trackSegmentationChanges();

        var saveOrdersBtn = document.getElementById('saveOrdersSegmentationBtn');
        if (saveOrdersBtn) {
            saveOrdersBtn.addEventListener('click', saveOrdersSegmentation);
        }
        var saveAmountBtn = document.getElementById('saveAmountSegmentationBtn');
        if (saveAmountBtn) {
            saveAmountBtn.addEventListener('click', saveAmountSegmentation);
        }
    </script>
</body>
</html>