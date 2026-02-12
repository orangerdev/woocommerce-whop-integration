# Development Guide: Whop Payment Gateway Plugin
## Phase 2 - Phase 5 Implementation

**Version:** 1.0.0  
**Last Updated:** February 12, 2026  
**Author:** Development Team

---

## Table of Contents

1. [Phase 2: Payment Processing](#phase-2-payment-processing)
2. [Phase 3: Subscription Integration](#phase-3-subscription-integration)
3. [Phase 4: Refunds & Error Handling](#phase-4-refunds--error-handling)
4. [Phase 5: Admin Interface](#phase-5-admin-interface)
5. [API Reference](#api-reference)
6. [Testing Guidelines](#testing-guidelines)
7. [Troubleshooting](#troubleshooting)

---

## Phase 2: Payment Processing

### Overview
Phase 2 focuses on implementing the core payment processing functionality, including checkout flow, webhook integration, and order status synchronization.

**Timeline:** Weeks 3-4  
**Dependencies:** Phase 1 (Foundation) completed

---

### Week 3: Basic Payment Flow

#### 3.1 Payment Gateway Class Implementation

The `WC_Gateway_Whop` class extends `WC_Payment_Gateway` and handles all payment operations.

**File:** `includes/class-whop-gateway.php`

```php
class WC_Gateway_Whop extends WC_Payment_Gateway {
    
    public function __construct() {
        $this->id                 = 'whop';
        $this->method_title       = __( 'Whop', 'whop-payment-gateway' );
        $this->method_description = __( 'Accept payments through Whop payment gateway.', 'whop-payment-gateway' );
        $this->has_fields         = true;
        
        // Supported features
        $this->supports = array(
            'products',
            'refunds',
            'subscriptions',
            'subscription_cancellation',
            'subscription_suspension',
            'subscription_reactivation',
            'subscription_amount_changes',
            'subscription_date_changes',
            'multiple_subscriptions',
        );
        
        // Load settings
        $this->init_form_fields();
        $this->init_settings();
        
        // Define user settings
        $this->title       = $this->get_option( 'title' );
        $this->description = $this->get_option( 'description' );
        $this->enabled     = $this->get_option( 'enabled' );
        $this->testmode    = 'yes' === $this->get_option( 'testmode' );
        
        // Hooks
        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, 
            array( $this, 'process_admin_options' ) 
        );
    }
}
```

#### 3.2 Process Payment Method

The `process_payment()` method handles the checkout process and creates payments via Whop API.

```php
public function process_payment( $order_id ) {
    $order = wc_get_order( $order_id );
    
    if ( ! $order ) {
        return array( 'result' => 'failure' );
    }
    
    try {
        $api_client = $this->get_api_client();
        
        // Prepare checkout session data
        $checkout_data = $this->prepare_checkout_data( $order );
        
        // Create checkout session
        $response = $api_client->create_checkout_session( $checkout_data );
        
        // Store Whop checkout ID
        $order->update_meta_data( '_whop_checkout_id', $response['id'] );
        $order->update_meta_data( '_whop_sync_status', 'pending' );
        $order->save();
        
        // Log the checkout session creation
        $this->get_logger()->info(
            sprintf( 'Checkout session created for order #%d', $order_id ),
            array( 'checkout_id' => $response['id'] )
        );
        
        // Return redirect URL
        return array(
            'result'   => 'success',
            'redirect' => $response['checkout_url'],
        );
        
    } catch ( Exception $e ) {
        $this->get_logger()->error(
            sprintf( 'Payment failed for order #%d: %s', $order_id, $e->getMessage() )
        );
        
        wc_add_notice( 
            __( 'Payment failed. Please try again.', 'whop-payment-gateway' ), 
            'error' 
        );
        
        return array( 'result' => 'failure' );
    }
}
```

#### 3.3 Checkout Data Preparation

```php
private function prepare_checkout_data( $order ) {
    $items = array();
    
    foreach ( $order->get_items() as $item ) {
        $product = $item->get_product();
        $whop_product_id = $product->get_meta( '_whop_product_id' );
        
        if ( ! empty( $whop_product_id ) ) {
            $items[] = array(
                'product_id' => $whop_product_id,
                'quantity'   => $item->get_quantity(),
            );
        }
    }
    
    return array(
        'customer' => array(
            'email'      => $order->get_billing_email(),
            'first_name' => $order->get_billing_first_name(),
            'last_name'  => $order->get_billing_last_name(),
        ),
        'items'       => $items,
        'metadata'    => array(
            'wc_order_id'   => $order->get_id(),
            'wc_order_key'  => $order->get_order_key(),
            'source'        => 'woocommerce',
        ),
        'success_url' => $this->get_return_url( $order ),
        'cancel_url'  => wc_get_checkout_url(),
    );
}
```

#### 3.4 Order Meta Data Keys

| Meta Key | Description | Example Value |
|----------|-------------|---------------|
| `_whop_payment_id` | Whop payment ID | `pay_xxxxx` |
| `_whop_checkout_id` | Whop checkout session ID | `cs_xxxxx` |
| `_whop_member_id` | Whop member ID | `mem_xxxxx` |
| `_whop_sync_status` | Sync status | `pending`, `synced`, `failed` |
| `_whop_sync_error` | Last sync error message | Error string |
| `_whop_last_sync` | Last sync timestamp | Unix timestamp |

---

### Week 4: Webhook Integration

#### 4.1 Webhook Handler Class

**File:** `includes/class-whop-webhook-handler.php`

```php
class Whop_Webhook_Handler {
    
    /**
     * Handle incoming webhook request.
     */
    public function handle_webhook() {
        // Get raw payload
        $payload = file_get_contents( 'php://input' );
        
        if ( empty( $payload ) ) {
            $this->send_response( 400, 'Empty payload' );
            return;
        }
        
        // Get signature header
        $signature = isset( $_SERVER['HTTP_WHOP_SIGNATURE'] ) 
            ? sanitize_text_field( $_SERVER['HTTP_WHOP_SIGNATURE'] ) 
            : '';
        
        // Verify signature
        if ( ! $this->verify_signature( $payload, $signature ) ) {
            $this->send_response( 401, 'Invalid signature' );
            return;
        }
        
        // Parse event
        $event = json_decode( $payload, true );
        
        if ( ! $event || empty( $event['event'] ) ) {
            $this->send_response( 400, 'Invalid event format' );
            return;
        }
        
        // Log webhook receipt
        $this->log_webhook( $event );
        
        // Route to appropriate handler
        $this->route_event( $event );
        
        $this->send_response( 200, 'OK' );
    }
    
    /**
     * Verify webhook signature.
     */
    private function verify_signature( $payload, $signature ) {
        $secret = $this->get_webhook_secret();
        
        if ( empty( $secret ) ) {
            return false;
        }
        
        $expected = hash_hmac( 'sha256', $payload, $secret );
        
        return hash_equals( $expected, $signature );
    }
    
    /**
     * Route event to handler.
     */
    private function route_event( $event ) {
        $event_type = $event['event'];
        
        switch ( $event_type ) {
            case 'payment.succeeded':
                $this->handle_payment_succeeded( $event );
                break;
                
            case 'payment.failed':
                $this->handle_payment_failed( $event );
                break;
                
            case 'payment.refunded':
                $this->handle_payment_refunded( $event );
                break;
                
            case 'membership.activated':
                $this->handle_membership_activated( $event );
                break;
                
            case 'membership.deactivated':
                $this->handle_membership_deactivated( $event );
                break;
                
            default:
                $this->log( 'Unhandled event type: ' . $event_type );
        }
    }
}
```

#### 4.2 Webhook Event Handlers

##### Payment Succeeded Handler

```php
private function handle_payment_succeeded( $event ) {
    $payment_data = $event['data'];
    $payment_id   = $payment_data['id'];
    
    // Find WooCommerce order by metadata
    $order = $this->find_order_by_whop_payment_id( $payment_id );
    
    if ( ! $order ) {
        // Try finding by metadata in payment
        $wc_order_id = $payment_data['metadata']['wc_order_id'] ?? null;
        
        if ( $wc_order_id ) {
            $order = wc_get_order( $wc_order_id );
        }
    }
    
    if ( ! $order ) {
        $this->log( 'Order not found for payment: ' . $payment_id, 'error' );
        return;
    }
    
    // Update order meta
    $order->update_meta_data( '_whop_payment_id', $payment_id );
    $order->update_meta_data( '_whop_payment_status', 'succeeded' );
    $order->update_meta_data( '_whop_sync_status', 'synced' );
    $order->update_meta_data( '_whop_last_sync', time() );
    
    // Mark order as processing or completed
    if ( $order->get_status() === 'pending' ) {
        $order->payment_complete( $payment_id );
        
        $order->add_order_note(
            sprintf( 
                __( 'Whop payment completed. Payment ID: %s', 'whop-payment-gateway' ),
                $payment_id
            )
        );
    }
    
    $order->save();
    
    $this->log( sprintf( 'Payment succeeded webhook processed for order #%d', $order->get_id() ) );
}
```

##### Payment Failed Handler

```php
private function handle_payment_failed( $event ) {
    $payment_data = $event['data'];
    $payment_id   = $payment_data['id'];
    
    $order = $this->find_order_by_whop_payment_id( $payment_id );
    
    if ( ! $order ) {
        return;
    }
    
    // Update order status
    $order->update_status( 
        'failed', 
        sprintf( 
            __( 'Whop payment failed. Payment ID: %s', 'whop-payment-gateway' ),
            $payment_id
        )
    );
    
    // Update meta
    $order->update_meta_data( '_whop_payment_status', 'failed' );
    $order->update_meta_data( '_whop_sync_status', 'synced' );
    $order->save();
    
    // Trigger email notification
    do_action( 'whop_payment_failed', $order, $payment_data );
}
```

#### 4.3 Webhook Events Reference

| Event | Description | Trigger |
|-------|-------------|---------|
| `payment.succeeded` | Payment completed successfully | Customer completes checkout |
| `payment.failed` | Payment processing failed | Card declined, insufficient funds |
| `payment.refunded` | Payment was refunded | Manual or automatic refund |
| `membership.activated` | Membership became active | New subscription or renewal |
| `membership.deactivated` | Membership deactivated | Cancellation or expiration |
| `membership.updated` | Membership details changed | Plan change, date update |

#### 4.4 Webhook Logging Schema

```sql
CREATE TABLE {prefix}whop_webhook_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_id VARCHAR(100) NOT NULL,
    event_type VARCHAR(100) NOT NULL,
    payload LONGTEXT NOT NULL,
    status VARCHAR(20) DEFAULT 'received',
    order_id BIGINT UNSIGNED NULL,
    subscription_id BIGINT UNSIGNED NULL,
    error_message TEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    processed_at DATETIME NULL,
    
    INDEX idx_event_id (event_id),
    INDEX idx_event_type (event_type),
    INDEX idx_order_id (order_id),
    INDEX idx_created_at (created_at)
);
```

---

## Phase 3: Subscription Integration

### Overview
Phase 3 implements full WooCommerce Subscriptions integration, syncing subscription lifecycle events with Whop memberships.

**Timeline:** Weeks 5-7  
**Dependencies:** Phase 2 completed, WooCommerce Subscriptions active

---

### Week 5: Subscription Creation

#### 5.1 Subscription Sync Class

**File:** `includes/class-whop-subscription-sync.php`

```php
class Whop_Subscription_Sync {
    
    private $api_client;
    private $logger;
    
    public function __construct() {
        $this->api_client = new Whop_API_Client();
        $this->logger     = whop_gateway()->get_logger();
        
        $this->init_hooks();
    }
    
    private function init_hooks() {
        // Subscription creation
        add_action( 'woocommerce_checkout_subscription_created', 
            array( $this, 'sync_subscription_created' ), 10, 3 );
        
        // Status changes
        add_action( 'woocommerce_subscription_status_active', 
            array( $this, 'sync_subscription_activated' ) );
        add_action( 'woocommerce_subscription_status_on-hold', 
            array( $this, 'sync_subscription_paused' ) );
        add_action( 'woocommerce_subscription_status_cancelled', 
            array( $this, 'sync_subscription_cancelled' ) );
        add_action( 'woocommerce_subscription_status_expired', 
            array( $this, 'sync_subscription_expired' ) );
        
        // Renewal payments
        add_action( 'woocommerce_scheduled_subscription_payment_whop', 
            array( $this, 'process_renewal_payment' ), 10, 2 );
    }
    
    /**
     * Sync subscription creation to Whop.
     */
    public function sync_subscription_created( $subscription, $order, $recurring_cart ) {
        // Check if payment method is Whop
        if ( $subscription->get_payment_method() !== 'whop' ) {
            return;
        }
        
        try {
            // Get customer Whop user ID
            $whop_user_id = $this->get_or_create_whop_user( $subscription );
            
            // Build membership data
            $membership_data = $this->build_membership_data( $subscription, $whop_user_id );
            
            // Create membership in Whop
            $response = $this->api_client->create_membership( $membership_data );
            
            // Store membership ID
            $subscription->update_meta_data( '_whop_membership_id', $response['id'] );
            $subscription->update_meta_data( '_whop_user_id', $whop_user_id );
            $subscription->update_meta_data( '_whop_sync_status', 'synced' );
            $subscription->update_meta_data( '_whop_last_sync', time() );
            $subscription->save();
            
            $this->logger->info(
                sprintf( 
                    'Subscription #%d synced to Whop membership %s', 
                    $subscription->get_id(),
                    $response['id']
                )
            );
            
        } catch ( Exception $e ) {
            $this->handle_sync_error( $subscription, $e );
        }
    }
}
```

#### 5.2 Membership Data Mapping

```php
private function build_membership_data( $subscription, $whop_user_id ) {
    $items       = $subscription->get_items();
    $first_item  = reset( $items );
    $product     = $first_item->get_product();
    
    // Get Whop product/plan IDs from WC product meta
    $whop_product_id = $product->get_meta( '_whop_product_id' );
    $whop_plan_id    = $product->get_meta( '_whop_plan_id' );
    
    if ( empty( $whop_product_id ) || empty( $whop_plan_id ) ) {
        throw new Exception( 'Whop product mapping not configured for this product.' );
    }
    
    return array(
        'user_id'    => $whop_user_id,
        'product_id' => $whop_product_id,
        'plan_id'    => $whop_plan_id,
        'metadata'   => array(
            'wc_subscription_id' => $subscription->get_id(),
            'source'             => 'woocommerce',
        ),
    );
}
```

#### 5.3 User Mapping

```php
private function get_or_create_whop_user( $subscription ) {
    $customer_id = $subscription->get_customer_id();
    
    // Check if user already has Whop ID
    $whop_user_id = get_user_meta( $customer_id, '_whop_user_id', true );
    
    if ( ! empty( $whop_user_id ) ) {
        return $whop_user_id;
    }
    
    // Create new Whop user
    $user = get_user_by( 'id', $customer_id );
    
    $user_data = array(
        'email'      => $user->user_email,
        'username'   => $user->display_name,
        'metadata'   => array(
            'wp_user_id' => $customer_id,
            'source'     => 'woocommerce',
        ),
    );
    
    $response = $this->api_client->create_user( $user_data );
    
    // Store Whop user ID
    update_user_meta( $customer_id, '_whop_user_id', $response['id'] );
    
    return $response['id'];
}
```

---

### Week 6: Subscription Lifecycle

#### 6.1 Status Change Handlers

##### Subscription Activated

```php
public function sync_subscription_activated( $subscription ) {
    $membership_id = $subscription->get_meta( '_whop_membership_id' );
    
    if ( empty( $membership_id ) ) {
        // Membership doesn't exist yet, create it
        $this->sync_subscription_created( $subscription, null, null );
        return;
    }
    
    try {
        $this->api_client->resume_membership( $membership_id );
        
        $subscription->update_meta_data( '_whop_sync_status', 'synced' );
        $subscription->update_meta_data( '_whop_last_sync', time() );
        $subscription->save();
        
    } catch ( Exception $e ) {
        $this->handle_sync_error( $subscription, $e );
    }
}
```

##### Subscription Paused (On-Hold)

```php
public function sync_subscription_paused( $subscription ) {
    $membership_id = $subscription->get_meta( '_whop_membership_id' );
    
    if ( empty( $membership_id ) ) {
        return;
    }
    
    try {
        $this->api_client->pause_membership( $membership_id );
        
        $subscription->update_meta_data( '_whop_sync_status', 'synced' );
        $subscription->save();
        
        $this->logger->info(
            sprintf( 'Subscription #%d paused in Whop', $subscription->get_id() )
        );
        
    } catch ( Exception $e ) {
        $this->handle_sync_error( $subscription, $e );
    }
}
```

##### Subscription Cancelled

```php
public function sync_subscription_cancelled( $subscription ) {
    $membership_id = $subscription->get_meta( '_whop_membership_id' );
    
    if ( empty( $membership_id ) ) {
        return;
    }
    
    try {
        $this->api_client->cancel_membership( 
            $membership_id, 
            false, // Cancel immediately
            'Cancelled via WooCommerce'
        );
        
        $subscription->update_meta_data( '_whop_sync_status', 'synced' );
        $subscription->save();
        
    } catch ( Exception $e ) {
        $this->handle_sync_error( $subscription, $e );
    }
}
```

#### 6.2 Renewal Payment Processing

```php
public function process_renewal_payment( $amount, $renewal_order ) {
    $subscriptions = wcs_get_subscriptions_for_renewal_order( $renewal_order );
    $subscription  = reset( $subscriptions );
    
    if ( ! $subscription ) {
        return;
    }
    
    $membership_id = $subscription->get_meta( '_whop_membership_id' );
    
    if ( empty( $membership_id ) ) {
        $renewal_order->update_status( 'failed', __( 'Whop membership not found.', 'whop-payment-gateway' ) );
        return;
    }
    
    try {
        // In a redirect-based flow, create checkout session for renewal
        $api_client = new Whop_API_Client();
        
        $checkout_data = array(
            'membership_id' => $membership_id,
            'amount'        => (int) ( $amount * 100 ),
            'currency'      => $renewal_order->get_currency(),
            'metadata'      => array(
                'wc_order_id'        => $renewal_order->get_id(),
                'wc_subscription_id' => $subscription->get_id(),
                'type'               => 'renewal',
            ),
        );
        
        // For automatic renewals, process payment directly if stored payment method
        // For manual renewals, customer will complete checkout
        
        $response = $api_client->create_payment( $checkout_data );
        
        $renewal_order->update_meta_data( '_whop_payment_id', $response['id'] );
        $renewal_order->save();
        
        // Payment status will be updated via webhook
        
    } catch ( Exception $e ) {
        $renewal_order->update_status( 
            'failed', 
            sprintf( __( 'Whop payment failed: %s', 'whop-payment-gateway' ), $e->getMessage() )
        );
    }
}
```

#### 6.3 Subscription Status Mapping

| WooCommerce Status | Whop Membership Status | Sync Action |
|-------------------|------------------------|-------------|
| `pending` | - | No sync |
| `active` | `active` | Resume/Create membership |
| `on-hold` | `paused` | Pause membership |
| `pending-cancel` | `active` (will cancel) | Schedule cancellation |
| `cancelled` | `cancelled` | Cancel membership |
| `expired` | `expired` | Expire membership |

---

### Week 7: Advanced Subscription Features

#### 7.1 Subscription Switching (Upgrades/Downgrades)

```php
public function sync_subscription_switched( $subscription, $new_order, $switch_item, $old_product_id ) {
    $membership_id = $subscription->get_meta( '_whop_membership_id' );
    
    if ( empty( $membership_id ) ) {
        return;
    }
    
    // Get new product's Whop plan ID
    $new_product     = wc_get_product( $switch_item->get_product_id() );
    $new_whop_plan   = $new_product->get_meta( '_whop_plan_id' );
    
    if ( empty( $new_whop_plan ) ) {
        $this->logger->error( 'No Whop plan ID for switched product' );
        return;
    }
    
    try {
        // Update membership plan in Whop
        $this->api_client->update_membership( $membership_id, array(
            'plan_id' => $new_whop_plan,
            'prorate' => true, // Apply proration
        ));
        
        $subscription->update_meta_data( '_whop_plan_id', $new_whop_plan );
        $subscription->save();
        
    } catch ( Exception $e ) {
        $this->handle_sync_error( $subscription, $e );
    }
}
```

#### 7.2 Trial Period Support

```php
private function build_membership_data_with_trial( $subscription, $whop_user_id ) {
    $data = $this->build_membership_data( $subscription, $whop_user_id );
    
    // Check for trial period
    $trial_end = $subscription->get_date( 'trial_end' );
    
    if ( ! empty( $trial_end ) ) {
        $data['trial_end_date'] = $trial_end;
    }
    
    return $data;
}
```

#### 7.3 Multiple Subscriptions Support

```php
public function sync_multiple_subscriptions_created( $order ) {
    $subscriptions = wcs_get_subscriptions_for_order( $order );
    
    foreach ( $subscriptions as $subscription ) {
        if ( $subscription->get_payment_method() === 'whop' ) {
            $this->sync_subscription_created( $subscription, $order, null );
        }
    }
}
```

---

## Phase 4: Refunds & Error Handling

### Overview
Phase 4 implements refund processing, sync queue for reliability, and comprehensive error handling with retry logic.

**Timeline:** Week 8  
**Dependencies:** Phase 3 completed

---

### 4.1 Refund Processing

**File:** `includes/class-whop-gateway.php`

```php
/**
 * Process refund through Whop API.
 *
 * @param int    $order_id Order ID.
 * @param float  $amount   Refund amount.
 * @param string $reason   Refund reason.
 * @return bool|WP_Error
 */
public function process_refund( $order_id, $amount = null, $reason = '' ) {
    $order = wc_get_order( $order_id );
    
    if ( ! $order ) {
        return new WP_Error( 'invalid_order', __( 'Invalid order.', 'whop-payment-gateway' ) );
    }
    
    $payment_id = $order->get_meta( '_whop_payment_id' );
    
    if ( empty( $payment_id ) ) {
        return new WP_Error( 
            'no_payment_id', 
            __( 'No Whop payment ID found for this order.', 'whop-payment-gateway' ) 
        );
    }
    
    try {
        $api_client = $this->get_api_client();
        
        $response = $api_client->refund_payment( $payment_id, $amount, $reason );
        
        // Store refund ID
        $order->update_meta_data( '_whop_refund_id', $response['id'] );
        $order->save();
        
        // Add order note
        $order->add_order_note(
            sprintf(
                __( 'Refund of %s processed via Whop. Refund ID: %s', 'whop-payment-gateway' ),
                wc_price( $amount ),
                $response['id']
            )
        );
        
        $this->get_logger()->info(
            sprintf( 'Refund processed for order #%d, amount: %s', $order_id, $amount )
        );
        
        return true;
        
    } catch ( Exception $e ) {
        $this->get_logger()->error(
            sprintf( 'Refund failed for order #%d: %s', $order_id, $e->getMessage() )
        );
        
        return new WP_Error( 'refund_failed', $e->getMessage() );
    }
}
```

---

### 4.2 Sync Queue System

**File:** `includes/class-whop-sync-queue.php`

```php
class Whop_Sync_Queue {
    
    const TABLE_NAME = 'whop_sync_queue';
    
    /**
     * Add item to sync queue.
     */
    public function add_to_queue( $entity_type, $entity_id, $action, $payload = array() ) {
        global $wpdb;
        
        $table = $wpdb->prefix . self::TABLE_NAME;
        
        $wpdb->insert(
            $table,
            array(
                'entity_type'  => $entity_type,
                'entity_id'    => $entity_id,
                'action'       => $action,
                'payload'      => wp_json_encode( $payload ),
                'status'       => 'pending',
                'created_at'   => current_time( 'mysql' ),
            ),
            array( '%s', '%d', '%s', '%s', '%s', '%s' )
        );
        
        return $wpdb->insert_id;
    }
    
    /**
     * Process pending queue items.
     */
    public function process_queue( $limit = 10 ) {
        global $wpdb;
        
        $table = $wpdb->prefix . self::TABLE_NAME;
        
        // Get pending items
        $items = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} 
             WHERE status = 'pending' 
             AND (next_retry_at IS NULL OR next_retry_at <= NOW())
             ORDER BY created_at ASC 
             LIMIT %d",
            $limit
        ) );
        
        foreach ( $items as $item ) {
            $this->process_queue_item( $item );
        }
    }
    
    /**
     * Process single queue item.
     */
    private function process_queue_item( $item ) {
        global $wpdb;
        
        $table = $wpdb->prefix . self::TABLE_NAME;
        
        // Mark as processing
        $wpdb->update(
            $table,
            array( 'status' => 'processing' ),
            array( 'id' => $item->id )
        );
        
        try {
            $payload = json_decode( $item->payload, true );
            
            // Route to appropriate handler
            switch ( $item->entity_type ) {
                case 'order':
                    $this->process_order_sync( $item->entity_id, $item->action, $payload );
                    break;
                    
                case 'subscription':
                    $this->process_subscription_sync( $item->entity_id, $item->action, $payload );
                    break;
                    
                case 'refund':
                    $this->process_refund_sync( $item->entity_id, $item->action, $payload );
                    break;
            }
            
            // Mark as completed
            $wpdb->update(
                $table,
                array(
                    'status'       => 'completed',
                    'completed_at' => current_time( 'mysql' ),
                ),
                array( 'id' => $item->id )
            );
            
        } catch ( Exception $e ) {
            $this->handle_queue_failure( $item, $e );
        }
    }
    
    /**
     * Handle queue item failure with retry logic.
     */
    private function handle_queue_failure( $item, $exception ) {
        global $wpdb;
        
        $table       = $wpdb->prefix . self::TABLE_NAME;
        $attempts    = $item->attempts + 1;
        $max_attempts = $item->max_attempts;
        
        if ( $attempts >= $max_attempts ) {
            // Max retries reached, mark as failed
            $wpdb->update(
                $table,
                array(
                    'status'        => 'failed',
                    'attempts'      => $attempts,
                    'error_message' => $exception->getMessage(),
                ),
                array( 'id' => $item->id )
            );
            
            // Send admin notification
            do_action( 'whop_sync_failed', $item, $exception );
            
        } else {
            // Schedule retry with exponential backoff
            $delay = min( 60 * pow( 2, $attempts ), 3600 ); // Max 1 hour
            
            $wpdb->update(
                $table,
                array(
                    'status'        => 'pending',
                    'attempts'      => $attempts,
                    'error_message' => $exception->getMessage(),
                    'next_retry_at' => gmdate( 'Y-m-d H:i:s', time() + $delay ),
                ),
                array( 'id' => $item->id )
            );
        }
    }
}
```

---

### 4.3 Error Recovery Mechanisms

#### Retry Configuration

```php
// Plugin options for retry configuration
$retry_settings = array(
    'max_attempts'     => 3,
    'initial_delay'    => 300,    // 5 minutes
    'max_delay'        => 3600,   // 1 hour
    'backoff_factor'   => 2,      // Exponential backoff
);
```

#### Action Scheduler Integration

```php
/**
 * Schedule sync retry using Action Scheduler.
 */
public function schedule_retry( $entity_type, $entity_id, $action, $payload, $delay = 300 ) {
    if ( ! function_exists( 'as_schedule_single_action' ) ) {
        // Fallback to wp_cron
        wp_schedule_single_event(
            time() + $delay,
            'whop_retry_sync',
            array( $entity_type, $entity_id, $action, $payload )
        );
        return;
    }
    
    as_schedule_single_action(
        time() + $delay,
        'whop_retry_sync',
        array(
            'entity_type' => $entity_type,
            'entity_id'   => $entity_id,
            'action'      => $action,
            'payload'     => $payload,
        ),
        'whop-gateway'
    );
}
```

---

### 4.4 Admin Notifications for Errors

```php
class Whop_Admin_Notices {
    
    public function __construct() {
        add_action( 'whop_sync_failed', array( $this, 'notify_sync_failure' ), 10, 2 );
        add_action( 'admin_notices', array( $this, 'display_notices' ) );
    }
    
    public function notify_sync_failure( $queue_item, $exception ) {
        // Store notice in transient
        $notices = get_transient( 'whop_admin_notices' ) ?: array();
        
        $notices[] = array(
            'type'    => 'error',
            'message' => sprintf(
                __( 'Whop sync failed for %s #%d: %s', 'whop-payment-gateway' ),
                $queue_item->entity_type,
                $queue_item->entity_id,
                $exception->getMessage()
            ),
            'time'    => time(),
        );
        
        set_transient( 'whop_admin_notices', $notices, DAY_IN_SECONDS );
        
        // Send email notification if enabled
        if ( $this->should_send_email_notification() ) {
            $this->send_failure_email( $queue_item, $exception );
        }
    }
    
    public function display_notices() {
        $notices = get_transient( 'whop_admin_notices' );
        
        if ( empty( $notices ) ) {
            return;
        }
        
        foreach ( $notices as $notice ) {
            printf(
                '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
                esc_attr( $notice['type'] ),
                esc_html( $notice['message'] )
            );
        }
        
        delete_transient( 'whop_admin_notices' );
    }
}
```

---

## Phase 5: Admin Interface

### Overview
Phase 5 implements the admin dashboard, sync monitoring, webhook logs viewer, and administrative tools for managing the integration.

**Timeline:** Weeks 9-10  
**Dependencies:** Phase 4 completed

---

### Week 9: Dashboard & Logs

#### 5.1 Admin Dashboard

**File:** `includes/admin/class-whop-admin.php`

```php
class Whop_Admin {
    
    public function __construct() {
        add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
    }
    
    public function add_admin_menu() {
        // Main menu
        add_menu_page(
            __( 'Whop Gateway', 'whop-payment-gateway' ),
            __( 'Whop Gateway', 'whop-payment-gateway' ),
            'manage_woocommerce',
            'whop-gateway',
            array( $this, 'render_dashboard' ),
            'dashicons-money-alt',
            56
        );
        
        // Submenus
        add_submenu_page(
            'whop-gateway',
            __( 'Dashboard', 'whop-payment-gateway' ),
            __( 'Dashboard', 'whop-payment-gateway' ),
            'manage_woocommerce',
            'whop-gateway',
            array( $this, 'render_dashboard' )
        );
        
        add_submenu_page(
            'whop-gateway',
            __( 'Sync Queue', 'whop-payment-gateway' ),
            __( 'Sync Queue', 'whop-payment-gateway' ),
            'manage_woocommerce',
            'whop-gateway-queue',
            array( $this, 'render_sync_queue' )
        );
        
        add_submenu_page(
            'whop-gateway',
            __( 'Webhook Logs', 'whop-payment-gateway' ),
            __( 'Webhook Logs', 'whop-payment-gateway' ),
            'manage_woocommerce',
            'whop-gateway-webhooks',
            array( $this, 'render_webhook_logs' )
        );
        
        add_submenu_page(
            'whop-gateway',
            __( 'Settings', 'whop-payment-gateway' ),
            __( 'Settings', 'whop-payment-gateway' ),
            'manage_woocommerce',
            'whop-gateway-settings',
            array( $this, 'render_settings' )
        );
    }
    
    public function render_dashboard() {
        $stats = $this->get_dashboard_stats();
        include WHOP_GATEWAY_PLUGIN_DIR . 'includes/admin/views/dashboard.php';
    }
    
    private function get_dashboard_stats() {
        global $wpdb;
        
        return array(
            'total_payments'      => $this->count_whop_orders(),
            'successful_payments' => $this->count_whop_orders( 'completed' ),
            'failed_payments'     => $this->count_whop_orders( 'failed' ),
            'active_subscriptions'=> $this->count_whop_subscriptions( 'active' ),
            'pending_syncs'       => $this->count_pending_syncs(),
            'failed_syncs'        => $this->count_failed_syncs(),
            'recent_webhooks'     => $this->get_recent_webhooks( 5 ),
        );
    }
}
```

#### 5.2 Dashboard View Template

**File:** `includes/admin/views/dashboard.php`

```php
<div class="wrap whop-admin-dashboard">
    <h1><?php _e( 'Whop Gateway Dashboard', 'whop-payment-gateway' ); ?></h1>
    
    <!-- Connection Status -->
    <div class="whop-status-card">
        <h2><?php _e( 'Connection Status', 'whop-payment-gateway' ); ?></h2>
        <div class="status-indicator <?php echo $this->is_connected() ? 'connected' : 'disconnected'; ?>">
            <?php echo $this->is_connected() 
                ? __( 'Connected', 'whop-payment-gateway' ) 
                : __( 'Disconnected', 'whop-payment-gateway' ); ?>
        </div>
    </div>
    
    <!-- Statistics Cards -->
    <div class="whop-stats-grid">
        <div class="stat-card">
            <h3><?php _e( 'Total Payments', 'whop-payment-gateway' ); ?></h3>
            <span class="stat-value"><?php echo esc_html( $stats['total_payments'] ); ?></span>
        </div>
        
        <div class="stat-card success">
            <h3><?php _e( 'Successful', 'whop-payment-gateway' ); ?></h3>
            <span class="stat-value"><?php echo esc_html( $stats['successful_payments'] ); ?></span>
        </div>
        
        <div class="stat-card error">
            <h3><?php _e( 'Failed', 'whop-payment-gateway' ); ?></h3>
            <span class="stat-value"><?php echo esc_html( $stats['failed_payments'] ); ?></span>
        </div>
        
        <div class="stat-card">
            <h3><?php _e( 'Active Subscriptions', 'whop-payment-gateway' ); ?></h3>
            <span class="stat-value"><?php echo esc_html( $stats['active_subscriptions'] ); ?></span>
        </div>
    </div>
    
    <!-- Sync Status -->
    <div class="whop-sync-status">
        <h2><?php _e( 'Sync Status', 'whop-payment-gateway' ); ?></h2>
        <table class="widefat">
            <thead>
                <tr>
                    <th><?php _e( 'Status', 'whop-payment-gateway' ); ?></th>
                    <th><?php _e( 'Count', 'whop-payment-gateway' ); ?></th>
                    <th><?php _e( 'Actions', 'whop-payment-gateway' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td><?php _e( 'Pending', 'whop-payment-gateway' ); ?></td>
                    <td><?php echo esc_html( $stats['pending_syncs'] ); ?></td>
                    <td>
                        <a href="<?php echo admin_url( 'admin.php?page=whop-gateway-queue&status=pending' ); ?>">
                            <?php _e( 'View', 'whop-payment-gateway' ); ?>
                        </a>
                    </td>
                </tr>
                <tr>
                    <td><?php _e( 'Failed', 'whop-payment-gateway' ); ?></td>
                    <td><?php echo esc_html( $stats['failed_syncs'] ); ?></td>
                    <td>
                        <a href="<?php echo admin_url( 'admin.php?page=whop-gateway-queue&status=failed' ); ?>">
                            <?php _e( 'View', 'whop-payment-gateway' ); ?>
                        </a>
                        <?php if ( $stats['failed_syncs'] > 0 ) : ?>
                        | <a href="<?php echo wp_nonce_url( admin_url( 'admin.php?page=whop-gateway&action=retry-failed' ), 'whop_retry_failed' ); ?>">
                            <?php _e( 'Retry All', 'whop-payment-gateway' ); ?>
                        </a>
                        <?php endif; ?>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
    
    <!-- Recent Webhooks -->
    <div class="whop-recent-webhooks">
        <h2><?php _e( 'Recent Webhooks', 'whop-payment-gateway' ); ?></h2>
        <table class="widefat">
            <thead>
                <tr>
                    <th><?php _e( 'Event', 'whop-payment-gateway' ); ?></th>
                    <th><?php _e( 'Status', 'whop-payment-gateway' ); ?></th>
                    <th><?php _e( 'Time', 'whop-payment-gateway' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $stats['recent_webhooks'] as $webhook ) : ?>
                <tr>
                    <td><?php echo esc_html( $webhook->event_type ); ?></td>
                    <td>
                        <span class="status-badge <?php echo esc_attr( $webhook->status ); ?>">
                            <?php echo esc_html( $webhook->status ); ?>
                        </span>
                    </td>
                    <td><?php echo esc_html( human_time_diff( strtotime( $webhook->created_at ) ) ); ?> ago</td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p>
            <a href="<?php echo admin_url( 'admin.php?page=whop-gateway-webhooks' ); ?>">
                <?php _e( 'View All Webhooks', 'whop-payment-gateway' ); ?> →
            </a>
        </p>
    </div>
</div>
```

#### 5.3 Webhook Logs Viewer

**File:** `includes/admin/views/webhook-logs.php`

```php
<div class="wrap whop-webhook-logs">
    <h1><?php _e( 'Webhook Logs', 'whop-payment-gateway' ); ?></h1>
    
    <!-- Filters -->
    <div class="tablenav top">
        <div class="alignleft actions">
            <select name="event_type" id="filter-event-type">
                <option value=""><?php _e( 'All Events', 'whop-payment-gateway' ); ?></option>
                <option value="payment.succeeded">payment.succeeded</option>
                <option value="payment.failed">payment.failed</option>
                <option value="membership.activated">membership.activated</option>
                <option value="membership.deactivated">membership.deactivated</option>
            </select>
            
            <select name="status" id="filter-status">
                <option value=""><?php _e( 'All Statuses', 'whop-payment-gateway' ); ?></option>
                <option value="processed">Processed</option>
                <option value="failed">Failed</option>
            </select>
            
            <input type="submit" class="button" value="<?php _e( 'Filter', 'whop-payment-gateway' ); ?>">
        </div>
    </div>
    
    <!-- Logs Table -->
    <table class="wp-list-table widefat fixed striped">
        <thead>
            <tr>
                <th scope="col" class="column-id"><?php _e( 'ID', 'whop-payment-gateway' ); ?></th>
                <th scope="col" class="column-event"><?php _e( 'Event', 'whop-payment-gateway' ); ?></th>
                <th scope="col" class="column-status"><?php _e( 'Status', 'whop-payment-gateway' ); ?></th>
                <th scope="col" class="column-order"><?php _e( 'Order', 'whop-payment-gateway' ); ?></th>
                <th scope="col" class="column-date"><?php _e( 'Date', 'whop-payment-gateway' ); ?></th>
                <th scope="col" class="column-actions"><?php _e( 'Actions', 'whop-payment-gateway' ); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ( $webhooks as $webhook ) : ?>
            <tr>
                <td><?php echo esc_html( $webhook->id ); ?></td>
                <td>
                    <code><?php echo esc_html( $webhook->event_type ); ?></code>
                </td>
                <td>
                    <span class="status-<?php echo esc_attr( $webhook->status ); ?>">
                        <?php echo esc_html( ucfirst( $webhook->status ) ); ?>
                    </span>
                </td>
                <td>
                    <?php if ( $webhook->order_id ) : ?>
                    <a href="<?php echo admin_url( 'post.php?post=' . $webhook->order_id . '&action=edit' ); ?>">
                        #<?php echo esc_html( $webhook->order_id ); ?>
                    </a>
                    <?php else : ?>
                    -
                    <?php endif; ?>
                </td>
                <td><?php echo esc_html( date_i18n( 'Y-m-d H:i:s', strtotime( $webhook->created_at ) ) ); ?></td>
                <td>
                    <a href="#" class="view-payload" data-id="<?php echo esc_attr( $webhook->id ); ?>">
                        <?php _e( 'View Payload', 'whop-payment-gateway' ); ?>
                    </a>
                    <?php if ( $webhook->status === 'failed' ) : ?>
                    | <a href="<?php echo wp_nonce_url( admin_url( 'admin.php?page=whop-gateway-webhooks&action=retry&id=' . $webhook->id ), 'whop_retry_webhook' ); ?>">
                        <?php _e( 'Retry', 'whop-payment-gateway' ); ?>
                    </a>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    
    <!-- Pagination -->
    <?php echo $this->render_pagination( $total, $per_page, $current_page ); ?>
</div>
```

#### 5.4 Order Sync Status Column

```php
/**
 * Add Whop sync status column to orders list.
 */
public function add_order_sync_column( $columns ) {
    $new_columns = array();
    
    foreach ( $columns as $key => $value ) {
        $new_columns[ $key ] = $value;
        
        if ( $key === 'order_status' ) {
            $new_columns['whop_sync'] = __( 'Whop Sync', 'whop-payment-gateway' );
        }
    }
    
    return $new_columns;
}

public function render_order_sync_column( $column, $order ) {
    if ( $column !== 'whop_sync' ) {
        return;
    }
    
    if ( $order->get_payment_method() !== 'whop' ) {
        echo '-';
        return;
    }
    
    $sync_status = $order->get_meta( '_whop_sync_status' );
    $payment_id  = $order->get_meta( '_whop_payment_id' );
    
    if ( empty( $sync_status ) ) {
        $sync_status = 'not_synced';
    }
    
    $status_labels = array(
        'synced'     => '<span class="whop-status synced">✓ Synced</span>',
        'pending'    => '<span class="whop-status pending">⏳ Pending</span>',
        'failed'     => '<span class="whop-status failed">✗ Failed</span>',
        'not_synced' => '<span class="whop-status not-synced">— Not Synced</span>',
    );
    
    echo $status_labels[ $sync_status ] ?? $status_labels['not_synced'];
    
    if ( $payment_id ) {
        echo '<br><small>' . esc_html( $payment_id ) . '</small>';
    }
}
```

---

### Week 10: Settings & Tools

#### 5.5 Connection Test Tool

```php
/**
 * AJAX handler for connection test.
 */
public function ajax_test_connection() {
    check_ajax_referer( 'whop_admin_nonce', 'nonce' );
    
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ) );
    }
    
    $api_client = new Whop_API_Client();
    $result     = $api_client->validate_credentials();
    
    if ( is_wp_error( $result ) ) {
        wp_send_json_error( array(
            'message' => $result->get_error_message(),
            'code'    => $result->get_error_code(),
        ));
    }
    
    try {
        $company = $api_client->get_company();
        
        wp_send_json_success( array(
            'message' => __( 'Connection successful!', 'whop-payment-gateway' ),
            'company' => array(
                'id'   => $company['id'],
                'name' => $company['title'],
            ),
        ));
        
    } catch ( Exception $e ) {
        wp_send_json_error( array(
            'message' => $e->getMessage(),
        ));
    }
}
```

#### 5.6 Manual Sync Triggers

```php
/**
 * Manual sync order to Whop.
 */
public function ajax_manual_sync_order() {
    check_ajax_referer( 'whop_admin_nonce', 'nonce' );
    
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( 'Unauthorized' );
    }
    
    $order_id = intval( $_POST['order_id'] );
    $order    = wc_get_order( $order_id );
    
    if ( ! $order ) {
        wp_send_json_error( 'Order not found' );
    }
    
    try {
        $order_sync = new Whop_Order_Sync();
        $result     = $order_sync->sync_order_to_whop( $order_id );
        
        wp_send_json_success( array(
            'message'    => __( 'Order synced successfully', 'whop-payment-gateway' ),
            'payment_id' => $result['payment_id'],
        ));
        
    } catch ( Exception $e ) {
        wp_send_json_error( array(
            'message' => $e->getMessage(),
        ));
    }
}

/**
 * Bulk sync orders.
 */
public function bulk_sync_orders( $order_ids ) {
    $results = array(
        'success' => 0,
        'failed'  => 0,
        'errors'  => array(),
    );
    
    $order_sync = new Whop_Order_Sync();
    
    foreach ( $order_ids as $order_id ) {
        try {
            $order_sync->sync_order_to_whop( $order_id );
            $results['success']++;
        } catch ( Exception $e ) {
            $results['failed']++;
            $results['errors'][ $order_id ] = $e->getMessage();
        }
    }
    
    return $results;
}
```

#### 5.7 Settings Page

**File:** `includes/admin/views/settings.php`

```php
<div class="wrap whop-settings">
    <h1><?php _e( 'Whop Gateway Settings', 'whop-payment-gateway' ); ?></h1>
    
    <form method="post" action="">
        <?php wp_nonce_field( 'whop_save_settings', 'whop_settings_nonce' ); ?>
        
        <h2><?php _e( 'API Configuration', 'whop-payment-gateway' ); ?></h2>
        <table class="form-table">
            <tr>
                <th scope="row">
                    <label for="whop_api_key"><?php _e( 'API Key', 'whop-payment-gateway' ); ?></label>
                </th>
                <td>
                    <input type="password" 
                           id="whop_api_key" 
                           name="whop_api_key" 
                           value="<?php echo esc_attr( $settings['api_key'] ); ?>" 
                           class="regular-text">
                    <p class="description">
                        <?php _e( 'Your Whop API key. Find this in your Whop dashboard.', 'whop-payment-gateway' ); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="whop_company_id"><?php _e( 'Company ID', 'whop-payment-gateway' ); ?></label>
                </th>
                <td>
                    <input type="text" 
                           id="whop_company_id" 
                           name="whop_company_id" 
                           value="<?php echo esc_attr( $settings['company_id'] ); ?>" 
                           class="regular-text">
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="whop_webhook_secret"><?php _e( 'Webhook Secret', 'whop-payment-gateway' ); ?></label>
                </th>
                <td>
                    <input type="password" 
                           id="whop_webhook_secret" 
                           name="whop_webhook_secret" 
                           value="<?php echo esc_attr( $settings['webhook_secret'] ); ?>" 
                           class="regular-text">
                </td>
            </tr>
        </table>
        
        <h2><?php _e( 'Sync Settings', 'whop-payment-gateway' ); ?></h2>
        <table class="form-table">
            <tr>
                <th scope="row"><?php _e( 'Auto Sync', 'whop-payment-gateway' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" 
                               name="whop_auto_sync" 
                               value="yes" 
                               <?php checked( $settings['auto_sync'], 'yes' ); ?>>
                        <?php _e( 'Automatically sync orders and subscriptions', 'whop-payment-gateway' ); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="whop_retry_attempts"><?php _e( 'Max Retry Attempts', 'whop-payment-gateway' ); ?></label>
                </th>
                <td>
                    <input type="number" 
                           id="whop_retry_attempts" 
                           name="whop_retry_attempts" 
                           value="<?php echo esc_attr( $settings['retry_attempts'] ); ?>" 
                           min="1" 
                           max="10" 
                           class="small-text">
                </td>
            </tr>
        </table>
        
        <h2><?php _e( 'Debug Settings', 'whop-payment-gateway' ); ?></h2>
        <table class="form-table">
            <tr>
                <th scope="row"><?php _e( 'Debug Mode', 'whop-payment-gateway' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" 
                               name="whop_debug_mode" 
                               value="yes" 
                               <?php checked( $settings['debug_mode'], 'yes' ); ?>>
                        <?php _e( 'Enable debug logging', 'whop-payment-gateway' ); ?>
                    </label>
                    <p class="description">
                        <?php _e( 'Logs will be written to WooCommerce > Status > Logs', 'whop-payment-gateway' ); ?>
                    </p>
                </td>
            </tr>
        </table>
        
        <?php submit_button( __( 'Save Settings', 'whop-payment-gateway' ) ); ?>
    </form>
    
    <!-- Connection Test -->
    <hr>
    <h2><?php _e( 'Connection Test', 'whop-payment-gateway' ); ?></h2>
    <p>
        <button type="button" id="whop-test-connection" class="button button-secondary">
            <?php _e( 'Test Connection', 'whop-payment-gateway' ); ?>
        </button>
        <span id="whop-connection-result"></span>
    </p>
    
    <!-- Webhook URL -->
    <hr>
    <h2><?php _e( 'Webhook Configuration', 'whop-payment-gateway' ); ?></h2>
    <p>
        <?php _e( 'Add this URL to your Whop webhook settings:', 'whop-payment-gateway' ); ?>
    </p>
    <code><?php echo esc_url( home_url( '/wc-api/whop_webhook/' ) ); ?></code>
</div>
```

---

## API Reference

### Whop API Endpoints Used

| Endpoint | Method | Description |
|----------|--------|-------------|
| `/company` | GET | Get company information |
| `/checkout_sessions` | POST | Create checkout session |
| `/payments` | POST | Create payment |
| `/payments/{id}` | GET | Get payment details |
| `/payments/{id}/refund` | POST | Refund payment |
| `/memberships` | POST | Create membership |
| `/memberships/{id}` | GET | Get membership |
| `/memberships/{id}` | PATCH | Update membership |
| `/memberships/{id}/cancel` | POST | Cancel membership |
| `/users` | POST | Create user |
| `/users/{id}` | GET | Get user |
| `/webhooks` | POST | Register webhook |

### Error Codes

| Code | Description | Resolution |
|------|-------------|------------|
| 400 | Bad Request | Check request payload |
| 401 | Unauthorized | Verify API key |
| 403 | Forbidden | Check permissions |
| 404 | Not Found | Verify resource ID |
| 429 | Rate Limited | Implement backoff |
| 500 | Server Error | Retry later |

---

## Testing Guidelines

### Unit Tests

```bash
# Run all tests
./vendor/bin/phpunit

# Run specific test suite
./vendor/bin/phpunit --testsuite=api

# Run with coverage
./vendor/bin/phpunit --coverage-html=coverage
```

### Test Scenarios

1. **Payment Processing**
   - Successful checkout
   - Failed payment handling
   - Webhook signature verification
   
2. **Subscription Lifecycle**
   - Create subscription
   - Pause/Resume
   - Cancel
   - Renewal payment

3. **Error Handling**
   - API timeout
   - Invalid credentials
   - Queue retry logic

---

## Troubleshooting

### Common Issues

| Issue | Cause | Solution |
|-------|-------|----------|
| Gateway not appearing | Class name mismatch | Verify `add_gateway()` returns correct class |
| 401 Error | Invalid API key | Regenerate API key in Whop dashboard |
| Webhooks not received | URL not registered | Add webhook URL in Whop settings |
| Sync failures | API timeout | Check retry queue, increase timeout |
| Subscription not syncing | Missing product mapping | Configure `_whop_product_id` on WC product |

### Debug Logging

Enable debug mode in settings to log:
- API requests/responses
- Webhook events
- Sync operations
- Error details

Logs location: **WooCommerce > Status > Logs > whop-payment-gateway**

---

## Version History

| Version | Date | Changes |
|---------|------|---------|
| 1.0.0 | 2026-02-12 | Initial release |

---

*This documentation covers Phase 2 through Phase 5 implementation. For Phase 1 (Foundation) and Phase 6 (Testing & Optimization), refer to the main Technical Documentation.*
