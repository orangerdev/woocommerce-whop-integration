# 📘 Technical Documentation: Whop WooCommerce Payment Gateway Plugin

**Project Name:** Whop WooCommerce Payment Gateway  
**Version:** 1.0.0  
**Date:** 20 January 2026  
**Author:** Hypestacks Development Team

---

## 📑 Table of Contents

1. [Executive Summary](#executive-summary)
2. [System Requirements](#system-requirements)
3. [Architecture Overview](#architecture-overview)
4. [Data Flow](#data-flow)
5. [Core Components](#core-components)
6. [API Integration](#api-integration)
7. [Database Schema](#database-schema)
8. [WooCommerce Integration Points](#woocommerce-integration-points)
9. [Security Considerations](#security-considerations)
10. [Error Handling & Logging](#error-handling--logging)
11. [Implementation Roadmap](#implementation-roadmap)
12. [Testing Strategy](#testing-strategy)
13. [Deployment Plan](#deployment-plan)
14. [Maintenance & Support](#maintenance--support)

---

## 1. Executive Summary

### 1.1 Purpose
Develop a WooCommerce payment gateway plugin that integrates Whop as a payment processor with one-way synchronization from WooCommerce to Whop, including full subscription and membership management.

### 1.2 Key Objectives
- ✅ Process payments through Whop API
- ✅ Sync WooCommerce orders to Whop payments
- ✅ Sync WooCommerce subscriptions to Whop memberships
- ✅ Handle subscription lifecycle (create, update, pause, cancel, renew)
- ✅ Receive and process Whop webhooks for payment status updates
- ✅ Ensure data consistency between WooCommerce and Whop

### 1.3 Integration Direction
**One-Way Sync:** WooCommerce → Whop
- WooCommerce is the source of truth for products and orders
- Whop handles payment processing and membership tracking
- Webhook events from Whop update WooCommerce order/subscription status

---

## 2. System Requirements

### 2.1 Minimum Requirements
| Component | Version | Reason |
|-----------|---------|--------|
| WordPress | 6.9+ | Latest security features and block editor |
| PHP | 8.1+ | Modern PHP features, type declarations, enums |
| WooCommerce | 10.4.x | Latest payment gateway APIs |
| WooCommerce Subscriptions | 6.0+ | Required for subscription management |
| MySQL | 5.7+ / MariaDB 10.3+ | JSON column support |
| HTTPS | Required | API communication security |

### 2.2 PHP Extensions Required
- `curl` - HTTP requests
- `json` - JSON parsing
- `openssl` - Webhook signature verification
- `mbstring` - String handling

### 2.3 WooCommerce Dependencies
- WooCommerce core
- WooCommerce Subscriptions plugin
- WooCommerce REST API enabled

---

## 3. Architecture Overview

### 3.1 High-Level Architecture

```
┌─────────────────────────────────────────────────────────────────┐
│                         WordPress/WooCommerce                    │
│                                                                   │
│  ┌──────────────┐  ┌──────────────┐  ┌──────────────┐          │
│  │   Products   │  │    Orders    │  │Subscriptions │          │
│  └──────┬───────┘  └──────┬───────┘  └──────┬───────┘          │
│         │                  │                  │                   │
│         └──────────────────┼──────────────────┘                  │
│                            │                                      │
│  ┌─────────────────────────▼────────────────────────────────┐   │
│  │         Whop Payment Gateway Plugin                       │   │
│  │                                                            │   │
│  │  ┌──────────────┐  ┌──────────────┐  ┌──────────────┐   │   │
│  │  │ API Client   │  │  Webhook     │  │  Sync        │   │   │
│  │  │              │  │  Handler     │  │  Manager     │   │   │
│  │  └──────┬───────┘  └──────┬───────┘  └──────┬───────┘   │   │
│  │         │                  │                  │            │   │
│  │         └──────────────────┼──────────────────┘            │   │
│  │                            │                                │   │
│  │  ┌─────────────────────────▼────────────────────────────┐ │   │
│  │  │         Database Layer (wp_options, custom tables)   │ │   │
│  │  └──────────────────────────────────────────────────────┘ │   │
│  └────────────────────────────┬───────────────────────────────┘   │
│                                │                                   │
└────────────────────────────────┼───────────────────────────────────┘
                                 │
                                 │ HTTPS/REST API
                                 │
                    ┌────────────▼────────────┐
                    │                         │
                    │      Whop Platform      │
                    │                         │
                    │  • Payment Processing   │
                    │  • Membership Mgmt      │
                    │  • Webhook Events       │
                    │                         │
                    └─────────────────────────┘
```

### 3.2 Plugin Structure

```
whop-payment-gateway/
├── whop-payment-gateway.php              # Main plugin file
├── composer.json                          # Dependencies (optional)
├── README.md
├── CHANGELOG.md
├── LICENSE.txt
│
├── includes/
│   ├── class-whop-gateway.php            # Main gateway class
│   ├── class-whop-api-client.php         # API communication
│   ├── class-whop-webhook-handler.php    # Webhook processor
│   ├── class-whop-subscription-sync.php  # Subscription sync
│   ├── class-whop-order-sync.php         # Order sync
│   ├── class-whop-logger.php             # Custom logger
│   ├── class-whop-settings.php           # Settings management
│   └── class-whop-installer.php          # Installation/activation
│
├── admin/
│   ├── class-whop-admin.php              # Admin interface
│   ├── class-whop-admin-notices.php      # Admin notifications
│   ├── views/
│   │   ├── settings-page.php             # Settings UI
│   │   ├── sync-dashboard.php            # Sync status dashboard
│   │   └── webhook-logs.php              # Webhook log viewer
│   └── assets/
│       ├── css/
│       │   └── admin-style.css
│       └── js/
│           └── admin-script.js
│
├── frontend/
│   └── class-whop-frontend.php           # Frontend display
│
├── templates/
│   ├── checkout/
│   │   └── payment-fields.php            # Payment form fields
│   └── emails/
│       └── payment-instructions.php      # Email templates
│
├── languages/
│   └── whop-payment-gateway.pot          # Translation template
│
└── tests/
    ├── bootstrap.php
    ├── test-api-client.php
    └── test-webhook-handler.php
```

---

## 4. Data Flow

### 4.1 Payment Processing Flow

```
┌──────────────┐
│   Customer   │
└──────┬───────┘
       │
       │ 1. Checkout
       ▼
┌──────────────────────────────┐
│   WooCommerce Checkout       │
│   (Select Whop Gateway)      │
└──────┬───────────────────────┘
       │
       │ 2. Place Order
       ▼
┌──────────────────────────────┐
│  process_payment()           │
│  - Create pending order      │
│  - Get customer data         │
└──────┬───────────────────────┘
       │
       │ 3. API Call
       ▼
┌──────────────────────────────┐
│  Whop API: POST /payments    │
│  {                           │
│    member_id: xxx,           │
│    plan: {...},              │
│    amount: xxx               │
│  }                           │
└──────┬───────────────────────┘
       │
       │ 4. Response
       ▼
┌──────────────────────────────┐
│  Payment Created             │
│  - payment_id: pay_xxx       │
│  - status: pending           │
└──────┬───────────────────────┘
       │
       │ 5. Save metadata
       ▼
┌──────────────────────────────┐
│  WC Order                    │
│  - _whop_payment_id          │
│  - status: pending           │
└──────┬───────────────────────┘
       │
       │ 6. Redirect
       ▼
┌──────────────────────────────┐
│  Whop Payment Page           │
│  (Customer completes)        │
└──────┬───────────────────────┘
       │
       │ 7. Webhook Event
       ▼
┌──────────────────────────────┐
│  payment.succeeded webhook   │
└──────┬───────────────────────┘
       │
       │ 8. Process webhook
       ▼
┌──────────────────────────────┐
│  Update WC Order             │
│  - status: completed         │
│  - payment complete          │
└──────┬───────────────────────┘
       │
       │ 9. Send email
       ▼
┌──────────────────────────────┐
│  Customer Notification       │
└──────────────────────────────┘
```

### 4.2 Subscription Lifecycle Flow

```
┌─────────────────────────────────────────────────────────────┐
│                    SUBSCRIPTION CREATION                      │
└─────────────────────────────────────────────────────────────┘

WooCommerce Event: woocommerce_checkout_subscription_created
       │
       ▼
Create Whop Membership via API: POST /memberships
{
  user_id: "user_xxx",
  product_id: "prod_xxx",
  plan_id: "plan_xxx",
  status: "active"
}
       │
       ▼
Save Mapping: _whop_membership_id = "mem_xxx"


┌─────────────────────────────────────────────────────────────┐
│                    SUBSCRIPTION RENEWAL                       │
└─────────────────────────────────────────────────────────────┘

WooCommerce Event: woocommerce_scheduled_subscription_payment
       │
       ▼
Create Whop Payment via API: POST /payments
{
  member_id: "mem_xxx",
  plan_id: "plan_xxx",
  amount: xxx
}
       │
       ▼
Webhook: payment.succeeded
       │
       ▼
Update WC Subscription: status = active


┌─────────────────────────────────────────────────────────────┐
│                    SUBSCRIPTION CANCELLATION                  │
└─────────────────────────────────────────────────────────────┘

WooCommerce Event: woocommerce_subscription_status_cancelled
       │
       ▼
Update Whop Membership via API: PATCH /memberships/{id}
{
  status: "cancelled",
  cancel_at_period_end: true
}
       │
       ▼
Webhook: membership.deactivated
       │
       ▼
Confirm WC Subscription: status = cancelled
```

---

## 5. Core Components

### 5.1 Whop_Gateway Class

**Purpose:** Main payment gateway class extending WC_Payment_Gateway

**Key Methods:**
```php
class Whop_Gateway extends WC_Payment_Gateway {
    // Initialization
    public function __construct()
    
    // Form fields for admin settings
    public function init_form_fields()
    
    // Process payment
    public function process_payment( $order_id )
    
    // Process refund
    public function process_refund( $order_id, $amount, $reason )
    
    // Webhook endpoint
    public function webhook_handler()
    
    // Validate API credentials
    public function validate_api_credentials()
}
```

### 5.2 Whop_API_Client Class

**Purpose:** Handle all API communications with Whop

**Key Methods:**
```php
class Whop_API_Client {
    private $api_key;
    private $base_url = 'https://api.whop.com/v1';
    
    // HTTP request wrapper
    private function request( $endpoint, $method, $body = null )
    
    // Payments
    public function create_payment( $data )
    public function get_payment( $payment_id )
    public function refund_payment( $payment_id, $amount, $reason )
    
    // Memberships
    public function create_membership( $data )
    public function get_membership( $membership_id )
    public function update_membership( $membership_id, $data )
    public function cancel_membership( $membership_id, $cancel_at_period_end )
    public function pause_membership( $membership_id )
    public function resume_membership( $membership_id )
    
    // Users
    public function get_or_create_user( $email, $name )
    
    // Products (minimal)
    public function get_product( $product_id )
    
    // Plans
    public function create_plan( $data )
    
    // Webhooks
    public function register_webhook( $url, $events )
    public function verify_webhook_signature( $payload, $signature, $secret )
}
```

### 5.3 Whop_Webhook_Handler Class

**Purpose:** Process incoming webhooks from Whop

**Key Methods:**
```php
class Whop_Webhook_Handler {
    // Main webhook processor
    public function process_webhook( $payload )
    
    // Event handlers
    private function handle_payment_succeeded( $event )
    private function handle_payment_failed( $event )
    private function handle_payment_pending( $event )
    
    private function handle_membership_activated( $event )
    private function handle_membership_deactivated( $event )
    
    private function handle_refund_created( $event )
    private function handle_refund_updated( $event )
    
    // Helper methods
    private function find_order_by_whop_payment_id( $payment_id )
    private function find_subscription_by_whop_membership_id( $membership_id )
    
    // Logging
    private function log_webhook_event( $event, $status, $message )
}
```

### 5.4 Whop_Subscription_Sync Class

**Purpose:** Synchronize WooCommerce subscriptions with Whop memberships

**Key Methods:**
```php
class Whop_Subscription_Sync {
    // Create Whop membership when WC subscription created
    public function sync_subscription_created( $subscription )
    
    // Update Whop membership on status change
    public function sync_subscription_status_changed( $subscription, $new_status, $old_status )
    
    // Sync renewal payment
    public function sync_renewal_payment( $renewal_order, $subscription )
    
    // Handle subscription cancellation
    public function sync_subscription_cancelled( $subscription )
    
    // Handle subscription pause
    public function sync_subscription_paused( $subscription )
    
    // Handle subscription reactivation
    public function sync_subscription_reactivated( $subscription )
    
    // Handle subscription expiration
    public function sync_subscription_expired( $subscription )
    
    // Mapping helpers
    private function get_whop_membership_id( $subscription_id )
    private function save_whop_membership_id( $subscription_id, $membership_id )
}
```

### 5.5 Whop_Order_Sync Class

**Purpose:** Synchronize WooCommerce orders with Whop payments

**Key Methods:**
```php
class Whop_Order_Sync {
    // Sync order to Whop
    public function sync_order_to_whop( $order_id )
    
    // Create Whop payment
    private function create_whop_payment( $order )
    
    // Get or create Whop user
    private function ensure_whop_user_exists( $order )
    
    // Mapping helpers
    private function get_whop_payment_id( $order_id )
    private function save_whop_payment_id( $order_id, $payment_id )
    
    // Data transformation
    private function transform_order_to_payment_data( $order )
}
```

---

## 6. API Integration

### 6.1 Whop API Endpoints Used

#### 6.1.1 Payments API

**Create Payment**
```
POST /v1/payments
Headers:
  Authorization: Bearer {api_key}
  Content-Type: application/json

Body:
{
  "company_id": "biz_xxx",
  "member_id": "mber_xxx",
  "payment_method_id": "pmt_xxx",
  "plan": {
    "currency": "usd",
    "amount": 2999,
    "billing_period": 1,
    "billing_period_unit": "month",
    "plan_type": "renewable"
  }
}

Response: 200 OK
{
  "id": "pay_xxx",
  "status": "pending",
  "amount": 2999,
  "currency": "usd",
  "created_at": "2026-01-20T10:00:00Z"
}
```

**Get Payment**
```
GET /v1/payments/{payment_id}
Response: Payment object
```

**Create Refund**
```
POST /v1/payments/{payment_id}/refund
Body:
{
  "amount": 2999,
  "reason": "Customer request"
}
```

#### 6.1.2 Memberships API

**Create Membership**
```
POST /v1/memberships
Body:
{
  "user_id": "user_xxx",
  "product_id": "prod_xxx",
  "plan_id": "plan_xxx",
  "status": "active"
}

Response: 200 OK
{
  "id": "mem_xxx",
  "status": "active",
  "user": {...},
  "product": {...},
  "created_at": "2026-01-20T10:00:00Z"
}
```

**Update Membership**
```
PATCH /v1/memberships/{membership_id}
Body:
{
  "status": "paused"
}
```

**Cancel Membership**
```
POST /v1/memberships/{membership_id}/cancel
Body:
{
  "cancel_at_period_end": true,
  "reason": "User requested cancellation"
}
```

#### 6.1.3 Users API

**Get User**
```
GET /v1/users/{user_id}
```

**Check User Access**
```
POST /v1/users/check-access
Body:
{
  "email": "customer@example.com",
  "product_id": "prod_xxx"
}
```

#### 6.1.4 Webhooks API

**Register Webhook**
```
POST /v1/webhooks
Body:
{
  "url": "https://yoursite.com/wc-api/whop_webhook",
  "events": [
    "payment.succeeded",
    "payment.failed",
    "membership.activated",
    "membership.deactivated",
    "refund.created"
  ]
}

Response: 200 OK
{
  "id": "hook_xxx",
  "url": "https://yoursite.com/wc-api/whop_webhook",
  "secret": "whsec_xxx",
  "events": [...]
}
```

### 6.2 API Request/Response Handling

**Request Structure:**
```php
private function request( $endpoint, $method = 'GET', $body = null ) {
    $url = $this->base_url . $endpoint;
    
    $args = array(
        'method'  => $method,
        'headers' => array(
            'Authorization' => 'Bearer ' . $this->api_key,
            'Content-Type'  => 'application/json',
            'User-Agent'    => 'WooCommerce-Whop-Gateway/1.0.0',
        ),
        'timeout' => 30,
    );
    
    if ( $body ) {
        $args['body'] = wp_json_encode( $body );
    }
    
    $response = wp_remote_request( $url, $args );
    
    if ( is_wp_error( $response ) ) {
        throw new Exception( $response->get_error_message() );
    }
    
    $status_code = wp_remote_retrieve_response_code( $response );
    $body        = wp_remote_retrieve_body( $response );
    $data        = json_decode( $body, true );
    
    if ( $status_code >= 400 ) {
        throw new Exception( 
            sprintf( 
                'API Error: %s (Status: %d)', 
                $data['message'] ?? 'Unknown error', 
                $status_code 
            ) 
        );
    }
    
    return $data;
}
```

**Error Handling:**
```php
try {
    $payment = $api_client->create_payment( $data );
} catch ( Exception $e ) {
    $this->logger->error( 'Payment creation failed', array(
        'error'    => $e->getMessage(),
        'order_id' => $order_id,
        'data'     => $data,
    ) );
    
    throw new Exception( 
        __( 'Payment processing failed. Please try again.', 'whop-payment-gateway' ) 
    );
}
```

---

## 7. Database Schema

### 7.1 Custom Tables

#### 7.1.1 Webhook Logs Table

```sql
CREATE TABLE {$wpdb->prefix}whop_webhook_logs (
    id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id VARCHAR(100) NOT NULL,
    event_type VARCHAR(100) NOT NULL,
    payload LONGTEXT NOT NULL,
    signature VARCHAR(255) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    response_code INT(3) NULL,
    response_message TEXT NULL,
    order_id BIGINT(20) UNSIGNED NULL,
    subscription_id BIGINT(20) UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at DATETIME NULL,
    PRIMARY KEY  (id),
    KEY event_id (event_id),
    KEY event_type (event_type),
    KEY status (status),
    KEY order_id (order_id),
    KEY subscription_id (subscription_id),
    KEY created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

#### 7.1.2 Sync Queue Table

```sql
CREATE TABLE {$wpdb->prefix}whop_sync_queue (
    id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    entity_type VARCHAR(50) NOT NULL, -- 'order', 'subscription', 'refund'
    entity_id BIGINT(20) UNSIGNED NOT NULL,
    action VARCHAR(50) NOT NULL, -- 'create', 'update', 'cancel'
    payload LONGTEXT NOT NULL,
    attempts INT(3) NOT NULL DEFAULT 0,
    max_attempts INT(3) NOT NULL DEFAULT 3,
    status VARCHAR(20) NOT NULL DEFAULT 'pending', -- 'pending', 'processing', 'completed', 'failed'
    error_message TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    next_retry_at DATETIME NULL,
    completed_at DATETIME NULL,
    PRIMARY KEY  (id),
    KEY entity_type (entity_type),
    KEY entity_id (entity_id),
    KEY status (status),
    KEY next_retry_at (next_retry_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 7.2 Order Meta Keys

```php
// Store Whop payment ID
update_post_meta( $order_id, '_whop_payment_id', 'pay_xxx' );

// Store Whop user/member ID
update_post_meta( $order_id, '_whop_member_id', 'mber_xxx' );

// Store payment status from Whop
update_post_meta( $order_id, '_whop_payment_status', 'succeeded' );

// Store sync status
update_post_meta( $order_id, '_whop_sync_status', 'synced' ); // 'pending', 'synced', 'failed'

// Store last sync time
update_post_meta( $order_id, '_whop_last_sync', time() );

// Store error message if sync failed
update_post_meta( $order_id, '_whop_sync_error', 'Error message' );
```

### 7.3 Subscription Meta Keys

```php
// Store Whop membership ID
update_post_meta( $subscription_id, '_whop_membership_id', 'mem_xxx' );

// Store Whop product ID
update_post_meta( $subscription_id, '_whop_product_id', 'prod_xxx' );

// Store Whop plan ID
update_post_meta( $subscription_id, '_whop_plan_id', 'plan_xxx' );

// Store sync status
update_post_meta( $subscription_id, '_whop_sync_status', 'synced' );

// Store last sync time
update_post_meta( $subscription_id, '_whop_last_sync', time() );
```

### 7.4 Plugin Options

```php
// API Credentials
update_option( 'whop_api_key', 'sk_xxx' );
update_option( 'whop_webhook_secret', 'whsec_xxx' );
update_option( 'whop_company_id', 'biz_xxx' );

// Plugin Settings
update_option( 'whop_test_mode', 'yes' );
update_option( 'whop_debug_mode', 'yes' );
update_option( 'whop_auto_sync', 'yes' );

// Webhook Configuration
update_option( 'whop_webhook_id', 'hook_xxx' );
update_option( 'whop_webhook_url', 'https://site.com/wc-api/whop_webhook' );

// Sync Settings
update_option( 'whop_sync_interval', 5 ); // minutes
update_option( 'whop_retry_attempts', 3 );
update_option( 'whop_retry_delay', 300 ); // seconds
```

---

## 8. WooCommerce Integration Points

### 8.1 Payment Gateway Hooks

```php
// Register payment gateway
add_filter( 'woocommerce_payment_gateways', 'add_whop_gateway' );

// Process payment
add_action( 'woocommerce_api_whop_webhook', array( $this, 'webhook_handler' ) );

// Order status changes
add_action( 'woocommerce_order_status_completed', 'whop_order_completed' );
add_action( 'woocommerce_order_status_refunded', 'whop_order_refunded' );
add_action( 'woocommerce_order_status_cancelled', 'whop_order_cancelled' );
```

### 8.2 Subscription Hooks

```php
// Subscription created
add_action( 'woocommerce_checkout_subscription_created', 'whop_subscription_created', 10, 3 );

// Subscription status changes
add_action( 'woocommerce_subscription_status_active', 'whop_subscription_activated' );
add_action( 'woocommerce_subscription_status_on-hold', 'whop_subscription_paused' );
add_action( 'woocommerce_subscription_status_cancelled', 'whop_subscription_cancelled' );
add_action( 'woocommerce_subscription_status_expired', 'whop_subscription_expired' );
add_action( 'woocommerce_subscription_status_pending-cancel', 'whop_subscription_pending_cancel' );

// Renewal payment
add_action( 'woocommerce_scheduled_subscription_payment', 'whop_process_renewal_payment', 10, 2 );
add_action( 'woocommerce_subscription_renewal_payment_complete', 'whop_renewal_payment_complete', 10, 2 );

// Subscription updates
add_action( 'woocommerce_subscription_date_updated', 'whop_subscription_date_updated', 10, 3 );
add_action( 'woocommerce_subscription_item_switched', 'whop_subscription_switched', 10, 4 );
```

### 8.3 Order Hooks

```php
// Order created
add_action( 'woocommerce_new_order', 'whop_new_order_created' );

// Order payment completed
add_action( 'woocommerce_payment_complete', 'whop_payment_completed' );

// Refund created
add_action( 'woocommerce_order_refunded', 'whop_order_refunded', 10, 2 );
```

### 8.4 Checkout Hooks

```php
// Add custom checkout fields if needed
add_action( 'woocommerce_after_checkout_billing_form', 'whop_checkout_fields' );

// Validate checkout fields
add_action( 'woocommerce_after_checkout_validation', 'whop_validate_checkout', 10, 2 );
```

---

## 9. Security Considerations

### 9.1 API Key Security

```php
// Store API key securely
define( 'WHOP_API_KEY_SALT', 'random-salt-string' );

class Whop_Security {
    public static function encrypt_api_key( $api_key ) {
        return base64_encode( 
            openssl_encrypt( 
                $api_key, 
                'AES-256-CBC', 
                WHOP_API_KEY_SALT, 
                0, 
                substr( WHOP_API_KEY_SALT, 0, 16 ) 
            ) 
        );
    }
    
    public static function decrypt_api_key( $encrypted_key ) {
        return openssl_decrypt( 
            base64_decode( $encrypted_key ), 
            'AES-256-CBC', 
            WHOP_API_KEY_SALT, 
            0, 
            substr( WHOP_API_KEY_SALT, 0, 16 ) 
        );
    }
}
```

### 9.2 Webhook Signature Verification

```php
public function verify_webhook_signature( $payload, $signature, $secret ) {
    $computed_signature = hash_hmac( 'sha256', $payload, $secret );
    
    if ( ! hash_equals( $computed_signature, $signature ) ) {
        throw new Exception( 'Invalid webhook signature' );
    }
    
    return true;
}
```

### 9.3 Input Sanitization

```php
// Sanitize all user inputs
$api_key = sanitize_text_field( $_POST['whop_api_key'] );
$company_id = sanitize_text_field( $_POST['whop_company_id'] );

// Validate nonces
if ( ! wp_verify_nonce( $_POST['_wpnonce'], 'whop_save_settings' ) ) {
    wp_die( 'Security check failed' );
}

// Check capabilities
if ( ! current_user_can( 'manage_woocommerce' ) ) {
    wp_die( 'Unauthorized access' );
}
```

### 9.4 Rate Limiting

```php
class Whop_Rate_Limiter {
    public function check_rate_limit( $key, $limit = 60, $period = 60 ) {
        $transient_key = 'whop_rate_limit_' . md5( $key );
        $count = get_transient( $transient_key );
        
        if ( false === $count ) {
            set_transient( $transient_key, 1, $period );
            return true;
        }
        
        if ( $count >= $limit ) {
            return false;
        }
        
        set_transient( $transient_key, $count + 1, $period );
        return true;
    }
}
```

### 9.5 HTTPS Enforcement

```php
if ( ! is_ssl() && ! $this->test_mode ) {
    $this->enabled = false;
    add_action( 'admin_notices', function() {
        echo '<div class="error"><p>';
        echo __( 'Whop Payment Gateway requires HTTPS to be enabled.', 'whop-payment-gateway' );
        echo '</p></div>';
    });
}
```

---

## 10. Error Handling & Logging

### 10.1 Logger Class

```php
class Whop_Logger {
    private $logger;
    
    public function __construct() {
        $this->logger = wc_get_logger();
    }
    
    public function info( $message, $context = array() ) {
        $this->logger->info( $message, array_merge( 
            array( 'source' => 'whop-payment-gateway' ), 
            $context 
        ));
    }
    
    public function error( $message, $context = array() ) {
        $this->logger->error( $message, array_merge( 
            array( 'source' => 'whop-payment-gateway' ), 
            $context 
        ));
    }
    
    public function debug( $message, $context = array() ) {
        if ( $this->is_debug_mode() ) {
            $this->logger->debug( $message, array_merge( 
                array( 'source' => 'whop-payment-gateway' ), 
                $context 
            ));
        }
    }
    
    private function is_debug_mode() {
        return 'yes' === get_option( 'whop_debug_mode' );
    }
}
```

### 10.2 Error Messages

```php
class Whop_Error_Messages {
    const API_CONNECTION_ERROR = 'Failed to connect to Whop API. Please check your internet connection.';
    const API_AUTH_ERROR = 'Invalid API credentials. Please check your API key.';
    const PAYMENT_CREATION_ERROR = 'Failed to create payment. Please try again.';
    const MEMBERSHIP_SYNC_ERROR = 'Failed to sync membership. Will retry automatically.';
    const WEBHOOK_VERIFICATION_ERROR = 'Webhook verification failed. Invalid signature.';
    
    public static function get_user_friendly_message( $error_code ) {
        $messages = array(
            'invalid_api_key' => __( 'Invalid API key. Please contact support.', 'whop-payment-gateway' ),
            'payment_failed' => __( 'Payment processing failed. Please try another payment method.', 'whop-payment-gateway' ),
            'network_error' => __( 'Network error. Please try again later.', 'whop-payment-gateway' ),
        );
        
        return $messages[ $error_code ] ?? __( 'An error occurred. Please contact support.', 'whop-payment-gateway' );
    }
}
```

### 10.3 Retry Logic

```php
class Whop_Retry_Handler {
    public function execute_with_retry( callable $callback, $max_attempts = 3, $delay = 5 ) {
        $attempt = 0;
        $last_exception = null;
        
        while ( $attempt < $max_attempts ) {
            try {
                return $callback();
            } catch ( Exception $e ) {
                $attempt++;
                $last_exception = $e;
                
                if ( $attempt < $max_attempts ) {
                    sleep( $delay * $attempt ); // Exponential backoff
                    continue;
                }
            }
        }
        
        throw $last_exception;
    }
}
```

---

## 11. Implementation Roadmap

### Phase 1: Foundation (Weeks 1-2)

#### Week 1: Core Setup
- [ ] Plugin structure and boilerplate
- [ ] Main plugin file with proper headers
- [ ] Admin settings page UI
- [ ] API client class skeleton
- [ ] Database tables creation
- [ ] Installation/activation hooks
- [ ] Basic logger implementation

**Deliverables:**
- Plugin can be activated
- Settings page accessible
- Database tables created

#### Week 2: API Integration
- [ ] Implement API client methods
- [ ] API authentication
- [ ] Error handling for API calls
- [ ] Unit tests for API client
- [ ] API credential validation
- [ ] Test mode implementation

**Deliverables:**
- API client fully functional
- Can connect to Whop API
- Test coverage >80%

---

### Phase 2: Payment Processing (Weeks 3-4)

#### Week 3: Basic Payment Flow
- [ ] Payment gateway class implementation
- [ ] process_payment() method
- [ ] Order meta data storage
- [ ] Payment creation via Whop API
- [ ] Payment redirect handling
- [ ] Order status updates

**Deliverables:**
- Customers can checkout using Whop
- Orders created successfully
- Payment data synced to Whop

#### Week 4: Webhook Integration
- [ ] Webhook endpoint creation
- [ ] Webhook signature verification
- [ ] Event handlers for payments
- [ ] Webhook logging system
- [ ] Order status sync from webhooks
- [ ] Email notifications

**Deliverables:**
- Webhooks processed correctly
- Order status updated based on payment status
- Logs visible in admin panel

---

### Phase 3: Subscription Integration (Weeks 5-7)

#### Week 5: Subscription Creation
- [ ] Subscription sync class
- [ ] Hook into subscription creation
- [ ] Create Whop membership
- [ ] Store membership ID
- [ ] Subscription metadata handling
- [ ] Initial subscription payment

**Deliverables:**
- Subscriptions create Whop memberships
- Membership IDs stored correctly
- Initial payments processed

#### Week 6: Subscription Lifecycle
- [ ] Subscription status sync
- [ ] Cancellation handling
- [ ] Pause/resume functionality
- [ ] Expiration handling
- [ ] Renewal payment processing
- [ ] Failed payment handling

**Deliverables:**
- All subscription states synced
- Renewal payments work correctly
- Failed payments handled gracefully

#### Week 7: Advanced Subscription Features
- [ ] Subscription switching
- [ ] Proration handling
- [ ] Trial period support
- [ ] Sign-up fee handling
- [ ] Subscription date updates
- [ ] Multiple subscriptions per order

**Deliverables:**
- Advanced subscription scenarios work
- Edge cases handled
- Comprehensive testing

---

### Phase 4: Refunds & Error Handling (Week 8)

#### Week 8: Refunds & Robustness
- [ ] Refund processing
- [ ] Partial refund support
- [ ] Refund sync to Whop
- [ ] Sync queue implementation
- [ ] Retry logic for failed syncs
- [ ] Error recovery mechanisms
- [ ] Admin notifications for errors

**Deliverables:**
- Refunds work end-to-end
- Failed syncs retry automatically
- Admins notified of issues

---

### Phase 5: Admin Interface (Weeks 9-10)

#### Week 9: Dashboard & Logs
- [ ] Sync status dashboard
- [ ] Webhook log viewer
- [ ] Order sync status column
- [ ] Subscription sync status
- [ ] Manual sync triggers
- [ ] Bulk actions for syncing

**Deliverables:**
- Admin can monitor sync status
- Manual sync options available
- Clear visibility into system state

#### Week 10: Settings & Documentation
- [ ] Advanced settings options
- [ ] Connection test tool
- [ ] Setup wizard
- [ ] In-plugin documentation
- [ ] Troubleshooting guide
- [ ] Admin help tooltips

**Deliverables:**
- Easy setup process
- Self-service troubleshooting
- Clear documentation

---

### Phase 6: Testing & Optimization (Weeks 11-12)

#### Week 11: Testing
- [ ] Unit tests (>80% coverage)
- [ ] Integration tests
- [ ] End-to-end testing
- [ ] Load testing
- [ ] Security audit
- [ ] Performance optimization

**Deliverables:**
- Comprehensive test suite
- Security vulnerabilities addressed
- Performance benchmarks met

#### Week 12: Polish & Launch Prep
- [ ] Code review and refactoring
- [ ] Translation ready (i18n)
- [ ] User documentation
- [ ] Developer documentation
- [ ] Video tutorials
- [ ] Launch checklist

**Deliverables:**
- Production-ready code
- Complete documentation
- Ready for release

---

### Post-Launch: Maintenance (Ongoing)

- [ ] Monitor error logs
- [ ] User support
- [ ] Bug fixes
- [ ] Feature requests
- [ ] WordPress/WooCommerce compatibility updates
- [ ] Security patches

---

## 12. Testing Strategy

### 12.1 Unit Tests

```php
// tests/test-api-client.php
class Test_Whop_API_Client extends WP_UnitTestCase {
    public function test_create_payment() {
        $api_client = new Whop_API_Client( 'test_key' );
        
        $data = array(
            'company_id' => 'biz_test',
            'member_id' => 'mber_test',
            'amount' => 2999,
        );
        
        $result = $api_client->create_payment( $data );
        
        $this->assertArrayHasKey( 'id', $result );
        $this->assertEquals( 'pay_', substr( $result['id'], 0, 4 ) );
    }
    
    public function test_api_authentication_failure() {
        $api_client = new Whop_API_Client( 'invalid_key' );
        
        $this->expectException( Exception::class );
        $api_client->get_payment( 'pay_test' );
    }
}
```

### 12.2 Integration Tests

```php
// tests/test-subscription-sync.php
class Test_Subscription_Sync extends WP_UnitTestCase {
    public function test_subscription_creates_membership() {
        // Create a WC subscription
        $subscription = wcs_create_subscription( array(
            'status' => 'active',
        ));
        
        // Trigger sync
        $sync = new Whop_Subscription_Sync();
        $sync->sync_subscription_created( $subscription );
        
        // Check if membership ID is stored
        $membership_id = get_post_meta( $subscription->get_id(), '_whop_membership_id', true );
        
        $this->assertNotEmpty( $membership_id );
        $this->assertEquals( 'mem_', substr( $membership_id, 0, 4 ) );
    }
}
```

### 12.3 Test Scenarios

**Payment Processing:**
- ✅ Successful payment
- ❌ Failed payment
- ⏳ Pending payment
- 🔄 Payment retry
- 💰 Refund processing

**Subscriptions:**
- ✅ New subscription creation
- 🔄 Subscription renewal
- ⏸️ Subscription pause
- ▶️ Subscription resume
- ❌ Subscription cancellation
- ⌛ Subscription expiration
- 🔀 Subscription switching

**Webhooks:**
- ✅ Valid webhook signature
- ❌ Invalid webhook signature
- 🔄 Webhook retry
- 📝 Webhook logging

**Error Handling:**
- 🌐 Network timeout
- 🔑 Invalid API key
- 💣 API error response
- 🔁 Retry logic
- 📊 Error reporting

---

## 13. Deployment Plan

### 13.1 Pre-Deployment Checklist

- [ ] All tests passing
- [ ] Code reviewed
- [ ] Security audit completed
- [ ] Performance benchmarks met
- [ ] Documentation complete
- [ ] Translation files generated
- [ ] Changelog updated
- [ ] Version bumped

### 13.2 Staging Environment

```bash
# Setup staging site
wp plugin install woocommerce --activate
wp plugin install woocommerce-subscriptions --activate

# Install Whop plugin
wp plugin install whop-payment-gateway.zip --activate

# Configure test mode
wp option update whop_test_mode yes
wp option update whop_api_key sk_test_xxx

# Test scenarios
# 1. Process test payment
# 2. Create test subscription
# 3. Trigger test webhook
# 4. Test cancellation
# 5. Test refund
```

### 13.3 Production Deployment

```bash
# Backup site
wp db export backup.sql
wp plugin list --format=json > plugins-backup.json

# Deploy plugin
wp plugin install whop-payment-gateway.zip --activate

# Run database migrations
wp whop migrate

# Configure production
wp option update whop_test_mode no
wp option update whop_api_key sk_live_xxx

# Register webhook
wp whop register-webhook

# Test production
# 1. Small test payment
# 2. Verify webhook delivery
# 3. Check order status
```

### 13.4 Rollback Plan

```bash
# Deactivate plugin
wp plugin deactivate whop-payment-gateway

# Restore database
wp db import backup.sql

# Remove plugin
wp plugin delete whop-payment-gateway

# Revert to previous gateway
# Manual configuration required
```

---

## 14. Maintenance & Support

### 14.1 Monitoring

**Key Metrics:**
- API success rate (target: >99%)
- Average response time (target: <2s)
- Webhook processing time (target: <5s)
- Failed sync count (target: <1%)
- Error rate (target: <0.5%)

**Monitoring Tools:**
- WooCommerce Status Report
- Plugin logs (WooCommerce → Status → Logs)
- Webhook logs (custom admin page)
- Sync queue status (custom admin page)

### 14.2 Support Channels

- Email: support@hypestacks.com
- Documentation: docs.hypestacks.com/whop-gateway
- Issue Tracker: github.com/hypestacks/whop-gateway/issues
- Community Forum: forum.hypestacks.com

### 14.3 Update Strategy

**Semantic Versioning:**
- MAJOR.MINOR.PATCH (e.g., 1.2.3)
- MAJOR: Breaking changes
- MINOR: New features (backward compatible)
- PATCH: Bug fixes

**Update Process:**
1. Test update on staging
2. Notify users via admin notice
3. Release update to WordPress.org
4. Monitor error logs post-release
5. Hotfix if critical issues found

### 14.4 Backup Recommendations

**For Site Owners:**
- Daily database backups
- Weekly full site backups
- Keep backups for 30 days
- Test restore process quarterly

**For Developers:**
- Version control (Git)
- Backup before major updates
- Export plugin settings before changes
- Document all customizations

---

## 15. Appendices

### 15.1 Glossary

| Term | Definition |
|------|------------|
| **Whop** | Digital marketplace platform for products and memberships |
| **WC** | WooCommerce (WordPress e-commerce plugin) |
| **Membership** | Whop's term for a subscription/active access |
| **Plan** | Pricing structure (one-time, recurring, etc.) |
| **Payment** | Transaction record in Whop |
| **Webhook** | HTTP callback for event notifications |
| **Sync** | Data synchronization between WC and Whop |

### 15.2 API Rate Limits

| Endpoint | Limit | Window |
|----------|-------|--------|
| POST /payments | 100 | 1 minute |
| GET /payments | 300 | 1 minute |
| POST /memberships | 60 | 1 minute |
| GET /memberships | 300 | 1 minute |
| Webhooks | 1000 | 1 minute |

### 15.3 Webhook Events Reference

| Event | Trigger | Action |
|-------|---------|--------|
| `payment.succeeded` | Payment completed | Mark order as completed |
| `payment.failed` | Payment declined | Mark order as failed |
| `payment.pending` | Payment processing | Keep order as pending |
| `membership.activated` | Subscription started | Activate WC subscription |
| `membership.deactivated` | Subscription ended | Cancel WC subscription |
| `refund.created` | Refund initiated | Create WC refund |
| `refund.updated` | Refund processed | Update WC refund status |

### 15.4 Error Codes

| Code | Description | Resolution |
|------|-------------|------------|
| `ERR_API_AUTH` | Invalid API key | Check API credentials in settings |
| `ERR_API_CONN` | Connection failed | Check internet connection, firewall |
| `ERR_PAYMENT_CREATE` | Payment creation failed | Check payment data, try again |
| `ERR_WEBHOOK_SIG` | Invalid webhook signature | Verify webhook secret |
| `ERR_SYNC_FAILED` | Sync operation failed | Check sync queue, retry manually |

### 15.5 Useful WP-CLI Commands

```bash
# Check plugin status
wp plugin status whop-payment-gateway

# View logs
wp wc tool run whop_view_logs

# Manual sync specific order
wp whop sync order 12345

# Manual sync specific subscription
wp whop sync subscription 67890

# Reprocess failed webhooks
wp whop reprocess-webhooks --status=failed

# Test API connection
wp whop test-api-connection

# Export plugin settings
wp option get whop_api_key > api_key.txt

# Clear sync queue
wp whop clear-sync-queue
```

---

## 16. FAQ

### Q1: Can I use this plugin without WooCommerce Subscriptions?
**A:** No, this plugin requires WooCommerce Subscriptions for full functionality. However, one-time payments work without it.

### Q2: Does this plugin support multiple currencies?
**A:** Yes, as long as they are supported by Whop (USD, EUR, GBP, etc.).

### Q3: What happens if sync fails?
**A:** Failed syncs are queued and automatically retried up to 3 times with exponential backoff.

### Q4: Can I manually trigger a sync?
**A:** Yes, from the order/subscription edit page, there's a "Sync to Whop" button.

### Q5: Is test mode available?
**A:** Yes, enable test mode in settings to use Whop's test API.

### Q6: How do I troubleshoot webhook issues?
**A:** Check WooCommerce → Status → Logs → whop-payment-gateway. Also verify webhook secret in settings.

### Q7: Can I customize the payment flow?
**A:** Yes, use WordPress filters and actions provided by the plugin.

### Q8: Does this affect my existing orders?
**A:** No, only new orders after plugin activation are synced to Whop.

---

## 17. Contact & Support

**Development Team:** Hypestacks  
**Email:** support@hypestacks.com  
**Website:** https://hypestacks.com  
**Documentation:** https://docs.hypestacks.com/whop-gateway  
**GitHub:** https://github.com/hypestacks/whop-gateway  

**For Security Issues:**  
Email: security@hypestacks.com  
PGP Key: Available on website

---

## 18. License

This plugin is released under the GPL v2 or later.

---

## 19. Changelog

### Version 1.0.0 (Planned)
- Initial release
- Payment processing via Whop
- Subscription sync
- Webhook integration
- Admin dashboard
- Comprehensive logging

---

**Document Version:** 1.0  
**Last Updated:** 20 January 2026  
**Status:** Planning Phase  
**Next Review:** Upon Phase 1 Completion

---

*End of Technical Documentation*
