<?php
/**
 * Plugin Name: Jaybart and CodeCraft Order Pusher
 * Description: Pushes WooCommerce orders - MTN via JayBart API, iShare/BigTime/AirtelTigo via CodeCraft API.
 * Version: 1.1.0
 * Author: RK Services
 */

if (!defined('ABSPATH')) exit;

class Dataworld_Order_Pusher {

    private $base_url = 'https://agent.jaybartservices.com/api/v1';
    private $api_key = 'e86efb714fb64202ad66481ea24ee784ce570a05';

    // CodeCraft API credentials (for iShare, BigTime, AirtelTigo)
    private $codecraft_api_key = '250905051915-|9zeDO-YdLmuU-rCa?vb-TqFnqX-TcWFy3';
    private $codecraft_client_email = 'ammababaah@gmail.com';

    public function __construct() {
        // API integration
        add_action('woocommerce_order_status_processing', array($this, 'push_order_to_api'));
        
        // Add admin notice for debugging
        add_action('admin_notices', array($this, 'show_debug_log'));
    }
    
    public function show_debug_log() {
        if (!current_user_can('manage_options')) return;
        
        $logs = get_option('jaybart_api_debug_logs', array());
        if (empty($logs)) return;
        
        echo '<div class="notice notice-info is-dismissible"><p><strong>JayBart API Debug Log:</strong></p><pre style="background:#f8f8f8;padding:10px;overflow:auto;max-height:300px;">';
        foreach ($logs as $log) {
            echo htmlspecialchars($log) . "\n";
        }
        echo '</pre><p><a href="' . admin_url('admin.php?page=wc-settings&tab=advanced&section=&clear_jaybart_logs=1') . '" class="button">Clear Logs</a></p></div>';
        
        if (isset($_GET['clear_jaybart_logs'])) {
            delete_option('jaybart_api_debug_logs');
            wp_redirect(remove_query_arg('clear_jaybart_logs'));
            exit;
        }
    }

    public function push_order_to_api($order_id) {
        $order = wc_get_order($order_id);
        $this->log('Processing order #' . $order_id);
        
        // Check if order already has a transaction ID (avoid duplicate processing)
        $existing_txn = $order->get_meta('_external_transaction_id');
        if ($existing_txn) {
            $this->log('Order #' . $order_id . ' already has transaction ID: ' . $existing_txn . ', skipping');
            return;
        }
        
        // Log complete order data ONCE at the beginning
        $this->log('=== COMPLETE ORDER DATA ===');
        $this->log('Order Data: ' . print_r($order->get_data(), true));
        
        // Process each item separately
        $items = $order->get_items();
        $this->log('Order has ' . count($items) . ' items');
        

        foreach ($items as $item_id => $item) {
            $this->log('Processing item: ' . $item->get_name());
            
            $product_name = $item->get_name();
            
            // Try multiple possible meta keys for beneficiary number
            $beneficiary_phone = '';
            $possible_keys = [' beneficiary number', 'beneficiary number', 'beneficiary', 'beneficiary_number', 'beneficiary_phone', 'ENTER NUMBER', 'enter_beneficiary_number'];
            
            foreach ($possible_keys as $key) {
                $value = $item->get_meta($key, true);
                if (!empty($value)) {
                    $beneficiary_phone = $value;
                    $this->log("Found beneficiary number using key '$key': $value");
                    break;
                }
            }
            
            // If no beneficiary number found in item meta, try billing phone as fallback
            if (empty($beneficiary_phone)) {
                $billing_phone = $order->get_billing_phone();
                if (!empty($billing_phone)) {
                    $beneficiary_phone = $billing_phone;
                    $this->log("No beneficiary number found in item meta, using billing phone as fallback: $billing_phone");
                } else {
                    $this->log("No beneficiary phone found for item $item_id using any of these keys: " . implode(', ', $possible_keys) . " and no billing phone available");
                }
            }
            
            $shared_bundle = $this->get_bundle_size_from_product($product_name);
            $network_id = $this->get_network_id_from_product($product_name);
            
            $this->log('Item: ' . $product_name . ', Beneficiary: ' . $beneficiary_phone . ', Bundle: ' . $shared_bundle . ', Network ID: ' . $network_id);

            if (empty($beneficiary_phone) || !$network_id || !$shared_bundle) {
                $this->log('Missing required data, skipping item');
                continue;
            }

            if ($network_id === 3) {
                // MTN - use JayBart API
                $this->process_order($order, $beneficiary_phone, $network_id, $shared_bundle, $product_name);
            } else {
                // iShare, BigTime, AirtelTigo - use CodeCraft API
                $this->process_codecraft_order($order, $beneficiary_phone, $shared_bundle, $product_name);
            }
        }
    }

