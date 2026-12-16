<?php
/**
 * Plugin Name: Listed Companies Directory (Pro - Admin Power)
 * Description: Enterprise directory with Admin Search, Pagination, CSV Import, and High-Performance Frontend Search.
 * Version: 3.0.0
 * Author: MarketBandhu
 */

if (!defined('ABSPATH')) exit;

class Listed_Companies_Directory_Pro {

    private $table;
    private $api_url;
    private $cache_dir;

    public function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . 'listed_companies';
        
        // Setup paths
        $this->api_url = plugin_dir_url(__FILE__) . 'search-api.php';
        $this->cache_dir = plugin_dir_path(__FILE__) . 'cache/';

        register_activation_hook(__FILE__, [$this, 'activate']);
        
        add_action('admin_menu', [$this, 'admin_menu']);
        add_shortcode('company_search', [$this, 'shortcode']);
        
        // New Alphabet Shortcode & AJAX
        add_shortcode('listed_company_by_alpahabet', [$this, 'alphabet_shortcode']);
        add_action('wp_ajax_nopriv_lcd_get_by_alphabet', [$this, 'ajax_get_by_alphabet']);
        add_action('wp_ajax_lcd_get_by_alphabet', [$this, 'ajax_get_by_alphabet']);
    }

    /** ---------------- ACTIVATE ---------------- */
    public function activate() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$this->table} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_name VARCHAR(255) NOT NULL,
            company_url VARCHAR(2048) DEFAULT NULL,
            symbol VARCHAR(50),
            isin VARCHAR(20) UNIQUE,
            bse_code VARCHAR(20),
            nse_symbol VARCHAR(50),
            exchange ENUM('NSE','BSE','BOTH') DEFAULT 'BOTH',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FULLTEXT KEY ft_search (company_name, symbol, isin, bse_code, nse_symbol),
            KEY exchange (exchange)
        ) $charset;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /** ---------------- ADMIN MENU ---------------- */
    public function admin_menu() {
        add_menu_page('Listed Companies', 'Listed Companies', 'manage_options',
            'listed-companies', [$this, 'admin_page'], 'dashicons-building', 25);
    }

    /** ---------------- HELPER: CLEAR CACHE ---------------- */
    private function clear_cache() {
        // 1. Clear File Cache
        if (is_dir($this->cache_dir)) {
            $files = glob($this->cache_dir . '*', GLOB_MARK);
            foreach ($files as $file) {
                if (!is_dir($file)) @unlink($file);
            }
        }
        // 2. Clear Object Cache (Redis)
        if (function_exists('wp_cache_flush')) { 
            wp_cache_flush(); 
        }
    }

    /** ---------------- ADMIN PAGE (FULL FEATURES) ---------------- */
    public function admin_page() {
        global $wpdb;
        $message = '';
        $edit_data = null;

        // --- 1. HANDLE ACTIONS (Save/Delete/Import) ---

        // DELETE
        if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
            check_admin_referer('delete_company_' . $_GET['id']);
            $wpdb->delete($this->table, ['id' => intval($_GET['id'])]);
            $this->clear_cache(); 
            $message = '<div class="updated"><p>Company deleted. Cache cleared.</p></div>';
        }

        // CSV IMPORT
        if (isset($_POST['import_csv'])) {
            check_admin_referer('import_csv_nonce');
            if (!empty($_FILES['csv_file']['tmp_name'])) {
                $file = fopen($_FILES['csv_file']['tmp_name'], 'r');
                $headers = fgetcsv($file);
                $map = array_flip($headers);
                $required = ['company_name', 'isin'];
                
                $valid_header = true;
                foreach($required as $req) if (!isset($map[$req])) $valid_header = false;

                if ($valid_header) {
                    $imported = 0; $updated = 0;
                    while (($row = fgetcsv($file)) !== FALSE) {
                        $data = [
                            'company_name' => isset($map['company_name']) ? sanitize_text_field($row[$map['company_name']]) : '',
                            'isin'         => isset($map['isin']) ? sanitize_text_field($row[$map['isin']]) : '',
                            'symbol'       => isset($map['symbol']) ? sanitize_text_field($row[$map['symbol']]) : '',
                            'nse_symbol'   => isset($map['nse_symbol']) ? sanitize_text_field($row[$map['nse_symbol']]) : '',
                            'bse_code'     => isset($map['bse_code']) ? sanitize_text_field($row[$map['bse_code']]) : '',
                            'exchange'     => isset($map['exchange']) ? sanitize_text_field($row[$map['exchange']]) : 'BOTH',
                            'company_url'  => isset($map['company_url']) ? esc_url_raw($row[$map['company_url']]) : '',
                        ];

                        if ($data['company_name'] && $data['isin']) {
                            $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table} WHERE isin = %s", $data['isin']));
                            if ($exists) {
                                $wpdb->update($this->table, $data, ['id' => $exists]);
                                $updated++;
                            } else {
                                $wpdb->insert($this->table, $data);
                                $imported++;
                            }
                        }
                    }
                    fclose($file);
                    $this->clear_cache();
                    $message = "<div class='updated'><p>Import: $imported added, $updated updated.</p></div>";
                } else {
                    $message = '<div class="error"><p>Invalid CSV. Missing headers.</p></div>';
                }
            }
        }

        // SAVE / UPDATE SINGLE
        if (isset($_POST['save_company'])) {
            check_admin_referer('save_company_nonce');
            $data = [
                'company_name' => sanitize_text_field($_POST['company_name']),
                'company_url'  => esc_url_raw($_POST['company_url']),
                'symbol'       => sanitize_text_field($_POST['symbol']),
                'nse_symbol'   => sanitize_text_field($_POST['nse_symbol']),
                'isin'         => sanitize_text_field($_POST['isin']),
                'bse_code'     => sanitize_text_field($_POST['bse_code']),
                'exchange'     => sanitize_text_field($_POST['exchange'])
            ];

            if (!empty($_POST['company_id'])) {
                $wpdb->update($this->table, $data, ['id' => intval($_POST['company_id'])]);
                $message = '<div class="updated"><p>Company updated.</p></div>';
            } else {
                $wpdb->insert($this->table, $data);
                $message = '<div class="updated"><p>Company added.</p></div>';
            }
            $this->clear_cache();
        }

        // FETCH FOR EDIT
        if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
            $edit_data = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE id = %d", $_GET['id']));
        }

        // --- 2. ADMIN SEARCH & PAGINATION LOGIC ---
        
        // Search Query
        $search_q = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
        $where_sql = "1=1";
        if ($search_q) {
            $like = '%' . $wpdb->esc_like($search_q) . '%';
            $where_sql .= $wpdb->prepare(" AND (company_name LIKE %s OR symbol LIKE %s OR isin LIKE %s)", $like, $like, $like);
        }

        // Pagination
        $per_page = 100;
        $current_page = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1;
        $offset = ($current_page - 1) * $per_page;

        // Get Total Count
        $total_items = $wpdb->get_var("SELECT COUNT(*) FROM {$this->table} WHERE $where_sql");
        $total_pages = ceil($total_items / $per_page);

        // Get Data
        $all_companies = $wpdb->get_results("SELECT * FROM {$this->table} WHERE $where_sql ORDER BY id DESC LIMIT $per_page OFFSET $offset");
        
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline">Listed Companies Directory</h1>
            <?= $message ?>
            
            <form method="get" style="float:right; margin-bottom:10px;">
                <input type="hidden" name="page" value="listed-companies">
                <input type="search" name="s" value="<?= esc_attr($search_q) ?>" placeholder="Search name, symbol, ISIN...">
                <button class="button">Search Companies</button>
            </form>
            <div style="clear:both;"></div>

            <div style="display: flex; gap: 20px; flex-wrap: wrap; margin-top: 20px;">
                
                <div class="card" style="flex: 1; min-width: 300px; padding: 20px;">
                    <h2><?= $edit_data ? 'Edit Company' : 'Add Single Company' ?></h2>
                    <form method="post" action="admin.php?page=listed-companies<?= $current_page > 1 ? '&paged='.$current_page : '' ?>">
                        <?php wp_nonce_field('save_company_nonce'); ?>
                        <input type="hidden" name="company_id" value="<?= $edit_data ? esc_attr($edit_data->id) : '' ?>">
                        
                        <p>
                            <label><strong>Name (Required):</strong></label><br>
                            <input type="text" required name="company_name" style="width:100%" value="<?= $edit_data ? esc_attr($edit_data->company_name) : '' ?>">
                        </p>
                        <p>
                            <label><strong>ISIN (Required/Unique):</strong></label><br>
                            <input type="text" required name="isin" style="width:100%" value="<?= $edit_data ? esc_attr($edit_data->isin) : '' ?>">
                        </p>
                        <p>
                            <label><strong>Website URL (Optional):</strong></label><br>
                            <input type="url" name="company_url" style="width:100%" placeholder="https://..." value="<?= $edit_data ? esc_attr($edit_data->company_url) : '' ?>">
                        </p>
                        <p>
                            <label><strong>Codes:</strong></label><br>
                            <input type="text" name="symbol" placeholder="Symbol" value="<?= $edit_data ? esc_attr($edit_data->symbol) : '' ?>" style="width:30%">
                            <input type="text" name="nse_symbol" placeholder="NSE Code" value="<?= $edit_data ? esc_attr($edit_data->nse_symbol) : '' ?>" style="width:30%">
                            <input type="text" name="bse_code" placeholder="BSE Code" value="<?= $edit_data ? esc_attr($edit_data->bse_code) : '' ?>" style="width:30%">
                        </p>
                        <p>
                            <label><strong>Exchange:</strong></label><br>
                            <select name="exchange">
                                <option value="BOTH" <?= ($edit_data && $edit_data->exchange == 'BOTH') ? 'selected' : '' ?>>NSE + BSE</option>
                                <option value="NSE" <?= ($edit_data && $edit_data->exchange == 'NSE') ? 'selected' : '' ?>>NSE Only</option>
                                <option value="BSE" <?= ($edit_data && $edit_data->exchange == 'BSE') ? 'selected' : '' ?>>BSE Only</option>
                            </select>
                        </p>
                        <button class="button button-primary" name="save_company"><?= $edit_data ? 'Update Company' : 'Add Company' ?></button>
                        <?php if($edit_data): ?>
                             <a href="admin.php?page=listed-companies" class="button">Cancel</a>
                        <?php endif; ?>
                    </form>
                </div>

                <div class="card" style="flex: 1; min-width: 300px; padding: 20px; background-color: #f9f9f9; border-left: 4px solid #0073aa;">
                    <h2>Bulk Import (CSV)</h2>
                    <p><strong>Required Headers:</strong> company_name, isin</p>
                    <p><strong>Optional:</strong> symbol, nse_symbol, bse_code, exchange, company_url</p>
                    <form method="post" enctype="multipart/form-data" action="admin.php?page=listed-companies">
                        <?php wp_nonce_field('import_csv_nonce'); ?>
                        <input type="file" name="csv_file" accept=".csv" required style="margin: 15px 0;">
                        <br>
                        <button class="button button-secondary" name="import_csv">Upload & Import</button>
                    </form>
                </div>
            </div>

            <br><hr>
