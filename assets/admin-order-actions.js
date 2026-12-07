(function ($) {
    'use strict';

    // Waybills and labels are documents hosted by TCG, on another origin. Open
    // them in a new tab and let the browser's own viewer handle printing.
    //
    // This used to inject a hidden iframe and call contentWindow.print() on it.
    // That never actually worked: the same-origin policy makes contentWindow
    // inaccessible for a cross-origin document, so every click threw and landed
    // in the window.open() fallback anyway. Opening the tab directly is what the
    // code already did in practice, minus an iframe embedding a third-party
    // document inside wp-admin.
    function openDocument(url) {
        if (!url) {
            return;
        }

        var opened = window.open(url, '_blank', 'noopener');

        if (!opened && window.tcgconnectOrderDocs && window.tcgconnectOrderDocs.messages) {
            // Popup blocker. Say so rather than failing silently.
            window.alert(window.tcgconnectOrderDocs.messages.printFallback);
        }
    }

    function createButton(label, url) {
        if (!url) {
            return null;
        }

        var button = document.createElement('a');
        button.className = 'button button-secondary tcgconnect-print-doc';
        button.href = url;
        button.target = '_blank';
        button.rel = 'noopener noreferrer';
        button.setAttribute('data-print-url', url);
        button.textContent = label;
        return button;
    }

    function findOrderActionsContainer() {
        var container = document.querySelector('#woocommerce-order-actions .order_actions');
        if (container) {
            return container;
        }

        var select = document.querySelector('select[name="order_action"]');
        if (select) {
            var parentGroup = select.closest('.order-actions');
            if (parentGroup) {
                return parentGroup;
            }
            if (select.parentNode) {
                return select.parentNode;
            }
        }

        var panel = document.querySelector('[data-testid="order-actions-panel"]');
        if (panel) {
            return panel;
        }

        return null;
    }

    function createResendButton(orderId, alreadySent) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'button button-secondary tcgconnect-resend-order';
        button.setAttribute('data-order-id', String(orderId));
        button.textContent = alreadySent ? 'Resend Update to TCG' : 'Send to TCG';
        return button;
    }

    function injectOrderActionButtons(data) {
        if (!data || !data.isOrderEdit) {
            return false;
        }

        if (document.querySelector('.tcgconnect-order-actions-inline')) {
            return true;
        }

        var container = findOrderActionsContainer();
        if (!container) {
            return false;
        }

        var wrap = document.createElement('div');
        wrap.className = 'tcgconnect-order-actions-inline';

        var status = (data.documents && data.documents.status) || '';
        if (status === 'tcgconn-fulfilled' || status === 'wc-tcgconn-fulfilled') {
            var waybillButton = createButton(data.labels.waybill, data.documents.waybill);
            var labelButton = createButton(data.labels.label, data.documents.label);

            if (waybillButton) {
                wrap.appendChild(waybillButton);
            }
            if (labelButton) {
                wrap.appendChild(labelButton);
            }
        }

        // Unlike waybill/label, the resend button is shown regardless of order
        // status — its purpose is recovering from a failed/never-attempted send.
        if (data.usesTcgShipping && data.orderId) {
            wrap.appendChild(createResendButton(data.orderId, data.alreadySentToTcg));
        }

        if (!wrap.childNodes.length) {
            return true;
        }

        if (container.classList && container.classList.contains('order_actions')) {
            container.parentNode.insertBefore(wrap, container);
        } else {
            container.insertBefore(wrap, container.firstChild);
        }

        return true;
    }

    $(document).on('click', '.tcgconnect-print-doc', function (event) {
        var url = this.getAttribute('data-print-url');
        if (!url) {
            return;
        }
        event.preventDefault();
        openDocument(url);
    });

    $(document).on('click', '.tcgconnect-resend-order', function (event) {
        event.preventDefault();

        var button = $(this);
        var orderId = button.data('order-id') || (window.tcgconnectOrderDocs && window.tcgconnectOrderDocs.orderId);
        var nonce = (window.tcgconnectOrderDocs && window.tcgconnectOrderDocs.resendNonce) || '';
        var ajaxUrl = (window.tcgconnectOrderDocs && window.tcgconnectOrderDocs.ajaxUrl) || (window.ajaxurl || '');
        var originalLabel = button.text();

        if (!orderId || !nonce || !ajaxUrl) {
            return;
        }

        button.prop('disabled', true).text('Sending...');

        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            data: {
                action: 'tcgconnect_resend_order_to_api',
                nonce: nonce,
                order_id: orderId
            },
            success: function (response) {
                if (response && response.success) {
                    window.alert('Success: ' + response.data.message);
                    location.reload();
                } else {
                    window.alert('Error: ' + ((response && response.data && response.data.message) || 'Unknown error'));
                    button.prop('disabled', false).text(originalLabel);
                }
            },
            error: function () {
                window.alert('Error: Failed to resend order. Please try again.');
                button.prop('disabled', false).text(originalLabel);
            }
        });
    });

    $(function () {
        if (window.tcgconnectOrderDocs) {
            if (window.console && window.console.debug) {
                window.console.debug('TCG order documents', window.tcgconnectOrderDocs);
            }
            var mounted = injectOrderActionButtons(window.tcgconnectOrderDocs);
            if (!mounted) {
                var attempts = 0;
                var observer = new MutationObserver(function () {
                    attempts++;
                    if (injectOrderActionButtons(window.tcgconnectOrderDocs) || attempts > 50) {
                        observer.disconnect();
                    }
                });
                observer.observe(document.body, { childList: true, subtree: true });
            }
        }
    });
})(jQuery);
