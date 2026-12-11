<?php
/**
 * Plugin Name: Order API Integration
 */

add_action('woocommerce_payment_complete', function($order_id) {
    $order = wc_get_order($order_id);
    
    wp_remote_post('https://hub.data4ugh.com/api/v1/placeOrder', array(
        'headers' => array(
            'Authorization' => 'Bearer <token>',
            'Content-Type' => 'application/json'
        ),
        'body' => json_encode(array(
            'network' => 'mtn',
            'reference' => (string)$order->get_order_number(),
            'recipient' => preg_replace('/[^0-9]/', '', $order->get_billing_phone()),
            'capacity' => 2
        ))
    ));
});
?>