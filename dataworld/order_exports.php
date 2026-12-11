<?php
/*
Plugin Name: WooCommerce Order Export to CSV
Description: Export selected WooCommerce orders to CSV
Version: 1.2
Author: kortey
*/

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Debug function
function debug_log($message) {
    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log('[WC Order Export Debug] ' . $message);
    }
}

// Add debug notice in admin
add_action('admin_notices', function() {
    if (isset($_GET['wc_export_debug'])) {
        $screen = get_current_screen();
        echo '<div class="notice notice-info"><p>Current Screen: ' . $screen->id . '</p></div>';
        
        // Check if WooCommerce is active
        if (class_exists('WooCommerce')) {
            echo '<div class="notice notice-success"><p>WooCommerce is active</p></div>';
        } else {
            echo '<div class="notice notice-error"><p>WooCommerce is NOT active</p></div>';
        }
    }
});

// Check what page we're on and log it
add_action('current_screen', function($screen) {
    debug_log('Current screen: ' . $screen->id);
    if (strpos($screen->id, 'shop_order') !== false || strpos($screen->id, 'wc-orders') !== false) {
        debug_log('On orders page - registering bulk actions');
    }
});

// Function to clean size value by removing GB
function clean_size_value($size) {
    if (empty($size)) {
        return $size;
    }
    
    // Remove 'GB' (case insensitive) from the end of the string
    $cleaned_size = preg_replace('/\s*gb\s*$/i', '', trim($size));
    
    return $cleaned_size;
}

// Method 1: Hook directly to admin_init (most reliable)
add_action('admin_init', function() {
    if (!class_exists('WooCommerce')) {
        return;
    }
    
    $screen = get_current_screen();
    if (!$screen) return;
    
    debug_log('Admin init - Screen: ' . $screen->id);
    
    // Add hooks based on screen
    if ($screen->id === 'edit-shop_order' || $screen->id === 'woocommerce_page_wc-orders') {
        add_filter('bulk_actions-' . $screen->id, 'wc_add_export_bulk_action');
        add_filter('handle_bulk_actions-' . $screen->id, 'wc_handle_export_bulk_action', 10, 3);
        debug_log('Hooks added for screen: ' . $screen->id);
    }
});

// Method 2: Try multiple hooks as fallback
add_action('admin_head', function() {
    $screen = get_current_screen();
    if (!$screen) return;
    
    if (strpos($screen->id, 'shop_order') !== false || strpos($screen->id, 'wc-orders') !== false) {
        ?>
        <script>
        jQuery(document).ready(function($) {
            // Force add our option if it's missing
            var selectElement = $('select[name="action"], select[name="action2"]');
            if (selectElement.length && !selectElement.find('option[value="export_orders_to_csv"]').length) {
                selectElement.append('<option value="export_orders_to_csv">Export to CSV</option>');
                console.log('Manually added export option via JavaScript');
            }
        });
        </script>
        <?php
    }
});

// Universal bulk action function
function wc_add_export_bulk_action($bulk_actions) {
    debug_log('Adding bulk action - Current actions: ' . print_r(array_keys($bulk_actions), true));
    $bulk_actions['export_orders_to_csv'] = __('Export to CSV', 'textdomain');
    debug_log('Added export_orders_to_csv action');
    return $bulk_actions;
}

// Try hooking to multiple possible screens
$possible_screens = [
    'bulk_actions-edit-shop_order',
    'bulk_actions-woocommerce_page_wc-orders',
    'bulk_actions-shop_order',
    'bulk_actions-wc-orders'
];

foreach ($possible_screens as $hook) {
    add_filter($hook, 'wc_add_export_bulk_action', 10);
    debug_log('Added filter for: ' . $hook);
}

