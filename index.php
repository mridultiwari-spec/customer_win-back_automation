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

            <div class="customer-card">
                <div style="padding: 20px; text-align: center; color: #5c5f62;">
                    Campaign performance charts will appear here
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
                    <button class="filter-btn" data-filter="vip">VIP (10+ orders)</button>
                    <button class="filter-btn" data-filter="regular">Regular (3-9 orders)</button>
                    <button class="filter-btn" data-filter="new">New (1-2 orders)</button>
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
                <!-- Left Panel - Form -->
                <div class="customer-card">
                    <div style="padding: 20px;">
                        <div id="templateMessage"
                            style="display: none; margin-bottom: 20px; padding: 12px; border-radius: 6px;"></div>

                        <!-- Template Type Selector -->
                        <div
                            style="margin-bottom: 24px; display: flex; gap: 12px; align-items: center; justify-content: space-between; flex-wrap: wrap;">
                            <div style="display: flex; gap: 12px;">
                                <button class="template-type-btn active" data-template-type="vip"
                                    style="padding: 8px 20px; background: #5c6ac4; color: white; border: none; border-radius: 6px; cursor: pointer;">👑
                                    VIP Template</button>
                                <button class="template-type-btn" data-template-type="regular"
                                    style="padding: 8px 20px; background: white; color: #202223; border: 1px solid #c9cccf; border-radius: 6px; cursor: pointer;">⭐
                                    Regular Template</button>
                                <button class="template-type-btn" data-template-type="new"
                                    style="padding: 8px 20px; background: white; color: #202223; border: 1px solid #c9cccf; border-radius: 6px; cursor: pointer;">🌱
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

                        <!-- Form Fields -->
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

                <!-- Right Panel - Variables -->
                <div class="customer-card">
                    <div style="padding: 20px;">
                        <h3 style="font-size: 16px; font-weight: 600; margin-bottom: 16px;">📋 Available Variables</h3>
                        <p style="font-size: 12px; color: #5c5f62; margin-bottom: 16px;">Click on any variable to copy
                            it</p>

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

                        <div style="margin-top: 20px; padding: 12px; background: #eaf4ff; border-radius: 6px;">
                            <p style="font-size: 12px; color: #2c6e9e; margin: 0;">
                                💡 <strong>Tip:</strong> Click on any variable above to insert it at the cursor position
                                in the message field.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div id="settings" class="section">
            <div class="section-header">
                <h1 class="section-title">Campaign Settings</h1>
                <p class="section-description">Configure when to send win-back emails to different customer segments</p>
            </div>

            <div class="customer-card">
                <div style="padding: 20px;">
                    <div id="settingsMessage"
                        style="display: none; margin-bottom: 20px; padding: 12px; border-radius: 6px;"></div>

                    <div class="setting-row"
                        style="display: flex; justify-content: space-between; align-items: center; padding: 16px 0; border-bottom: 1px solid #e1e3e5;">
                        <div>
                            <h4 style="margin-bottom: 4px;">VIP Customers</h4>
                            <p style="font-size: 12px; color: #5c5f62;">Customers with 10+ orders</p>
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
                            <p style="font-size: 12px; color: #5c5f62;">Customers with 3-9 orders</p>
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
                            <p style="font-size: 12px; color: #5c5f62;">Customers with 1-2 orders</p>
                        </div>
                        <div class="setting-value">
                            <span>Send email after</span>
                            <input type="number" id="newDays" min="1" max="365" value="30"
                                style="width: 80px; padding: 6px; border: 1px solid #c9cccf; border-radius: 4px;">
                            <span>days of inactivity</span>
                        </div>
                    </div>

                    <div style="margin-top: 24px; text-align: right;">
                        <button class="btn-primary" id="saveSettingsBtn">Save Settings</button>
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
    <script>
        // Template variables
        var currentTemplateType = 'vip';
        var templateModified = false;
        var originalTemplate = {
            is_enabled: 1,
            subject: '',
            message: '',
            discount_code: ''
        };

        // Load template from database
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

        // Show toast notification
        function showToast(message, isError) {
            // Check if Shopify App Bridge is available
            if (typeof Shopify !== 'undefined' && Shopify.toast) {
                Shopify.toast.show(message, isError);
            } else {
                // Fallback custom toast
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

        // Insert variable at cursor position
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

            // Copy to clipboard
            var tempInput = document.createElement('input');
            tempInput.value = variable;
            document.body.appendChild(tempInput);
            tempInput.select();
            document.execCommand('copy');
            document.body.removeChild(tempInput);

            showToast('✓ ' + variable + ' copied successfully!', false);
        }

        // Save template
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

        // Preview email
        function previewTemplate() {
            var subject = document.getElementById('templateSubject').value;
            var message = document.getElementById('templateMessageBody').value;
            var discountCode = document.getElementById('discountCode').value;

            // Create preview modal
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

        // Track template changes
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

        // Template type switcher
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

        // Attach variable click handlers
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

        // Template event listeners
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
            if (settingsModified) {
                var message = 'You have unsaved changes in your campaign settings. Are you sure you want to leave?';
                e.returnValue = message;
                return message;
            }
        });

        // Load all customers from database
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
                var searchLower = currentSearch.toLowerCase();
                filteredCustomers = [];
                for (var i = 0; i < typeFiltered.length; i++) {
                    var customer = typeFiltered[i];
                    var name = (customer.first_name || '') + ' ' + (customer.last_name || '');
                    name = name.toLowerCase();
                    var email = (customer.email || '').toLowerCase();
                    var phone = (customer.phone || '').toLowerCase();

                    if (name.indexOf(searchLower) !== -1 ||
                        email.indexOf(searchLower) !== -1 ||
                        phone.indexOf(searchLower) !== -1) {
                        filteredCustomers.push(customer);
                    }
                }
            } else {
                filteredCustomers = typeFiltered;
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
                '<input type="text" id="searchInput" placeholder="Search by name, email or phone..." value="' + escapeHtml(currentSearch) + '" autocomplete="off">' +
                '<button id="clearSearchBtn" class="clear-search" title="Clear search">✕</button>' +
                '</div>' +
                '<div class="customer-count-info">Showing ' + (startIndex + 1) + ' - ' + endIndex + ' of ' + filteredCustomers.length + ' customers</div>' +
                '<div class="items-per-page">' +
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
                    '<td>' + (customer.status || 'not_sent') + '</td>' +
                    '</tr>';
            }

            html += '</tbody>' +
                '</table>' +
                '</div>';
            html += '<div class="pagination">';

            if (currentPage > 1) {
                html += '<button class="btn-secondary" onclick="goToPage(1)">« First</button>';
                html += '<button class="btn-secondary" onclick="goToPage(' + (currentPage - 1) + ')">← Previous</button>';
            } else {
                html += '<button class="btn-secondary" disabled style="opacity: 0.5;">« First</button>';
                html += '<button class="btn-secondary" disabled style="opacity: 0.5;">← Previous</button>';
            }

            html += '<span style="padding: 8px;">Page ' + currentPage + ' of ' + totalPages + '</span>';

            if (currentPage < totalPages) {
                html += '<button class="btn-secondary" onclick="goToPage(' + (currentPage + 1) + ')">Next →</button>';
                html += '<button class="btn-secondary" onclick="goToPage(' + totalPages + ')">Last »</button>';
            } else {
                html += '<button class="btn-secondary" disabled style="opacity: 0.5;">Next →</button>';
                html += '<button class="btn-secondary" disabled style="opacity: 0.5;">Last »</button>';
            }

            html += '</div>';

            customerTableDiv.innerHTML = html;
            attachFilterButtons();
            var searchInput = document.getElementById('searchInput');
            if (searchInput) {
                if (searchHasFocus) {
                    searchInput.focus();
                    var len = searchInput.value.length;
                    searchInput.setSelectionRange(len, len);
                }

                searchInput.addEventListener('input', function (e) {
                    var searchValue = this.value;

                    if (searchTimeout) {
                        clearTimeout(searchTimeout);
                    }

                    var clearBtn = document.getElementById('clearSearchBtn');
                    if (clearBtn && searchValue !== currentSearch) {
                        clearBtn.innerHTML = '<span class="search-loading"></span>';
                    }

                    searchTimeout = setTimeout(function () {
                        currentSearch = searchValue;
                        currentPage = 1;
                        searchHasFocus = true;
                        applyFiltersAndDisplay();
                    }, 300);
                });

                searchInput.addEventListener('focus', function () {
                    searchHasFocus = true;
                });

                searchInput.addEventListener('blur', function () {
                    searchHasFocus = false;
                });
            }

            var clearSearchBtn = document.getElementById('clearSearchBtn');
            if (clearSearchBtn) {
                clearSearchBtn.addEventListener('click', function () {
                    var searchInput = document.getElementById('searchInput');
                    if (searchInput) {
                        searchInput.value = '';
                        currentSearch = '';
                        currentPage = 1;
                        searchHasFocus = true;
                        applyFiltersAndDisplay();
                    }
                });
            }

            var itemsPerPageSelect = document.getElementById('itemsPerPageSelect');
            if (itemsPerPageSelect) {
                itemsPerPageSelect.addEventListener('change', function () {
                    itemsPerPage = parseInt(this.value);
                    currentPage = 1;
                    applyFiltersAndDisplay();
                });
            }
        }

        function goToPage(page) {
            currentPage = page;
            displayCustomers();
        }

        function showEmptyState(container) {
            var html = '<div class="empty-state"><p>';
            if (currentSearch !== '') {
                html += 'No customers found matching "<strong>' + escapeHtml(currentSearch) + '</strong>".';
            } else {
                html += 'No customers found. Click "Start Sync" to load your customers.';
            }
            html += '</p>';

            if (allCustomers.length === 0) {
                html += '<button class="btn-primary" id="startSyncBtn" style="margin-top: 16px;">Start Customer Sync</button>';
            }

            if (currentSearch !== '') {
                html += '<button class="btn-primary" id="clearSearchEmptyBtn" style="margin-top: 16px; margin-left: 10px;">Clear Search</button>';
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
        }

        function escapeHtml(text) {
            if (!text) return '';
            var div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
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
                            '<p>✅ <strong>Sync Complete!</strong></p>' +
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
                        '<p>❌ Error: ' + error.message + '</p>' +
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
    </script>
</body>

</html>