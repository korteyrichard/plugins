<?php
/**
 * Plugin Name: EasyData and CodeCraft Order Pusher
 * Description: Pushes WooCommerce orders - MTN via EasyData API, iShare/BigTime/Telecel via CodeCraft API.
 * Version: 1.1
 * Author: RK Services
 */

if (!defined('ABSPATH')) exit;

class EasyData_CodeCraft_Order_Pusher {

    // EasyData API credentials (for MTN)
    private $easydata_base_url = 'https://easydatagh.pro/wp-json/custom/v1'; // Replace with actual EasyData base URL
    private $easydata_username = 'Bright Sarpong'; // Replace with actual EasyData username
    private $easydata_password = 'PWiOCj43epVmwXsvpMq2dtZF'; // Replace with actual EasyData password
    
    // CodeCraft API credentials (for iShare, BigTime, Telecel)
    private $codecraft_api_key = '250905051915-|9zeDO-YdLmuU-rCa?vb-TqFnqX-TcWFy3';
    private $codecraft_client_email = 'ammababaah@gmail.com';

    public function __construct() {
        add_action('woocommerce_order_status_processing', array($this, 'push_order_to_api'));
        add_action('admin_notices', array($this, 'show_debug_log'));
    }
    
    public function show_debug_log() {
        if (!current_user_can('manage_options')) return;
        
        $logs = get_option('easydata_codecraft_debug_logs', array());
        if (empty($logs)) return;
        
        echo '<div class="notice notice-info is-dismissible"><p><strong>EasyData CodeCraft API Debug Log:</strong></p><pre style="background:#f8f8f8;padding:10px;overflow:auto;max-height:300px;">';
        foreach ($logs as $log) {
            echo htmlspecialchars($log) . "\n";
        }
        echo '</pre><p><a href="' . admin_url('admin.php?page=wc-settings&tab=advanced&section=&clear_easydata_logs=1') . '" class="button">Clear Logs</a></p></div>';
        
        if (isset($_GET['clear_easydata_logs'])) {
            delete_option('easydata_codecraft_debug_logs');
            wp_redirect(remove_query_arg('clear_easydata_logs'));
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
            
            $shared_bundle = $this->get_bundle_size_from_product($product_name);
            $network_id = $this->get_network_id_from_product($product_name);
            
            if (empty($beneficiary_phone) || !$network_id || !$shared_bundle) {
                $this->log('Missing required data for item: ' . $product_name);
                continue;
            }

            // Route based on network
            if ($network_id === 3) {
                // MTN - use EasyData API
                $this->process_easydata_order($order, $beneficiary_phone, $network_id, $shared_bundle, $product_name);
            } else {
                // iShare, BigTime, Telecel - use CodeCraft API
                $this->process_codecraft_order($order, $beneficiary_phone, $network_id, $shared_bundle, $product_name);
            }
        }
    }