// Handle export action - universal function
function wc_handle_export_bulk_action($redirect_to, $action, $post_ids) {
    debug_log('Handle bulk action called - Action: ' . $action . ', Posts: ' . print_r($post_ids, true));
    
    if ($action !== 'export_orders_to_csv') {
        return $redirect_to;
    }
    
    if (empty($post_ids)) {
        debug_log('No post IDs provided');
        return add_query_arg(['export_error' => 'no_orders'], $redirect_to);
    }
    
    if (!current_user_can('manage_woocommerce')) {
        debug_log('User lacks permission');
        return add_query_arg(['export_error' => 'no_permission'], $redirect_to);
    }
    
    debug_log('Starting export for ' . count($post_ids) . ' orders');
    
    // Simple CSV generation
    $csv_data = [];
    $csv_data[] = ['Beneficiary Number', 'Size'];
    
    foreach ($post_ids as $order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            debug_log('Could not load order: ' . $order_id);
            continue;
        }
        
        foreach ($order->get_items() as $item) {
            $product_name = $item->get_name();
            
            // Get beneficiary number - updated to match your format
            $beneficiary = '';
            $meta_keys = [
                'enter_beneficiary_number',
                'Enter beneficiary number', 
                'beneficiary_number', 
                'beneficiary number', 
                'beneficiary',
                'ENTER NUMBER'
            ];
            foreach ($meta_keys as $key) {
                $value = $item->get_meta($key, true);
                if (!empty($value)) {
                    $beneficiary = $value;
                    break;
                }
            }
            
            // Also check order-level meta if not found in item
            if (empty($beneficiary)) {
                foreach ($meta_keys as $key) {
                    $value = $order->get_meta($key, true);
                    if (!empty($value)) {
                        $beneficiary = $value;
                        break;
                    }
                }
            }
            
            // Get size from variation data
            $size = '';
            
            // First, try to get from variation attributes
            if ($item->get_variation_id()) {
                $variation = wc_get_product($item->get_variation_id());
                if ($variation) {
                    $attributes = $variation->get_attributes();
                    
                    // Check for GIGS attribute (your data shows "GIGS:10GB")
                    if (isset($attributes['gigs'])) {
                        $size = $attributes['gigs'];
                    } elseif (isset($attributes['pa_gigs'])) {
                        $size = $attributes['pa_gigs'];
                    }
                    
                    // Fallback to standard size attributes
                    if (empty($size)) {
                        if (isset($attributes['size'])) {
                            $size = $attributes['size'];
                        } elseif (isset($attributes['pa_size'])) {
                            $size = $attributes['pa_size'];
                        }
                    }
                }
            }
            
            // Try getting from item meta if variation lookup failed
            if (empty($size)) {
                $size_keys = ['pa_gigs', 'gigs', 'GIGS', 'pa_size', 'Size', 'size', '_size'];
                foreach ($size_keys as $key) {
                    $value = $item->get_meta($key, true);
                    if (!empty($value)) {
                        $size = $value;
                        break;
                    }
                }
            }
            
            // Try getting formatted variation data as last resort
            if (empty($size) && $item->get_variation_id()) {
                $formatted_meta = $item->get_formatted_meta_data('_', true);
                foreach ($formatted_meta as $meta) {
                    if (stripos($meta->key, 'gigs') !== false || stripos($meta->display_key, 'gigs') !== false) {
                        $size = $meta->display_value;
                        break;
                    }
                }
            }
            
            // Clean the size value to remove GB
            $size = clean_size_value($size);
            
            $csv_data[] = [
                $beneficiary,
                $size
            ];
        }
    }
    
    // Update order statuses to completed after processing
    $updated_orders = 0;
    foreach ($post_ids as $order_id) {
        $order = wc_get_order($order_id);
        if ($order && $order->get_status() !== 'completed') {
            $order->update_status('completed', 'Order status changed to completed after CSV export.');
            $updated_orders++;
            debug_log('Updated order ' . $order_id . ' status to completed');
        }
    }
    debug_log('Updated ' . $updated_orders . ' orders to completed status');
    
    // Create file
    $upload_dir = wp_upload_dir();
    $filename = 'orders-export-' . date('Y-m-d-H-i-s') . '.csv';
    $file_path = $upload_dir['basedir'] . '/' . $filename;
    
    $file = fopen($file_path, 'w');
    if ($file) {
        foreach ($csv_data as $row) {
            fputcsv($file, $row);
        }
        fclose($file);
        
        $file_url = $upload_dir['baseurl'] . '/' . $filename;
        debug_log('CSV created successfully: ' . $file_url);
        
        return add_query_arg([
            'exported' => count($post_ids),
            'updated_orders' => $updated_orders,
            'file_url' => urlencode($file_url)
        ], $redirect_to);
    } else {
        debug_log('Failed to create file: ' . $file_path);
        return add_query_arg(['export_error' => 'file_creation'], $redirect_to);
    }
}

// Try all possible handle hooks
$possible_handle_screens = [
    'handle_bulk_actions-edit-shop_order',
    'handle_bulk_actions-woocommerce_page_wc-orders',
    'handle_bulk_actions-shop_order',
    'handle_bulk_actions-wc-orders'
];

foreach ($possible_handle_screens as $hook) {
    add_filter($hook, 'wc_handle_export_bulk_action', 10, 3);
    debug_log('Added handle filter for: ' . $hook);
}

