<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../app_config.php';
require_once __DIR__ . '/../config/session_token_auth.php';

header('Content-Type: application/json');

session_start();
$shop = '';

if (isset($_GET['shop'])) {
    $shop = $_GET['shop'];
} elseif (isset($_POST['shop'])) {
    $shop = $_POST['shop'];
} elseif (isset($_SESSION['shop'])) {
    $shop = $_SESSION['shop'];
}
if (!$shop) {
    http_response_code(400);
    echo json_encode(array('success' => false, 'message' => 'Shop parameter missing'));
    exit;
}

$pdo = getDatabaseConnection();

$sessionToken = get_bearer_token_php53();
$tokenResult = get_valid_shop_access_token_php53(
    $pdo,
    'shops',
    $shop,
    $api_key,
    $api_secret,
    $sessionToken,
    false
);

if (!$tokenResult['success']) {
    $errorMsg = isset($tokenResult['error']) ? $tokenResult['error'] : 'Unknown error';
    echo json_encode(array('success' => false, 'message' => 'Authentication failed: ' . $errorMsg));
    exit;
}
$access_token = $tokenResult['access_token'];

function getCustomerType($orderCount) {
    if ($orderCount >= 10) {
        return 'vip';
    } elseif ($orderCount >= 3) {
        return 'regular';
    } else {
        return 'new';
    }
}

function convertShopifyDateToMySQL($shopifyDate) {
    if (empty($shopifyDate)) {
        return null;
    }
    $date = str_replace('T', ' ', $shopifyDate);
    $date = str_replace('Z', '', $date);
    return $date;
}