    private function process_easydata_order($order, $beneficiary_phone, $network_id, $shared_bundle, $product_name) {
        $endpoint = $this->easydata_base_url . '/place-order';
        $package_size = $this->getEasyDataPackageSize($shared_bundle);
        
        if (!$package_size) {
            $this->log('Could not map bundle size to EasyData package: ' . $shared_bundle);
            $order->add_order_note('EasyData mapping error: Invalid package size');
            return;
        }
        
        $payload = array(
            'network' => 'mtn',
            'recipient' => $this->format_phone($beneficiary_phone),
            'package_size' => $package_size,
            'order_id' => 'ORDER_' . $order->get_id() . '_' . time()
        );
        
        $this->log('Sending MTN order to EasyData API: ' . json_encode($payload));

        $credentials = base64_encode($this->easydata_username . ':' . $this->easydata_password);
        
        $response = wp_remote_post($endpoint, array(
            'headers' => array(
                'Authorization' => 'Basic ' . $credentials,
                'Content-Type' => 'application/json'
            ),
            'body' => json_encode($payload),
            'timeout' => 30
        ));

        if (is_wp_error($response)) {
            $this->log('EasyData API Error: ' . $response->get_error_message());
            $order->add_order_note('EasyData API Error: ' . $response->get_error_message());
        } else {
            $status_code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);
            $this->log('EasyData API Response: ' . $body);
            $this->process_easydata_response($order, $status_code, $body, $product_name);
        }
    }

    private function process_codecraft_order($order, $beneficiary_phone, $network_id, $shared_bundle, $product_name) {
        $network = $this->get_codecraft_network($product_name);
        $endpoint = $this->get_codecraft_endpoint($network);
        $reference_id = $this->generate_reference_id();
        $gig = (int)($shared_bundle / 1000); // Convert MB to GB
        
        $payload = array(
            'agent_api' => $this->codecraft_api_key,
            'recipient_number' => $this->format_phone($beneficiary_phone),
            'gig' => (string)$gig,
            'reference_id' => $reference_id,
            'client_email' => $this->codecraft_client_email
        );
        
        // Add network and customer details (not needed for AT_BIGTIME)
        if ($network !== 'AT_BIGTIME') {
            $payload['network'] = $network;
            $payload['customer_name'] = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
            $payload['customer_tel'] = $order->get_billing_phone() ?: $beneficiary_phone;
        } else {
            $payload['network'] = 'AT';
        }
        
        $this->log('Sending CodeCraft order: ' . json_encode($payload));
        $this->log('CodeCraft Endpoint: ' . $endpoint);
        $this->log('Network determined: ' . $network);

        $response = wp_remote_post($endpoint, array(
            'headers' => array(
                'Content-Type' => 'application/json'
            ),
            'body' => json_encode($payload),
            'timeout' => 30
        ));

        if (is_wp_error($response)) {
            $this->log('CodeCraft API Error: ' . $response->get_error_message());
            $order->add_order_note('CodeCraft API Error: ' . $response->get_error_message());
        } else {
            $status_code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);
            $this->log('CodeCraft API Response: ' . $body);
            $this->process_codecraft_response($order, $status_code, $body, $product_name, $reference_id, $network);
        }
    }

    private function process_easydata_response($order, $status_code, $body, $product_name) {
        if ($status_code === 200) {
            $response_data = json_decode($body, true);
            
            if ((isset($response_data['status']) && $response_data['status'] === true) || 
                (isset($response_data['status']) && $response_data['status'] === 'success')) {
                $easydataOrderId = isset($response_data['order_id']) ? $response_data['order_id'] : 
                                 (isset($response_data['order_reference']) ? $response_data['order_reference'] : null);
                
                if ($easydataOrderId) {
                    $order->update_meta_data('_external_transaction_id', $easydataOrderId);
                    $order->save();
                    $order->add_order_note('EasyData MTN order processed. Order ID: ' . $easydataOrderId);
                    $this->log('SUCCESS: EasyData order ID ' . $easydataOrderId);
                } else {
                    $order->add_order_note('EasyData MTN order processed successfully');
                    $this->log('SUCCESS: EasyData order processed but no order ID');
                }
            } else {
                $error_msg = isset($response_data['message']) ? $response_data['message'] : 'Unknown error';
                $order->add_order_note('EasyData API Error: ' . $error_msg);
                $this->log('EasyData API Error: ' . $error_msg);
            }
        } else {
            if ($status_code === 401) {
                $this->log('EasyData API authentication failed - check credentials');
                $order->add_order_note('EasyData API authentication failed');
            } else {
                $this->log('EasyData API HTTP Error: ' . $status_code);
                $order->add_order_note('EasyData API HTTP Error: ' . $status_code);
            }
        }
    }

    private function process_codecraft_response($order, $status_code, $body, $product_name, $reference_id, $network) {
        if ($status_code === 200) {
            $response_data = json_decode($body, true);
            
            if (isset($response_data['status']) && $response_data['status'] === 'success') {
                $order->update_meta_data('_external_transaction_id', $reference_id);
                $order->save();
                $order->add_order_note('CodeCraft ' . $network . ' order processed. Reference ID: ' . $reference_id);
                $this->log('SUCCESS: CodeCraft reference ID ' . $reference_id);
            } else {
                $error_msg = isset($response_data['message']) ? $response_data['message'] : 'Unknown error';
                $order->add_order_note('CodeCraft API Error: ' . $error_msg);
            }
        }
    }

    private function get_bundle_size_from_product($product_name) {
        $product_name = strtolower($product_name);
        
        if (preg_match('/(\d+(?:\.\d+)?)\s*gb/i', $product_name, $matches)) {
            return floatval($matches[1]) * 1000;
        }
        if (preg_match('/(\d+)\s*mb/i', $product_name, $matches)) {
            return intval($matches[1]);
        }
        
        return null;
    }

    private function get_network_id_from_product($product_name) {
        $product_name = strtolower($product_name);
        
        if (strpos($product_name, 'mtn') !== false) return 3;
        if (strpos($product_name, 'ishare') !== false || strpos($product_name, 'airtel') !== false) return 1;
        if (strpos($product_name, 'bigtime') !== false) return 2;
        if (strpos($product_name, 'telecel') !== false) return 4;
        
        return null;
    }

    private function get_codecraft_network($product_name) {
        $product_name = strtolower($product_name);
        
        if (stripos($product_name, 'telecel') !== false) {
            return 'TELECEL';
        } elseif (stripos($product_name, 'bigtime') !== false) {
            return 'AT_BIGTIME';
        } elseif (stripos($product_name, 'airteltigo') !== false || stripos($product_name, 'at') !== false) {
            return 'AT';
        }
        
        return null;
    }

    private function get_codecraft_endpoint($network) {
        if ($network === 'AT_BIGTIME') {
            return 'https://api.codecraftnetwork.com/api/special.php';
        }
        
        return 'https://api.codecraftnetwork.com/api/initiate.php';
    }

    private function format_phone($phone) {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        
        // For Jesco API - keep 0 prefix format
        if (strlen($phone) == 10 && substr($phone, 0, 1) == '0') {
            return $phone;
        }
        
        if (strlen($phone) == 9) {
            return '0' . $phone;
        }
        
        return $phone;
    }

    private function generate_reference_id() {
        return strtoupper(
            $this->random_string(5) . '-' . 
            $this->random_string(5) . '-' . 
            $this->random_string(6) . '-' . 
            $this->random_string(5) . '-' . 
            wp_rand(10000, 99999)
        );
    }
    
    private function random_string($length) {
        $characters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $result = '';
        for ($i = 0; $i < $length; $i++) {
            $result .= $characters[wp_rand(0, strlen($characters) - 1)];
        }
        return $result;
    }
    
    private function getEasyDataPackageSize($shared_bundle) {
        $gig = $shared_bundle / 1000;
        
        // EasyData expects numeric package size (e.g., 5 for 5GB)
        if ($gig > 0) {
            $this->log('Successfully mapped to EasyData package size: ' . (int)$gig);
            return (int)$gig;
        }
        
        $this->log('Could not extract numeric size from bundle: ' . $shared_bundle);
        return null;
    }

    private function log($message) {
        $logs = get_option('easydata_codecraft_debug_logs', array());
        $logs[] = date('Y-m-d H:i:s') . ' - ' . $message;
        
        if (count($logs) > 100) {
            $logs = array_slice($logs, -50);
        }
        
        update_option('easydata_codecraft_debug_logs', $logs);
    }
}

new EasyData_CodeCraft_Order_Pusher();