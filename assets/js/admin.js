/**
 * Bitcoin Invoice Form - Admin JavaScript (form edit screens).
 *
 * The settings, transactions and logs pages are coinsnap-core's and use core's admin script; the BTCPay
 * "Generate API key" button lives there. This file only serves the invoice form screens.
 */

(function($) {
    'use strict';

    $(document).ready(function() {
        // Form field toggles: a disabled field's options are greyed out.
        $('.bif-field-config input[type="checkbox"]').on('change', handleFieldToggle);

        // Connection status of the form's payment provider (the form's provider override is used).
        if (!$('.coinsnapConnectionStatus').length) {
            $('form#post').prepend('<div class="coinsnapConnectionStatus"></div>');
        }

        if ($('.coinsnapConnectionStatus').length && typeof coinsnapbif_ajax !== 'undefined') {
            $.post(coinsnapbif_ajax.ajax_url, {
                action: 'coinsnapbif_connection_handler',
                apiNonce: coinsnapbif_ajax.nonce,
                apiPost: coinsnapbif_ajax.post
            }, function(response) {
                var connectionCheckResponse;
                try {
                    connectionCheckResponse = (typeof response === 'string') ? JSON.parse(response) : response;
                } catch (e) {
                    return;
                }
                var resultClass = (connectionCheckResponse.result === true) ? 'success' : 'error';
                // The message is built and escaped on the server (it may hold a line break).
                $('.coinsnapConnectionStatus').html('<span class="' + resultClass + '">' + connectionCheckResponse.message + '</span>');
            });
        }
    });

    /**
     * Handle field toggle
     */
    function handleFieldToggle() {
        var checkbox = $(this);
        var fieldConfig = checkbox.closest('.bif-field-config');
        var fieldInputs = fieldConfig.find('input[type="text"], input[type="number"], select');

        if (checkbox.is(':checked')) {
            fieldInputs.prop('disabled', false);
        } else {
            fieldInputs.prop('disabled', true);
        }
    }

})(jQuery);
