jQuery(document).ready(function($) {
    const pluginRuntime = window.TCGConnectPlugin = window.TCGConnectPlugin || {};
    const checkoutConfig = pluginRuntime.checkout || (typeof window.tcgconnect_checkout_ajax !== 'undefined' ? window.tcgconnect_checkout_ajax : {});
    pluginRuntime.checkout = checkoutConfig;
    pluginRuntime.state = pluginRuntime.state || {};
    const state = pluginRuntime.state;
    const dom = checkoutConfig.dom || {};
    const domIds = {
        modal: dom.modal_id || 'tcgconnect-modal',
        map: dom.map_id || 'tcgconnect-map',
        mapStyle: dom.map_style_id || 'tcgconnect-map-modal-css',
        spinnerStyle: dom.spinner_style_id || 'tcgconnect-spinner-css',
        searchInput: dom.search_input_id || 'tcgconnect-search-input',
        lockerList: dom.locker_list_id || 'tcgconnect-locker-list',
        shippingNotice: dom.shipping_notice_id || 'tcgconnect-shipping-selection-notice'
    };
    const domClasses = {
        selectedLocker: dom.selected_locker_class || 'selected_from_map_locker',
        loadingIndicator: dom.loading_indicator_class || 'tcgconnect-loading-indicator',
        modal: dom.modal_class || 'tcgconnect-modal',
        modalContent: dom.modal_content_class || 'tcgconnect-modal-content',
        close: dom.close_class || 'tcgconnect-close',
        mapContainer: dom.map_container_class || 'tcgconnect-map-container',
        mapSidebar: dom.map_sidebar_class || 'tcgconnect-map-sidebar',
        mapCanvas: dom.map_canvas_class || 'tcgconnect-map',
        lockerItem: dom.locker_item_class || 'tcgconnect-locker-item',
        lockerName: dom.locker_name_class || 'tcgconnect-locker-name',
        lockerAddress: dom.locker_address_class || 'tcgconnect-locker-address'
    };
    const modalSelector = '#' + domIds.modal;
    const mapSelector = '#' + domIds.map;
    const searchInputSelector = '#' + domIds.searchInput;
    const lockerListSelector = '#' + domIds.lockerList;
    const selectedLockerSelector = '.' + domClasses.selectedLocker;
    const lockerItemSelector = '.' + domClasses.lockerItem;

    function getSelectedLocker() {
        if (!state.selectedLocker && window.tcgconnectSelectedLocker) {
            state.selectedLocker = window.tcgconnectSelectedLocker;
        }
        return state.selectedLocker || null;
    }

    function setSelectedLocker(locker) {
        state.selectedLocker = locker;
        window.tcgconnectSelectedLocker = locker;
    }

    function getMapInstance() {
        if (!state.map && window.tcgconnectMap) {
            state.map = window.tcgconnectMap;
        }
        return state.map || null;
    }

    function setMapInstance(map) {
        state.map = map;
        window.tcgconnectMap = map;
    }

    function getMarkersLayer() {
        return state.allMarkers || null;
    }

    function setMarkersLayer(layer) {
        state.allMarkers = layer;
        window.allMarkers = layer;
    }

    function getAllLockers() {
        return state.allLockers || [];
    }

    function setAllLockers(lockers) {
        state.allLockers = lockers;
        window.allLockers = lockers;
    }

    let isLoadingRates = false;
    let currentLockerType = null;
    let lockersXHR = null;
    let lockersRequestSeq = 0;
    let mapAssetsPromise = null;
    let mapStylesInjected = false;
    let isCheckoutUpdating = false;
    let checkoutUpdatingTimer = null;
    let shouldResetShippingSelection = false;
    let userHasChosenShippingMethod = false;
    let hasClearedInitialAutoSelection = false;
    let lastVisibleShippingMarkup = '';
    let lastVisibleShippingSelector = '';
    let funnelKitRefreshAttemptCount = 0;
    let funnelKitRefreshScheduled = false;
    let funnelKitDetectedAsLoaded = false;
    let suppressLockerModalUntil = 0;
    let lastShippingOptionsSignature = '';
    
    function debugLog(message, data) {
        if (checkoutConfig.debug) {
            console.log('[TCG Debug]', message, data || '');
        }
    }

    function serializeLogContext(context) {
        try {
            return JSON.stringify(context || {});
        } catch (e) {
            return JSON.stringify({ note: 'Failed to serialize context' });
        }
    }

    function sendFrontendLog(level, message, context) {
        if (!checkoutConfig.ajax_url || !checkoutConfig.nonce) {
            return;
        }

        // Info-level entries are dropped server-side unless TCGCONNECT_DEBUG is on;
        // don't spend an AJAX call on them in production.
        if (level === 'info' && !checkoutConfig.debug) {
            return;
        }

        $.ajax({
            url: checkoutConfig.ajax_url,
            type: 'POST',
            data: {
                action: 'tcgconnect_frontend_log',
                nonce: checkoutConfig.nonce,
                level: level || 'error',
                source: 'checkout-script',
                message: String(message || 'Unknown frontend error'),
                context: serializeLogContext(context || {})
            }
        });
    }

    function logFrontendError(message, context) {
        sendFrontendLog('error', message, context);
    }

    function logFrontendWarning(message, context) {
        sendFrontendLog('warning', message, context);
    }

    // Checkout events (shipping method changes, checkout refreshes) can repeat
    // rapidly; identical diagnostics within the window are sent only once so
    // the log stays readable and the buffer isn't flooded.
    const throttledLogSentAt = {};
    function logFrontendThrottled(level, message, context, throttleKey) {
        const key = level + '|' + (throttleKey || message);
        const now = Date.now();
        if (throttledLogSentAt[key] && (now - throttledLogSentAt[key]) < 30000) {
            return;
        }
        throttledLogSentAt[key] = now;
        sendFrontendLog(level, message, context);
    }

    // Snapshot of the trigger-chain state, attached to every map-flow
    // diagnostic so a single log line shows why the map did or didn't open.
    function getCheckoutDiagnosticContext(extra) {
        const $selected = getSelectedShippingMethodInputs().first();
        const base = {
            funnelkit: isFunnelKitCheckout(),
            blocks: $('.wc-block-components-radio-control__input').length > 0,
            shipping_input_count: getShippingMethodInputs().length,
            selected_method: getSelectedShippingMethodValue(),
            selected_label: $selected.length ? getShippingMethodLabel($selected) : '',
            user_has_chosen: userHasChosenShippingMethod,
            checkout_updating: isCheckoutUpdating,
            suppression_ms_left: Math.max(0, suppressLockerModalUntil - Date.now()),
            modal_in_dom: $(modalSelector).length > 0,
            modal_display: $(modalSelector).length ? String($(modalSelector).css('display')) : ''
        };
        return $.extend(base, extra || {});
    }

    // Safely set isCheckoutUpdating with auto-clear fallback
    // This prevents the flag from getting stuck true if the expected
    // updated_checkout or wc-blocks_checkout_context_change event never fires
    function setCheckoutUpdating(updating) {
        isCheckoutUpdating = updating;
        if (checkoutUpdatingTimer) {
            clearTimeout(checkoutUpdatingTimer);
            checkoutUpdatingTimer = null;
        }
        if (updating) {
            // Safety: auto-clear after 3 seconds in case no checkout event fires
            checkoutUpdatingTimer = setTimeout(function() {
                debugLog('Safety clearing isCheckoutUpdating flag (timeout)');
                isCheckoutUpdating = false;
                checkoutUpdatingTimer = null;
            }, 3000);
        }
    }

    function labelIndicatesLockerType(text) {
        const label = String(text || '').toLowerCase();
        return getLockerTypeFromServiceName(label) !== null;
    }

    function getLockerTypeFromServiceName(text) {
        const label = String(text || '').trim().toLowerCase();
        switch (label) {
            case 'tcg deliver to locker': return 'locker';
            case 'tcg deliver to kiosk': return 'kiosk';
            case 'tcg deliver to pickup point': return 'pickup point';
            default: return null;
        }
    }

    function getMethodSuffix(methodValue) {
        const value = String(methodValue || '').toLowerCase().trim();
        if (value.indexOf(':') !== -1) {
            const parts = value.split(':');
            return parts[parts.length - 1];
        }
        return value;
    }

    function getLockerTypeFromMethodValue(methodValue) {
        const suffix = getMethodSuffix(methodValue);
        if (suffix === '66' || suffix.includes('kiosk')) {
            return 'kiosk';
        }
        if (suffix === '67' || suffix.includes('pickup') || suffix === 'point' || suffix.includes('point')) {
            return 'pickup point';
        }
        if (suffix === '35' || suffix === 'locker' || suffix.includes('locker')) {
            return 'locker';
        }
        return null;
    }

    function isLockerMethodValue(methodValue) {
        return getLockerTypeFromMethodValue(methodValue) !== null;
    }

    function getShippingMethodLabel($input) {
        const $container = $input.closest('.wc-block-components-radio-control__option, .woocommerce-shipping-method, li');
        let $label = $container.find('.wc-block-components-radio-control__label').first();
        if (!$label.length) {
            $label = $container.find('label').filter(function() {
                return $(this).attr('for') === $input.attr('id') || $(this).find($input).length > 0;
            }).first();
        }
        const $name = ($label.length ? $label : $container).clone();
        const hasPrice = $name.find('.woocommerce-Price-amount, .amount').length > 0;
        $name.find('.woocommerce-Price-amount, .amount, .woocommerce-shipping-destination, .tax_label, input, ' + selectedLockerSelector).remove();
        const name = $name.text().trim();
        // Classic checkout separates the method name and price with a colon.
        return hasPrice ? name.replace(/:\s*$/, '').trim() : name;
    }

    function getSelectedShippingMethodLockerType() {
        const $selected = getSelectedShippingMethodInputs().first();
        if (!$selected.length) {
            return null;
        }

        return getLockerTypeFromServiceName(getShippingMethodLabel($selected));
    }

    function isFunnelKitCheckout() {
        if (checkoutConfig.is_funnelkit_checkout) {
            return true;
        }

        const body = document.body;
        if (body && (
            body.classList.contains('wfacp_checkout') ||
            body.classList.contains('wfacp_checkout_page') ||
            body.classList.contains('wfop_checkout')
        )) {
            return true;
        }

        return $('.wfacp_main_form, .wfacp_checkout_form, .wfacp_shipping_methods, form[name="wfacp_checkout"]').length > 0;
    }

    function getShippingMethodInputs() {
        const $classic = $(
            'input[type="radio"][name^="shipping_method"], ' +
            'input[type="radio"][name*="[shipping_method]"], ' +
            'input[type="radio"][name*="shipping_method"]'
        );

        // Blocks payment methods (and express-pay / saved-card options) render
        // with the same .wc-block-components-radio-control__input class as the
        // shipping rates, so an unscoped match here picks up the pre-checked
        // payment radio and reports IT as "the selected shipping method" —
        // which blocked the locker map from ever opening on layouts where the
        // payment options sit above the shipping options. Scope to the
        // shipping-rates control; only if that container is absent, fall back
        // to the broad match minus anything payment-named.
        let $blocks = $(
            '.wc-block-components-shipping-rates-control ' +
            '.wc-block-components-radio-control__input[type="radio"]'
        );
        if (!$blocks.length) {
            $blocks = $('.wc-block-components-radio-control__input[type="radio"]').filter(function() {
                const name = String($(this).attr('name') || '').toLowerCase();
                return name.indexOf('payment') === -1;
            });
        }

        return $classic.add($blocks).filter(function() {
            return !!$(this).val();
        });
    }

    function isShippingMethodInput($input) {
        if (!$input || !$input.length) {
            return false;
        }
        return getShippingMethodInputs().filter($input[0]).length > 0;
    }

    function getSelectedShippingMethodInputs() {
        return getShippingMethodInputs().filter(':checked');
    }

    function getSelectedShippingMethodValue() {
        const $selected = getSelectedShippingMethodInputs().first();
        return $selected.length ? $selected.val() : '';
    }

    function shippingMethodIsCurrentlySelected(methodValue) {
        if (!methodValue) {
            return false;
        }
        // Any checked shipping input may carry the value — never trust just the
        // first checked radio in DOM order (multi-package checkouts, stray
        // radio groups).
        return getSelectedShippingMethodInputs().filter(function() {
            return String($(this).val()) === String(methodValue);
        }).length > 0;
    }

    let lastShippingInteractionAt = 0;
    let lastAnyInteractionAt = 0;

    // Any trusted interaction anywhere on the page. Used to tell "the customer
    // clicked something and the map didn't open" (worth a diagnostic log) apart
    // from "the page auto-selected a method at load" (routine, not logged).
    $(document).on('pointerdown mousedown touchstart keydown', function(event) {
        if (event && event.originalEvent && event.originalEvent.isTrusted !== false) {
            lastAnyInteractionAt = Date.now();
        }
    });

    // Record genuine interactions with the shipping-options UI. Checkout
    // builders (FunnelKit) and themes often select the radio programmatically
    // and re-fire 'change' via jQuery — those events carry no originalEvent,
    // so trust alone can't tell "the customer picked this" from "the page
    // auto-selected this". A recent real click/keypress on the shipping area
    // is the missing signal.
    $(document).on(
        'pointerdown mousedown touchstart keydown',
        '#shipping_method, .woocommerce-shipping-methods, ' +
        '.wfacp_shipping_methods, .wfacp_shipping_table, ' +
        '.wc-block-components-shipping-rates-control, ' +
        '.wc-block-components-radio-control__option, ' +
        'input[type="radio"][name*="shipping_method"]',
        function(event) {
            if (isUserInitiatedEvent(event)) {
                lastShippingInteractionAt = Date.now();
            }
        }
    );

    function isUserInitiatedEvent(event) {
        const originalEvent = event && event.originalEvent;
        if (!!originalEvent && originalEvent.isTrusted !== false) {
            return true;
        }
        // Programmatic event (no originalEvent / untrusted): treat it as
        // user-initiated when it immediately follows a real interaction with
        // the shipping options, since builders relay the customer's click as
        // a scripted change event.
        return (Date.now() - lastShippingInteractionAt) < 2000;
    }

    function normaliseLockerServiceType(serviceType) {
        const type = String(serviceType || '').toLowerCase().trim();
        if (type === 'kiosk') {
            return 'kiosk';
        }
        if (type === 'pickup' || type === 'point' || type === 'pickup point') {
            return 'pickup point';
        }
        return 'locker';
    }

    function resolveSelectedLockerType() {
        return getSelectedShippingMethodLockerType();
    }

    function hasSavedLockerForMethod(methodValue) {
        const selectedLocker = getSelectedLocker();
        if (!selectedLocker || !selectedLocker.code) {
            return false;
        }

        const selectedType = resolveSelectedLockerType(methodValue);
        if (!selectedType) {
            return false;
        }

        const savedType = normaliseLockerServiceType(selectedLocker.serviceType);
        return selectedType === savedType;
    }

    function getShippingMarkupContainer() {
        const selectors = [
            '.wfacp_shipping_methods',
            '.wfacp_shipping_table',
            '.woocommerce-shipping-methods',
            '#shipping_method',
            '.wc-block-components-shipping-rates-control__package',
            '.wc-block-checkout__shipping-option',
            '.wc-block-components-totals-shipping'
        ];

        for (let i = 0; i < selectors.length; i += 1) {
            const $container = $(selectors[i]).first();
            if ($container.length) {
                return {
                    $element: $container,
                    selector: selectors[i]
                };
            }
        }

        return {
            $element: $(),
            selector: ''
        };
    }

    function cacheVisibleShippingMarkup() {
        const container = getShippingMarkupContainer();
        if (!container.$element.length) {
            return;
        }

        const html = container.$element.html();
        if (typeof html !== 'string' || html.trim() === '') {
            return;
        }

        lastVisibleShippingMarkup = html;
        lastVisibleShippingSelector = container.selector;
    }

    function ensureShippingPlaceholderVisible() {
        if (!isFunnelKitCheckout() || !isCheckoutUpdating || !lastVisibleShippingMarkup) {
            return;
        }

        const container = getShippingMarkupContainer();
        if (!container.$element.length) {
            return;
        }

        const currentHtml = container.$element.html();
        if (typeof currentHtml === 'string' && currentHtml.trim() !== '') {
            return;
        }

        container.$element
            .attr('data-tcgconnect-placeholder', '1')
            .css('opacity', '0.6')
            .html(lastVisibleShippingMarkup);

        debugLog('Restored cached shipping markup while checkout updates', {
            selector: container.selector || lastVisibleShippingSelector
        });
    }

    function clearShippingPlaceholderState() {
        const container = getShippingMarkupContainer();
        if (!container.$element.length) {
            return;
        }

        if (container.$element.attr('data-tcgconnect-placeholder') === '1') {
            container.$element.removeAttr('data-tcgconnect-placeholder').css('opacity', '');
        }
    }

    function triggerCheckoutRefresh(reason) {
        debugLog('Triggering checkout refresh', { reason: reason || 'manual' });
        showLoadingIndicator();
        setCheckoutUpdating(true);
        cacheVisibleShippingMarkup();
        setTimeout(ensureShippingPlaceholderVisible, 50);

        if (typeof $('body').trigger === 'function') {
            $('body').trigger('update_checkout');
        }

        if (window.wp && window.wp.data) {
            try {
                const dispatch = window.wp.data.dispatch('wc/store/checkout');
                if (dispatch && typeof dispatch.__internalSetIdle === 'function') {
                    dispatch.__internalSetIdle();
                }
            } catch (e) {
                debugLog('WC Blocks checkout refresh dispatch failed', e);
            }
        }
    }

    function needsFunnelKitShippingRefresh() {
        if (!isFunnelKitCheckout()) {
            return false;
        }

        const hasInputs = hasShippingOptions();
        if (hasInputs) {
            return false;
        }

        const container = getShippingMarkupContainer();
        if (container.$element.length === 0) {
            return false;
        }

        const html = container.$element.html();
        return typeof html !== 'string' || html.trim() === '';
    }

    function scheduleFunnelKitShippingRefresh(reason) {
        if (!isFunnelKitCheckout()) {
            return;
        }

        if (funnelKitRefreshScheduled) {
            return;
        }

        if (!needsFunnelKitShippingRefresh()) {
            return;
        }

        if (funnelKitRefreshAttemptCount >= 6) {
            debugLog('Skipped FunnelKit shipping refresh after max attempts', {
                reason: reason || 'unknown'
            });
            return;
        }

        funnelKitRefreshScheduled = true;
        funnelKitRefreshAttemptCount += 1;

        setTimeout(function() {
            funnelKitRefreshScheduled = false;
            triggerCheckoutRefresh(reason || 'funnelkit-loaded');
        }, 120);
    }

    function watchForFunnelKitCheckoutLoad() {
        if (funnelKitDetectedAsLoaded || !isFunnelKitCheckout()) {
            return;
        }

        const hasLoadedMarkup = $('.wfacp_main_form, .wfacp_checkout_form, .wfacp_shipping_methods, .wfacp_shipping_table').length > 0;
        if (!hasLoadedMarkup) {
            return;
        }

        funnelKitDetectedAsLoaded = true;
        debugLog('FunnelKit checkout detected as loaded');
        scheduleFunnelKitShippingRefresh('funnelkit-checkout-loaded');
    }

    function resyncCheckoutDom(reason) {
        hideLoadingIndicator();
        setCheckoutUpdating(false);
        clearShippingPlaceholderState();
        cacheVisibleShippingMarkup();
        syncShippingSelectionState();
        clearAutoSelectionAfterRateChange(reason);
        checkForSelectedLockerMethod();
        initializeLockerDisplays();

        debugLog('Checkout DOM resynced', {
            reason: reason || 'manual',
            funnelkit: isFunnelKitCheckout(),
            shippingMethodCount: getShippingMethodInputs().length
        });

        if (getShippingMethodInputs().length > 0) {
            funnelKitRefreshAttemptCount = 0;
        }
    }

    function injectMapModalStyles() {
        if (mapStylesInjected) return;
        mapStylesInjected = true;
        const modalScope = modalSelector;
        const css = `
            ${modalScope} {
                display: none;
                position: fixed;
                z-index: 9999;
                left: 0;
                top: 0;
                width: 100%;
                height: 100%;
                overflow: auto;
                background-color: rgba(0,0,0,0.4);
            }
            ${modalScope} .${domClasses.modalContent} {
                background-color: #fefefe;
                margin: 5% auto;
                padding: 0;
                border: none;
                border-radius: 8px;
                width: 90%;
                max-width: 1200px;
                height: 80%;
                position: relative;
                overflow: hidden;
                display: flex;
                flex-direction: column;
            }
            ${modalScope} .${domClasses.close} {
                color: #aaa;
                float: right;
                font-size: 28px;
                font-weight: bold;
                position: absolute;
                right: 15px;
                top: 10px;
                z-index: 10000;
                cursor: pointer;
            }
            ${modalScope} .${domClasses.close}:hover,
            ${modalScope} .${domClasses.close}:focus {
                color: black;
                text-decoration: none;
            }
            ${modalScope} .${domClasses.mapContainer} {
                flex: 1;
                display: flex;
                min-height: 0;
                overflow: hidden;
            }
            ${modalScope} .${domClasses.mapSidebar} {
                width: 300px;
                min-width: 300px;
                padding: 20px;
                background: #f8f9fa;
                border-right: 1px solid #dee2e6;
                overflow-y: auto;
            }
            ${modalScope} .${domClasses.mapCanvas} {
                flex: 1;
                min-height: 0;
                min-width: 0;
            }
            ${modalScope} .${domClasses.lockerItem} {
                padding: 10px;
                margin-bottom: 10px;
                border: 1px solid #ddd;
                border-radius: 5px;
                cursor: pointer;
                transition: background-color 0.2s;
            }
            ${modalScope} .${domClasses.lockerItem}:hover {
                background-color: #e9ecef;
            }
            ${modalScope} .${domClasses.lockerItem}.selected {
                background-color: #007cba;
                color: white;
            }
            ${modalScope} .${domClasses.lockerName} {
                font-weight: bold;
                margin-bottom: 5px;
            }
            ${modalScope} .${domClasses.lockerAddress} {
                font-size: 0.9em;
                color: #666;
            }
            ${modalScope} .${domClasses.lockerItem}.selected .${domClasses.lockerAddress} {
                color: #ccc;
            }
        `;
        if (!document.getElementById(domIds.mapStyle)) {
            const style = document.createElement('style');
            style.id = domIds.mapStyle;
            style.appendChild(document.createTextNode(css));
            document.head.appendChild(style);
        }
    }

    function loadStyleOnce(id, href) {
        return new Promise(function(resolve, reject) {
            const existing = document.getElementById(id);
            if (existing) { resolve(); return; }
            const link = document.createElement('link');
            link.id = id;
            link.rel = 'stylesheet';
            link.href = href;
            link.onload = resolve;
            link.onerror = function() { reject(new Error('Failed to load ' + href)); };
            document.head.appendChild(link);
        });
    }

    function loadScriptOnce(id, src) {
        return new Promise(function(resolve, reject) {
            const existing = document.getElementById(id);
            if (existing) {
                if (existing.dataset.loaded === '1') { resolve(); return; }
                existing.addEventListener('load', resolve, { once: true });
                existing.addEventListener('error', reject, { once: true });
                return;
            }
            const script = document.createElement('script');
            script.id = id;
            script.src = src;
            script.async = true;
            script.defer = true;
            script.onload = function() { script.dataset.loaded = '1'; resolve(); };
            script.onerror = function() { reject(new Error('Failed to load ' + src)); };
            document.head.appendChild(script);
        });
    }

    function loadMapAssets() {
        injectMapModalStyles();

        const hasLeaflet = (typeof window.L !== 'undefined');
        const hasCluster = (hasLeaflet && typeof window.L.markerClusterGroup === 'function');

        if (hasLeaflet && hasCluster) {
            return Promise.resolve();
        }

        if (mapAssetsPromise) {
            return mapAssetsPromise;
        }

        // Leaflet + MarkerCluster are bundled with the plugin (assets/vendor/) —
        // loading them from a CDN is disallowed for WordPress.org plugins.
        const vendorBaseUrl = (checkoutConfig.plugin_url || '') + 'assets/vendor/';

        mapAssetsPromise = new Promise(function(resolve, reject) {
            const tasks = [];
            if (!hasLeaflet) {
                tasks.push(loadStyleOnce('tcgconnect-leaflet-css', vendorBaseUrl + 'leaflet/leaflet.css'));
            }
            if (!hasCluster) {
                tasks.push(loadStyleOnce('tcgconnect-leaflet-markercluster-css', vendorBaseUrl + 'leaflet.markercluster/MarkerCluster.css'));
                tasks.push(loadStyleOnce('tcgconnect-leaflet-markercluster-default-css', vendorBaseUrl + 'leaflet.markercluster/MarkerCluster.Default.css'));
            }

            Promise.all(tasks).then(function() {
                if (!hasLeaflet) {
                    return loadScriptOnce('tcgconnect-leaflet-js', vendorBaseUrl + 'leaflet/leaflet.js');
                }
            }).then(function() {
                if (!hasCluster) {
                    return loadScriptOnce('tcgconnect-leaflet-markercluster-js', vendorBaseUrl + 'leaflet.markercluster/leaflet.markercluster.js');
                }
            }).then(function() {
                resolve();
            }).catch(function(err) {
                reject(err);
            });
        });

        mapAssetsPromise = mapAssetsPromise.catch(function(err) {
            mapAssetsPromise = null;
            throw err;
        });

        return mapAssetsPromise;
    }
    
    clearSelectedLocker();
    
    function createLoadingIndicator() {
        return $('<div class="' + domClasses.loadingIndicator + '" style="display:none; text-align:center; margin:10px 0;">' +
            '<span class="spinner" style="display:inline-block; width:16px; height:16px; border:2px solid #ddd; border-top:2px solid #007cba; border-radius:50%; animation:spin 1s linear infinite;"></span>' +
            ' <span style="margin-left:8px;">Loading shipping rates...</span>' +
            '</div>');
    }
    
    if (!$('#' + domIds.spinnerStyle).length) {
        $('head').append('<style id="' + domIds.spinnerStyle + '">@keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }</style>');
    }
    
    function showLoadingIndicator() {
        if (isLoadingRates) return;
        
        isLoadingRates = true;
        cacheVisibleShippingMarkup();
        
        let $shippingContainer = $('.woocommerce-shipping-methods, #shipping_method');
        if ($shippingContainer.length === 0) {
            $shippingContainer = $('.wfacp_shipping_methods, .wfacp_shipping_table').first();
        }
        
        if ($shippingContainer.length === 0) {
            $shippingContainer = $('.shop_table.woocommerce-checkout-review-order-table tbody');
        }
        
        if ($shippingContainer.length > 0) {
            $('.' + domClasses.loadingIndicator).remove();
            
            let $indicator = createLoadingIndicator();
            $shippingContainer.before($indicator);
            $indicator.show();
        }
    }
    
    function hideLoadingIndicator() {
        isLoadingRates = false;
        $('.' + domClasses.loadingIndicator).fadeOut(300, function() {
            $(this).remove();
        });
    }

    function clearShippingMethodSelection(reason) {
        debugLog('Clearing selected shipping method', { reason: reason || 'unspecified' });

        const $inputs = getShippingMethodInputs();
        if ($inputs.length) {
            $inputs.prop('checked', false).removeAttr('checked').attr('aria-checked', 'false');
        }

        // Only clear the shipping options' visual state — payment methods use
        // the same radio-control classes and must keep their selection.
        const $blocks = $inputs.filter('.wc-block-components-radio-control__input[type="radio"]');
        $blocks.closest('.wc-block-components-radio-control__option')
            .removeClass('is-selected wc-block-components-radio-control__option--checked')
            .attr('aria-checked', 'false');
        $blocks.closest('[role="radio"]').attr('aria-checked', 'false');

        $('input[type="hidden"][name^="shipping_method["]').val('');
        $(selectedLockerSelector).html('');
        clearSelectedLocker();
        $(modalSelector).hide();
        userHasChosenShippingMethod = false;
        syncShippingSelectionState();
    }

    function clearAutoSelectedShippingMethod(reason, force) {
        if (!hasShippingOptions()) {
            syncShippingSelectionState();
            return;
        }

        if (!hasSelectedShippingMethod()) {
            syncShippingSelectionState();
            return;
        }

        if (!force && userHasChosenShippingMethod) {
            syncShippingSelectionState();
            return;
        }

        clearShippingMethodSelection(reason || 'auto-selected-shipping-method');
    }

    function hasShippingOptions() {
        return getShippingMethodInputs().length > 0;
    }

    function getShippingOptionsSignature() {
        return getShippingMethodInputs().map(function() {
            const $input = $(this);
            const value = $input.val() || '';
            const label = $input.closest('.wc-block-components-radio-control__option, .woocommerce-shipping-method, li').text() || '';
            return String(value) + '|' + String(label).replace(/\s+/g, ' ').trim();
        }).get().join('||');
    }

    function clearAutoSelectionAfterRateChange(reason) {
        const signature = getShippingOptionsSignature();

        if (!signature) {
            lastShippingOptionsSignature = '';
            return;
        }

        if (signature === lastShippingOptionsSignature) {
            return;
        }

        lastShippingOptionsSignature = signature;

        if (userHasChosenShippingMethod) {
            return;
        }

        setTimeout(function() {
            clearAutoSelectedShippingMethod(reason || 'rates-changed');
        }, 80);
    }

    function hasSelectedShippingMethod() {
        return getSelectedShippingMethodInputs().length > 0;
    }

    function getPlaceOrderButtons() {
        return $('#place_order, .wc-block-components-checkout-place-order-button');
    }

    function renderShippingSelectionNotice(showNotice) {
        const noticeId = domIds.shippingNotice;
        const noticeHtml = '<div id="' + noticeId + '" class="woocommerce-error" style="margin-top:10px;">Please select a shipping method before placing your order.</div>';
        const $existing = $('#' + noticeId);

        if (!showNotice) {
            $existing.remove();
            return;
        }

        if ($existing.length) {
            return;
        }

        let $target = $('.woocommerce-shipping-methods, #shipping_method, .wfacp_shipping_methods, .wfacp_shipping_table').first();
        if (!$target.length) {
            $target = $('.wc-block-components-shipping-rates-control__package, .wc-block-checkout__shipping-option, .wc-block-components-totals-shipping').first();
        }
        if (!$target.length) {
            $target = $('.wfacp_order_review, .wfacp_order_summary, .wfacp_main_form').first();
        }
        if (!$target.length) {
            $target = $('.woocommerce-checkout-review-order-table, .wc-block-checkout').first();
        }

        if ($target.length) {
            $target.after(noticeHtml);
        }
    }

    function syncShippingSelectionState() {
        const hasOptions = hasShippingOptions();
        const hasSelectedMethod = hasSelectedShippingMethod();
        const requiresSelection = hasOptions && !hasSelectedMethod;
        const $buttons = getPlaceOrderButtons();

        $buttons.prop('disabled', requiresSelection);
        $buttons.attr('aria-disabled', requiresSelection ? 'true' : 'false');
        renderShippingSelectionNotice(requiresSelection);

        debugLog('Shipping selection state synced', {
            hasOptions: hasOptions,
            hasSelectedMethod: hasSelectedMethod,
            requiresSelection: requiresSelection
        });
    }

    function invalidateShippingSelection(force) {
        if (!hasShippingOptions()) {
            syncShippingSelectionState();
            return;
        }

        if (!force && userHasChosenShippingMethod) {
            syncShippingSelectionState();
            return;
        }

        clearShippingMethodSelection(force ? 'forced-invalidation' : 'invalidation');
        setTimeout(syncShippingSelectionState, 150);
    }
    
    let addressChangeTimer = null;
    
    function handleAddressChange() {
        if (addressChangeTimer) {
            clearTimeout(addressChangeTimer);
        }

        showLoadingIndicator();
        setCheckoutUpdating(true);
        setTimeout(ensureShippingPlaceholderVisible, 50);
        shouldResetShippingSelection = true;
        userHasChosenShippingMethod = false;

        addressChangeTimer = setTimeout(function() {
            triggerCheckoutRefresh('address-change');
        }, 1000);
    }
    
    $(document).on('change input', 'input[name^="shipping_"], input[name^="billing_"], #shipping-address_2, #billing-address_2, #shipping .wc-block-components-address-form__address_2-hidden-input, #billing .wc-block-components-address-form__address_2-hidden-input', function() {
        const fieldName = ($(this).attr('name') || '').toLowerCase();
        if (fieldName.includes('address') || 
            fieldName.includes('city') || 
            fieldName.includes('postcode') ||
            fieldName.includes('state')) {
            handleAddressChange();
        } else {
            // Blocks inputs might not have name attributes; trigger when matching IDs/selectors above
            const id = $(this).attr('id') || '';
            if (id.endsWith('-address_2') || id.endsWith('-city') || id.endsWith('-postcode') || id.endsWith('-state')) {
                handleAddressChange();
            }
        }
    });
    
    $(document).on('updated_checkout', function() {
        // Allow a brief delay for WooCommerce to finish re-selecting radio buttons
        // before clearing the flag, so handleShippingMethodChange won't re-open the map
        setTimeout(function() {
            setCheckoutUpdating(false);
        }, 500);
        if (shouldResetShippingSelection) {
            setTimeout(function() {
                clearAutoSelectedShippingMethod('address-updated', true);
            }, 80);
            shouldResetShippingSelection = false;
        } else {
            resyncCheckoutDom('updated_checkout');
            if (!hasClearedInitialAutoSelection) {
                setTimeout(function() {
                    clearAutoSelectedShippingMethod('initial-auto-selection');
                    hasClearedInitialAutoSelection = true;
                }, 80);
            }
        }
    });
    
    $(document).on('wc-blocks_checkout_context_change', function() {
        setTimeout(function() {
            setCheckoutUpdating(false);
        }, 500);
        if (shouldResetShippingSelection) {
            setTimeout(function() {
                clearAutoSelectedShippingMethod('blocks-address-updated', true);
            }, 80);
            shouldResetShippingSelection = false;
        } else {
            resyncCheckoutDom('wc-blocks_checkout_context_change');
            if (!hasClearedInitialAutoSelection) {
                setTimeout(function() {
                    clearAutoSelectedShippingMethod('initial-blocks-auto-selection');
                    hasClearedInitialAutoSelection = true;
                }, 80);
            }
        }
    });

    if (window.MutationObserver) {
        const observer = new MutationObserver(function(mutations) {
            mutations.forEach(function(mutation) {
                if (mutation.type === 'childList') {
                    watchForFunnelKitCheckoutLoad();
                    if (isCheckoutUpdating) {
                        setTimeout(ensureShippingPlaceholderVisible, 0);
                    }
                    if (isFunnelKitCheckout()) {
                        setTimeout(function() {
                            scheduleFunnelKitShippingRefresh('mutation-observer');
                        }, 0);
                    }
                    if ($(mutation.target).find('.wc-block-components-radio-control__input').length > 0) {
                        setTimeout(checkForSelectedLockerMethod, 200);
                    }
                }
            });
        });
        
        setTimeout(function() {
            const checkoutContainer = document.querySelector('.wc-block-checkout') || 
                                    document.querySelector('#checkout') ||
                                    document.body;
            if (checkoutContainer) {
                observer.observe(checkoutContainer, {
                    childList: true,
                    subtree: true
                });
            }
        }, 1000);
    }
    
    function checkForSelectedLockerMethod() {
        setTimeout(function() {
            let selectedMethod = getSelectedShippingMethodValue();

            if (!userHasChosenShippingMethod) {
                return;
            }
            
            if (selectedMethod && resolveSelectedLockerType(selectedMethod)) {
                debugLog('Locker method already selected on checkout update');
                if (hasSavedLockerForMethod(selectedMethod)) {
                    const savedLocker = getSelectedLocker();
                    updateSelectedLockerDisplay(
                        savedLocker.code,
                        savedLocker.name,
                        savedLocker.serviceType
                    );
                    return;
                }
                if (!isCheckoutUpdating) {
                    handleShippingMethodChange(selectedMethod);
                }
            }
        }, 500);
    }
    
    $(document).on('change', 'input[type="radio"][name*="shipping_method"]', function(event) {
        debugLog('Classic shipping method changed', $(this).val());
        if ($(this).is(':checked') && isUserInitiatedEvent(event)) {
            userHasChosenShippingMethod = true;
        }
        syncShippingSelectionState();
        if ($(this).is(':checked')) {
            handleShippingMethodChange($(this).val());
        }
    });

    $(document).on('change', '.wc-block-components-radio-control__input', function(event) {
        let $this = $(this);
        let name = $this.attr('name');
        let value = $this.val();

        // Payment-method radios share this class; their changes must never
        // reach the shipping logic (which would hide an open locker modal).
        if (!isShippingMethodInput($this)) {
            debugLog('Ignoring non-shipping blocks radio change', { name: name, value: value });
            return;
        }

        debugLog('Blocks radio changed', { name: name, value: value, checked: $this.is(':checked') });

        if ($this.is(':checked')) {
            if (isUserInitiatedEvent(event)) {
                userHasChosenShippingMethod = true;
            }
            syncShippingSelectionState();
            handleShippingMethodChange(value);
        } else {
            syncShippingSelectionState();
        }
    });

    $(document).on('click', '.wc-block-components-radio-control__option', function() {
        let $option = $(this);
        let input = $option.find('.wc-block-components-radio-control__input');
        let labelText = $option.find('.wc-block-components-radio-control__label').text();

        if (input.length && !isShippingMethodInput(input)) {
            return;
        }

        debugLog('Blocks option clicked', { labelText: labelText, hasInput: input.length > 0 });

        if (input.length) {
            setTimeout(function() {
                if (input.is(':checked')) {
                    userHasChosenShippingMethod = true;
                    syncShippingSelectionState();
                    handleShippingMethodChange(input.val());
                }
            }, 50);
        }
    });

    $(document).on('checkout_place_order', 'form.checkout', function() {
        syncShippingSelectionState();

        if (hasShippingOptions() && !hasSelectedShippingMethod()) {
            $('html, body').animate({
                scrollTop: Math.max($('#' + domIds.shippingNotice).offset()?.top - 120 || 0, 0)
            }, 200);
            return false;
        }
    });

    $(document).on('click', '.wc-block-components-checkout-place-order-button', function(event) {
        syncShippingSelectionState();

        if (hasShippingOptions() && !hasSelectedShippingMethod()) {
            event.preventDefault();
            event.stopImmediatePropagation();
            const notice = document.getElementById(domIds.shippingNotice);
            if (notice && typeof notice.scrollIntoView === 'function') {
                notice.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            return false;
        }
    });
    
    function handleShippingMethodChange(selectedMethod) {
        debugLog('handleShippingMethodChange called', { selectedMethod: selectedMethod, isCheckoutUpdating: isCheckoutUpdating });

        if (!userHasChosenShippingMethod || !shippingMethodIsCurrentlySelected(selectedMethod)) {
            debugLog('Skipping shipping method handler without an explicit current selection', {
                selectedMethod: selectedMethod,
                userHasChosenShippingMethod: userHasChosenShippingMethod,
                currentSelectedMethod: getSelectedShippingMethodValue()
            });
            // If the blocked method was a locker-type rate, the customer just
            // lost the map — record why in the diagnostic logs. Page-load
            // auto-selections (no interaction anywhere in the last 5s) are
            // routine and intentionally kept out of the logs.
            const gateReason = !userHasChosenShippingMethod ? 'no-user-interaction' : 'method-not-currently-selected';
            const recentlyInteracted = (Date.now() - lastAnyInteractionAt) < 5000;
            if (getLockerTypeFromMethodValue(selectedMethod) !== null &&
                (gateReason !== 'no-user-interaction' || recentlyInteracted)) {
                logFrontendThrottled(
                    'warning',
                    'Locker map not opened: shipping change gated',
                    getCheckoutDiagnosticContext({
                        gate: gateReason,
                        changed_method: selectedMethod,
                        ms_since_any_interaction: lastAnyInteractionAt ? Date.now() - lastAnyInteractionAt : -1
                    }),
                    'gated:' + selectedMethod
                );
            }
            $(modalSelector).hide();
            return;
        }

        const selectedLockerType = getSelectedShippingMethodLockerType();
        const isLockerType = selectedLockerType !== null;
        const detectionSource = isLockerType ? 'exact selected label' : '';

        debugLog('Locker detection result', { isLockerType: isLockerType, detectionSource: detectionSource, isCheckoutUpdating: isCheckoutUpdating });

        if (isLockerType && !isCheckoutUpdating) {
            if (Date.now() < suppressLockerModalUntil) {
                debugLog('Skipping locker modal reopen during suppression window');
                if (hasSavedLockerForMethod(selectedMethod)) {
                    const savedLocker = getSelectedLocker();
                    updateSelectedLockerDisplay(
                        savedLocker.code,
                        savedLocker.name,
                        savedLocker.serviceType
                    );
                }
                return;
            }
            if (hasSavedLockerForMethod(selectedMethod)) {
                debugLog('Locker already selected for current method; not reopening modal');
                const savedLocker = getSelectedLocker();
                updateSelectedLockerDisplay(
                    savedLocker.code,
                    savedLocker.name,
                    savedLocker.serviceType
                );
                return;
            }
            tryShowTcglModal(selectedLockerType || getDesiredLockerType(selectedMethod));
        } else if (isLockerType && isCheckoutUpdating) {
            // Normally recovered by checkForSelectedLockerMethod after the
            // refresh completes — logged so a failed recovery is traceable.
            logFrontendThrottled(
                'warning',
                'Locker map open deferred: checkout is updating',
                getCheckoutDiagnosticContext({ changed_method: selectedMethod }),
                'deferred:' + selectedMethod
            );
        } else if (!isLockerType) {
            if (typeof TcglModal !== 'undefined' && TcglModal) {
                TcglModal.style.display = 'none';
            }
            $(modalSelector).hide();
        }
    }
    
    function tryShowTcglModal(type) {
        showLockerMap(type);
    }
    
    function showLockerMap(type) {
        const selectedType = getSelectedShippingMethodLockerType();
        if (!selectedType) return;
        currentLockerType = selectedType;
        const selectedMethod = getSelectedShippingMethodValue();
        const selectionStillMatches = function() {
            return getSelectedShippingMethodValue() === selectedMethod &&
                getSelectedShippingMethodLockerType() === selectedType;
        };
        mapInitAttempts = 0;
        debugLog('showLockerMap called', { type: currentLockerType });
        loadMapAssets().then(function() {
            if (!selectionStillMatches()) return;
            if ($(modalSelector).length === 0) {
                createMapModal();
            }
            $(modalSelector).show();
            // Debug-only breadcrumb: confirms in the diagnostic logs that the
            // trigger chain got as far as opening the modal.
            logFrontendThrottled(
                'info',
                'Locker map modal opened',
                getCheckoutDiagnosticContext({ locker_type: currentLockerType }),
                'map-opened'
            );
            setTimeout(function() {
                if (!selectionStillMatches()) return;
                initializeMap();
                const map = getMapInstance();
                if (map && typeof map.invalidateSize === 'function') {
                    map.invalidateSize();
                }
                // Second invalidation after layout has fully settled
                setTimeout(function() {
                    const currentMap = getMapInstance();
                    if (currentMap && typeof currentMap.invalidateSize === 'function') {
                        currentMap.invalidateSize();
                    }
                }, 300);
            }, 200);
        }).catch(function(err) {
            if (!selectionStillMatches()) return;
            debugLog('Failed to load map assets', err);
            logFrontendError('Failed to load map assets', { error: err && err.message ? err.message : String(err) });
            if ($(modalSelector).length === 0) {
                createMapModal();
            }
            $(modalSelector).show();
            $(lockerListSelector).html('<div style="color: #e74c3c; padding: 20px; text-align: center;">Unable to load map assets. Please refresh and try again.</div>');
        });
    }
    
    function createMapModal() {
        const modalHtml = `
            <div id="${domIds.modal}" class="${domClasses.modal}">
                <div class="${domClasses.modalContent}">
                    <span class="${domClasses.close}">&times;</span>
                    <div class="${domClasses.mapContainer}">
                        <div class="${domClasses.mapSidebar}">
                            <h4 style="margin-top: 0;">Select a Pickup Point</h4>
                            <div style="margin-bottom: 15px;">
                                <input type="text" id="${domIds.searchInput}" placeholder="Search by address, city, or locker name..." 
                                       style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 3px; font-size: 14px;">
                            </div>
                            <div id="${domIds.lockerList}">
                                <div style="text-align: center; padding: 20px;">
                                    <span class="spinner" style="display:inline-block; width:20px; height:20px; border:2px solid #ddd; border-top:2px solid #007cba; border-radius:50%; animation:spin 1s linear infinite;"></span>
                                    <br><br>Loading pickup points...
                                </div>
                            </div>
                        </div>
                        <div id="${domIds.map}" class="${domClasses.mapCanvas}"></div>
                    </div>
                </div>
            </div>
        `;
        
        $('body').append(modalHtml);
        
        $(modalSelector + ' .' + domClasses.close).on('click', function() {
            $(modalSelector).hide();
        });
        
        $(modalSelector).on('click', function(e) {
            if (e.target === this) {
                $(this).hide();
            }
        });
    }
    
    let mapInitAttempts = 0;

    function initializeMap() {
        if (!getSelectedShippingMethodLockerType()) return;
        if (typeof L === 'undefined') {
            debugLog('Leaflet not loaded yet, retrying...');
            if (mapInitAttempts++ < 20) {
                setTimeout(initializeMap, 500);
            } else {
                debugLog('Leaflet failed to load after max retries');
                logFrontendError('Leaflet failed to load after max retries');
                $(lockerListSelector).html('<div style="color: #e74c3c; padding: 20px; text-align: center;">Map library failed to load. Please refresh the page.</div>');
            }
            return;
        }

        const existingMap = getMapInstance();
        if (existingMap) {
            // Map already exists, just reload lockers and invalidate
            existingMap.invalidateSize();
            loadLockers(currentLockerType);
            return;
        }

        // Check that the map container has valid dimensions
        const mapContainer = document.getElementById(domIds.map);
        if (!mapContainer) {
            debugLog('Map container not found, retrying...', { selector: mapSelector });
            if (mapInitAttempts++ < 20) {
                setTimeout(initializeMap, 300);
            }
            return;
        }

        const rect = mapContainer.getBoundingClientRect();
        if (rect.width === 0 || rect.height === 0) {
            if (mapInitAttempts++ < 20) {
                debugLog('Map container has zero dimensions, retrying...', { width: rect.width, height: rect.height });
                setTimeout(initializeMap, 300);
                return;
            }
            // Theme/builder CSS is collapsing the modal. Previously this gave
            // up silently with the sidebar stuck on "Loading pickup points...".
            // Initialise anyway — Leaflet tolerates a zero-size container and
            // the scheduled invalidateSize() calls recover the tiles once CSS
            // gives it room — and record the failure in the diagnostic logs.
            logFrontendError(
                'Locker map container has zero dimensions after max retries; initializing anyway',
                getCheckoutDiagnosticContext({ width: rect.width, height: rect.height })
            );
        }

        debugLog('Initializing map in container', { width: rect.width, height: rect.height });

        try {
            const map = L.map(domIds.map).setView([-26.2041, 28.0473], 6);
            setMapInstance(map);

            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors'
            }).addTo(map);

            // Extra invalidation after tiles start loading
            setTimeout(function() {
                const currentMap = getMapInstance();
                if (currentMap) { currentMap.invalidateSize(); }
            }, 500);

            loadLockers(currentLockerType);
        } catch (error) {
            debugLog('Error initializing map:', error);
            logFrontendError('Error initializing map', { error: error && error.message ? error.message : String(error) });
            setMapInstance(null);
            if (mapInitAttempts++ < 10) {
                setTimeout(initializeMap, 1000);
            }
        }
    }
    
    function getDesiredLockerType() {
        return getSelectedShippingMethodLockerType();
    }

    function getSelectedCheckoutProvince() {
        const selectors = [
            '#shipping_state:visible',
            '#shipping-state:visible',
            'select[name="shipping_state"]:visible',
            'input[name="shipping_state"]:visible',
            '#billing_state:visible',
            '#billing-state:visible',
            'select[name="billing_state"]:visible',
            'input[name="billing_state"]:visible',
            '#shipping_state',
            '#shipping-state',
            '[name="shipping_state"]',
            '#billing_state',
            '#billing-state',
            '[name="billing_state"]'
        ];

        for (let index = 0; index < selectors.length; index++) {
            const $field = $(selectors[index]).first();
            if (!$field.length) {
                continue;
            }

            const value = String($field.val() || '').trim();
            if (value !== '') {
                return value;
            }
        }

        return '';
    }

    function loadLockers(type) {
        if (!getSelectedShippingMethodLockerType()) return;
        // Abort any previous request
        if (lockersXHR && typeof lockersXHR.abort === 'function') {
            try { lockersXHR.abort(); } catch(e) {}
            lockersXHR = null;
        }
        const desiredType = type || getDesiredLockerType();
        const province = getSelectedCheckoutProvince();
        debugLog('Loading delivery locations', { deliveryAddressType: desiredType, province: province });
        const reqId = ++lockersRequestSeq;
        // Show a light loading state in the list
        $(lockerListSelector).html('<div style="text-align: center; padding: 20px;"><span class="spinner" style="display:inline-block; width:20px; height:20px; border:2px solid #ddd; border-top:2px solid #007cba; border-radius:50%; animation:spin 1s linear infinite;"></span><br><br>Loading pickup points...</div>');

        lockersXHR = $.ajax({
            url: checkoutConfig.ajax_url,
            type: 'POST',
            data: {
                action: 'tcgconnect_get_lockers',
                nonce: checkoutConfig.nonce,
                province: province,
                delivery_address_type: desiredType
            },
            success: function(response) {
                if (reqId !== lockersRequestSeq) { return; }
                if (response.success && response.data) {
                    displayLockers(response.data);
                } else {
                    logFrontendWarning('Locker API returned unsuccessful response', {
                        response: response,
                        province: province,
                        delivery_address_type: desiredType
                    });
                    $(lockerListSelector).html('<div style="color: #e74c3c; padding: 20px; text-align: center;">Failed to load pickup points</div>');
                }
            },
            error: function(jqXHR, textStatus) {
                if (reqId !== lockersRequestSeq) { return; }
                // Ignore aborted requests to avoid flashing errors during refresh
                if (textStatus === 'abort' || textStatus === 'canceled') { return; }
                logFrontendError('AJAX error loading lockers', { status: textStatus, response: jqXHR && jqXHR.responseText ? jqXHR.responseText : '' });
                $(lockerListSelector).html('<div style="color: #e74c3c; padding: 20px; text-align: center;">Error loading pickup points</div>');
            }
        });
    }
    
    function displayLockers(lockers) {
        const $lockerList = $(lockerListSelector);
        $lockerList.empty();
        
        setAllLockers(lockers);
        setMarkersLayer(L.markerClusterGroup());
        
        renderLockers(lockers);
        
        $(searchInputSelector).off('input').on('input', function() {
            const searchTerm = $(this).val().toLowerCase().trim();
            
            if (searchTerm === '') {
                renderLockers(getAllLockers());
            } else {
                const filteredLockers = getAllLockers().filter(function(locker) {
                    return locker.code.toLowerCase().includes(searchTerm) ||
                           locker.name.toLowerCase().includes(searchTerm) ||
                           locker.address.toLowerCase().includes(searchTerm);
                });
                
                renderLockers(filteredLockers);
            }
        });
    }
    
function renderLockers(lockers) {
        const $lockerList = $(lockerListSelector);
        $lockerList.empty();
        
        const map = getMapInstance();
        const markers = getMarkersLayer();
        if (map && markers) {
            map.removeLayer(markers);
            markers.clearLayers();
        }
        
        if (lockers.length === 0) {
            $lockerList.html('<div style="text-align: center; padding: 20px; color: #666;">No pickup points found matching your search.</div>');
            return;
        }
        
    // Prepare custom marker icons (cached once)
    const baseIconUrl = (checkoutConfig.plugin_url || '') + 'assets/icons/';
    const lockerIcon = (state.tcgconnectLockerIcon ||= (typeof L !== 'undefined' ? L.icon({
        iconUrl: encodeURI(baseIconUrl + 'blue-locker.png'),
        iconSize: [28, 28],
        iconAnchor: [14, 28],
        popupAnchor: [0, -24]
    }) : null));
    const kioskIcon = (state.tcgconnectKioskIcon ||= (typeof L !== 'undefined' ? L.icon({
        iconUrl: encodeURI(baseIconUrl + 'kiosk.png'),
        iconSize: [28, 28],
        iconAnchor: [14, 28],
        popupAnchor: [0, -24]
    }) : null));

    function getIconForType(serviceType) {
        const type = (serviceType || '').toLowerCase();
        if (type === 'kiosk') return kioskIcon || undefined;
        // default and 'point' use locker icon
        return lockerIcon || undefined;
    }

    lockers.forEach(function(locker, index) {
            const serviceType = locker.type && locker.type.name ? String(locker.type.name).toLowerCase() : '';
            const lockerHtml = `
                <div class="${domClasses.lockerItem}" data-code="${esc_html(locker.code)}" data-name="${esc_html(locker.name)}" data-address="${esc_html(locker.address)}" data-service-type="${esc_html(serviceType)}">
                    <div class="${domClasses.lockerName}">${esc_html(locker.code)} - ${esc_html(locker.name)}</div>
                    <div class="${domClasses.lockerAddress}">${esc_html(locker.address)}</div>
                </div>
            `;
            $lockerList.append(lockerHtml);
            
        if (locker.latitude && locker.longitude) {
            const safeCode = (locker.code || '').replace(/'/g, "\\'").replace(/"/g, '&quot;');
            const safeName = (locker.name || '').replace(/'/g, "\\'").replace(/"/g, '&quot;');
            const safeAddress = (locker.address || '').replace(/'/g, "\\'").replace(/"/g, '&quot;');
            const marker = L.marker([parseFloat(locker.latitude), parseFloat(locker.longitude)], { icon: getIconForType(serviceType) })
                .bindPopup(`
                    <strong>${esc_html(locker.code)} - ${esc_html(locker.name)}</strong><br>
                    ${esc_html(locker.address)}<br>
                    <button onclick="window.TCGConnectPlugin.selectLockerFromMap('${safeCode}', '${safeName}', '${safeAddress}', '${serviceType}')"
                            style="margin-top: 10px; background: #007cba; color: white; border: none; padding: 5px 10px; border-radius: 3px; cursor: pointer;">
                        Select This Location
                    </button>
                `);
        
            getMarkersLayer().addLayer(marker);
        }
        });
        
        if (map) {
            map.addLayer(getMarkersLayer());
            if (getMarkersLayer().getLayers().length > 0) {
                map.fitBounds(getMarkersLayer().getBounds(), { padding: [20, 20] });
            }
        }

        $(lockerItemSelector).on('click', function() {
            const code = $(this).data('code');
            const name = $(this).data('name');
            const address = $(this).data('address');
            const serviceType = $(this).data('service-type') || '';
            
            selectLockerFromList(code, name, address, serviceType, $(this));
        });
    }
    
    function selectLockerFromList(code, name, address, serviceType, $element) {
        
        $(lockerItemSelector).removeClass('selected');
        $element.addClass('selected');
        
        selectLocker(code, name, address, serviceType);
        
        setTimeout(function() {
            $(modalSelector).hide();
        }, 500);
    }
    
    pluginRuntime.selectLockerFromMap = function(code, name, address, serviceType) {
        
        $(lockerItemSelector).removeClass('selected');
        $(`${lockerItemSelector}[data-code="${code}"]`).addClass('selected');
        
        selectLocker(code, name, address, serviceType);
        
        $(modalSelector).hide();
    };

    window.selectLockerFromMap = pluginRuntime.selectLockerFromMap;
    
    function selectLocker(code, name, address, serviceType) {
        if (!getSelectedShippingMethodLockerType()) return;
        debugLog('Selecting locker:', {code, name, address, serviceType});
        $.ajax({
            url: checkoutConfig.ajax_url,
            type: 'POST',
            data: {
                action: 'tcgconnect_save_locker_selection',
                nonce: checkoutConfig.nonce,
                locker_code: code,
                locker_name: name,
                locker_address: address,
                service_type: (serviceType || '').toLowerCase()
            },
            success: function(response) {
                if (response.success) {
                    setSelectedLocker({ code: code, name: name, address: address, serviceType: (serviceType || '').toLowerCase() });
                    suppressLockerModalUntil = Date.now() + 4000;
                    updateSelectedLockerDisplay(code, name, serviceType);

                    setCheckoutUpdating(true);
                    if (typeof $('body').trigger === 'function') {
                        $('body').trigger('update_checkout');
                    }
                    
                    setTimeout(function() {
                        if (window.wp && window.wp.data) {
                            try {
                                const { dispatch } = window.wp.data;
                                if (dispatch('wc/store/checkout')) {
                                    dispatch('wc/store/checkout').__internalSetIdle();
                                }
                            } catch (e) {
                                debugLog('WC Blocks update attempt failed:', e);
                                logFrontendError('WC Blocks checkout update failed', { error: e && e.message ? e.message : String(e) });
                            }
                        }
                        
                        setTimeout(function() {
                            updateSelectedLockerDisplay(code, name, serviceType);
                        }, 500);
                    }, 100);
                    
                } else {
                    debugLog('Failed to save locker selection:', response.data);
                    logFrontendError('Failed to save locker selection', { response: response });
                }
            },
            error: function() {
                debugLog('AJAX error saving locker selection');
                logFrontendError('AJAX error saving locker selection');
            }
        });
    }
    
    function updateSelectedLockerDisplay(code, name, serviceType) {
        
        $(selectedLockerSelector).html('');
        

        let $selectedInput = getSelectedShippingMethodInputs().filter(function() {
            return getLockerTypeFromServiceName(getShippingMethodLabel($(this))) !== null;
        });
        let $container = null;

        if ($selectedInput.length > 0) {
            $container = $selectedInput.closest('.wc-block-components-radio-control__option, .woocommerce-shipping-method, li');
        } else {
            // Try to find the selected option by label text (Blocks/classic)
            const $blocksChecked = $('.wc-block-components-radio-control__input:checked').closest('.wc-block-components-radio-control__option');
            if ($blocksChecked.length) {
                const labelText = ($blocksChecked.find('.wc-block-components-radio-control__label').text() || '').toLowerCase();
                if (labelIndicatesLockerType(labelText)) {
                    $container = $blocksChecked;
                }
            }
            if (!$container) {
                const $classicChecked = $('input[name^="shipping_method"]:checked').closest('li');
                if ($classicChecked.length) {
                    const classicText = ($classicChecked.text() || '').toLowerCase();
                    if (labelIndicatesLockerType(classicText)) {
                        $container = $classicChecked;
                    }
                }
            }
        }
        
        if ($container && $container.length > 0) {
            
            if ($container.length > 0) {

                let $selectedDiv = $container.find(selectedLockerSelector);
                
                if ($selectedDiv.length === 0) {

                    $selectedDiv = $('<div class="' + domClasses.selectedLocker + '" style="margin-top: 5px;"></div>');
                    

                    const $labelGroup = $container.find('.wc-block-components-radio-control__label-group, .woocommerce-shipping-method');
                    if ($labelGroup.length > 0) {
                        $labelGroup.after($selectedDiv);
                    } else {
                        $container.append($selectedDiv);
                    }
                }
                

                $selectedDiv.html('<small style="color: #666; font-size: 0.85em;">Selected: ' + 
                                esc_html(code + ' - ' + name) + '</small>');
                
                debugLog('Updated locker display for selected container:', $container[0]);
            }
        } else {
            debugLog('No locker shipping method currently selected');
        }
    }
    

    function esc_html(text) {
        return text.replace(/[&<>"']/g, function(match) {
            const escapeMap = {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#x27;'
            };
            return escapeMap[match];
        });
    }
    
    function clearSelectedLocker() {        
        setSelectedLocker(null);
        suppressLockerModalUntil = 0;
        $.ajax({
            url: checkoutConfig.ajax_url,
            type: 'POST',
            data: {
                action: 'tcgconnect_clear_locker_selection',
                nonce: checkoutConfig.nonce
            },
            success: function(response) {
            },
            error: function() {
                debugLog('Error clearing locker selection');
                logFrontendError('Error clearing locker selection');
            }
        });
    }

    window.addEventListener('error', function(event) {
        logFrontendError('Unhandled JS error', {
            message: event.message,
            file: event.filename,
            line: event.lineno,
            column: event.colno
        });
    });

    window.addEventListener('unhandledrejection', function(event) {
        var reason = event.reason;
        logFrontendError('Unhandled promise rejection', {
            reason: reason && reason.message ? reason.message : String(reason)
        });
    });
    
    function initializeLockerDisplays() {
        
        // Ensure a placeholder for exact delivery-to-location methods only.
        const $lockerInputs = getShippingMethodInputs().filter(function() {
            return getLockerTypeFromServiceName(getShippingMethodLabel($(this))) !== null;
        });
        const $blockOptions = $('.wc-block-components-radio-control__option');
        if ($lockerInputs.length) {
            $lockerInputs.each(function() {
                const $input = $(this);
                const $container = $input.closest('.wc-block-components-radio-control__option, .woocommerce-shipping-method');
                if ($container.length > 0) {
                    let $selectedDiv = $container.find(selectedLockerSelector);
                    if ($selectedDiv.length === 0) {
                        $selectedDiv = $('<div class="' + domClasses.selectedLocker + '" style="margin-top: 5px;"></div>');
                        const $labelGroup = $container.find('.wc-block-components-radio-control__label-group');
                        if ($labelGroup.length > 0) {
                            $labelGroup.after($selectedDiv);
                        } else {
                            $container.append($selectedDiv);
                        }
                    }
                }
            });
        } else if ($blockOptions.length) {
            $blockOptions.each(function() {
                const $opt = $(this);
                const labelText = ($opt.find('.wc-block-components-radio-control__label').text() || '').toLowerCase();
                if (labelIndicatesLockerType(labelText)) {
                    let $selectedDiv = $opt.find(selectedLockerSelector);
                    if ($selectedDiv.length === 0) {
                        $selectedDiv = $('<div class="' + domClasses.selectedLocker + '" style="margin-top: 5px;"></div>');
                        const $labelGroup = $opt.find('.wc-block-components-radio-control__label-group');
                        if ($labelGroup.length > 0) {
                            $labelGroup.after($selectedDiv);
                        } else {
                            $opt.append($selectedDiv);
                        }
                    }
                }
            });
        
        }
    }

    syncShippingSelectionState();
    cacheVisibleShippingMarkup();
    watchForFunnelKitCheckoutLoad();

    if (isFunnelKitCheckout()) {
        let lastShippingMethodCount = -1;
        let funnelKitWatchdogRuns = 0;
        const funnelKitWatchdog = setInterval(function() {
            watchForFunnelKitCheckoutLoad();
            const shippingMethodCount = getShippingMethodInputs().length;
            if (shippingMethodCount !== lastShippingMethodCount) {
                lastShippingMethodCount = shippingMethodCount;
                resyncCheckoutDom('funnelkit-watchdog');
            }

            if (shippingMethodCount === 0) {
                scheduleFunnelKitShippingRefresh('funnelkit-watchdog');
            }

            funnelKitWatchdogRuns += 1;
            if (funnelKitWatchdogRuns >= 40) {
                clearInterval(funnelKitWatchdog);
            }
        }, 400);
    }

    $(document).on(
        'wfacp_loaded wfacp_checkout_page_found wfacp_after_checkout_page_found wfacp_step_changed',
        function(event) {
            debugLog('Observed FunnelKit event', { event: event.type });
            funnelKitDetectedAsLoaded = true;
            scheduleFunnelKitShippingRefresh(event.type);
        }
    );

    $(document).ajaxComplete(function(event, xhr, settings) {
        const url = settings && settings.url ? String(settings.url) : '';
        const data = settings && settings.data ? String(settings.data) : '';
        const isCheckoutRefresh = url.includes('update_order_review') ||
            data.includes('update_order_review') ||
            data.includes('wc-ajax=update_order_review') ||
            data.includes('action=wfacp') ||
            data.includes('wfacp_checkout');

        if (!isCheckoutRefresh) {
            return;
        }

        setTimeout(function() {
            resyncCheckoutDom('ajaxComplete');
            if (isFunnelKitCheckout()) {
                scheduleFunnelKitShippingRefresh('ajaxComplete');
            }
        }, 150);
    });
    
});