// Show success/error notices
add_action('admin_notices', function () {
    if (!empty($_REQUEST['exported']) && !empty($_REQUEST['file_url'])) {
        $count = intval($_REQUEST['exported']);
        $updated_orders = isset($_REQUEST['updated_orders']) ? intval($_REQUEST['updated_orders']) : 0;
        $file_url = esc_url_raw(urldecode($_REQUEST['file_url']));
        
        $message = sprintf(__('%d orders exported. <a href="%s" target="_blank" download>Download CSV</a>', 'textdomain'), $count, $file_url);
        if ($updated_orders > 0) {
            $message .= sprintf(__(' %d orders updated to completed status.', 'textdomain'), $updated_orders);
        }
        
        echo '<div class="notice notice-success is-dismissible">
            <p>' . $message . '</p>
        </div>';
    }
    
    if (!empty($_REQUEST['export_error'])) {
        echo '<div class="notice notice-error is-dismissible">
            <p>' . __('Export failed. Check error logs for details.', 'textdomain') . '</p>
        </div>';
    }
});

// Alternative: Add custom button via admin_footer if bulk actions don't work
add_action('admin_footer', function() {
    $screen = get_current_screen();
    if ($screen && (strpos($screen->id, 'shop_order') !== false || strpos($screen->id, 'wc-orders') !== false)) {
        ?>
        <script>
        jQuery(document).ready(function($) {
            // Check if our bulk action exists
            var exportOption = $('select[name="action"] option[value="export_orders_to_csv"]');
            console.log('Export option found:', exportOption.length > 0);
            
            // If bulk action doesn't exist, add a custom button
            if (exportOption.length === 0) {
                var customButton = '<button type="button" id="custom-export-btn" class="button" style="margin-left: 10px;">Export Selected to CSV</button>';
                $('.tablenav.top .bulkactions').append(customButton);
                
                $('#custom-export-btn').on('click', function() {
                    var selectedOrders = [];
                    $('input[name="post[]"]:checked, input[name="id[]"]:checked').each(function() {
                        selectedOrders.push($(this).val());
                    });
                    
                    if (selectedOrders.length === 0) {
                        alert('Please select orders to export');
                        return;
                    }
                    
                    // Create form and submit
                    var form = $('<form method="post" style="display:none;">');
                    form.append('<input type="hidden" name="action" value="custom_export_orders">');
                    form.append('<input type="hidden" name="security" value="<?php echo wp_create_nonce('export_orders'); ?>">');
                    
                    $.each(selectedOrders, function(i, orderId) {
                        form.append('<input type="hidden" name="order_ids[]" value="' + orderId + '">');
                    });
                    
                    $('body').append(form);
                    form.submit();
                });
            }
        });
        </script>
        <?php
    }
});

// Handle custom export action
add_action('admin_post_custom_export_orders', function() {
    if (!wp_verify_nonce($_POST['security'], 'export_orders') || !current_user_can('manage_woocommerce')) {
        wp_die('Security check failed');
    }
    
    $order_ids = isset($_POST['order_ids']) ? array_map('intval', $_POST['order_ids']) : [];
    
    if (empty($order_ids)) {
        wp_redirect(admin_url('edit.php?post_type=shop_order&export_error=no_orders'));
        exit;
    }
    
    // Generate CSV (same logic as above)
    $csv_data = [];
    $csv_data[] = ['Order Number', 'Product Name', 'Beneficiary Number', 'Size'];
    
    foreach ($order_ids as $order_id) {
        $order = wc_get_order($order_id);
        if (!$order) continue;
        
        foreach ($order->get_items() as $item) {
            $product_name = $item->get_name();
            
            // Get beneficiary number
            $beneficiary = '';
            $meta_keys = ['beneficiary_number', 'beneficiary number', 'beneficiary'];
            foreach ($meta_keys as $key) {
                $value = $item->get_meta($key, true);
                if (!empty($value)) {
                    $beneficiary = $value;
                    break;
                }
            }
            
            // Get size
            $size = $item->get_meta('pa_size', true);
            if (empty($size)) {
                $size = $item->get_meta('Size', true);
            }
            
            // Clean the size value to remove GB
            $size = clean_size_value($size);
            
            $csv_data[] = [
                $order->get_order_number(),
                $product_name,
                $beneficiary,
                $size
            ];
        }
    }
    
    // Update order statuses to completed after processing
    $updated_orders = 0;
    foreach ($order_ids as $order_id) {
        $order = wc_get_order($order_id);
        if ($order && $order->get_status() !== 'completed') {
            $order->update_status('completed', 'Order status changed to completed after CSV export.');
            $updated_orders++;
        }
    }
    
    // Output CSV directly
    $filename = 'orders-export-' . date('Y-m-d-H-i-s') . '.csv';
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    
    $output = fopen('php://output', 'w');
    foreach ($csv_data as $row) {
        fputcsv($output, $row);
    }
    fclose($output);
    exit;
});
?>