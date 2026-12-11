<?php
/**
 * Plugin Name: Moolre SMS Notification
 * Description: Sends SMS notifications via Moolre API when WooCommerce orders are marked as completed.
 * Version: 1.0.0
 * Author: Afficonet
 * Requires Plugins: woocommerce
 */

if (!defined('ABSPATH')) exit;

class Moolre_SMS_Notification {

    private $option_key = 'moolre_sms_settings';

    public function __construct() {
        add_action('admin_menu', [$this, 'add_settings_page']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('woocommerce_order_status_completed', [$this, 'send_order_completed_sms'], 10, 1);
    }

    private function get_settings() {
        return wp_parse_args(get_option($this->option_key, []), [
            'api_key'   => '',
            'sender_id' => '',
            'message_template' => 'Your {product_name} order of {size_variant} to {beneficiary_number} is delivered successfully.',
        ]);
    }

    public function add_settings_page() {
        add_submenu_page(
            'woocommerce',
            'Moolre SMS Settings',
            'Moolre SMS',
            'manage_options',
            'moolre-sms-settings',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings() {
        register_setting('moolre_sms_settings_group', $this->option_key, [$this, 'sanitize_settings']);
    }

    public function sanitize_settings($input) {
        return [
            'api_key'          => sanitize_text_field(trim($input['api_key'] ?? '')),
            'sender_id'        => sanitize_text_field(trim($input['sender_id'] ?? '')),
            'message_template' => sanitize_textarea_field(trim($input['message_template'] ?? '')),
        ];
    }

    public function render_settings_page() {
        $settings = $this->get_settings();
        ?>
        <div class="wrap">
            <h1>Moolre SMS Notification Settings</h1>
            <form method="post" action="options.php">
                <?php settings_fields('moolre_sms_settings_group'); ?>
                <table class="form-table">
                    <tr>
                        <th><label for="api_key">API Key</label></th>
                        <td><input type="password" id="api_key" name="<?php echo $this->option_key; ?>[api_key]" value="<?php echo esc_attr($settings['api_key']); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th><label for="sender_id">Sender ID</label></th>
                        <td><input type="text" id="sender_id" name="<?php echo $this->option_key; ?>[sender_id]" value="<?php echo esc_attr($settings['sender_id']); ?>" class="regular-text" placeholder="AFFICONET" /></td>
                    </tr>
                    <tr>
                        <th><label for="message_template">Message Template</label></th>
                        <td>
                            <textarea id="message_template" name="<?php echo $this->option_key; ?>[message_template]" rows="4" class="large-text"><?php echo esc_textarea($settings['message_template']); ?></textarea>
                            <p class="description">Placeholders: <code>{name}</code>, <code>{order_id}</code>, <code>{order_total}</code>, <code>{product_name}</code>, <code>{size_variant}</code>, <code>{beneficiary_number}</code></p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>

            <?php $this->render_logs(); ?>
        </div>
        <?php
    }

    public function send_order_completed_sms($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) return;

        $settings = $this->get_settings();
        if (empty($settings['api_key']) || empty($settings['sender_id'])) {
            $this->log("Order #$order_id: SMS skipped — API key or Sender ID not configured.");
            return;
        }

        $phone = $order->get_billing_phone();
        if (empty($phone)) {
            $this->log("Order #$order_id: No billing phone number found.");
            return;
        }

        foreach ($order->get_items() as $item) {
            $product_name = $item->get_name();
            $beneficiary_number = $item->get_meta('Beneficiary Number', true);
            $size_variant = preg_match('/(\d+\s*gb)/i', $product_name, $m) ? strtoupper($m[1]) : '';

            $message = str_replace(
                ['{name}', '{order_id}', '{order_total}', '{product_name}', '{size_variant}', '{beneficiary_number}'],
                [
                    $order->get_billing_first_name(),
                    $order_id,
                    $order->get_formatted_order_total(),
                    $product_name,
                    $size_variant ?: 'N/A',
                    $beneficiary_number ?: $beneficiary_number,
                ],
                $settings['message_template']
            );

            $this->send_sms($phone, $message, $order_id, $settings);
        }
    }

    private function send_sms($phone, $message, $order_id, $settings) {
        $response = wp_remote_post('https://api.moolre.com/open/sms/send', [
            'timeout' => 30,
            'headers' => [
                'X-API-VASKEY' => $settings['api_key'],
                'Content-Type' => 'application/json',
            ],
            'body' => wp_json_encode([
                'type'     => 1,
                'senderid' => $settings['sender_id'],
                'messages' => [[
                    'recipient' => $phone,
                    'message'   => $message,
                ]],
            ]),
        ]);

        if (is_wp_error($response)) {
            $this->log("Order #$order_id: SMS failed — " . $response->get_error_message());
            return;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $status_code = wp_remote_retrieve_response_code($response);

        if ($status_code >= 200 && $status_code < 300 && isset($body['status']) && $body['status'] === 1) {
            $this->log("Order #$order_id: SMS sent to $phone.");
        } else {
            $this->log("Order #$order_id: SMS failed — HTTP $status_code — " . wp_json_encode($body));
        }
    }

    private function log($message) {
        $logs = get_option('moolre_sms_logs', []);
        $logs[] = date('[Y-m-d H:i:s] ') . $message;
        if (count($logs) > 50) $logs = array_slice($logs, -50);
        update_option('moolre_sms_logs', $logs);
    }

    private function render_logs() {
        if (isset($_GET['clear_moolre_logs'])) {
            delete_option('moolre_sms_logs');
            wp_redirect(remove_query_arg('clear_moolre_logs'));
            exit;
        }

        $logs = get_option('moolre_sms_logs', []);
        if (empty($logs)) return;

        echo '<h2>SMS Log</h2>';
        echo '<pre style="background:#f8f8f8;padding:10px;max-height:300px;overflow:auto;">';
        foreach ($logs as $log) echo esc_html($log) . "\n";
        echo '</pre>';
        echo '<a href="' . esc_url(add_query_arg('clear_moolre_logs', '1')) . '" class="button">Clear Logs</a>';
    }
}

new Moolre_SMS_Notification();
