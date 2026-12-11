<?php
/**
 * Plugin Name: ProDataWorld Order Pusher
 * Description: Pushes WooCommerce orders to ProDataWorld API for all networks (MTN, Telecel, iShare, BigTime).
 * Version: 2.0
 * Author: RK Services
 */

if (!defined('ABSPATH')) exit;

class ProDataWorld_Order_Pusher {

    public function __construct() {
        add_action('woocommerce_order_status_processing', array($this, 'push_order_to_api'));
        add_action('admin_notices', array($this, 'show_debug_log'));
        add_action('admin_menu', array($this, 'add_settings_page'));
        add_action('admin_init', array($this, 'register_settings'));
    }
    
    public function add_settings_page() {
        add_options_page(
            'ProDataWorld Settings',
            'ProDataWorld API',
            'manage_options',
            'prodataworld-settings',
            array($this, 'render_settings_page')
        );
    }
    
    public function register_settings() {
        register_setting('prodataworld_settings', 'prodataworld_api_url');
        register_setting('prodataworld_settings', 'prodataworld_api_token');
    }
    
    public function render_settings_page() {
        ?>
        <div class="wrap">
            <h1>ProDataWorld API Settings</h1>
            <form method="post" action="options.php">
                <?php settings_fields('prodataworld_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="prodataworld_api_url">API Base URL</label></th>
                        <td>
                            <input type="text" id="prodataworld_api_url" name="prodataworld_api_url" 
                                   value="<?php echo esc_attr(get_option('prodataworld_api_url', 'https://www.prodataworld.com')); ?>" 
                                   class="regular-text" />
                            <p class="description">Enter the ProDataWorld API base URL (e.g., https://www.prodataworld.com)</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="prodataworld_api_token">API Token</label></th>
                        <td>
                            <input type="text" id="prodataworld_api_token" name="prodataworld_api_token" 
                                   value="<?php echo esc_attr(get_option('prodataworld_api_token')); ?>" 
                                   class="regular-text" />
                            <p class="description">Enter your ProDataWorld API Bearer token</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
    
    public function show_debug_log() {
        if (!current_user_can('manage_options')) return;
        
        $logs = get_option('prodataworld_debug_logs', array());
        if (empty($logs)) return;
        
        echo '<div class="notice notice-info is-dismissible"><p><strong>ProDataWorld API Debug Log:</strong></p><pre style="background:#f8f8f8;padding:10px;overflow:auto;max-height:300px;">';
        foreach ($logs as $log) {
            echo htmlspecialchars($log) . "\n";
        }
        echo '</pre><p><a href="' . admin_url('admin.php?page=wc-settings&tab=advanced&section=&clear_prodataworld_logs=1') . '" class="button">Clear Logs</a></p></div>';
        
        if (isset($_GET['clear_prodataworld_logs'])) {
            delete_option('prodataworld_debug_logs');
            wp_redirect(remove_query_arg('clear_prodataworld_logs'));
            exit;
        }
    }

    public function push_order_to_api($order_id) {
        $order = wc_get_order($order_id);
        $this->log('Processing order #' . $order_id);
        
        $existing_txn = $order->get_meta('_external_transaction_id');
        if ($existing_txn) {
            $this->log('Order #' . $order_id . ' already processed, skipping');
            return;
        }
        
        $items = $order->get_items();
        $this->log('Order has ' . count($items) . ' items');

        foreach ($items as $item_id => $item) {
            $product_name = $item->get_name();
            
            $beneficiary_phone = '';
            $possible_keys = [' beneficiary number', 'beneficiary number', 'beneficiary', 'beneficiary_number', 'beneficiary_phone', 'ENTER NUMBER', 'enter_beneficiary_number'];
            
            foreach ($possible_keys as $key) {
                $value = $item->get_meta($key, true);
                if (!empty($value)) {
                    $beneficiary_phone = $value;
                    break;
                }
            }
            
            $bundle_size = $this->get_bundle_size_from_product($product_name);
            $network_id = $this->get_network_id_from_product($product_name);
            
            if (empty($beneficiary_phone) || !$network_id || !$bundle_size) {
                $this->log('Missing required data for item: ' . $product_name);
                continue;
            }

            $this->process_order($order, $beneficiary_phone, $network_id, $bundle_size, $product_name);
        }
    }

    private function process_order($order, $beneficiary_phone, $network_id, $bundle_size, $product_name) {
        $api_url = get_option('prodataworld_api_url', 'https://www.prodataworld.com');
        $api_token = get_option('prodataworld_api_token');
        
        if (empty($api_token)) {
            $this->log('API token not configured');
            $order->add_order_note('ProDataWorld API token not configured. Please configure in Settings > ProDataWorld API');
            return;
        }
        
        $endpoint = $api_url . '/api/v1/normal-orders';
        
        $payload = array(
            'beneficiary_number' => $this->format_phone($beneficiary_phone),
            'network_id' => $network_id,
            'size' => $bundle_size
        );
        
        $this->log('Sending order to ProDataWorld API: ' . json_encode($payload));

        $response = wp_remote_post($endpoint, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ),
            'body' => json_encode($payload),
            'timeout' => 30
        ));

        if (is_wp_error($response)) {
            $this->log('ProDataWorld API Error: ' . $response->get_error_message());
            $order->add_order_note('ProDataWorld API Error: ' . $response->get_error_message());
        } else {
            $status_code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);
            $this->log('ProDataWorld API Response (Status ' . $status_code . '): ' . $body);
            $this->process_response($order, $status_code, $body, $product_name);
        }
    }

