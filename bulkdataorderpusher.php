<?php
/**
 * Plugin Name: BulkData Order Pusher
 * Description: Pushes WooCommerce orders to the BulkDataGhana API.
 * Version: 2.0
 * Author: JayBart Services
 */

if (!defined('ABSPATH')) exit;

class BulkData_Order_Pusher {

    public function __construct() {
        add_action('woocommerce_order_status_processing', array($this, 'push_order_to_api'));
        add_action('admin_menu', array($this, 'add_settings_page'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_notices', array($this, 'show_debug_log'));
    }

    public function add_settings_page() {
        add_submenu_page('woocommerce', 'BulkData API Settings', 'BulkData API', 'manage_options', 'bulkdata-api-settings', array($this, 'render_settings_page'));
    }

    public function register_settings() {
        register_setting('jaybart_api_settings', 'jaybart_api_base_url');
        register_setting('jaybart_api_settings', 'jaybart_api_token');
    }

    public function render_settings_page() {
        ?>
        <div class="wrap">
            <h1>BulkData API Settings</h1>
            <form method="post" action="options.php">
                <?php settings_fields('jaybart_api_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th>API Base URL</th>
                        <td><input type="url" name="jaybart_api_base_url" value="<?php echo esc_attr(get_option('jaybart_api_base_url', 'https://bulkdataghana.com/api/v1')); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th>API Token (Bearer)</th>
                        <td><input type="text" name="jaybart_api_token" value="<?php echo esc_attr(get_option('jaybart_api_token', '')); ?>" class="regular-text" /></td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    public function show_debug_log() {
        if (!current_user_can('manage_options')) return;

        $logs = get_option('jaybart_api_debug_logs', array());
        if (empty($logs)) return;

        echo '<div class="notice notice-info is-dismissible"><p><strong>BulkData API Debug Log:</strong></p><pre style="background:#f8f8f8;padding:10px;overflow:auto;max-height:300px;">';
        foreach ($logs as $log) {
            echo htmlspecialchars($log) . "\n";
        }
        echo '</pre><p><a href="' . admin_url('admin.php?page=bulkdata-api-settings&clear_jaybart_logs=1') . '" class="button">Clear Logs</a></p></div>';

        if (isset($_GET['clear_jaybart_logs'])) {
            delete_option('jaybart_api_debug_logs');
            wp_redirect(remove_query_arg('clear_jaybart_logs'));
            exit;
        }
    }

    public function push_order_to_api($order_id) {
        $order = wc_get_order($order_id);
        $base_url = rtrim(get_option('jaybart_api_base_url', 'https://bulkdataghana.com/api/v1'), '/');
        $token = get_option('jaybart_api_token', '');

        if (empty($token)) {
            $this->log('API token not configured. Skipping order #' . $order_id);
            return;
        }

        $this->log('Processing order #' . $order_id);

        foreach ($order->get_items() as $item_id => $item) {
            $product_name = $item->get_name();
            $this->log('Processing item: ' . $product_name);

            $beneficiary_phone = '';
            $possible_keys = [' beneficiary number', 'beneficiary number', 'beneficiary', 'beneficiary_number', 'beneficiary_phone'];
            foreach ($possible_keys as $key) {
                $value = $item->get_meta($key, true);
                if (!empty($value)) {
                    $beneficiary_phone = $value;
                    break;
                }
            }

            $network_id = $this->get_network_id_from_product($product_name);
            $size = $this->get_size_from_product($product_name);

            if (!$network_id) {
                $this->log('Unknown network for item: ' . $product_name . ', skipping');
                continue;
            }
            if (empty($beneficiary_phone)) {
                $this->log('No beneficiary phone for item: ' . $product_name . ', skipping');
                continue;
            }
            if (!$size) {
                $this->log('No bundle size found for item: ' . $product_name . ', skipping');
                continue;
            }

            $endpoint = $base_url . '/normal-orders';
            $payload = array(
                'beneficiary_number' => $this->format_phone($beneficiary_phone),
                'network_id' => $network_id,
                'size' => $size
            );

            $this->log('Sending to ' . $endpoint . ': ' . json_encode($payload));

            $response = wp_remote_post($endpoint, array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json'
                ),
                'body' => json_encode($payload),
                'timeout' => 30
            ));

            if (is_wp_error($response)) {
                $this->log('API Error: ' . $response->get_error_message());
            } else {
                $this->log('Response [' . wp_remote_retrieve_response_code($response) . ']: ' . wp_remote_retrieve_body($response));
            }
        }
    }

    private function format_phone($phone) {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        return $phone;
    }

    private function get_size_from_product($product_name) {
        if (preg_match('/(\d+)\s*GB/i', $product_name, $matches)) {
            return $matches[1] . 'GB';
        }
        return null;
    }

    private function get_network_id_from_product($product_name) {
        $name = strtolower($product_name);

        if (strpos($name, 'mtn') !== false) return 9;
        if (strpos($name, 'telecel') !== false) return 10;
        if (strpos($name, 'ishare') !== false) return 11;
        if (strpos($name, 'bigtime') !== false) return 12;

        return null;
    }

    private function log($message) {
        error_log('[JayBart] ' . $message);
        $logs = get_option('jaybart_api_debug_logs', array());
        $logs[] = date('[Y-m-d H:i:s] ') . $message;
        if (count($logs) > 100) $logs = array_slice($logs, -100);
        update_option('jaybart_api_debug_logs', $logs);
    }
}

new BulkData_Order_Pusher();
