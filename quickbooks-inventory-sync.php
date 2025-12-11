<?php
/**
 * Plugin Name: QuickBooks Inventory Sync
 * Description: Custom sync solution for QuickBooks inventory to WordPress
 * Version: 1.0.0
 * Author: Your Name
 */

// Prevent direct access
if (!defined('ABSPATH')) exit;

class QB_WP_Inventory_Sync {

    private $table_name;
    private $qb_client_id;
    private $qb_client_secret;
    private $qb_redirect_uri;
    private $encryption_key;

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'qb_inventory';

        // Set encryption key (use WordPress salt for security)
        $this->encryption_key = wp_salt('auth');

        // Get settings from WordPress options (decrypt sensitive data)
        $this->qb_client_id = $this->decrypt_data(get_option('qb_client_id'));
        $this->qb_client_secret = $this->decrypt_data(get_option('qb_client_secret'));
        $this->qb_redirect_uri = admin_url('admin.php?page=qb-inventory-sync&action=callback');

        // Hooks
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'handle_oauth_callback'));
        add_action('qb_sync_inventory_cron', array($this, 'sync_inventory'));
        add_action('rest_api_init', array($this, 'register_rest_routes'));

        // Activation/Deactivation
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));
    }

    // Encryption/Decryption methods for sensitive data
    private function encrypt_data($data) {
        if (empty($data)) {
            return '';
        }

        $method = 'AES-256-CBC';
        $key = hash('sha256', $this->encryption_key);
        $iv = substr(hash('sha256', $this->encryption_key), 0, 16);

        $encrypted = openssl_encrypt($data, $method, $key, 0, $iv);
        return base64_encode($encrypted);
    }

    private function decrypt_data($encrypted_data) {
        if (empty($encrypted_data)) {
            return '';
        }

        // Check if data is already decrypted (for backward compatibility)
        if (strpos($encrypted_data, 'QB') === 0 || strlen($encrypted_data) < 30) {
            return $encrypted_data;
        }

        $method = 'AES-256-CBC';
        $key = hash('sha256', $this->encryption_key);
        $iv = substr(hash('sha256', $this->encryption_key), 0, 16);

        $decrypted = openssl_decrypt(base64_decode($encrypted_data), $method, $key, 0, $iv);
        return $decrypted ? $decrypted : $encrypted_data;
    }

    private function is_woocommerce_active() {
        return class_exists('WooCommerce');
    }

    public function activate() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$this->table_name} (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            qb_item_id varchar(255) NOT NULL,
            sku varchar(100),
            name varchar(255) NOT NULL,
            description text,
            unit_price decimal(10,2),
            quantity_on_hand int(11),
            inventory_start_date date,
            last_sync datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            active tinyint(1) DEFAULT 1,
            PRIMARY KEY  (id),
            UNIQUE KEY qb_item_id (qb_item_id)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        // Create log table
        $log_table = $wpdb->prefix . 'qb_sync_log';
        $log_sql = "CREATE TABLE IF NOT EXISTS {$log_table} (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            action varchar(100) NOT NULL,
            message text,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id)
        ) $charset_collate;";
        dbDelta($log_sql);

        // Schedule cron job (every hour)
        if (!wp_next_scheduled('qb_sync_inventory_cron')) {
            wp_schedule_event(time(), 'hourly', 'qb_sync_inventory_cron');
        }
    }

    public function deactivate() {
        wp_clear_scheduled_hook('qb_sync_inventory_cron');
    }

    public function register_rest_routes() {
        register_rest_route('qb-inventory/v1', '/sync', array(
            'methods' => 'POST',
            'callback' => array($this, 'rest_sync_inventory'),
            'permission_callback' => function() {
                return current_user_can('manage_options');
            }
        ));

        register_rest_route('qb-inventory/v1', '/items', array(
            'methods' => 'GET',
            'callback' => array($this, 'rest_get_items'),
            'permission_callback' => function() {
                return current_user_can('manage_options');
            }
        ));
    }

    public function rest_sync_inventory($request) {
        $result = $this->sync_inventory();
        return new WP_REST_Response(array('message' => $result), 200);
    }

    public function rest_get_items($request) {
        global $wpdb;
        $items = $wpdb->get_results("SELECT * FROM {$this->table_name} ORDER BY last_sync DESC");
        return new WP_REST_Response($items, 200);
    }

    public function add_admin_menu() {
        add_menu_page(
            'QuickBooks Sync',
            'QB Inventory',
            'manage_options',
            'qb-inventory-sync',
            array($this, 'admin_page'),
            'dashicons-update',
            30
        );

        add_submenu_page(
            'qb-inventory-sync',
            'Settings',
            'Settings',
            'manage_options',
            'qb-inventory-settings',
            array($this, 'settings_page')
        );
    }

    public function admin_page() {
        global $wpdb;

        // Handle manual sync
        if (isset($_POST['manual_sync']) && check_admin_referer('qb_manual_sync')) {
            $result = $this->sync_inventory();
            echo '<div class="notice notice-success"><p>Sync completed! ' . esc_html($result) . '</p></div>';
        }

        $items = $wpdb->get_results("SELECT * FROM {$this->table_name} ORDER BY last_sync DESC LIMIT 100");
        $token_exists = get_option('qb_access_token') ? true : false;

        ?>
        <div class="wrap">
            <h1>QuickBooks Inventory Sync</h1>

            <?php if (!$token_exists): ?>
                <div class="notice notice-warning">
                    <p><strong>Not Connected:</strong> Please connect to QuickBooks to start syncing.</p>
                    <p><a href="<?php echo esc_url($this->get_authorization_url()); ?>" class="button button-primary">Connect to QuickBooks</a></p>
                </div>
            <?php else: ?>
                <div class="notice notice-success">
                    <p><strong>Connected</strong> - Last sync: <?php echo esc_html(get_option('qb_last_sync', 'Never')); ?></p>
                </div>

                <form method="post">
                    <?php wp_nonce_field('qb_manual_sync'); ?>
                    <input type="submit" name="manual_sync" class="button button-primary" value="Sync Now">
                    <a href="<?php echo esc_url(admin_url('admin.php?page=qb-inventory-sync&action=disconnect')); ?>" class="button">Disconnect</a>
                </form>
            <?php endif; ?>

            <h2>Inventory Items (<?php echo count($items); ?>)</h2>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th>SKU</th>
                        <th>Name</th>
                        <th>Unit Price</th>
                        <th>Quantity</th>
                        <th>Last Sync</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($items)): ?>
                        <tr><td colspan="6">No items synced yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($items as $item): ?>
                        <tr>
                            <td><?php echo esc_html($item->sku); ?></td>
                            <td><?php echo esc_html($item->name); ?></td>
                            <td>$<?php echo number_format($item->unit_price, 2); ?></td>
                            <td><?php echo esc_html($item->quantity_on_hand); ?></td>
                            <td><?php echo esc_html($item->last_sync); ?></td>
                            <td><?php echo $item->active ? '<span style="color: green;">●</span> Active' : '<span style="color: red;">●</span> Inactive'; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public function settings_page() {
        if (isset($_POST['save_settings']) && check_admin_referer('qb_save_settings')) {
            // Validate and sanitize inputs
            $client_id = sanitize_text_field($_POST['client_id']);
            $client_secret = sanitize_text_field($_POST['client_secret']);

            // Only update if new values provided
            if (!empty($client_id)) {
                update_option('qb_client_id', $this->encrypt_data($client_id));
            }
            if (!empty($client_secret)) {
                update_option('qb_client_secret', $this->encrypt_data($client_secret));
            }

            update_option('qb_sandbox_mode', isset($_POST['sandbox_mode']) ? 1 : 0);
            update_option('qb_sync_to_woocommerce', isset($_POST['sync_to_woocommerce']) ? 1 : 0);
            update_option('qb_woo_match_by', sanitize_text_field($_POST['woo_match_by']));
            update_option('qb_woo_create_products', isset($_POST['woo_create_products']) ? 1 : 0);
            update_option('qb_woo_manage_stock', isset($_POST['woo_manage_stock']) ? 1 : 0);
            update_option('qb_woo_update_price', isset($_POST['woo_update_price']) ? 1 : 0);

            // Log the settings change
            $this->log_action('settings_updated', 'Settings saved by ' . wp_get_current_user()->user_login);

            echo '<div class="notice notice-success"><p>Settings saved securely!</p></div>';
        }

        $woo_active = $this->is_woocommerce_active();

        // Get decrypted values for display (show masked)
        $client_id = get_option('qb_client_id');
        $client_secret = get_option('qb_client_secret');
        $client_id_display = !empty($client_id) ? 'Saved (encrypted)' : '';
        $client_secret_display = !empty($client_secret) ? '••••••••••••••••' : '';

        ?>
        <div class="wrap">
            <h1>QuickBooks Settings</h1>

            <form method="post">
                <?php wp_nonce_field('qb_save_settings'); ?>

                <h2>QuickBooks API Settings</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="client_id">Client ID</label></th>
                        <td>
                            <input type="text" name="client_id" id="client_id" value="" class="regular-text" placeholder="<?php echo esc_attr($client_id_display); ?>">
                            <p class="description">Stored encrypted. Leave blank to keep current value.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="client_secret">Client Secret</label></th>
                        <td>
                            <input type="password" name="client_secret" id="client_secret" value="" class="regular-text" placeholder="<?php echo esc_attr($client_secret_display); ?>">
                            <p class="description">Stored encrypted. Leave blank to keep current value.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="sandbox_mode">Sandbox Mode</label></th>
                        <td><input type="checkbox" name="sandbox_mode" id="sandbox_mode" <?php checked(get_option('qb_sandbox_mode'), 1); ?>> Use QuickBooks Sandbox</td>
                    </tr>
                    <tr>
                        <th>Redirect URI</th>
                        <td><code><?php echo esc_html($this->qb_redirect_uri); ?></code><br><small>Copy this URL into your QuickBooks app settings</small></td>
                    </tr>
                </table>

                <?php if ($woo_active): ?>
                <h2>WooCommerce Integration</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="sync_to_woocommerce">Enable WooCommerce Sync</label></th>
                        <td>
                            <input type="checkbox" name="sync_to_woocommerce" id="sync_to_woocommerce" <?php checked(get_option('qb_sync_to_woocommerce'), 1); ?>>
                            <label for="sync_to_woocommerce">Update WooCommerce products when syncing from QuickBooks</label>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="woo_match_by">Match Products By</label></th>
                        <td>
                            <select name="woo_match_by" id="woo_match_by">
                                <option value="sku" <?php selected(get_option('qb_woo_match_by', 'sku'), 'sku'); ?>>SKU (Recommended)</option>
                                <option value="name" <?php selected(get_option('qb_woo_match_by'), 'name'); ?>>Product Name</option>
                            </select>
                            <br><small>How to match QuickBooks items with WooCommerce products</small>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="woo_create_products">Auto-Create Products</label></th>
                        <td>
                            <input type="checkbox" name="woo_create_products" id="woo_create_products" <?php checked(get_option('qb_woo_create_products'), 1); ?>>
                            <label for="woo_create_products">Create new WooCommerce products if they don't exist</label>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="woo_manage_stock">Update Stock Quantity</label></th>
                        <td>
                            <input type="checkbox" name="woo_manage_stock" id="woo_manage_stock" <?php checked(get_option('qb_woo_manage_stock', 1), 1); ?>>
                            <label for="woo_manage_stock">Sync inventory quantities to WooCommerce</label>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="woo_update_price">Update Prices</label></th>
                        <td>
                            <input type="checkbox" name="woo_update_price" id="woo_update_price" <?php checked(get_option('qb_woo_update_price'), 1); ?>>
                            <label for="woo_update_price">Update WooCommerce prices from QuickBooks</label>
                        </td>
                    </tr>
                </table>
                <?php else: ?>
                <h2>WooCommerce Integration</h2>
                <div class="notice notice-warning inline">
                    <p><strong>WooCommerce is not active.</strong> Install and activate WooCommerce to enable product syncing.</p>
                </div>
                <?php endif; ?>

                <p class="submit">
                    <input type="submit" name="save_settings" class="button button-primary" value="Save Settings">
                </p>
            </form>

            <hr>

            <h2>Setup Instructions</h2>
            <ol>
                <li>Go to <a href="https://developer.intuit.com/" target="_blank">developer.intuit.com</a></li>
                <li>Create a new app (or use existing one)</li>
                <li>Copy your Client ID and Client Secret here</li>
                <li>Add the Redirect URI shown above to your app's settings</li>
                <li>Select "Accounting" scope in your app</li>
                <li>Click "Connect to QuickBooks" on the main page</li>
            </ol>
        </div>
        <?php
    }

    private function get_authorization_url() {
        $base_url = 'https://appcenter.intuit.com/connect/oauth2';

        $params = array(
            'client_id' => $this->qb_client_id,
            'response_type' => 'code',
            'scope' => 'com.intuit.quickbooks.accounting',
            'redirect_uri' => $this->qb_redirect_uri,
            'state' => wp_create_nonce('qb_oauth_state')
        );

        return $base_url . '?' . http_build_query($params);
    }

    public function handle_oauth_callback() {
        if (!isset($_GET['page']) || $_GET['page'] !== 'qb-inventory-sync') {
            return;
        }

        if (isset($_GET['action']) && $_GET['action'] === 'disconnect') {
            delete_option('qb_access_token');
            delete_option('qb_refresh_token');
            delete_option('qb_realm_id');
            $this->log_action('qb_disconnected', 'QuickBooks disconnected');
            wp_redirect(admin_url('admin.php?page=qb-inventory-sync'));
            exit;
        }

        if (isset($_GET['code']) && isset($_GET['realmId'])) {
            $code = sanitize_text_field($_GET['code']);
            $realm_id = sanitize_text_field($_GET['realmId']);

            // Exchange code for tokens
            $token_endpoint = 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer';

            $response = wp_remote_post($token_endpoint, array(
                'headers' => array(
                    'Authorization' => 'Basic ' . base64_encode($this->qb_client_id . ':' . $this->qb_client_secret),
                    'Content-Type' => 'application/x-www-form-urlencoded'
                ),
                'body' => array(
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $this->qb_redirect_uri
                )
            ));

            if (!is_wp_error($response)) {
                $body = json_decode(wp_remote_retrieve_body($response), true);

                if (isset($body['access_token'])) {
                    // Encrypt tokens before storing
                    update_option('qb_access_token', $this->encrypt_data($body['access_token']));
                    update_option('qb_refresh_token', $this->encrypt_data($body['refresh_token']));
                    update_option('qb_realm_id', sanitize_text_field($realm_id));
                    update_option('qb_token_expires', time() + $body['expires_in']);

                    // Log the connection
                    $this->log_action('qb_connected', 'QuickBooks connected successfully');

                    wp_redirect(admin_url('admin.php?page=qb-inventory-sync'));
                    exit;
                }
            }
        }
    }

    private function refresh_access_token() {
        $refresh_token = $this->decrypt_data(get_option('qb_refresh_token'));

        if (empty($refresh_token)) {
            return false;
        }

        $token_endpoint = 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer';

        $response = wp_remote_post($token_endpoint, array(
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode($this->qb_client_id . ':' . $this->qb_client_secret),
                'Content-Type' => 'application/x-www-form-urlencoded'
            ),
            'body' => array(
                'grant_type' => 'refresh_token',
                'refresh_token' => $refresh_token
            )
        ));

        if (is_wp_error($response)) {
            $this->log_action('token_refresh_error', $response->get_error_message());
            return false;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (isset($body['access_token'])) {
            update_option('qb_access_token', $this->encrypt_data($body['access_token']));
            update_option('qb_refresh_token', $this->encrypt_data($body['refresh_token']));
            update_option('qb_token_expires', time() + $body['expires_in']);
            $this->log_action('token_refreshed', 'Access token refreshed successfully');
            return true;
        }

        $this->log_action('token_refresh_failed', 'Failed to refresh token: ' . wp_remote_retrieve_body($response));
        return false;
    }

    private function log_action($action, $message) {
        global $wpdb;
        $log_table = $wpdb->prefix . 'qb_sync_log';

        // Check if table exists before inserting
        $table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$log_table}'") === $log_table;

        if ($table_exists) {
            $wpdb->insert($log_table, array(
                'action' => $action,
                'message' => $message,
                'created_at' => current_time('mysql')
            ));

            // Keep only last 1000 log entries
            $wpdb->query("DELETE FROM {$log_table} WHERE id NOT IN (SELECT id FROM (SELECT id FROM {$log_table} ORDER BY id DESC LIMIT 1000) AS t)");
        }

        // Also log to WordPress debug log if enabled
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log("QB Inventory Sync [{$action}]: {$message}");
        }
    }

    public function sync_inventory() {
        // Decrypt tokens
        $access_token = $this->decrypt_data(get_option('qb_access_token'));
        $realm_id = get_option('qb_realm_id');

        if (!$access_token || !$realm_id) {
            return 'Not connected to QuickBooks';
        }

        // Check if token needs refresh
        if (time() > get_option('qb_token_expires', 0)) {
            $refresh_result = $this->refresh_access_token();
            if (!$refresh_result) {
                $this->log_action('token_refresh_failed', 'Token refresh failed - manual reconnection required');
                return 'Token expired. Please reconnect to QuickBooks.';
            }
            $access_token = $this->decrypt_data(get_option('qb_access_token'));
        }

        $base_url = get_option('qb_sandbox_mode') ?
            'https://sandbox-quickbooks.api.intuit.com' :
            'https://quickbooks.api.intuit.com';

        // Query for inventory items with retry logic for transient failures
        $query = "SELECT * FROM Item WHERE Type='Inventory'";
        $url = $base_url . '/v3/company/' . $realm_id . '/query?query=' . urlencode($query);

        $response = $this->api_request_with_retry($url, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $access_token,
                'Accept' => 'application/json'
            )
        ));

        if (is_wp_error($response)) {
            $error_message = $response->get_error_message();
            $this->log_action('sync_failed', 'API request failed: ' . $error_message);
            return 'Error: ' . $error_message;
        }

        $status_code = wp_remote_retrieve_response_code($response);

        // Handle authentication failures (do NOT retry)
        if ($status_code === 401) {
            $this->log_action('auth_failed', 'Authentication failed (401) - manual reconnection required');
            delete_option('qb_access_token');
            delete_option('qb_refresh_token');
            return 'Authentication failed. Please reconnect to QuickBooks.';
        }

        if ($status_code !== 200) {
            $this->log_action('sync_failed', 'API returned status code: ' . $status_code);
            return 'Error: QuickBooks API returned status ' . $status_code;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (!isset($body['QueryResponse']['Item'])) {
            return 'No inventory items found';
        }

        global $wpdb;
        $count = 0;
        $woo_updated = 0;
        $woo_created = 0;

        foreach ($body['QueryResponse']['Item'] as $item) {
            $data = array(
                'qb_item_id' => $item['Id'],
                'sku' => isset($item['Sku']) ? $item['Sku'] : '',
                'name' => $item['Name'],
                'description' => isset($item['Description']) ? $item['Description'] : '',
                'unit_price' => isset($item['UnitPrice']) ? $item['UnitPrice'] : 0,
                'quantity_on_hand' => isset($item['QtyOnHand']) ? $item['QtyOnHand'] : 0,
                'active' => ($item['Active'] === true || $item['Active'] === 'true') ? 1 : 0
            );

            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$this->table_name} WHERE qb_item_id = %s",
                $item['Id']
            ));

            if ($existing) {
                $wpdb->update($this->table_name, $data, array('qb_item_id' => $item['Id']));
            } else {
                $wpdb->insert($this->table_name, $data);
            }
            $count++;

            // Sync to WooCommerce if enabled
            if (get_option('qb_sync_to_woocommerce') && $this->is_woocommerce_active()) {
                $result = $this->sync_to_woocommerce($data);
                if ($result === 'updated') {
                    $woo_updated++;
                } elseif ($result === 'created') {
                    $woo_created++;
                }
            }
        }

        update_option('qb_last_sync', current_time('mysql'));

        // Log sync results
        $this->log_action('inventory_synced', "Synced $count items from QuickBooks");

        // Clear WooCommerce system caches after bulk sync
        if ($woo_updated > 0 || $woo_created > 0) {
            $this->clear_woocommerce_system_caches();
        }

        $message = "Synced $count items from QuickBooks";
        if ($woo_updated > 0 || $woo_created > 0) {
            $message .= " | WooCommerce: $woo_updated updated, $woo_created created";
        }

        return $message;
    }

    // Smart retry logic for transient failures only
    private function api_request_with_retry($url, $args, $max_retries = 3) {
        $retry_count = 0;
        $base_delay = 1; // Start with 1 second

        while ($retry_count <= $max_retries) {
            $response = wp_remote_get($url, $args);

            // Success - return immediately
            if (!is_wp_error($response)) {
                $status_code = wp_remote_retrieve_response_code($response);

                // Authentication failures - do NOT retry
                if ($status_code === 401 || $status_code === 403) {
                    return $response;
                }

                // Success or client error (400s except auth) - do NOT retry
                if ($status_code < 500) {
                    return $response;
                }

                // Server error (500+) - retry with backoff
                if ($retry_count < $max_retries) {
                    $delay = $base_delay * pow(2, $retry_count); // Exponential backoff
                    $this->log_action('api_retry', "Server error {$status_code}, retrying in {$delay}s (attempt " . ($retry_count + 1) . "/{$max_retries})");
                    sleep($delay);
                    $retry_count++;
                    continue;
                }
            }

            // Network error - retry with backoff
            if (is_wp_error($response) && $retry_count < $max_retries) {
                $delay = $base_delay * pow(2, $retry_count); // Exponential backoff
                $error_msg = $response->get_error_message();
                $this->log_action('api_retry', "Network error: {$error_msg}, retrying in {$delay}s (attempt " . ($retry_count + 1) . "/{$max_retries})");
                sleep($delay);
                $retry_count++;
                continue;
            }

            // Max retries reached or non-retryable error
            return $response;
        }

        return $response;
    }

    private function sync_to_woocommerce($item_data) {
        if (!$this->is_woocommerce_active()) {
            return false;
        }

        $match_by = get_option('qb_woo_match_by', 'sku');
        $product_id = null;
        $is_variation = false;

        // Find existing WooCommerce product or variation
        if ($match_by === 'sku' && !empty($item_data['sku'])) {
            $product_id = wc_get_product_id_by_sku($item_data['sku']);

            // Check if this is a variation
            if ($product_id) {
                $product = wc_get_product($product_id);
                if ($product && $product->get_type() === 'variation') {
                    $is_variation = true;
                }
            }
        } elseif ($match_by === 'name') {
            $products = wc_get_products(array(
                'name' => $item_data['name'],
                'limit' => 1
            ));
            if (!empty($products)) {
                $product_id = $products[0]->get_id();
            }
        }

        // Handle variation updates
        if ($product_id && $is_variation) {
            return $this->update_woocommerce_variation($product_id, $item_data);
        }

        // Create new product if doesn't exist and auto-create is enabled
        if (!$product_id && get_option('qb_woo_create_products')) {
            $product = new WC_Product_Simple();
            $product->set_name($item_data['name']);

            if (!empty($item_data['sku'])) {
                $product->set_sku($item_data['sku']);
            }

            if (!empty($item_data['description'])) {
                $product->set_description($item_data['description']);
            }

            if (get_option('qb_woo_update_price') && $item_data['unit_price'] > 0) {
                $product->set_regular_price($item_data['unit_price']);
            }

            if (get_option('qb_woo_manage_stock', 1)) {
                $product->set_manage_stock(true);
                $product->set_stock_quantity($item_data['quantity_on_hand']);
                $product->set_stock_status($item_data['quantity_on_hand'] > 0 ? 'instock' : 'outofstock');
            }

            $product->set_status($item_data['active'] ? 'publish' : 'draft');
            $product->save();

            return 'created';
        }

        // Update existing simple product
        if ($product_id) {
            $product = wc_get_product($product_id);

            if ($product) {
                // Update stock quantity
                if (get_option('qb_woo_manage_stock', 1)) {
                    $product->set_manage_stock(true);
                    $product->set_stock_quantity($item_data['quantity_on_hand']);
                    $product->set_stock_status($item_data['quantity_on_hand'] > 0 ? 'instock' : 'outofstock');
                }

                // Update price if enabled
                if (get_option('qb_woo_update_price') && $item_data['unit_price'] > 0) {
                    $product->set_regular_price($item_data['unit_price']);
                }

                $product->save();

                return 'updated';
            }
        }

        return false;
    }

    private function update_woocommerce_variation($variation_id, $item_data) {
        $variation = wc_get_product($variation_id);

        if (!$variation || $variation->get_type() !== 'variation') {
            return false;
        }

        // Update stock quantity
        if (get_option('qb_woo_manage_stock', 1)) {
            $variation->set_manage_stock(true);
            $variation->set_stock_quantity($item_data['quantity_on_hand']);
            $variation->set_stock_status($item_data['quantity_on_hand'] > 0 ? 'instock' : 'outofstock');
        }

        // Update price if enabled
        if (get_option('qb_woo_update_price') && $item_data['unit_price'] > 0) {
            $variation->set_regular_price($item_data['unit_price']);
        }

        $variation->save();

        // Update parent product stock status
        $parent_id = $variation->get_parent_id();
        if ($parent_id) {
            $parent = wc_get_product($parent_id);
            if ($parent) {
                // Let WooCommerce recalculate parent stock status
                $parent->save();
            }
        }

        return 'updated';
    }

    private function clear_woocommerce_system_caches() {
        if (!$this->is_woocommerce_active()) {
            return;
        }

        // Clear WooCommerce transients
        wc_delete_product_transients();

        // Clear any object caches
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }

        // Clear WooCommerce cart fragments if available
        if (class_exists('WC_Cache_Helper')) {
            WC_Cache_Helper::invalidate_cache_group('products');
        }
    }
}

// Initialize the plugin
new QB_WP_Inventory_Sync();
