/**
 * Whop Payment Gateway - Admin Scripts
 *
 * @package Whop_Payment_Gateway
 */

(function ($) {
  "use strict";

  /**
   * Whop Admin Handler
   */
  var WhopAdmin = {
    /**
     * Initialize
     */
    init: function () {
      this.bindEvents();
    },

    /**
     * Bind events
     */
    bindEvents: function () {
      // Test connection button
      $("#whop-test-connection").on("click", this.testConnection);

      // Sync products button
      $("#whop-sync-products").on("click", this.syncProducts);

      // Delete confirmation
      $(".whop-delete-btn").on("click", this.confirmDelete);

      // Retry confirmation
      $(".whop-retry-btn").on("click", this.confirmRetry);

      // Manual sync buttons
      $(".whop-manual-sync").on("click", this.manualSync);
    },

    /**
     * Test connection
     */
    testConnection: function (e) {
      e.preventDefault();

      var $button = $(this);
      var $result = $("#whop-action-result");
      var originalText = $button.text();

      $button
        .addClass("whop-loading")
        .prop("disabled", true)
        .text(whopAdmin.i18n.testing);
      $result.removeClass("success error").hide();

      $.ajax({
        url: whopAdmin.ajaxUrl,
        type: "POST",
        data: {
          action: "whop_test_connection",
          nonce: whopAdmin.nonce,
        },
        success: function (response) {
          if (response.success) {
            $result.addClass("success").text(response.data.message).show();
          } else {
            $result
              .addClass("error")
              .text(whopAdmin.i18n.error + " " + response.data)
              .show();
          }
        },
        error: function () {
          $result
            .addClass("error")
            .text(whopAdmin.i18n.error + " Connection failed")
            .show();
        },
        complete: function () {
          $button
            .removeClass("whop-loading")
            .prop("disabled", false)
            .text(originalText);
        },
      });
    },

    /**
     * Sync products
     */
    syncProducts: function (e) {
      e.preventDefault();

      var $button = $(this);
      var $result = $("#whop-action-result");
      var originalText = $button.text();

      $button
        .addClass("whop-loading")
        .prop("disabled", true)
        .text(whopAdmin.i18n.syncing);
      $result.removeClass("success error").hide();

      $.ajax({
        url: whopAdmin.ajaxUrl,
        type: "POST",
        data: {
          action: "whop_sync_products",
          nonce: whopAdmin.nonce,
        },
        success: function (response) {
          if (response.success) {
            $result.addClass("success").text(response.data.message).show();
          } else {
            $result
              .addClass("error")
              .text(whopAdmin.i18n.error + " " + response.data)
              .show();
          }
        },
        error: function () {
          $result
            .addClass("error")
            .text(whopAdmin.i18n.error + " Sync failed")
            .show();
        },
        complete: function () {
          $button
            .removeClass("whop-loading")
            .prop("disabled", false)
            .text(originalText);
        },
      });
    },

    /**
     * Confirm delete
     */
    confirmDelete: function (e) {
      if (!confirm(whopAdmin.i18n.confirmDelete)) {
        e.preventDefault();
        return false;
      }
    },

    /**
     * Confirm retry
     */
    confirmRetry: function (e) {
      if (!confirm(whopAdmin.i18n.confirmRetry)) {
        e.preventDefault();
        return false;
      }
    },

    /**
     * Manual sync from order/subscription page
     */
    manualSync: function (e) {
      e.preventDefault();

      var $button = $(this);
      var orderId = $button.data("order-id");
      var originalText = $button.text();

      if (!orderId) {
        return;
      }

      $button
        .addClass("whop-loading")
        .prop("disabled", true)
        .text(whopAdmin.i18n.syncing);

      $.ajax({
        url: whopAdmin.ajaxUrl,
        type: "POST",
        data: {
          action: "whop_manual_sync_order",
          order_id: orderId,
          nonce: whopAdmin.nonce,
        },
        success: function (response) {
          if (response.success) {
            alert(whopAdmin.i18n.success + " " + response.data.message);
            location.reload();
          } else {
            alert(whopAdmin.i18n.error + " " + response.data);
          }
        },
        error: function () {
          alert(whopAdmin.i18n.error + " Sync failed");
        },
        complete: function () {
          $button
            .removeClass("whop-loading")
            .prop("disabled", false)
            .text(originalText);
        },
      });
    },
  };

  /**
   * Order Sync Meta Box Handler
   */
  var WhopOrderSync = {
    /**
     * Initialize
     */
    init: function () {
      this.bindEvents();
    },

    /**
     * Bind events
     */
    bindEvents: function () {
      $("#whop-sync-order").on("click", this.syncOrder);
    },

    /**
     * Sync order
     */
    syncOrder: function (e) {
      e.preventDefault();

      var $button = $(this);
      var $result = $(".whop-sync-result");
      var orderId = $button.data("order-id");
      var originalText = $button.text();

      if (!orderId) {
        return;
      }

      $button.addClass("whop-loading").prop("disabled", true);
      $result.removeClass("success error").hide();

      $.ajax({
        url: ajaxurl,
        type: "POST",
        data: {
          action: "whop_sync_order",
          order_id: orderId,
          security: $("#whop_sync_nonce").val(),
        },
        success: function (response) {
          if (response.success) {
            $result.addClass("success").html(response.data.message).show();
            // Update sync status display
            if (response.data.sync_status) {
              $(".whop-sync-status-value").text(response.data.sync_status);
            }
            if (response.data.whop_id) {
              $(".whop-payment-id").text(response.data.whop_id);
            }
          } else {
            $result.addClass("error").html(response.data).show();
          }
        },
        error: function () {
          $result.addClass("error").text("Connection error").show();
        },
        complete: function () {
          $button
            .removeClass("whop-loading")
            .prop("disabled", false)
            .text(originalText);
        },
      });
    },
  };

  /**
   * Document ready
   */
  $(document).ready(function () {
    WhopAdmin.init();
    WhopOrderSync.init();
  });
})(jQuery);
