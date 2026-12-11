<?php
/**
 * Plugin Name: ProDataWorld Order Pusher
 * Description: Pushes WooCommerce orders to ProDataWorld API.
 * Version: 1.0
 * Author: Your Name
 */

if (!defined('ABSPATH')) exit;

class ProDataWorld_Order_Pusher {

    private $base_url = 'https://www.prodataworld.com/api/v1';
    private $token = null;

    public function __construct() {
        add_action('woocommerce_order_status_processing', array($this, 'push_order_to_api'));
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'settings_init'));
    }

    public function add_admin_menu() {
        add_options_page('ProDataWorld Settings', 'ProDataWorld', 'manage_options', 'prodataworld', array($this, 'options_page'));
    }

    public function settings_init() {
        register_setting('prodataworld', 'prodataworld_token');
    }

    public function options_page() {
        ?>
        <form action='options.php' method='post'>
            <h2>ProDataWorld API Settings</h2>
            <?php
            settings_fields('prodataworld');
            do_settings_sections('prodataworld');
            ?>
            <table class="form-table">
                <tr>
                    <th scope="row">API Token</th>
                    <td><input type="text" name="prodataworld_token" value="<?php echo esc_attr(get_option('prodataworld_token')); ?>" style="width: 400px;" /></td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>
        <?php
    }

    private function get_token() {
        return get_option('prodataworld_token');
    }

    public function push_order_to_api($order_id) {
        error_log('[ProDataWorld] Processing order #' . $order_id);
        
        $token = $this->get_token();
        if (!$token) {
            error_log('[ProDataWorld] No API token configured');
            return;
        }

        $order = wc_get_order($order_id);
        $items = $order->get_items();
        error_log('[ProDataWorld] Order has ' . count($items) . ' items');

        foreach ($items as $item) {
            $product_name = $item->get_name();
            error_log('[ProDataWorld] Processing item: ' . $product_name);
            
            if (strpos(strtolower($product_name), 'afa') !== false) {
                error_log('[ProDataWorld] Pushing AFA order');
                $this->push_afa_order($order, $item, $token);
            } else {
                error_log('[ProDataWorld] Pushing normal order');
                $this->push_normal_order($order, $item, $token);
            }
        }
    }

    private function push_normal_order($order, $item, $token) {
        // Debug: Log all order meta to find the correct phone field
        $all_meta = $order->get_meta_data();
        foreach ($all_meta as $meta) {
            if (stripos($meta->key, 'phone') !== false || stripos($meta->key, 'beneficiary') !== false) {
                error_log('[ProDataWorld] Found meta: ' . $meta->key . ' = ' . $meta->value);
            }
        }
        
        // Try to get beneficiary phone from item meta first
        $beneficiary_phone = $item->get_meta('Beneficiary', true);
        
        if (!$beneficiary_phone) {
            error_log('[ProDataWorld] No beneficiary phone found for item: ' . $item->get_name());
            return;
        }
        
        error_log('[ProDataWorld] Using beneficiary phone: ' . $beneficiary_phone);

        $product_name = $item->get_name();
        $size = $this->get_size_from_product($product_name);
        $network_id = $this->get_network_id_from_product($product_name);

        $payload = array(
            'beneficiary_number' => $this->format_phone($beneficiary_phone),
            'network_id' => $network_id,
            'size' => $size
        );

        error_log('[ProDataWorld] Sending normal order: ' . json_encode($payload));
        
        $response = wp_remote_post($this->base_url . '/normal-orders', array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ),
            'body' => json_encode($payload),
            'timeout' => 30
        ));
        
        if (is_wp_error($response)) {
            error_log('[ProDataWorld] Normal order API error: ' . $response->get_error_message());
        } else {
            error_log('[ProDataWorld] Normal order API response: ' . wp_remote_retrieve_body($response));
        }
    }

    private function push_afa_order($order, $item, $token) {
        $payload = array(
            'afa_product_id' => 1, // Default
            'full_name' => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
            'email' => $order->get_billing_email(),
            'phone' => $this->format_phone($order->get_billing_phone()),
            'dob' => '1990-01-01', // Default
            'occupation' => 'Customer', // Default
            'region' => $order->get_billing_state() ?: 'Greater Accra'
        );

        error_log('[ProDataWorld] Sending AFA order: ' . json_encode($payload));
        
        $response = wp_remote_post($this->base_url . '/afa', array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ),
            'body' => json_encode($payload),
            'timeout' => 30
        ));
        
        if (is_wp_error($response)) {
            error_log('[ProDataWorld] AFA order API error: ' . $response->get_error_message());
        } else {
            error_log('[ProDataWorld] AFA order API response: ' . wp_remote_retrieve_body($response));
        }
    }

    private function format_phone($phone) {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        if (strlen($phone) == 10 && substr($phone, 0, 1) == '0') {
            return $phone;
        }
        return $phone;
    }

    private function get_size_from_product($product_name) {
        if (preg_match('/(\d+)\s*mb/i', $product_name, $matches)) {
            return ($matches[1] / 1000) . 'GB';
        }
        if (preg_match('/(\d+)\s*gb/i', $product_name, $matches)) {
            return $matches[1] . 'GB';
        }
        return '1GB';
    }

    private function get_network_id_from_product($product_name) {
        $product_name = strtolower($product_name);
        
        if (stripos($product_name, 'mtn') !== false) return 5;
        if (stripos($product_name, 'bigtime') !== false) return 8;
        
        return 5; // Default MTN
    }
}

new ProDataWorld_Order_Pusher();