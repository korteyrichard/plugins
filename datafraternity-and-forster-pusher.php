<?php
/**
 * Plugin Name: DataFraternity & CodeCraft Order Pusher
 * Description: Pushes WooCommerce orders - MTN/Telecel via DataFraternity API, iShare/BigTime via CodeCraft API.
 * Version: 2.1
 * Author: DataFraternity
 */

if (!defined('ABSPATH')) exit;

class DataFraternity_Order_Pusher {

    private $option_key = 'datafraternity_order_pusher_settings';

    public function __construct() {
        add_action('woocommerce_order_status_processing', array($this, 'push_order_to_api'));
        add_action('admin_notices', array($this, 'show_debug_log'));
        add_action('admin_menu', array($this, 'add_settings_page'));
        add_action('admin_init', array($this, 'register_settings'));
    }

    private function get_settings() {
        return wp_parse_args(get_option($this->option_key, array()), array(
            'datafraternity_base_url'     => 'https://datafraternity.com/api',
            'datafraternity_bearer_token' => '',
            'codecraft_api_key'  => '',
            'codecraft_base_url' => '',
        ));
    }

    public function add_settings_page() {
        add_submenu_page(
            'woocommerce',
            'DataFraternity Order Pusher Settings',
            'DataFraternity Pusher',
            'manage_options',
            'datafraternity-order-pusher',
            array($this, 'render_settings_page')
        );
    }

    public function register_settings() {
        register_setting('datafraternity_order_pusher', $this->option_key, array($this, 'sanitize_settings'));
    }

    public function sanitize_settings($input) {
        return array(
            'datafraternity_base_url'     => esc_url_raw(trim($input['datafraternity_base_url'] ?? 'https://datafraternity.com/api')),
            'datafraternity_bearer_token' => sanitize_text_field(trim($input['datafraternity_bearer_token'] ?? '')),
            'codecraft_api_key'  => sanitize_text_field(trim($input['codecraft_api_key'] ?? '')),
            'codecraft_base_url' => esc_url_raw(trim($input['codecraft_base_url'] ?? '')),
        );
    }

