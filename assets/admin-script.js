jQuery(document).ready(function($) {
    const pluginRuntime = window.TCGConnectPlugin = window.TCGConnectPlugin || {};
    const adminConfig = pluginRuntime.admin || (typeof window.tcgconnect_ajax !== 'undefined' ? window.tcgconnect_ajax : {});
    pluginRuntime.admin = adminConfig;

    function serializeLogContext(context) {
        try {
            return JSON.stringify(context || {});
        } catch (e) {
            return JSON.stringify({ note: 'Failed to serialize context' });
        }
    }

    function sendAdminLog(level, message, context) {
        if (!adminConfig.ajax_url || !adminConfig.nonce) {
            return;
        }
        $.ajax({
            url: adminConfig.ajax_url,
            type: 'POST',
            data: {
                action: 'tcgconnect_frontend_log',
                nonce: adminConfig.nonce,
                level: level || 'error',
                source: 'admin-script',
                message: String(message || 'Unknown admin frontend error'),
                context: serializeLogContext(context || {})
            }
        });
    }
    
    $('.copyable-token').on('click', function() {
        $(this).select();
        document.execCommand('copy');
        var originalValue = $(this).val();
        $(this).val('Copied!');
        setTimeout(function() {
            $('.copyable-token').val(originalValue);
        }, 1000);
    });

    function runAdminAction(options) {
        var button = $(options.selector);
        if (!button.length || button.data('tcgconnect-request-running')) {
            return;
        }

        button.data('tcgconnect-request-running', true).prop('disabled', true);
        button.find(options.idleSelector).hide();
        button.find(options.loadingSelector).show();

        $.ajax({
            url: adminConfig.ajax_url,
            type: 'POST',
            timeout: options.timeout || 30000,
            data: {
                action: options.action,
                nonce: adminConfig.nonce
            },
            success: function(response) {
                if (response.success) {
                    if (options.alertOnSuccess && response.data && response.data.message) {
                        alert('Success: ' + response.data.message);
                    }
                    if (options.reloadOnSuccess !== false) {
                        location.reload();
                    }
                    return;
                }

                alert('Error: ' + ((response.data && response.data.message) || 'Unknown error occurred'));
                resetAdminActionButton(button, options);
            },
            error: function(xhr, status, error) {
                alert(options.errorMessage);
                sendAdminLog('error', options.logMessage, {
                    status: status,
                    error: error,
                    response: xhr && xhr.responseText ? xhr.responseText : ''
                });
                resetAdminActionButton(button, options);
            }
        });
    }

    function resetAdminActionButton(button, options) {
        button.data('tcgconnect-request-running', false).prop('disabled', false);
        button.find(options.idleSelector).show();
        button.find(options.loadingSelector).hide();
    }

    $('#repair-shipping').on('click', function(event) {
        event.preventDefault();
        runAdminAction({
            selector: '#repair-shipping',
            action: 'tcgconnect_repair_shipping',
            idleSelector: '.repair-text',
            loadingSelector: '.repair-loading',
            alertOnSuccess: true,
            errorMessage: 'Error: Failed to update shipping setup. Please try again.',
            logMessage: 'AJAX error while repairing shipping'
        });
    });

    $('#tcgconnect-recheck-repair-routes').on('click', function(event) {
        event.preventDefault();
        runAdminAction({
            selector: '#tcgconnect-recheck-repair-routes',
            action: 'tcgconnect_recheck_repair_routes',
            idleSelector: '.recheck-text',
            loadingSelector: '.recheck-loading',
            alertOnSuccess: true,
            errorMessage: 'Error: Failed to recheck/repair routes. Please try again.',
            logMessage: 'AJAX error while rechecking/repairing routes'
        });
    });

    $('#tcgconnect-run-self-test').on('click', function(event) {
        event.preventDefault();
        runAdminAction({
            selector: '#tcgconnect-run-self-test',
            action: 'tcgconnect_run_diagnostics_self_test',
            idleSelector: '.selftest-text',
            loadingSelector: '.selftest-loading',
            timeout: 60000,
            errorMessage: 'Error: Failed to run self-test. Please try again.',
            logMessage: 'AJAX error while running diagnostics self-test'
        });
    });

    $('#create-return-page').on('click', function(event) {
        event.preventDefault();
        runAdminAction({
            selector: '#create-return-page',
            action: 'tcgconnect_create_return_page',
            idleSelector: '.return-text',
            loadingSelector: '.return-loading',
            alertOnSuccess: true,
            errorMessage: 'Error: Failed to create Return page. Please try again.',
            logMessage: 'AJAX error while creating return page'
        });
    });

    window.addEventListener('error', function(event) {
        sendAdminLog('error', 'Unhandled admin JS error', {
            message: event.message,
            file: event.filename,
            line: event.lineno,
            column: event.colno
        });
    });

    window.addEventListener('unhandledrejection', function(event) {
        var reason = event.reason;
        sendAdminLog('error', 'Unhandled admin promise rejection', {
            reason: reason && reason.message ? reason.message : String(reason)
        });
    });
});
