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

      // Clear logs button
      $("#whop-clear-logs").on("click", this.clearLogs);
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
     * Clear logs
     */
    clearLogs: function (e) {
      e.preventDefault();

      if (!confirm(whopAdmin.i18n.confirmClear)) {
        return;
      }

      var $button = $(this);
      var originalText = $button.text();

      $button.addClass("whop-loading").prop("disabled", true);

      $.ajax({
        url: whopAdmin.ajaxUrl,
        type: "POST",
        data: {
          action: "whop_clear_logs",
          nonce: whopAdmin.nonce,
        },
        success: function (response) {
          if (response.success) {
            alert(whopAdmin.i18n.success + " " + response.data);
            location.reload();
          } else {
            alert(whopAdmin.i18n.error + " " + response.data);
          }
        },
        error: function () {
          alert(whopAdmin.i18n.error + " Failed to clear logs");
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
  });
})(jQuery);
