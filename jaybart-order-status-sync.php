<?php
/*
Plugin Name: WooCommerce Order Status Sync
Plugin URI: https://yourwebsite.com
Description: Sync WooCommerce order statuses with external API when Orders pages load (admin + customer).
Version: 2.0
Author: Your Name
Author URI: https://yourwebsite.com
License: GPL v2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: woo-order-sync
Domain Path: /languages
Requires at least: 5.0
Tested up to: 6.5
Requires PHP: 7.4
WC requires at least: 5.0
WC tested up to: 8.8
*/

// Prevent direct access
if (!defined('ABSPATH')) exit;

// Check if WooCommerce is active
if (!in_array('woocommerce/woocommerce.php', apply_filters('active_plugins', get_option('active_plugins')))) {
    add_action('admin_notices', function() {
        echo '<div class="error"><p><strong>WooCommerce Order Status Sync</strong> requires WooCommerce to be installed and activated.</p></div>';
    });
    return;
}

class WooOrderStatusSync {
    
    public function __construct() {
        add_action('admin_menu', array($this, 'add_settings_menu'));
        add_action('admin_init', array($this, 'register_settings'));

        // Sync on Orders page load
        add_action('load-edit.php', array($this, 'maybe_sync_on_admin_orders'));
        add_action('woocommerce_account_orders_endpoint', array($this, 'maybe_sync_on_customer_orders'));

        // Meta box on single order
        add_action('add_meta_boxes', array($this, 'add_order_meta_box'));

        // Extra columns in admin Orders list
        add_filter('manage_edit-shop_order_columns', array($this, 'add_order_list_columns'));
        add_action('manage_shop_order_posts_custom_column', array($this, 'populate_order_list_columns'), 10, 2);
    }

    /** Settings menu **/
    public function add_settings_menu() {
        add_options_page(
            'Order Sync Settings',
            'Order Sync Settings',
            'manage_options',
            'woo-order-sync',
            array($this, 'settings_page')
        );
    }

    public function register_settings() {
        register_setting('woo_order_sync_settings', 'woo_api_key', array(
            'sanitize_callback' => 'sanitize_text_field'
        ));
    }

    public function settings_page() {
        $api_key = get_option('woo_api_key', '');
        ?>
        <div class="wrap">
            <h2>WooCommerce Order Status Sync Settings</h2>
            <form method="post" action="options.php">
                <?php 
                settings_fields('woo_order_sync_settings');
                do_settings_sections('woo_order_sync_settings');
                ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">API Key</th>
                        <td>
                            <input type="password" name="woo_api_key" value="<?php echo esc_attr($api_key); ?>" class="regular-text" />
                            <p class="description">Enter your API key for the external service</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
            <p><strong>Note:</strong> Sync now happens automatically when Orders pages are viewed (admin & customers).</p>
        </div>
        <?php
    }

    /** Trigger sync on admin Orders page **/
    public function maybe_sync_on_admin_orders() {
        global $typenow;
        if ($typenow === 'shop_order') {
            $this->maybe_throttled_sync();
        }
    }

    /** Trigger sync on customer My Orders page **/
    public function maybe_sync_on_customer_orders() {
        $this->maybe_throttled_sync();
    }

    /** Throttle sync to every 5 minutes **/
    private function maybe_throttled_sync() {
        $last_sync = get_option('woo_last_page_load_sync', 0);
        $now = time();

        if (($now - $last_sync) > 300) { // 5 minutes
            $this->sync_order_statuses();
            update_option('woo_last_page_load_sync', $now);
        }
    }

    /** Add transaction info to order details **/
    public function add_order_meta_box() {
        add_meta_box(
            'woo-order-sync-info',
            'External Transaction Info',
            array($this, 'order_meta_box_content'),
            'shop_order',
            'side',
            'default'
        );
    }

    public function order_meta_box_content($post) {
        $order = wc_get_order($post->ID);
        $txn_id = $order->get_meta('_external_transaction_id');
        $last_sync = $order->get_meta('_last_status_sync');
        $external_status = $order->get_meta('_external_status');

        echo '<div style="padding:10px 0;">';
        echo '<p><strong>Transaction ID:</strong><br>' . ($txn_id ? '<code>' . esc_html($txn_id) . '</code>' : '<em>Not set</em>') . '</p>';
        echo '<p><strong>External Status:</strong><br>' . ($external_status ? esc_html($external_status) : '<em>Unknown</em>') . '</p>';
        echo '<p><strong>Last Sync:</strong><br>' . ($last_sync ? date('Y-m-d H:i:s', $last_sync) : '<em>Never</em>') . '</p>';
        echo '</div>';
    }

    /** Add extra columns in Orders list **/
    public function add_order_list_columns($columns) {
        $new_columns = array();
        foreach ($columns as $key => $value) {
            $new_columns[$key] = $value;
            if ($key === 'order_status') {
                $new_columns['external_status'] = 'External Status';
                $new_columns['transaction_id'] = 'Transaction ID';
            }
        }
        return $new_columns;
    }

    public function populate_order_list_columns($column, $post_id) {
        $order = wc_get_order($post_id);

        if ($column === 'external_status') {
            $status = $order->get_meta('_external_status');
            echo $status ? esc_html($status) : '—';
        }

        if ($column === 'transaction_id') {
            $txn_id = $order->get_meta('_external_transaction_id');
            echo $txn_id ? '<code>' . esc_html(substr($txn_id, 0, 12)) . '...</code>' : '—';
        }
    }

    /** Sync all eligible orders **/
    public function sync_order_statuses() {
        $api_key = get_option('woo_api_key', '');
        if (!$api_key) return;

        $orders = wc_get_orders(array(
            'status' => array('pending', 'processing'),
            'limit'  => 30,
            'meta_query' => array(
                array(
                    'key' => '_external_transaction_id',
                    'compare' => 'EXISTS'
                )
            )
        ));

        foreach ($orders as $order) {
            $this->sync_single_order_status($order, $api_key);
            usleep(100000); // slight delay to ease API
        }

        update_option('woo_last_sync', current_time('mysql'));
    }

    /** Sync one order **/
    private function sync_single_order_status($order, $api_key) {
        $txn_id = $order->get_meta('_external_transaction_id');
        if (!$txn_id) return false;

        $last_sync = $order->get_meta('_last_status_sync');
        if ($last_sync && (time() - $last_sync) < 300) return null;

        $response = wp_remote_post('https://agent.jaybartservices.com/api/v1/fetch-other-network-transaction', array(
            'headers' => array(
                'x-api-key'    => $api_key,
                'Accept'       => 'application/json',
                'Content-Type' => 'application/json'
            ),
            'body'    => json_encode(array('transaction_id' => $txn_id)),
            'timeout' => 20
        ));

        if (is_wp_error($response)) return false;

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code !== 200 || json_last_error() !== JSON_ERROR_NONE) return false;

        if (!isset($body['order_items'][0]['status'])) return false;

        $external_status = $body['order_items'][0]['status'];
        $new_status = $this->map_external_status($external_status);

        $order->update_meta_data('_external_status', $external_status);
        $order->update_meta_data('_last_status_sync', time());

        if ($new_status && $order->get_status() !== $new_status) {
            $order->update_status($new_status, "Status updated via API sync. External status: $external_status");
        }

        $order->save();
        return true;
    }

    /** Map external → Woo statuses **/
    private function map_external_status($external_status) {
        $map = array(
            'PLACED'     => 'processing',
            'PROCESSING' => 'processing',
            'DELIVERED'  => 'completed'
        );
        return $map[$external_status] ?? null;
    }
}

// Init plugin
new WooOrderStatusSync();
