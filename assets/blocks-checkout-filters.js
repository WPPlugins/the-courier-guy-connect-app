(function() {
    function registerFilters() {
        if (!window.wc || !wc.blocksCheckout || typeof wc.blocksCheckout.registerCheckoutFilters !== 'function') {
            return false;
        }

        var registerCheckoutFilters = wc.blocksCheckout.registerCheckoutFilters;

        registerCheckoutFilters('tcgconnect-required-fields', {
            checkoutFields: function(fields, context) {
                ['billing', 'shipping'].forEach(function(section) {
                    var phoneKey = section + '_phone';
                    if (fields && fields[phoneKey]) {
                        var phoneField = fields[phoneKey];
                        var phoneLabel = phoneField.label || 'Phone';
                        if (typeof phoneLabel === 'string') {
                            phoneLabel = phoneLabel.replace(/\(optional\)/i, '').trim();
                        }

                        fields[phoneKey] = Object.assign({}, phoneField, {
                            required: true,
                            label: phoneLabel
                        });
                    }
                });

                return fields;
            }
        });

        return true;
    }

    // Try now, then retry until Blocks are present
    if (!registerFilters()) {
        var attempts = 0;
        (function waitForBlocks() {
            attempts++;
            if (registerFilters()) return;
            if (attempts < 200) { // ~10s max
                setTimeout(waitForBlocks, 50);
            }
        })();
    }
})();
