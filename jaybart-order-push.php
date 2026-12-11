<?php
/**
 * Plugin Name: JayBart Order Pusher
 * Description: Pushes WooCommerce orders - MTN/Telecel via JayBart API, iShare/BigTime via CodeCraft API.
 * Version: 1.7
 * Author: JayBart Services
 */

if (!defined('ABSPATH')) exit;

class JayBart_Order_Pusher {

    private $option_key = 'jaybart_order_pusher_settings';

    public function __construct() {
        add_action('woocommerce_order_status_processing', array($this, 'push_order_to_api'));
        add_action('admin_notices', array($this, 'show_debug_log'));
        add_action('admin_menu', array($this, 'add_settings_page'));
        add_action('admin_init', array($this, 'register_settings'));
    }

    private function get_settings() {
        return wp_parse_args(get_option($this->option_key, array()), array(
            'jaybart_proxy_url'      => '',
            'jaybart_proxy_key'      => '',
            'codecraft_api_key'  => '',
            'codecraft_base_url' => ''
        ));
    }

    public function add_settings_page() {
        add_submenu_page(
            'woocommerce',
            'JayBart Order Pusher Settings',
            'JayBart Pusher',
            'manage_options',
            'jaybart-order-pusher',
            array($this, 'render_settings_page')
        );
    }

    public function register_settings() {
        register_setting('jaybart_order_pusher', $this->option_key, array($this, 'sanitize_settings'));
    }

    public function sanitize_settings($input) {
        return array(
            'jaybart_proxy_url'      => esc_url_raw(trim($input['jaybart_proxy_url'] ?? '')),
            'jaybart_proxy_key'      => sanitize_text_field(trim($input['jaybart_proxy_key'] ?? '')),
            'codecraft_api_key'  => sanitize_text_field(trim($input['codecraft_api_key'] ?? '')),
            'codecraft_base_url' => esc_url_raw(trim($input['codecraft_base_url'] ?? '')),
        );
    }

    public function render_settings_page() {
        $settings = $this->get_settings();
        ?>
        <div class="wrap">
            <h1>JayBart Order Pusher Settings</h1>
            <form method="post" action="options.php">
                <?php settings_fields('jaybart_order_pusher'); ?>
                <table class="form-table">
                    <tr>
                        <th colspan="2"><h2>JayBart API (MTN / Telecel) — via Laravel Proxy</h2></th>
                    </tr>
                    <tr>
                        <th><label for="jaybart_proxy_url">Proxy URL</label></th>
                        <td><input type="url" id="jaybart_proxy_url" name="<?php echo $this->option_key; ?>[jaybart_proxy_url]" value="<?php echo esc_attr($settings['jaybart_proxy_url']); ?>" class="regular-text" placeholder="https://agent.jaybartservices.com/api/v1" /></td>
                    </tr>
                    <tr>
                        <th><label for="jaybart_proxy_key">Proxy Secret Key</label></th>
                        <td><input type="text" id="jaybart_proxy_key" name="<?php echo $this->option_key; ?>[jaybart_proxy_key]" value="<?php echo esc_attr($settings['jaybart_proxy_key']); ?>" class="regular-text" autocomplete="off" /></td>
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

            <?php
            // Show current saved values (masked) for verification
            $proxy_key_display      = !empty($settings['jaybart_proxy_key'])      ? substr($settings['jaybart_proxy_key'], 0, 4)      . str_repeat('*', max(0, strlen($settings['jaybart_proxy_key']) - 4))      : '(empty)';
            $codecraft_key_display  = !empty($settings['codecraft_api_key'])      ? substr($settings['codecraft_api_key'], 0, 4)      . str_repeat('*', max(0, strlen($settings['codecraft_api_key']) - 4))      : '(empty)';
            ?>
            <div class="notice notice-info" style="margin-top:20px;">
                <p><strong>Saved Credentials Check:</strong></p>
                <ul>
                    <li>Proxy URL: <code><?php echo esc_html($settings['jaybart_proxy_url'] ?: '(empty)'); ?></code></li>
                    <li>Proxy Key: <code><?php echo esc_html($proxy_key_display); ?></code></li>
                    <li>CodeCraft API Key: <code><?php echo esc_html($codecraft_key_display); ?></code></li>
                    <li>CodeCraft Base URL: <code><?php echo esc_html($settings['codecraft_base_url'] ?: '(empty)'); ?></code></li>
                </ul>
            </div>
        </div>
        <?php
    }