    public function render_settings_page() {
        $settings = $this->get_settings();
        ?>
        <div class="wrap">
            <h1>DataFraternity &amp; CodeCraft Order Pusher Settings</h1>
            <form method="post" action="options.php">
                <?php settings_fields('datafraternity_order_pusher'); ?>
                <table class="form-table">
                    <tr>
                        <th colspan="2"><h2>DataFraternity API (MTN / Telecel)</h2></th>
                    </tr>
                    <tr>
                        <th><label for="datafraternity_base_url">Base URL</label></th>
                        <td><input type="url" id="datafraternity_base_url" name="<?php echo $this->option_key; ?>[datafraternity_base_url]" value="<?php echo esc_attr($settings['datafraternity_base_url']); ?>" class="regular-text" placeholder="https://datafraternity.com/api" /></td>
                    </tr>
                    <tr>
                        <th><label for="datafraternity_bearer_token">Bearer Token</label></th>
                        <td><input type="password" id="datafraternity_bearer_token" name="<?php echo $this->option_key; ?>[datafraternity_bearer_token]" value="<?php echo esc_attr($settings['datafraternity_bearer_token']); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th colspan="2"><h2>CodeCraft API (iShare / BigTime)</h2></th>
                    </tr>
                    <tr>
                        <th><label for="codecraft_api_key">API Key</label></th>
                        <td><input type="text" id="codecraft_api_key" name="<?php echo $this->option_key; ?>[codecraft_api_key]" value="<?php echo esc_attr($settings['codecraft_api_key']); ?>" class="regular-text" autocomplete="off" /></td>
                    </tr>
                    <tr>
                        <th><label for="codecraft_base_url">Base URL</label></th>
                        <td><input type="url" id="codecraft_base_url" name="<?php echo $this->option_key; ?>[codecraft_base_url]" value="<?php echo esc_attr($settings['codecraft_base_url']); ?>" class="regular-text" placeholder="https://api.codecraftnetwork.com/api" /></td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    public function show_debug_log() {
        if (!current_user_can('manage_options')) return;

        if (isset($_GET['clear_df_logs'])) {
            delete_option('datafraternity_api_debug_logs');
            wp_redirect(remove_query_arg('clear_df_logs'));
            exit;
        }

        $logs = get_option('datafraternity_api_debug_logs', array());
        if (empty($logs)) return;

        echo '<div class="notice notice-info is-dismissible"><p><strong>DataFraternity API Debug Log:</strong></p><pre style="background:#f8f8f8;padding:10px;overflow:auto;max-height:300px;">';
        foreach ($logs as $log) {
            echo htmlspecialchars($log) . "\n";
        }
        echo '</pre><p><a href="' . esc_url(admin_url('admin.php?page=datafraternity-order-pusher&clear_df_logs=1')) . '" class="button">Clear Logs</a></p></div>';
    }

    public function push_order_to_api($order_id) {
        $order    = wc_get_order($order_id);
        $settings = $this->get_settings();
        $this->log('Processing order #' . $order_id);

        $items = $order->get_items();
        $this->log('Order has ' . count($items) . ' items');

        foreach ($items as $item_id => $item) {
            $this->log('Processing item: ' . $item->get_name());

            $product_name      = $item->get_name();
            $beneficiary_phone = $item->get_meta('Beneficiary Number', true);
            $shared_bundle     = $this->get_bundle_size_from_product($product_name);
            $network_id        = $this->get_network_id_from_product($product_name);

            $this->log('Item: ' . $product_name . ', Beneficiary: ' . $beneficiary_phone . ', Bundle: ' . $shared_bundle . ', Network ID: ' . $network_id);

            if (empty($beneficiary_phone)) {
                $this->log('No beneficiary phone found for item, skipping');
                continue;
            }

            if (!$network_id || !$shared_bundle) {
                $this->log("Missing required order data for order #$order_id, item #$item_id");
                continue;
            }

            // iShare/Airtel/Tigo and BigTime — use CodeCraft API
            if ($network_id === 'ishare' || $network_id === 'bigtime') {
                $this->process_codecraft_order($order, $beneficiary_phone, $shared_bundle, $product_name);
                continue;
            }

            // DataFraternity API for MTN / Telecel
            $base_url = rtrim($settings['datafraternity_base_url'], '/');
            $endpoint = $base_url . '/normal-orders';
            $payload  = array(
                'beneficiary_number' => $this->format_phone($beneficiary_phone),
                'network_id'         => $network_id,
                'size'               => $this->get_bundle_label_from_product($product_name)
            );
            $headers  = array(
                'Authorization' => 'Bearer ' . $settings['datafraternity_bearer_token'],
                'Accept'        => 'application/json',
                'Content-Type'  => 'application/json'
            );

            $this->log('Endpoint: ' . $endpoint);
            $this->log('Sending to DataFraternity API: ' . json_encode($payload));

            $response = wp_remote_post($endpoint, array(
                'headers' => $headers,
                'body'    => json_encode($payload),
                'timeout' => 30
            ));

            if (is_wp_error($response)) {
                $this->log('API Error: ' . $response->get_error_message());
            } else {
                $this->log('API Response Code: ' . wp_remote_retrieve_response_code($response));
                $this->log('API Response: ' . wp_remote_retrieve_body($response));
            }
        }
    }

    private function format_phone($phone) {
        return preg_replace('/[^0-9]/', '', $phone);
    }

    private function get_bundle_size_from_product($product_name) {
        if (preg_match('/(\d+)\s*gb/i', $product_name, $matches)) {
            return (int)$matches[1] * 1000;
        }
        return 1000;
    }

    // Returns the human-readable size string for DataFraternity API (e.g. "2GB")
    private function get_bundle_label_from_product($product_name) {
        if (preg_match('/(\d+)\s*gb/i', $product_name, $matches)) {
            return $matches[1] . 'GB';
        }
        return '1GB';
    }

    private function get_network_id_from_product($product_name) {
        if (stripos($product_name, 'mtn') !== false) {
            return 9;
        } elseif (stripos($product_name, 'telecel') !== false) {
            return 10;
        } elseif (stripos($product_name, 'airteltigo') !== false || stripos($product_name, 'airtel') !== false || stripos($product_name, 'tigo') !== false || stripos($product_name, 'ishare') !== false) {
            return 'ishare';
        } elseif (stripos($product_name, 'bigtime') !== false) {
            return 'bigtime';
        }
        return 9;
    }

    private function process_codecraft_order($order, $beneficiary_phone, $shared_bundle, $product_name) {
        $settings = $this->get_settings();
        $network  = (stripos($product_name, 'bigtime') !== false) ? 'AT_BIGTIME' : 'AT';
        $base_url = rtrim($settings['codecraft_base_url'], '/');
        $endpoint = ($network === 'AT_BIGTIME') ? $base_url . '/special.php' : $base_url . '/initiate.php';
        $gig      = (int)($shared_bundle / 1000);

        $payload = array(
            'recipient_number' => $this->format_phone($beneficiary_phone),
            'gig'              => (string)$gig,
            'network'          => str_replace('_BIGTIME', '', $network),
        );

        $this->log('Sending CodeCraft order to ' . $endpoint . ': ' . json_encode($payload));

        $response = wp_remote_post($endpoint, array(
            'headers' => array(
                'x-api-key'    => $settings['codecraft_api_key'],
                'Content-Type' => 'application/json',
            ),
            'body'    => json_encode($payload),
            'timeout' => 30,
        ));

        if (is_wp_error($response)) {
            $this->log('CodeCraft API Error: ' . $response->get_error_message());
            $order->add_order_note('CodeCraft API Error: ' . $response->get_error_message());
        } else {
            $status_code   = wp_remote_retrieve_response_code($response);
            $body          = wp_remote_retrieve_body($response);
            $response_data = json_decode($body, true);
            $this->log('CodeCraft API Response (' . $status_code . '): ' . $body);
            if ($status_code === 200 && isset($response_data['reference_id'])) {
                $order->update_meta_data('_external_transaction_id', $response_data['reference_id']);
                $order->save();
                $order->add_order_note('CodeCraft ' . $network . ' order processed. Reference ID: ' . $response_data['reference_id']);
                $this->log('SUCCESS: CodeCraft reference ID ' . $response_data['reference_id']);
            } else {
                $error_msg = isset($response_data['message']) ? $response_data['message'] : 'Unknown error';
                $order->add_order_note('CodeCraft API Error: ' . $error_msg);
                $this->log('CodeCraft API Error: ' . $error_msg);
            }
        }
    }

    private function generate_reference_id() {
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $rand  = function($len) use ($chars) {
            $s = '';
            for ($i = 0; $i < $len; $i++) $s .= $chars[wp_rand(0, strlen($chars) - 1)];
            return $s;
        };
        return $rand(5) . '-' . $rand(5) . '-' . $rand(6) . '-' . $rand(5) . '-' . wp_rand(10000, 99999);
    }

    private function log($message) {
        error_log($message);
        $logs   = get_option('datafraternity_api_debug_logs', array());
        $logs[] = date('[Y-m-d H:i:s] ') . $message;
        if (count($logs) > 100) {
            $logs = array_slice($logs, -100);
        }
        update_option('datafraternity_api_debug_logs', $logs);
    }
}

new DataFraternity_Order_Pusher();