    private function process_response($order, $status_code, $body, $product_name) {
        $response_data = json_decode($body, true);
        
        if ($status_code === 200 || $status_code === 201) {
            if (isset($response_data['success']) && $response_data['success'] === true) {
                $transaction_id = isset($response_data['data']['id']) ? $response_data['data']['id'] : null;
                
                if ($transaction_id) {
                    $order->update_meta_data('_external_transaction_id', $transaction_id);
                    $order->save();
                    $order->add_order_note('ProDataWorld order processed successfully. Transaction ID: ' . $transaction_id);
                    $this->log('SUCCESS: ProDataWorld transaction ID ' . $transaction_id);
                } else {
                    $order->add_order_note('ProDataWorld order processed successfully');
                    $this->log('SUCCESS: ProDataWorld order processed');
                }
            } else {
                $error_msg = isset($response_data['message']) ? $response_data['message'] : 'Unknown error';
                $order->add_order_note('ProDataWorld API Error: ' . $error_msg);
                $this->log('ProDataWorld API Error: ' . $error_msg);
            }
        } else {
            if ($status_code === 401) {
                $this->log('ProDataWorld API authentication failed - check API token');
                $order->add_order_note('ProDataWorld API authentication failed');
            } else {
                $error_msg = isset($response_data['message']) ? $response_data['message'] : 'HTTP Error ' . $status_code;
                $this->log('ProDataWorld API Error: ' . $error_msg);
                $order->add_order_note('ProDataWorld API Error: ' . $error_msg);
            }
        }
    }

    private function get_bundle_size_from_product($product_name) {
        if (preg_match('/(\d+(?:\.\d+)?)\s*gb/i', $product_name, $matches)) {
            return $matches[1] . 'GB';
        }
        return null;
    }

    private function get_network_id_from_product($product_name) {
        $product_name = strtolower($product_name);
        
        if (strpos($product_name, 'mtn') !== false) return 5;
        if (strpos($product_name, 'telecel') !== false) return 6;
        if (strpos($product_name, 'ishare') !== false || strpos($product_name, 'airtel') !== false) return 7;
        if (strpos($product_name, 'bigtime') !== false) return 8;
        
        return null;
    }

    private function format_phone($phone) {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        
        if (strlen($phone) == 10 && substr($phone, 0, 1) == '0') {
            return $phone;
        }
        
        if (strlen($phone) == 9) {
            return '0' . $phone;
        }
        
        return $phone;
    }

    private function log($message) {
        $logs = get_option('prodataworld_debug_logs', array());
        $logs[] = date('Y-m-d H:i:s') . ' - ' . $message;
        
        if (count($logs) > 100) {
            $logs = array_slice($logs, -50);
        }
        
        update_option('prodataworld_debug_logs', $logs);
    }
}

new ProDataWorld_Order_Pusher();