function executeGraphQLQuery($access_token, $shop, $query, $variables = null) {
    $api_version = '2024-01';
    $url = "https://" . $shop . "/admin/api/" . $api_version . "/graphql.json";
    
    $payload = array('query' => $query);
    if ($variables) {
        $payload['variables'] = $variables;
    }

    $data = json_encode($payload);
    $headers = array(
        "Content-Type: application/json",
        "X-Shopify-Access-Token: " . $access_token
    );

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    $result = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($curl_error) {
        error_log("GRAPHQL ERROR: CURL Error - " . $curl_error);
        return array('success' => false, 'error' => "CURL Error: " . $curl_error);
    }

    if ($http_code !== 200) {
        error_log("GRAPHQL ERROR: HTTP Error Code - " . $http_code);
        return array('success' => false, 'error' => "HTTP Error: " . $http_code);
    }

    $response = json_decode($result, true);
    if (isset($response['errors'])) {
        error_log("GRAPHQL ERROR: GraphQL Errors - " . json_encode($response['errors']));
        return array('success' => false, 'error' => $response['errors']);
    }

    return array('success' => true, 'data' => $response);
}
function executeParallelGraphQLRequests($access_token, $shop, $queries_with_vars) {
    $api_version = '2024-01';
    $url = "https://" . $shop . "/admin/api/" . $api_version . "/graphql.json";
    
    $curlHandles = array();
    $mh = curl_multi_init();
    
    foreach ($queries_with_vars as $index => $qv) {
        $payload = array('query' => $qv['query']);
        if (isset($qv['variables'])) {
            $payload['variables'] = $qv['variables'];
        }
        
        $data = json_encode($payload);
        $headers = array(
            "Content-Type: application/json",
            "X-Shopify-Access-Token: " . $access_token
        );
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        
        curl_multi_add_handle($mh, $ch);
        $curlHandles[$index] = $ch;
    }
    $running = null;
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh);
    } while ($running > 0);
    $results = array();
    foreach ($curlHandles as $index => $ch) {
        $response = curl_multi_getcontent($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        if ($http_code === 200) {
            $results[$index] = json_decode($response, true);
        } else {
            $results[$index] = array('error' => "HTTP $http_code", 'response' => $response);
        }
        
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    
    curl_multi_close($mh);
    return $results;
}
function batchInsertCustomers($pdo, $shop, $customers) {
    if (empty($customers)) {
        return 0;
    }
    
    $sql = "INSERT INTO customers (
        shop, customer_id, email, first_name, last_name, phone,
        total_orders, total_spent, last_order_date,
        customer_type, status, accepts_marketing, is_unsubscribed, created_at
    ) VALUES ";
    
    $values = array();
    $params = array();
    $paramIndex = 0;
    
    foreach ($customers as $customer) {
        $paramIndex++;
        $values[] = "(:shop{$paramIndex}, :customer_id{$paramIndex}, :email{$paramIndex}, :first_name{$paramIndex}, :last_name{$paramIndex}, :phone{$paramIndex}, :total_orders{$paramIndex}, :total_spent{$paramIndex}, :last_order_date{$paramIndex}, :customer_type{$paramIndex}, 'not_sent', 0, 0, :created_at{$paramIndex})";
        $params[":shop{$paramIndex}"] = $shop;
        $params[":customer_id{$paramIndex}"] = $customer['customer_id'];
        $params[":email{$paramIndex}"] = $customer['email'];
        $params[":first_name{$paramIndex}"] = $customer['first_name'];
        $params[":last_name{$paramIndex}"] = $customer['last_name'];
        $params[":phone{$paramIndex}"] = $customer['phone'];
        $params[":total_orders{$paramIndex}"] = $customer['total_orders'];
        $params[":total_spent{$paramIndex}"] = $customer['total_spent'];
        $params[":last_order_date{$paramIndex}"] = $customer['last_order_date'];
        $params[":customer_type{$paramIndex}"] = $customer['customer_type'];
        $params[":created_at{$paramIndex}"] = $customer['created_at'];
    }
    
    $sql .= implode(', ', $values);
    $sql .= " ON DUPLICATE KEY UPDATE 
        email = VALUES(email),
        first_name = VALUES(first_name),
        last_name = VALUES(last_name),
        phone = VALUES(phone),
        total_orders = VALUES(total_orders),
        total_spent = VALUES(total_spent),
        last_order_date = VALUES(last_order_date),
        customer_type = VALUES(customer_type),
        updated_at = CURRENT_TIMESTAMP";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}

function saveCustomer($pdo, $shop, $customer) {
    $customerId = preg_replace('/^gid:\/\/shopify\/Customer\//', '', $customer['id']);
    
    $email = isset($customer['email']) ? $customer['email'] : null;
    $firstName = isset($customer['firstName']) ? $customer['firstName'] : '';
    $lastName = isset($customer['lastName']) ? $customer['lastName'] : '';
    $phone = isset($customer['phone']) ? $customer['phone'] : null;
    $totalOrders = isset($customer['numberOfOrders']) ? $customer['numberOfOrders'] : 0;
    $totalSpent = 0;
    if (isset($customer['amountSpent']['amount'])) {
        $totalSpent = floatval($customer['amountSpent']['amount']);
    }
    $lastOrderDate = null;
    if (isset($customer['lastOrder']['createdAt'])) {
        $lastOrderDate = convertShopifyDateToMySQL($customer['lastOrder']['createdAt']);
    }
    $createdAt = null;
    if (isset($customer['createdAt'])) {
        $createdAt = convertShopifyDateToMySQL($customer['createdAt']);
    }
    $customerType = getCustomerType($totalOrders);
    
    return array(
        'customer_id' => $customerId,
        'email' => $email,
        'first_name' => $firstName,
        'last_name' => $lastName,
        'phone' => $phone,
        'total_orders' => $totalOrders,
        'total_spent' => $totalSpent,
        'last_order_date' => $lastOrderDate,
        'customer_type' => $customerType,
        'created_at' => $createdAt
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $startTime = microtime(true);
        set_time_limit(1800);
        ini_set('memory_limit', '1G');
        
        $stats = array(
            'fetched' => 0,
            'saved' => 0,
            'vip' => 0,
            'regular' => 0,
            'new' => 0
        );
        $cursors = array();
        $hasNextPage = true;
        $after = null;
        
        error_log("SYNC: Fetching page cursors...");
        $cursorQuery = '
query GetCursors($first: Int!, $after: String) {
  customers(first: $first, after: $after) {
    pageInfo {
      hasNextPage
      endCursor
    }
  }
}';
        
        while ($hasNextPage) {
            $variables = array('first' => 250, 'after' => $after);
            $result = executeGraphQLQuery($access_token, $shop, $cursorQuery, $variables);
            
            if (!$result['success']) {
                throw new Exception('Failed to get cursors: ' . json_encode($result['error']));
            }
            
            $pageInfo = $result['data']['data']['customers']['pageInfo'];
            $hasNextPage = $pageInfo['hasNextPage'];
            $after = $pageInfo['endCursor'];
            
            if ($after) {
                $cursors[] = $after;
            }
            
            if (count($cursors) > 500) break;
        }
        
        $totalPages = count($cursors) + 1;
        error_log("SYNC: Found " . $totalPages . " pages to fetch");
        
        $queries = array();
        $afterCursor = null;
        
        $queries[] = array(
            'query' => '
query GetCustomers($first: Int!) {
  customers(first: $first) {
    edges {
      cursor
      node {
        id
        firstName
        lastName
        email
        phone
        createdAt
        numberOfOrders
        amountSpent { amount currencyCode }
        lastOrder: orders(first: 1, sortKey: CREATED_AT, reverse: true) {
          edges { node { createdAt } }
        }
      }
    }
    pageInfo { hasNextPage endCursor }
  }
}',
            'variables' => array('first' => 250)
        );
        foreach ($cursors as $cursor) {
            $queries[] = array(
                'query' => '
query GetCustomers($first: Int!, $after: String!) {
  customers(first: $first, after: $after) {
    edges {
      cursor
      node {
        id
        firstName
        lastName
        email
        phone
        createdAt
        numberOfOrders
        amountSpent { amount currencyCode }
        lastOrder: orders(first: 1, sortKey: CREATED_AT, reverse: true) {
          edges { node { createdAt } }
        }
      }
    }
    pageInfo { hasNextPage endCursor }
  }
}',
                'variables' => array('first' => 250, 'after' => $cursor)
            );
        }
        $batchSize = 10;
        $allCustomers = array();
        
        for ($i = 0; $i < count($queries); $i += $batchSize) {
            $batch = array_slice($queries, $i, $batchSize);
            error_log("SYNC: Processing batch " . (floor($i / $batchSize) + 1) . " of " . ceil(count($queries) / $batchSize));
            
            $results = executeParallelGraphQLRequests($access_token, $shop, $batch);
            
            foreach ($results as $result) {
                if (isset($result['error'])) {
                    error_log("SYNC: Error in batch - " . json_encode($result['error']));
                    continue;
                }
                
                if (isset($result['data']['customers']['edges'])) {
                    $edges = $result['data']['customers']['edges'];
                    foreach ($edges as $edge) {
                        $customer = $edge['node'];
                        if (isset($customer['lastOrder']['edges'][0]['node']['createdAt'])) {
                            $customer['lastOrder']['createdAt'] = $customer['lastOrder']['edges'][0]['node']['createdAt'];
                        }
                        $allCustomers[] = $customer;
                        $stats['fetched']++;
                    }
                }
            }
            usleep(500000);
        }
        
        error_log("SYNC: Fetched " . $stats['fetched'] . " customers. Now saving to database...");
        $batchInsertSize = 500;
        $customerBatch = array();
        $customerData = array();
        
        foreach ($allCustomers as $customer) {
            $customerData[] = saveCustomer($pdo, $shop, $customer);
            
            if (count($customerData) >= $batchInsertSize) {
                $saved = batchInsertCustomers($pdo, $shop, $customerData);
                $stats['saved'] += $saved;
                foreach ($customerData as $cd) {
                    $type = $cd['customer_type'];
                    switch ($type) {
                        case 'vip': $stats['vip']++; break;
                        case 'regular': $stats['regular']++; break;
                        case 'new': $stats['new']++; break;
                    }
                }
                
                $customerData = array();
            }
        }
        if (!empty($customerData)) {
            $saved = batchInsertCustomers($pdo, $shop, $customerData);
            $stats['saved'] += $saved;
            
            foreach ($customerData as $cd) {
                $type = $cd['customer_type'];
                switch ($type) {
                    case 'vip': $stats['vip']++; break;
                    case 'regular': $stats['regular']++; break;
                    case 'new': $stats['new']++; break;
                }
            }
        }
        
        $endTime = microtime(true);
        $duration = round($endTime - $startTime, 2);
        
        error_log("SYNC: Completed in {$duration} seconds - Fetched: " . $stats['fetched'] . ", Saved: " . $stats['saved']);
        
        echo json_encode(array(
            'success' => true,
            'message' => "Sync completed successfully in {$duration} seconds!",
            'stats' => $stats,
            'duration_seconds' => $duration
        ));
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(array(
            'success' => false,
            'message' => 'Sync failed: ' . $e->getMessage()
        ));
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM customers WHERE shop = ?");
        $stmt->execute(array($shop));
        $total = $stmt->fetchColumn();
        
        echo json_encode(array(
            'success' => true,
            'has_customers' => $total > 0,
            'total_customers' => $total
        ));
    } catch (Exception $e) {
        echo json_encode(array(
            'success' => true,
            'has_customers' => false,
            'total_customers' => 0
        ));
    }
    exit;
}
?>