    public function show_debug_log() {
        if (!current_user_can('manage_options')) return;

        if (isset($_GET['clear_jaybart_logs'])) {
            delete_option('jaybart_api_debug_logs');
            wp_redirect(remove_query_arg('clear_jaybart_logs'));
            exit;
        }

        $logs = get_option('jaybart_api_debug_logs', array());
        if (empty($logs)) return;

        echo '<div class="notice notice-info is-dismissible"><p><strong>JayBart API Debug Log:</strong></p><pre style="background:#f8f8f8;padding:10px;overflow:auto;max-height:300px;">';
        foreach ($logs as $log) {
            echo htmlspecialchars($log) . "\n";
        }
        echo '</pre><p><a href="' . esc_url(admin_url('admin.php?page=jaybart-order-pusher&clear_jaybart_logs=1')) . '" class="button">Clear Logs</a></p></div>';
    }

    public function push_order_to_api($order_id) {
        $order    = wc_get_order($order_id);
        $settings = $this->get_settings();
        $this->log('Processing order #' . $order_id);

        // Verify credentials are loaded
        $this->log('Proxy Key loaded: ' . (!empty($settings['jaybart_proxy_key']) ? 'YES (' . substr($settings['jaybart_proxy_key'], 0, 4) . '****)' : 'NO — KEY IS EMPTY'));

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

            // iShare (1) and BigTime (4) — use CodeCraft API
            if ($network_id == 1 || $network_id == 4) {
                $this->process_codecraft_order($order, $beneficiary_phone, $shared_bundle, $product_name);
                continue;
            }

            // JayBart API for MTN / Telecel
            $base_url = rtrim($settings['jaybart_proxy_url'], '/');
            $endpoint = $base_url . '/buy-other-package';
            $payload  = array(
                'recipient_msisdn' => $this->format_phone($beneficiary_phone),
                'network_id'       => $network_id,
                'shared_bundle'    => $shared_bundle,
            );
            $headers = array(
                'x-api-key'    => $settings['jaybart_proxy_key'],
                'Accept'       => 'application/json',
                'Content-Type' => 'application/json',
            );

            $this->log('Endpoint: ' . $endpoint);
            $this->log('Sending to JayBart Proxy: ' . json_encode($payload));

            $result = $this->jaybart_curl_post($endpoint, $payload, $headers);
            $this->log('JayBart API Response Code: ' . $result['code']);
            $this->log('JayBart API Response: ' . $result['body']);
        }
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

    private function format_phone($phone) {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        return $phone;
    }

    private function get_bundle_size_from_product($product_name) {
        if (preg_match('/(\d+)\s*gb/i', $product_name, $matches)) {
            return (int)$matches[1] * 1000;
        }
        return 1000;
    }

    private function get_network_id_from_product($product_name) {
        $product_name_lower = strtolower($product_name);

        if (stripos($product_name_lower, 'mtn') !== false) {
            return 3;
        } elseif (stripos($product_name_lower, 'telecel') !== false) {
            return 2;
        } elseif (
            stripos($product_name_lower, 'airteltigo') !== false ||
            stripos($product_name_lower, 'airtel') !== false ||
            stripos($product_name_lower, 'tigo') !== false
        ) {
            return 1;
        } elseif (stripos($product_name_lower, 'bigtime') !== false) {
            return 4;
        }

        return 3; // Default to MTN
    }

    private function jaybart_curl_post($endpoint, $payload, $headers) {
        $base_url   = 'https://agent.jaybartservices.com';
        $cookie_jar = tempnam(sys_get_temp_dir(), 'jaybart_cookie_');

        // Step 1: GET the base URL to obtain the StackProtect session cookie
        $ch = curl_init($base_url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR      => $cookie_jar,
            CURLOPT_COOKIEFILE     => $cookie_jar,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            CURLOPT_SSL_VERIFYPEER => false,
        ));
        curl_exec($ch);
        curl_close($ch);

        // Step 2: POST to the actual endpoint with the session cookie and all headers
        $curl_headers = array();
        foreach ($headers as $key => $value) {
            $curl_headers[] = $key . ': ' . $value;
        }

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => $curl_headers,
            CURLOPT_COOKIEJAR      => $cookie_jar,
            CURLOPT_COOKIEFILE     => $cookie_jar,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            CURLOPT_SSL_VERIFYPEER => false,
        ));
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        curl_close($ch);
        @unlink($cookie_jar);

        if ($curl_error) {
            $this->log('cURL Error: ' . $curl_error);
        }

        return array('code' => $code, 'body' => $body);
    }

    private function log($message) {
        error_log('[JayBart] ' . $message);
        $logs   = get_option('jaybart_api_debug_logs', array());
        $logs[] = date('[Y-m-d H:i:s] ') . $message;
        if (count($logs) > 100) {
            $logs = array_slice($logs, -100);
        }
        update_option('jaybart_api_debug_logs', $logs);
    }
}

new JayBart_Order_Pusher();