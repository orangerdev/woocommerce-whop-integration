/**
 * Whop Payment Gateway - Frontend Scripts
 *
 * @package Whop_Payment_Gateway
 */

(function ($) {
  "use strict";

  /**
   * Whop Frontend Handler
   */
  var WhopFrontend = {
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
      // Payment method selection
      $("form.checkout").on(
        "change",
        'input[name="payment_method"]',
        this.onPaymentMethodChange,
      );

      // Checkout form submission
      $("form.checkout").on("checkout_place_order_whop", this.onCheckoutSubmit);
    },

    /**
     * Payment method change handler
     */
    onPaymentMethodChange: function () {
      var selectedMethod = $('input[name="payment_method"]:checked').val();

      if (selectedMethod === "whop") {
        // Show Whop-specific elements
        $(".whop-payment-info").slideDown();
      } else {
        $(".whop-payment-info").slideUp();
      }
    },

    /**
     * Checkout submit handler
     */
    onCheckoutSubmit: function () {
      // Add processing state
      $(".woocommerce-checkout-payment").addClass("whop-processing");

      return true;
    },

    /**
     * Show error message
     */
    showError: function (message) {
      var $notices = $(".woocommerce-notices-wrapper").first();

      if ($notices.length === 0) {
        $notices = $('<div class="woocommerce-notices-wrapper"></div>');
        $("form.checkout").prepend($notices);
      }

      $notices.html(
        '<div class="woocommerce-error" role="alert">' + message + "</div>",
      );

      // Scroll to error
      $("html, body").animate(
        {
          scrollTop: $notices.offset().top - 100,
        },
        500,
      );
    },

    /**
     * Remove processing state
     */
    removeProcessing: function () {
      $(".woocommerce-checkout-payment").removeClass("whop-processing");
    },
  };

  /**
   * My Account - Memberships Handler
   */
  var WhopMemberships = {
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
      // Refresh memberships
      $(".whop-refresh-memberships").on("click", this.refreshMemberships);
    },

    /**
     * Refresh memberships
     */
    refreshMemberships: function (e) {
      e.preventDefault();

      var $button = $(this);
      var $container = $(".whop-memberships-list");

      $button.prop("disabled", true).addClass("loading");

      $.ajax({
        url: whopFrontend.ajaxUrl,
        type: "POST",
        data: {
          action: "whop_refresh_memberships",
          nonce: whopFrontend.nonce,
        },
        success: function (response) {
          if (response.success) {
            $container.html(response.data.html);
          } else {
            alert(response.data || whopFrontend.i18n.error);
          }
        },
        error: function () {
          alert(whopFrontend.i18n.error);
        },
        complete: function () {
          $button.prop("disabled", false).removeClass("loading");
        },
      });
    },
  };

  /**
   * Document ready
   */
  $(document).ready(function () {
    WhopFrontend.init();
    WhopMemberships.init();

    // Initialize payment method state
    WhopFrontend.onPaymentMethodChange();
  });

  /**
   * Handle checkout errors
   */
  $(document.body).on("checkout_error", function () {
    WhopFrontend.removeProcessing();
  });
})(jQuery);