<form method="get" style="float:right; margin-bottom:10px;">
                <input type="hidden" name="page" value="listed-companies">
                <input type="search" name="s" value="<?= esc_attr($search_q) ?>" placeholder="Search name, symbol, ISIN...">
                <button class="button">Search Companies</button>
            </form>
			<br><hr>
			
            <h2>Company List (Total: <?= $total_items ?>)</h2>
            
            <?php if ($total_pages > 1): ?>
                <div class="tablenav top">
                    <div class="tablenav-pages">
                        <span class="displaying-num"><?= $total_items ?> items</span>
                        <?php
                        $page_links = paginate_links([
                            'base' => add_query_arg('paged', '%#%'),
                            'format' => '',
                            'prev_text' => '&laquo;',
                            'next_text' => '&raquo;',
                            'total' => $total_pages,
                            'current' => $current_page
                        ]);
                        if ($page_links) echo "<span class='pagination-links'>$page_links</span>";
                        ?>
                    </div>
                </div>
            <?php endif; ?>

            <table class="wp-list-table widefat fixed striped">
                <thead><tr><th>ID</th><th>Company Name</th><th>ISIN</th><th>Codes</th><th>Exchange</th><th>Actions</th></tr></thead>
                <tbody>
                    <?php if (!empty($all_companies)): foreach ($all_companies as $c): ?>
                    <tr>
                        <td><?= $c->id ?></td>
                        <td>
                            <strong><?= esc_html($c->company_name) ?></strong>
                            <?php if (!empty($c->company_url)): ?>
                                <br><a href="<?= esc_url($c->company_url) ?>" target="_blank" style="font-size:11px; text-decoration:none;">Visit Site &rarr;</a>
                            <?php endif; ?>
                        </td>
                        <td><?= esc_html($c->isin) ?></td>
                        <td><?= $c->symbol ?: '-' ?> <br><span style="font-size:11px;color:#666">N:<?= $c->nse_symbol?:'-' ?> B:<?= $c->bse_code?:'-' ?></span></td>
                        <td><?= esc_html($c->exchange) ?></td>
                        <td>
                            <a href="admin.php?page=listed-companies&action=edit&id=<?= $c->id ?>&paged=<?= $current_page ?>" class="button button-small">Edit</a>
                            <a href="<?= wp_nonce_url('admin.php?page=listed-companies&action=delete&id=' . $c->id, 'delete_company_' . $c->id) ?>" onclick="return confirm('Delete?')" class="button button-small button-link-delete">Delete</a>
                        </td>
                    </tr>
                    <?php endforeach; else: ?><tr><td colspan="6">No companies found.</td></tr><?php endif; ?>
                </tbody>
            </table>
            
            <?php if ($total_pages > 1): ?>
                <div class="tablenav bottom">
                    <div class="tablenav-pages">
                        <span class="pagination-links"><?= $page_links ?></span>
                    </div>
                </div>
            <?php endif; ?>

        </div>
        <?php
    }

    /** ---------------- FRONTEND SHORTCODE ---------------- */
    public function shortcode() {
        ob_start(); ?>
        
        <style>
            .lcd-search-wrapper { background-color:#e6ecff; border:1px solid #ebd08d; border-radius:4px; padding:15px 20px; display:flex; align-items:center; gap:20px; margin-bottom:20px; }
            .lcd-label { font-weight:800; color:#5a4e1d; font-size:18px; white-space:nowrap; min-width:180px; }
            .lcd-input { flex-grow:1; padding:10px 15px; border:1px solid #ccd0d5; border-radius:4px; background-color:#f0f2f5; font-size:16px; width:100%; outline:none; }
            .lcd-input:focus { background-color:#fff; border-color:#0073aa; }
            .lcd-results { border-top:3px solid #0073aa; }
            .lcd-result-item { display:flex; align-items:center; justify-content:space-between; padding:15px 10px; background:#fff; border-bottom:1px solid #eee; }
            .lcd-result-item:hover { background-color:#f9fbfd; }
            .lcd-company-name { font-size:18px; font-weight:600; color:#0073aa; display:block; margin-bottom:5px; text-decoration:none; }
            .lcd-company-name:hover { text-decoration:underline;  }
            .lcd-meta { font-size:13px; color:#555; display:flex; gap:15px; flex-wrap:wrap; }
            .lcd-meta span { background:#f4f4f4; padding:2px 6px; border-radius:3px; border:1px solid #ddd; }
            .lcd-badge { padding:6px 12px; border-radius:4px; font-size:12px; font-weight:bold; color:white; margin-left:10px; min-width:80px; text-align:center; }
            .badge-nse { background-color:#28a745; } .badge-bse { background-color:#dc3545; } .badge-both { background-color:#0073aa; }
            #loadMore { background-color:#0073aa; color:#fff; border:none; padding:10px 25px; font-size:14px; font-weight:600; border-radius:4px; cursor:pointer; margin-top:20px; display:none; }
            @media (max-width:600px) { .lcd-search-wrapper { flex-direction:column; align-items:stretch; } .lcd-result-item { flex-direction:column; align-items:flex-start; } .lcd-badge { margin-left:0; margin-top:10px; } }
        </style>
        
        <div class="lcd-search-wrapper">
            <div class="lcd-label">Search Stock:</div>
            <input id="q" class="lcd-input" placeholder="Enter Security Name / ISIN / NSE Symbol / BSE Code">
        </div>
        <div id="company-results" class="lcd-results"></div>
        <div style="text-align:center;"><button id="loadMore">Load More Results</button></div>

        <script>
        document.addEventListener('DOMContentLoaded', function() {
            let page = 1;
            const q = document.getElementById('q');
            const results = document.getElementById('company-results');
            const loadMore = document.getElementById('loadMore');
            const apiUrl = "<?= $this->api_url ?>";

            function search(reset=false){
                if(reset){ page=1; results.innerHTML=''; }
                
                const formData = new FormData();
                formData.append('q', q.value);
                formData.append('page', page);

                fetch(apiUrl, { method: "POST", body: formData })
                .then(r => r.json())
                .then(data => {
                    const items = data.results || [];
                    const hasMore = (typeof data.has_more !== 'undefined') ? data.has_more : false;

                    if(items.length > 0){
                        let html = '';
                        items.forEach(item => {
                            const exClass = (item.exchange === 'BOTH') ? 'badge-both' : 'badge-' + item.exchange.toLowerCase();
                            const exLabel = (item.exchange === 'BOTH') ? 'NSE & BSE' : item.exchange;
                            let nameHtml = item.company_url ? `<a href="${item.company_url}" target="_blank" class="lcd-company-name">${item.company_name}</a>` : `<span class="lcd-company-name">${item.company_name}</span>`;
                            let metaHtml = '';
                            if(item.isin) metaHtml += `<span>ISIN: ${item.isin}</span>`;
                            if(item.bse_code) metaHtml += `<span>BSE: ${item.bse_code}</span>`;
                            if(item.nse_symbol) metaHtml += `<span>NSE: ${item.nse_symbol}</span>`;

                            html += `<div class="lcd-result-item"><div class="lcd-company-info">${nameHtml}<div class="lcd-meta">${metaHtml}</div></div><span class="lcd-badge ${exClass}">${exLabel}</span></div>`;
                        });
                        results.insertAdjacentHTML('beforeend', html);
                        loadMore.style.display = hasMore ? 'inline-block' : 'none';
                    } else {
                        loadMore.style.display = 'none';
                        if(reset && q.value) results.innerHTML = '<div style="padding:20px; color:#888; text-align:center;">No listed companies found.</div>';
                    }
                }).catch(err => console.error(err));
            }
            let timeout;
            q.onkeyup = () => { clearTimeout(timeout); timeout = setTimeout(() => search(true), 300); };
            loadMore.onclick = () => { page++; search(); }
        });
        </script>
        <?php
        return ob_get_clean();
    }

    /** ---------------- ALPHABET SHORTCODE & AJAX ---------------- */
    public function alphabet_shortcode() {
        ob_start(); ?>
        <style>
            .lcd-alpha-filter { display: flex; flex-wrap: wrap; gap: 5px; margin-bottom: 20px; }
            .lcd-alpha-btn { padding: 8px 15px; border: 1px solid #0073aa; background: #fff; color: #0073aa; cursor: pointer; border-radius: 4px; text-align: center; font-weight: bold; transition: all 0.2s;}
            .lcd-alpha-btn:hover {  color: white; border-color: #0073aa; }
			.lcd-alpha-btn.active { background: #0073aa; color: white; border-color: #0073aa; }
            .lcd-alpha-results { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 10px; }
            .lcd-alpha-company { padding: 10px; border: 1px solid #eee; background: #fff; border-radius: 4px; box-shadow: 0 1px 3px rgba(0,0,0,0.05);}
            .lcd-alpha-company a { text-decoration: none;  font-weight: 600; display:block;}
            .lcd-alpha-company a:hover { text-decoration: underline; }
            .lcd-alpha-loading { text-align: center; padding: 20px; color: #888; display: none; }
        </style>
        
        <div class="lcd-alpha-filter">
            <button class="lcd-alpha-btn" data-char="0-9">0-9</button>
            <?php foreach(range('A', 'Z') as $char): ?>
                <button class="lcd-alpha-btn" data-char="<?= $char ?>"><?= $char ?></button>
            <?php endforeach; ?>
        </div>
        
        <div id="lcd-alpha-loader" class="lcd-alpha-loading">Loading...</div>
        <div id="lcd-alpha-results-container" class="lcd-alpha-results"></div>

        <script>
        document.addEventListener('DOMContentLoaded', function() {
            const btns = document.querySelectorAll('.lcd-alpha-btn');
            const container = document.getElementById('lcd-alpha-results-container');
            const loader = document.getElementById('lcd-alpha-loader');
            
            btns.forEach(btn => {
                btn.addEventListener('click', function() {
                    btns.forEach(b => b.classList.remove('active'));
                    this.classList.add('active');
                    
                    const char = this.getAttribute('data-char');
                    container.innerHTML = '';
                    loader.style.display = 'block';
                    
                    const formData = new FormData();
                    formData.append('action', 'lcd_get_by_alphabet');
                    formData.append('char', char);
                    
                    fetch('<?= admin_url('admin-ajax.php') ?>', {
                        method: 'POST',
                        body: formData
                    })
                    .then(res => res.json())
                    .then(data => {
                        loader.style.display = 'none';
                        if(data.success && data.data.length > 0) {
                            let html = '';
                            data.data.forEach(item => {
                                let link = item.company_url ? item.company_url : 'javascript:void(0);';
                                let target = item.company_url ? 'target="_blank"' : '';
                                html += `<div class="lcd-alpha-company"><a href="${link}" ${target}>${item.company_name}</a></div>`;
                            });
                            container.innerHTML = html;
                        } else {
                            container.innerHTML = '<div style="grid-column: 1 / -1; padding: 20px; text-align: center; color: #888;">No companies found.</div>';
                        }
                    })
                    .catch(err => {
                        loader.style.display = 'none';
                        console.error(err);
                    });
                });
            });

          
            const defaultBtn = document.querySelector('.lcd-alpha-btn[data-char="0-9"]');
            if (defaultBtn) {
                defaultBtn.click();
            }
        });
        </script>
        <?php
        return ob_get_clean();
    }

    public function ajax_get_by_alphabet() {
        global $wpdb;
        $char = isset($_POST['char']) ? sanitize_text_field($_POST['char']) : '';
        
        if ($char === '0-9') {
            $where = "company_name REGEXP '^[0-9]'";
        } else {
            $char = substr($char, 0, 1);
            $like = $wpdb->esc_like($char) . '%';
            $where = $wpdb->prepare("company_name LIKE %s", $like);
        }
        
        $results = $wpdb->get_results("SELECT company_name, company_url FROM {$this->table} WHERE $where ORDER BY company_name ASC");
        
        wp_send_json_success($results);
    }
}

new Listed_Companies_Directory_Pro();