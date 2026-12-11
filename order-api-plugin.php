<?php
/**
 * Plugin Name: Order API Integration
 * Description: Sends WooCommerce orders to external API
 * Version: 1.0
 */

if (!defined('ABSPATH')) exit;

class OrderAPIIntegration {
    
    private $api_url = 'https://hub.data4ugh.com/api/v1/placeOrder';
    private $api_token = '8|U2w8jJEPN3m0ZUVNKmlmjBG2V4GIhGvIb4L0X5TY6da34b0c'; // Replace with your actual token
    
    public function __construct() {
        // API integration
        add_action('woocommerce_order_status_processing', array($this, 'send_order'));
        
        // Add network selection field to checkout
        add_action('woocommerce_after_order_notes', array($this, 'add_network_field'));
        add_action('woocommerce_checkout_update_order_meta', array($this, 'save_network_field'));
        
        // Add admin notice for debugging
        add_action('admin_notices', array($this, 'show_debug_log'));
    }
    
    public function add_network_field($checkout) {
        echo '<div id="network_field"><h3>' . __('Network Provider') . '</h3>';
        
        woocommerce_form_field('network_provider', array(
            'type'      => 'select',
            'class'     => array('form-row-wide'),
            'label'     => __('Select Network'),
            'required'  => true,
            'options'   => array(
                'mtn'             => 'MTN',
                'telecel'         => 'Telecel',
                'at-data-instant' => 'AT Data Instant',
                'at-big-packages' => 'AT Big Packages'
            )
        ), $checkout->get_value('network_provider'));
        
        echo '</div>';
    }
    
    public function save_network_field($order_id) {
        if (!empty($_POST['network_provider'])) {
            update_post_meta($order_id, 'network_provider', sanitize_text_field($_POST['network_provider']));
        }
    }
    
    public function show_debug_log() {
        if (!current_user_can('manage_options')) return;
        
        $logs = get_option('order_api_debug_logs', array());
        if (empty($logs)) return;
        
        echo '<div class="notice notice-info is-dismissible"><p><strong>API Debug Log:</strong></p><pre style="background:#f8f8f8;padding:10px;overflow:auto;max-height:300px;">';
        foreach ($logs as $log) {
            echo htmlspecialchars($log) . "\n";
        }
        echo '</pre><p><a href="' . admin_url('admin.php?page=wc-settings&tab=advanced&section=&clear_api_logs=1') . '" class="button">Clear Logs</a></p></div>';
        
        if (isset($_GET['clear_api_logs'])) {
            delete_option('order_api_debug_logs');
            wp_redirect(remove_query_arg('clear_api_logs'));
            exit;
        }
    }
    
    public function send_order($order_id) {
        $order = wc_get_order($order_id);
        $this->log('Processing order #' . $order_id);
        
        // Process each item separately
        $items = $order->get_items();
        $this->log('Order has ' . count($items) . ' items');
        
        foreach ($items as $item_id => $item) {
            $this->log('Processing item: ' . $item->get_name());
            
            // Get beneficiary phone for this item
            $beneficiary_phone = $item->get_meta('beneficiary number', true);
            $this->log('Item: ' . $item->get_name() . ', Beneficiary: ' . $beneficiary_phone);
            
            if (empty($beneficiary_phone)) {
                $this->log('No beneficiary phone found for item, skipping');
                continue;
            }
            
            // Get network from product name
            $network = $this->get_network_from_item($item);
            $this->log('Network for item: ' . $network);
            
            // Get capacity from product name
            $capacity = $this->get_capacity_from_item($item);
            $this->log('Capacity for item: ' . $capacity);
            
            // Prepare data for this item
            $data = array(
                'network' => $network,
                'reference' => (string)$order->get_order_number() . '-' . $item_id,
                'recipient' => $this->format_phone($beneficiary_phone),
                'capacity' => $capacity
            );
            
            // Log what we're sending
            $this->log('Sending to API: ' . json_encode($data));
            
            // Send to API
            $response = wp_remote_post($this->api_url, array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $this->api_token,
                    'Content-Type' => 'application/json'
                ),
                'body' => json_encode($data),
                'timeout' => 30
            ));
            
            // Log response
            if (is_wp_error($response)) {
                $this->log('API Error: ' . $response->get_error_message());
            } else {
                $status_code = wp_remote_retrieve_response_code($response);
                $body = wp_remote_retrieve_body($response);
                $this->log('API Response Code: ' . $status_code);
                $this->log('API Response: ' . $body);
            }
        }
    }
    
    private function get_network_from_item($item) {
        $networks = ['mtn', 'telecel', 'at-data-instant', 'at-big-packages'];
        $product_name = strtolower($item->get_name());
        
        // Direct check for network names in product name
        foreach ($networks as $net) {
            if (stripos($product_name, $net) !== false) {
                return $net;
            }
        }
        
        return 'mtn'; // Default
    }
    
    private function get_capacity_from_item($item) {
        $product_name = $item->get_name();
        
        // Extract GB value from product name (e.g., "2gb" or "2 gb")
        if (preg_match('/([0-9]+)\s*gb/i', $product_name, $matches)) {
            return (int)$matches[1];
        }
        
        // Fallback to quantity
        return $item->get_quantity();
    }
    
    // Legacy methods for backward compatibility
    private function get_network($order) {
        // First check if network was selected at checkout
        $network = get_post_meta($order->get_id(), 'network_provider', true);
        if (!empty($network)) {
            return $network;
        }
        
        foreach ($order->get_items() as $item) {
            return $this->get_network_from_item($item);
        }
        
        return 'mtn';
    }
    
    private function get_capacity($order) {
        foreach ($order->get_items() as $item) {
            return $this->get_capacity_from_item($item);
        }
        return 1;
    }
    
    private function format_phone($phone) {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        
        if (strlen($phone) == 10 && substr($phone, 0, 1) == '0') {
            return $phone;
        }
        
        return $phone;
    }
    
    private function log($message) {
        // Log to error log
        error_log($message);
        
        // Store in database for admin display
        $logs = get_option('order_api_debug_logs', array());
        $logs[] = date('[Y-m-d H:i:s] ') . $message;
        
        // Keep only the last 100 logs
        if (count($logs) > 100) {
            $logs = array_slice($logs, -100);
        }
        
        update_option('order_api_debug_logs', $logs);
    }
}

new OrderAPIIntegration();
?>