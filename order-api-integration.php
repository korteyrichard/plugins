<?php
/**
 * Plugin Name: Order API Integration
 * Description: Sends WooCommerce orders to DataMarketGH API with configurable settings
 * Version: 3.0
 * Author: RK Services
 */

if (!defined('ABSPATH')) exit;

class Order_API_Integration {

    // Product ID mapping: network_tag => [size_in_gb => product_id]
    private $product_id_map = array(
        'mtn' => array(
            1 => 85, 2 => 86, 3 => 87, 4 => 88, 5 => 89,
            6 => 90, 8 => 91, 10 => 92, 15 => 93, 20 => 94,
            25 => 95, 30 => 96, 40 => 97, 50 => 98
        ),
        'at-data-instant' => array(
            1 => 99, 2 => 100, 3 => 101, 4 => 102, 5 => 103,
            6 => 104, 8 => 105, 10 => 106, 15 => 107, 20 => 108
        ),
        'at-big-packages' => array(
            20 => 109, 25 => 110, 30 => 111, 40 => 112, 50 => 113, 100 => 114
        ),
        'telecel' => array(
            5 => 116, 10 => 117, 15 => 118, 20 => 119, 25 => 120,
            30 => 121, 40 => 122, 50 => 123, 100 => 124
        ),
    );

