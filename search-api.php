<?php
/*
 * Strategy: Connects to Redis directly using raw PHP (Bypasses WP wrapper).
 * Fallback: If Redis fails, it silently uses the Database (Fail-Safe).
 */

define('SHORTINIT', true);

// 1. Load WP Configuration (For DB credentials & Redis Password)
$possible_paths = [
    __DIR__ . '/../../../wp-load.php',
    __DIR__ . '/../../../../wp-load.php',
    '/opt/bitnami/wordpress/wp-load.php',
    '/var/www/html/wp-load.php'
];

$loaded = false;
foreach ($possible_paths as $path) {
    if (file_exists($path)) {
        require_once($path);
        $loaded = true;
        break;
    }
}

if (!$loaded) {
    header('Content-Type: application/json');
    echo json_encode(['results' => [], 'error' => 'CRITICAL: wp-load.php not found.']);
    exit;
}

// 2. Load Minimal Helper (for sanitization)
require_once( ABSPATH . WPINC . '/formatting.php' );

header('Content-Type: application/json');

// --- INPUTS ---
$q_raw = isset($_POST['q']) ? sanitize_text_field($_POST['q']) : '';
$page = isset($_POST['page']) ? max(1, intval($_POST['page'])) : 1;
$limit = 3; 

// --- STEP A: TRY DIRECT REDIS CACHE (RAM) ---
$redis_active = false;
$redis = null;
$cache_key = 'lcd_search_' . md5($q_raw . '_' . $page);

// Check if PHP has Redis extension installed (Bitnami usually does)
if (class_exists('Redis')) {
    try {
        $redis = new Redis();
        // Default Bitnami/Localhost settings
        $connected = $redis->connect('127.0.0.1', 6379, 1.0); // 1.0 sec timeout
        
        // Auth if password exists in wp-config.php
        if ($connected && defined('WP_REDIS_PASSWORD')) {
            $redis->auth(WP_REDIS_PASSWORD);
        } elseif ($connected && defined('REDIS_PASSWORD')) {
            $redis->auth(REDIS_PASSWORD);
        }

        if ($connected) {
            $redis_active = true;
            // CHECK CACHE
            $cached_data = $redis->get($cache_key);
            if ($cached_data) {
                header('X-LCD-Cache: HIT-DIRECT-REDIS'); // Debug Header
                echo $cached_data; // Print JSON directly
                exit; // STOP HERE (Fastest Path)
            }
        }
    } catch (Exception $e) {
        // If Redis fails, we ignore it and proceed to DB.
        $redis_active = false;
    }
}

// --- STEP B: DB SEARCH (Backup/Miss) ---

// Connect to DB Manually (Fastest/Safest way)
if (!defined('DB_USER')) {
    echo json_encode(['results' => [], 'error' => 'DB Config missing.']);
    exit;
}

$conn = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
if ($conn->connect_error) {
    echo json_encode(['results' => [], 'error' => 'DB Connect Error.']);
    exit;
}
$conn->set_charset(DB_CHARSET);

// Search Logic
global $table_prefix;
$table_name = $table_prefix . 'listed_companies';
$offset = ($page - 1) * $limit;

$results = [];
$has_more = false;

if ($q_raw) {
    $stop_words = ['of', 'the', 'and', 'a', 'an', 'in', 'on', 'ltd', 'limited', 'pvt', 'private'];
    $words = explode(' ', $q_raw);
    $conditions = [];

    foreach($words as $word){
        $clean = trim($word);
        if($clean !== '' && !in_array(strtolower($clean), $stop_words)) {
            $safe_word = $conn->real_escape_string($clean);
            $like = "%" . $safe_word . "%";
            $conditions[] = "(company_name LIKE '$like' OR symbol LIKE '$like' OR isin LIKE '$like' OR bse_code LIKE '$like' OR nse_symbol LIKE '$like')";
        }
    }

    if (!empty($conditions)) {
        $where_sql = implode(' AND ', $conditions);
        $fetch_limit = $limit + 1;
        
        $sql = "SELECT * FROM $table_name WHERE $where_sql ORDER BY company_name ASC LIMIT $fetch_limit OFFSET $offset";
        $query = $conn->query($sql);

        if ($query) {
            while ($row = $query->fetch_assoc()) {
                $results[] = $row;
            }
            if (count($results) > $limit) {
                $has_more = true;
                array_pop($results);
            }
        }
    }
}

$response = [
    'results' => $results,
    'has_more' => $has_more
];

$json_output = json_encode($response);

// --- STEP C: SAVE TO REDIS ---
if ($redis_active && $redis) {
    // Save for 1 Hour (3600 sec)
    $redis->setex($cache_key, 3600, $json_output);
}

// Output final result
echo $json_output;
$conn->close();
exit;