    private function process_order($order, $beneficiary_phone, $network_id, $shared_bundle, $product_name) {
        $endpoint = $this->base_url . '/buy-other-package';
        $payload = array(
            'recipient_msisdn' => $this->format_phone($beneficiary_phone),
            'network_id' => $network_id,
            'shared_bundle' => $shared_bundle
        );
        
        $this->log('Sending order to JayBart API: ' . json_encode($payload));

        $response = wp_remote_post($endpoint, array(
            'headers' => array(
                'x-api-key' => $this->api_key,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json'
            ),
            'body' => json_encode($payload),
            'timeout' => 30
        ));

        if (is_wp_error($response)) {
            $this->log('JayBart API Error: ' . $response->get_error_message());
            $order->add_order_note('JayBart API Error: ' . $response->get_error_message());
        } else {
            $status_code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);
            $this->log('JayBart API Response: ' . $body);
            $this->process_response($order, $status_code, $body, $product_name);
        }
    }

    private function process_codecraft_order($order, $beneficiary_phone, $shared_bundle, $product_name) {
        $network = $this->get_codecraft_network($product_name);
        $endpoint = ($network === 'AT_BIGTIME')
            ? 'https://api.codecraftnetwork.com/api/special.php'
            : 'https://api.codecraftnetwork.com/api/initiate.php';
        $reference_id = $this->generate_reference_id();
        $gig = (int)($shared_bundle / 1000);

        $payload = array(
            'agent_api'        => $this->codecraft_api_key,
            'recipient_number' => $this->format_phone($beneficiary_phone),
            'gig'              => (string)$gig,
            'reference_id'     => $reference_id,
            'client_email'     => $this->codecraft_client_email
        );

        if ($network === 'AT_BIGTIME') {
            $payload['network'] = 'AT';
        } else {
            $payload['network']        = $network;
            $payload['customer_name']  = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
            $payload['customer_tel']   = $order->get_billing_phone() ?: $beneficiary_phone;
        }

        $this->log('Sending CodeCraft order: ' . json_encode($payload));

        $response = wp_remote_post($endpoint, array(
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => json_encode($payload),
            'timeout' => 30
        ));

        if (is_wp_error($response)) {
            $this->log('CodeCraft API Error: ' . $response->get_error_message());
            $order->add_order_note('CodeCraft API Error: ' . $response->get_error_message());
        } else {
            $status_code = wp_remote_retrieve_response_code($response);
            $body        = wp_remote_retrieve_body($response);
            $this->log('CodeCraft API Response: ' . $body);
            $response_data = json_decode($body, true);
            if ($status_code === 200 && isset($response_data['status']) && $response_data['status'] === 'success') {
                $order->update_meta_data('_external_transaction_id', $reference_id);
                $order->save();
                $order->add_order_note('CodeCraft ' . $network . ' order processed. Reference ID: ' . $reference_id);
                $this->log('SUCCESS: CodeCraft reference ID ' . $reference_id);
            } else {
                $error_msg = isset($response_data['message']) ? $response_data['message'] : 'Unknown error';
                $order->add_order_note('CodeCraft API Error: ' . $error_msg);
                $this->log('CodeCraft API Error: ' . $error_msg);
            }
        }
    }

    private function get_codecraft_network($product_name) {
        if (stripos($product_name, 'bigtime') !== false) return 'AT_BIGTIME';
        if (stripos($product_name, 'ishare') !== false || stripos($product_name, 'airtel') !== false || stripos($product_name, 'tigo') !== false) return 'AT';
        return null;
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

    private function process_response($order, $status_code, $body, $product_name) {
        if ($status_code === 200) {
            $response_data = json_decode($body, true);
            
            if (isset($response_data['success']) && $response_data['success'] === true) {
                if (!empty($response_data['transaction_code'])) {
                    $order->update_meta_data('_external_transaction_id', $response_data['transaction_code']);
                    $order->save();
                    $order->add_order_note('Order processed via JayBart. Transaction ID: ' . $response_data['transaction_code']);
                    $this->log('SUCCESS: JayBart transaction ID ' . $response_data['transaction_code']);
                }
            } else {
                $error_msg = isset($response_data['message']) ? $response_data['message'] : 'Unknown error';
                $order->add_order_note('JayBart API Error: ' . $error_msg);
            }
        }
    }
    
    private function format_phone($phone) {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        
        if (strlen($phone) == 10 && substr($phone, 0, 1) == '0') {
            return $phone;
        }
        
        return $phone;
    }
    
    private function get_bundle_size_from_product($product_name) {
        // Extract GB value from product name (e.g., "2GB" or "1GB")
        if (preg_match('/(\d+)\s*gb/i', $product_name, $matches)) {
            return (int)$matches[1] * 1000; // Convert GB to MB
        }
        
        return 1000; // Default 1GB in MB
    }
    
    private function get_network_id_from_product($product_name) {
        $product_name = strtolower($product_name);
        
        if (stripos($product_name, 'mtn') !== false) {
            return 3; // MTN
        } elseif (stripos($product_name, 'telecel') !== false) {
            return 2; // Telecel
        } elseif (stripos($product_name, 'ishare') !== false || stripos($product_name, 'airteltigo') !== false || stripos($product_name, 'airtel') !== false || stripos($product_name, 'tigo') !== false) {
            return 1; // iShare/AirtelTigo
        } elseif (stripos($product_name, 'bigtime') !== false) {
            return 4; // BigTime
        }
        
        return null;
    }
    
    private function log($message) {
        // Log to error log
        error_log($message);
        
        // Store in database for admin display
        $logs = get_option('jaybart_api_debug_logs', array());
        $logs[] = date('[Y-m-d H:i:s] ') . $message;
        
        // Keep only the last 100 logs
        if (count($logs) > 100) {
            $logs = array_slice($logs, -100);
        }
        
        update_option('jaybart_api_debug_logs', $logs);
    }
}

new Dataworld_Order_Pusher();