    public function __construct() {
        add_action('woocommerce_payment_complete', array($this, 'send_order_to_api'));
        add_action('admin_menu', array($this, 'add_settings_page'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_notices', array($this, 'show_debug_log'));
    }

    public function add_settings_page() {
        add_options_page(
            'Order API Settings',
            'Order API Integration',
            'manage_options',
            'order-api-settings',
            array($this, 'render_settings_page')
        );
    }

    public function register_settings() {
        register_setting('order_api_settings', 'order_api_url');
        register_setting('order_api_settings', 'order_api_token');
    }

    public function render_settings_page() {
        ?>
        <div class="wrap">
            <h1>Order API Integration Settings</h1>
            <form method="post" action="options.php">
                <?php settings_fields('order_api_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="order_api_url">API Base URL</label></th>
                        <td>
                            <input type="text" id="order_api_url" name="order_api_url" 
                                   value="<?php echo esc_attr(get_option('order_api_url', 'https://datamarketgh.com')); ?>" 
                                   class="regular-text" />
                            <p class="description">Enter the API base URL (e.g., https://datamarketgh.com)</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="order_api_token">API Key (Bearer Token)</label></th>
                        <td>
                            <input type="password" id="order_api_token" name="order_api_token" 
                                   value="<?php echo esc_attr(get_option('order_api_token')); ?>" 
                                   class="regular-text" />
                            <p class="description">Enter your DataMarketGH API key</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>

            <h2>Product ID Mapping Reference</h2>
            <table class="widefat fixed" style="max-width:700px;">
                <thead>
                    <tr><th>Product Tag</th><th>Network</th><th>IDs</th><th>Sizes</th></tr>
                </thead>
                <tbody>
                    <tr><td>mtn</td><td>MTN</td><td>85–98</td><td>1,2,3,4,5,6,8,10,15,20,25,30,40,50 GB</td></tr>
                    <tr><td>at-data-instant</td><td>AT Data (Instant)</td><td>99–108</td><td>1,2,3,4,5,6,8,10,15,20 GB</td></tr>
                    <tr><td>at-big-packages</td><td>AT Big Packages</td><td>109–114</td><td>20,25,30,40,50,100 GB</td></tr>
                    <tr><td>telecel</td><td>Telecel</td><td>116–124</td><td>5,10,15,20,25,30,40,50,100 GB</td></tr>
                </tbody>
            </table>
        </div>
        <?php
    }

    public function show_debug_log() {
        if (!current_user_can('manage_options')) return;
        
        $logs = get_option('order_api_debug_logs', array());
        if (empty($logs)) return;
        
        echo '<div class="notice notice-info is-dismissible"><p><strong>Order API Debug Log:</strong></p><pre style="background:#f8f8f8;padding:10px;overflow:auto;max-height:300px;">';
        foreach ($logs as $log) {
            echo htmlspecialchars($log) . "\n";
        }
        echo '</pre><p><a href="' . admin_url('options-general.php?page=order-api-settings&clear_order_api_logs=1') . '" class="button">Clear Logs</a></p></div>';
        
        if (isset($_GET['clear_order_api_logs'])) {
            delete_option('order_api_debug_logs');
            wp_redirect(remove_query_arg('clear_order_api_logs'));
            exit;
        }
    }

    public function send_order_to_api($order_id) {
        $order = wc_get_order($order_id);
        
        $existing_txn = $order->get_meta('_external_transaction_id');
        if ($existing_txn) {
            $this->log('Order #' . $order_id . ' already processed, skipping');
            return;
        }

        $is_processing = $order->get_meta('_order_api_is_sending');
        if ($is_processing) {
            $this->log('Order #' . $order_id . ' is already being sent, skipping');
            return;
        }

        $order->update_meta_data('_order_api_is_sending', 'yes');
        $order->save();

        $this->log('Processing order #' . $order_id);

        foreach ($order->get_items() as $item_id => $item) {
            $product_name = $item->get_name();
            $this->log('Processing item: ' . $product_name);

            // Get beneficiary number
            $beneficiary_phone = '';
            $possible_keys = [' beneficiary number', 'beneficiary number', 'beneficiary', 'beneficiary_number', 'beneficiary_phone', 'ENTER NUMBER', 'enter_beneficiary_number', 'Enter Beneficiary Number'];
            foreach ($possible_keys as $key) {
                $value = $item->get_meta($key, true);
                if (!empty($value)) {
                    $beneficiary_phone = $value;
                    break;
                }
            }

            if (empty($beneficiary_phone)) {
                $this->log('No beneficiary phone found for item, skipping');
                continue;
            }

            // Determine network and size
            $network_tag = $this->get_network_tag_from_item($item);
            $capacity    = $this->get_capacity_from_name($product_name);

            if (!$network_tag || !$capacity) {
                $this->log('Could not determine network tag or capacity for: ' . $product_name);
                continue;
            }

            // Resolve product_id
            $product_id = $this->get_product_id($network_tag, $capacity);
            if (!$product_id) {
                $this->log('No product_id mapping for tag: ' . $network_tag . ', size: ' . $capacity . 'GB');
                $order->add_order_note('API Error: No product_id mapping for ' . $network_tag . ' ' . $capacity . 'GB');
                continue;
            }

            $payload = array(
                'product_id'          => $product_id,
                'quantity'            => $capacity . 'GB',
                'beneficiary_number'  => $this->format_phone($beneficiary_phone),
            );

            $this->log('Sending: ' . json_encode($payload));
            $this->send_api_request($order, $payload);
        }

        $order->delete_meta_data('_order_api_is_sending');
        $order->save();
    }

    private function get_product_id($network_tag, $capacity) {
        if (!isset($this->product_id_map[$network_tag])) return null;
        return $this->product_id_map[$network_tag][$capacity] ?? null;
    }

    private function get_network_tag_from_item($item) {
        $valid_tags = array_keys($this->product_id_map);
        $product = $item->get_product();
        if (!$product) return null;

        $tags = wp_get_post_terms($product->get_id(), 'product_tag', array('fields' => 'slugs'));
        foreach ($tags as $tag) {
            if (in_array($tag, $valid_tags)) {
                return $tag;
            }
        }

        // Fallback: detect from product name
        $name = strtolower($item->get_name());
        if (strpos($name, 'mtn') !== false) return 'mtn';
        if (strpos($name, 'big') !== false) return 'at-big-packages';
        if (strpos($name, 'ishare') !== false || strpos($name, 'at data') !== false || strpos($name, 'airteltigo') !== false) return 'at-data-instant';
        if (strpos($name, 'telecel') !== false) return 'telecel';

        return null;
    }

    private function send_api_request($order, $payload) {
        $api_url   = rtrim(get_option('order_api_url', 'https://datamarketgh.com'), '/');
        $api_token = get_option('order_api_token');

        if (empty($api_token)) {
            $this->log('API token not configured');
            $order->add_order_note('Order API token not configured.');
            return;
        }

        $endpoint = $api_url . '/api/orders';
        $this->log('POST ' . $endpoint . ' | Body: ' . json_encode($payload));

        $response = wp_remote_post($endpoint, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_token,
                'Accept'        => 'application/json',
                'Content-Type'  => 'application/json',
            ),
            'body'    => json_encode($payload),
            'timeout' => 30,
        ));

        if (is_wp_error($response)) {
            $this->log('API Error: ' . $response->get_error_message());
            $order->add_order_note('Order API Error: ' . $response->get_error_message());
            return;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body_raw    = wp_remote_retrieve_body($response);
        $this->log('API Response (HTTP ' . $status_code . '): ' . $body_raw);

        if ($status_code === 200 || $status_code === 201) {
            $response_data  = json_decode($body_raw, true);
            $transaction_id = $response_data['transaction_id'] ?? $response_data['id'] ?? $response_data['data']['id'] ?? ('txn_' . time() . '_' . $order->get_id());

            $order->update_meta_data('_external_transaction_id', $transaction_id);
            $order->save();
            $order->add_order_note('Order sent to DataMarketGH. Transaction: ' . $transaction_id . '. Response: ' . $body_raw);
            $this->log('SUCCESS: Order #' . $order->get_id() . ' - Transaction: ' . $transaction_id);
        } else {
            $order->add_order_note('Order API Error (HTTP ' . $status_code . '): ' . $body_raw);
            $this->log('FAILED: HTTP ' . $status_code . ' for order #' . $order->get_id() . ' - ' . $body_raw);
        }
    }

    private function get_capacity_from_name($product_name) {
        if (preg_match('/(\d+)\s*gb/i', $product_name, $matches)) {
            return (int)$matches[1];
        }
        return null;
    }

    private function format_phone($phone) {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        if (strlen($phone) === 10 && substr($phone, 0, 1) === '0') {
            return $phone;
        }
        if (strlen($phone) === 9) {
            return '0' . $phone;
        }
        return $phone;
    }

    private function log($message) {
        $logs   = get_option('order_api_debug_logs', array());
        $logs[] = date('Y-m-d H:i:s') . ' - ' . $message;
        if (count($logs) > 100) {
            $logs = array_slice($logs, -50);
        }
        update_option('order_api_debug_logs', $logs);
    }
}

new Order_API_Integration();