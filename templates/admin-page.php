<?php
defined('ABSPATH') || exit;

$tcgconnect_siteKey = isset($site_key) ? $site_key : get_option('tcgconnect-site-key', '');
$tcgconnect_connectionStatus = (isset($connection_status) && is_array($connection_status)) ? $connection_status : array(
    'connected' => false,
    'status' => 'disconnected',
    'label' => 'Disconnected',
    'message' => '',
    'color' => '#FF0000',
);
$tcgconnect_portalUrl = isset($portal_url) ? $portal_url : (defined('TCGCONNECT_NEXUS_SITE_URL') ? TCGCONNECT_NEXUS_SITE_URL : 'https://tcgconnect.co.za');
$tcgconnect_apiEnvironment = isset($api_environment) && $api_environment === 'live' ? 'live' : 'dev';
// Deliberately no local $apiBaseUrl var here — the resolved backend URL (dev vs
// live host) is treated as sensitive infrastructure detail and must never be
// rendered in wp-admin. The environment name (dev/live) alone is shown instead.

$tcgconnect_statusCircleColor = $tcgconnect_connectionStatus['color'] ?? '#FF0000';
$tcgconnect_statusText = $tcgconnect_connectionStatus['label'] ?? 'Disconnected';
$tcgconnect_statusTextColor = $tcgconnect_connectionStatus['color'] ?? '#FF0000';
$tcgconnect_statusMessage = isset($tcgconnect_connectionStatus['message']) ? trim($tcgconnect_connectionStatus['message']) : '';
$tcgconnect_activeTab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'home'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection, no state change.
$tcgconnect_tabs = array(
    'home' => 'Home',
    'diagnostics' => 'Diagnostics',
    'export' => 'Export',
);
$tcgconnect_baseUrl = admin_url('admin.php?page=tcgconnect-app');

$tcgconnectHasDataConsent = class_exists('TCGConnect_Orders') && TCGConnect_Orders::has_data_sharing_consent();
$tcgconnectDataConsent = get_option('tcgconnect_data_sharing_consent', array());

/**
 * The data sharing terms the administrator accepts before the store is
 * connected. Keep in step with "Data sharing terms" in readme.txt, and bump
 * TCGConnect_Orders::DATA_TERMS_VERSION when the substance changes.
 */
/**
 * Choice of which orders are sent. "Only orders that use TCG shipping" is the
 * default and is preselected; the other option is an explicit opt-in.
 */
$tcgconnectRenderOrderScope = function ($tcgconnect_current) {
    ?>
    <input type="hidden" name="tcgconnect_order_scope_submitted" value="1">
    <p style="max-width:48em;">
        <label><input type="radio" name="tcgconnect_order_sync_scope" value="only_tcg" <?php checked($tcgconnect_current, 'only_tcg') ?>>
            <strong>Only orders that use TCG shipping</strong> (default) &mdash; orders whose customer chose a The Courier Guy rate at checkout.</label><br>
        <label><input type="radio" name="tcgconnect_order_sync_scope" value="all" <?php checked($tcgconnect_current, 'all') ?>>
            <strong>All orders that need delivery</strong> &mdash; also orders with other delivery methods (for example Flat rate or Free shipping) that you ship with The Courier Guy and book from TCG Connect. Local Pickup orders and orders without shipping are never sent.</label>
    </p>
    <?php
};

/**
 * The data sharing terms the administrator accepts before the store is
 * connected. Keep in step with "Data sharing terms" in readme.txt, and bump
 * TCGConnect_Orders::DATA_TERMS_VERSION when the substance changes.
 */
$tcgconnectRenderDataTerms = function () use ($tcgconnectRenderOrderScope) {
    ?>
    <div class="tcgconnect-data-terms" style="max-width:48em; background:#fff; border:1px solid #c3c4c7; padding:4px 16px; margin:12px 0;">
        <h3>Data sharing with The Courier Guy</h3>
        <p>This plugin connects your store to TCG Connect, the fulfilment portal of The Courier Guy South Africa (Pty) Ltd (&ldquo;TCG&rdquo;). TCG uses it to quote, collect, deliver and track your orders, and you use it to book shipments, print waybills and labels, and handle returns. Connecting your store means:</p>
        <ul style="list-style:disc; padding-left:20px;">
            <li><strong>Orders that use TCG shipping are sent to TCG</strong> when they are placed, so TCG can collect and deliver them. You can choose below to also send other orders that need delivery; that is off unless you select it. Local Pickup orders are never sent.</li>
            <li><strong>What is sent per order:</strong> order number and status, customer name, email address and phone number, billing and delivery addresses, customer note, the items (name, SKU, quantity, dimensions, weight), order totals and the chosen shipping service.</li>
            <li>Later status changes, edits, cancellations and deletions of those orders are sent too, and TCG can look up and export them from your store.</li>
            <li>At checkout, the shopper&rsquo;s delivery address and cart contents are sent to TCG to calculate shipping rates and list pickup points.</li>
            <li>TCG sends back waybills, labels and tracking details, which are saved on the order.</li>
            <li>TCG handles this data under its <a href="https://thecourierguy.co.za/terms-conditions" target="_blank" rel="noopener noreferrer">Terms and Conditions</a> and <a href="https://thecourierguy.co.za/popia" target="_blank" rel="noopener noreferrer">POPIA Privacy Notice</a>. You remain responsible for telling your customers, for example in your privacy policy, that their order details are shared with your courier. Suggested wording is under Settings &rarr; Privacy.</li>
        </ul>
        <p><strong>Which orders should be sent to TCG?</strong></p>
        <?php $tcgconnectRenderOrderScope(class_exists('TCGConnect_Orders') ? TCGConnect_Orders::get_order_sync_scope() : 'only_tcg'); ?>
        <p>
            <label for="tcgconnect-accept-data-terms">
                <input type="checkbox" name="tcgconnect_accept_data_terms" id="tcgconnect-accept-data-terms" value="1" required>
                <strong>I have read and accept these data sharing terms.</strong>
            </label>
        </p>
    </div>
    <?php
};
?>

<div class="wrap tcgconnect-app-screen">
    <h1>TCG App Management</h1>
    <br />

    <h2 class="nav-tab-wrapper">
        <?php foreach ($tcgconnect_tabs as $tcgconnect_tabKey => $tcgconnect_tabLabel): ?>
            <?php $tcgconnect_tabUrl = add_query_arg(array('tab' => $tcgconnect_tabKey), $tcgconnect_baseUrl); ?>
            <a href="<?php echo esc_url($tcgconnect_tabUrl) ?>" class="nav-tab <?php echo $tcgconnect_activeTab === $tcgconnect_tabKey ? 'nav-tab-active' : '' ?>">
                <?php echo esc_html($tcgconnect_tabLabel) ?>
            </a>
        <?php endforeach; ?>
    </h2>

    <?php if ($tcgconnect_activeTab === 'home'): ?>
        <?php if (!empty($tcgconnect_portalUrl)): ?>
            <div class="tcgconnect-admin-top-actions">
                <a href="<?php echo esc_url($tcgconnect_portalUrl) ?>" class="button button-primary" target="_blank" rel="noopener noreferrer">Open TCG Connect Portal</a>
            </div>
        <?php endif; ?>

        <?php if ($tcgconnect_apiEnvironment === 'dev'): ?>
            <div class="notice notice-warning" style="margin-left:0;">
                <p><strong>Dev/Staging environment is active.</strong> This store is sending rate/order traffic to the DEV/staging backend, not the production TCG backend.</p>
            </div>
        <?php endif; ?>

        <h2>Status</h2>
        <p id="connection-status" style="font-weight: bold;">
            <span id="status-circle" style="display: inline-block; width: 12px; height: 12px; border-radius: 50%; margin-right: 5px; background-color: <?php echo esc_attr($tcgconnect_statusCircleColor) ?>;"></span>
            <span id="status-text" style="color: <?php echo esc_attr($tcgconnect_statusTextColor) ?>;"><?php echo esc_html($tcgconnect_statusText) ?></span>
        </p>
        <?php if ($tcgconnect_statusMessage !== ''): ?>
            <p id="connection-status-message" style="margin: 4px 0 0; color: #555;">
                <?php echo esc_html($tcgconnect_statusMessage) ?>
            </p>
        <?php endif; ?>

        <hr />

        <?php if (!$tcgconnect_siteKey): ?>
        <h2>Connect your store</h2>
        <p>Nothing is sent to TCG until you accept the terms below and generate a site key. Connecting also adds the TCG shipping method to your existing shipping zones (the first time only; you can remove it per zone in WooCommerce).</p>
        <form method="post" class="submit" style="margin: 0 0 20px;">
            <?php wp_nonce_field('tcgconnect_admin_action'); ?>
            <?php if ($tcgconnectHasDataConsent): ?>
                <p>Data sharing terms accepted.</p>
            <?php else: ?>
                <?php $tcgconnectRenderDataTerms(); ?>
            <?php endif; ?>
            <input type="submit" name="generate_token" id="generate_token" class="button button-primary" value="Accept and Generate Site Key">
        </form>
        <?php elseif (!$tcgconnectHasDataConsent): ?>
        <div class="notice notice-warning inline" style="margin-left:0;">
            <p><strong>Please review the updated data sharing terms.</strong> Until they are accepted, only orders that use TCG shipping are sent to TCG.</p>
        </div>
        <form method="post" style="margin: 0 0 20px;">
            <?php wp_nonce_field('tcgconnect_admin_action'); ?>
            <?php $tcgconnectRenderDataTerms(); ?>
            <input type="submit" class="button button-primary" value="Accept terms">
        </form>
        <?php endif; ?>

        <?php if (isset($tcgconnect_siteKey) && $tcgconnect_siteKey): ?>
            <h2>Configuration</h2>
            <table class="widefat">
            <thead><tr><th>Type</th><th>Value</th><th>Status</th><th>Action</th></tr></thead>
            <tbody>
            <tr>
            <td><strong>Site Key</strong><br><small>Unique store identifier</small></td>
            <td>
                <input type="text" id="site_key_<?php echo esc_attr($tcgconnect_siteKey) ?>" value="<?php echo esc_html($tcgconnect_siteKey) ?>" readonly style="width: 100%; cursor: pointer;" class="copyable-token">
            </td>
            <td>
                <span style="color: green;">✓ Active</span>
            </td>
            <td>
                <span style="color: green;">✓ Generated</span>
                <form method="post" style="display: inline-block; margin-left: 8px;">
                    <?php wp_nonce_field('tcgconnect_admin_action'); ?>
                    <input type="submit" name="generate_token" class="button button-secondary" value="Regenerate Site Code">
                </form>
            </td>
            </tr>
            </tbody>
            </table>
            
            <h2>Shipping Configuration</h2>
            <?php
            $tcgconnect_zone_info = array(
                'zone_count'    => 0,
                'missing_zones' => array(),
                'needs_repair'  => true,
                'zones'         => array(),
            );
            if (class_exists('TCGConnect_Zone_Manager')) {
                $tcgconnect_zone_info = TCGConnect_Zone_Manager::get_zone_info();
            }
            $tcgconnect_zone_count   = isset($tcgconnect_zone_info['zone_count']) ? (int) $tcgconnect_zone_info['zone_count'] : 0;
            $tcgconnect_needs_repair = !empty($tcgconnect_zone_info['needs_repair']);
            $tcgconnect_zones_detail = isset($tcgconnect_zone_info['zones']) ? $tcgconnect_zone_info['zones'] : array();
            ?>
            <p style="color:#555; margin-bottom:8px;">
                The TCG Shipping method is added to each of your WooCommerce shipping zones so it appears <em>alongside</em> your existing flat-rate or other methods — not instead of them.
            </p>
            <table class="widefat">
            <thead><tr><th>Zone</th><th>TCG Method</th></tr></thead>
            <tbody>
            <?php if (empty($tcgconnect_zones_detail)): ?>
            <tr><td colspan="2" style="color:#888;">No shipping zones found. Click "Add TCG to All Zones" to set up.</td></tr>
            <?php else: ?>
            <?php foreach ($tcgconnect_zones_detail as $tcgconnect_zd): ?>
            <tr>
                <td><?php echo esc_html($tcgconnect_zd['zone_name']) ?></td>
                <td>
                    <?php if ($tcgconnect_zd['tcgconnect_exists'] && $tcgconnect_zd['tcgconnect_enabled']): ?>
                        <span style="color:green;">✓ Enabled</span>
                    <?php elseif ($tcgconnect_zd['tcgconnect_exists'] && !$tcgconnect_zd['tcgconnect_enabled']): ?>
                        <span style="color:orange;">⚠ Disabled</span>
                    <?php else: ?>
                        <span style="color:red;">✗ Missing</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
            </table>

            <p style="margin-top:10px;">
                <?php if ($tcgconnect_zone_count > 0): ?>
                    <span style="color:green;">✓ TCG Shipping active in <?php echo (int) $tcgconnect_zone_count ?> zone(s).</span>
                    &nbsp;
                <?php endif; ?>
                <button type="button" id="repair-shipping" class="button button-secondary">
                    <span class="repair-text"><?php echo $tcgconnect_zone_count > 0 ? 'Re-add TCG to All Zones' : 'Add TCG to All Zones' ?></span>
                    <span class="repair-loading" style="display:none;">Processing&hellip;</span>
                </button>
            </p>

            <?php if ($tcgconnect_needs_repair): ?>
            <div class="notice notice-warning" style="margin-left:0;">
                <p><strong>Shipping Setup Needed:</strong> TCG Shipping is not enabled in any zone. Click "Add TCG to All Zones" to fix this.</p>
            </div>
            <?php endif; ?>
            
            <h2>Orders sent to TCG</h2>
            <?php if ($tcgconnectHasDataConsent): ?>
                <?php $tcgconnectOrderScope = TCGConnect_Orders::get_order_sync_scope(); ?>
                <form method="post">
                    <?php wp_nonce_field('tcgconnect_admin_action'); ?>
                    <?php $tcgconnectRenderOrderScope($tcgconnectOrderScope); ?>
                    <p>
                        <button type="submit" class="button button-secondary">Save order setting</button>
                        <span style="color:#555; margin-left:8px;">
                            Data sharing terms accepted<?php echo !empty($tcgconnectDataConsent['time']) ? ' on ' . esc_html(wp_date(get_option('date_format'), strtotime($tcgconnectDataConsent['time']))) : '' ?>.
                        </span>
                    </p>
                </form>
            <?php else: ?>
                <p style="max-width:44em;">Only orders whose customer chose a TCG shipping rate are sent to TCG.</p>
            <?php endif; ?>

            <h2>Checkout phone number</h2>
            <?php $tcgconnectRequirePhone = TCGConnect_Rates_Plugin::phone_required(); ?>
            <form method="post">
                <?php wp_nonce_field('tcgconnect_admin_action'); ?>
                <input type="hidden" name="tcgconnect_require_phone_submitted" value="1">
                <p>
                    <label for="tcgconnect-require-phone">
                        <input type="checkbox" name="tcgconnect_require_phone" id="tcgconnect-require-phone" value="1" <?php checked($tcgconnectRequirePhone) ?>>
                        <strong>Require a phone number at checkout</strong>
                    </label>
                </p>
                <p style="color:#555; max-width:44em;">
                    Recommended: TCG uses the number to contact the recipient about the delivery. While this is on,
                    the plugin marks the phone field as required at checkout. Your WooCommerce &ldquo;Phone field&rdquo;
                    setting is not changed; turn this off (or deactivate the plugin) and checkout follows that setting again.
                </p>
                <p><button type="submit" class="button button-secondary">Save phone setting</button></p>
            </form>

            <h2>Return Page Management</h2>
            <?php 
            $tcgconnect_return_page_id = get_option('tcgconnect_return_page_id', 0);
            $tcgconnect_return_page = $tcgconnect_return_page_id ? get_post($tcgconnect_return_page_id) : null;
            $tcgconnect_return_page_exists = $tcgconnect_return_page && $tcgconnect_return_page->post_status === 'publish';
            $tcgconnect_return_store_ref_ready = class_exists('TCGConnect_Admin') && (string) TCGConnect_Admin::get_store_ref() !== '';
            ?>
            <table class="widefat">
            <thead><tr><th>Component</th><th>Status</th><th>Details</th><th>Action</th></tr></thead>
            <tbody>
            <tr>
            <td><strong>Return Page</strong></td>
            <td>
                <?php if ($tcgconnect_return_page_exists): ?>
                    <span style="color: green;">✓ Active</span>
                <?php else: ?>
                    <span style="color: red;">✗ Missing</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($tcgconnect_return_page_exists): ?>
                    Page ID: <?php echo (int) $tcgconnect_return_page_id ?><br>
                    <a href="<?php echo esc_url(get_permalink($tcgconnect_return_page_id)) ?>" target="_blank">View Page</a> | 
                    <a href="<?php echo esc_url(admin_url('post.php?post=' . $tcgconnect_return_page_id . '&action=edit')) ?>" target="_blank">Edit Page</a>
                <?php elseif (!$tcgconnect_return_store_ref_ready): ?>
                    Available once TCG has issued your store reference (pushed automatically when your store is connected in TCG Connect).
                <?php else: ?>
                    Page will link customers to the TCG Connect returns form
                <?php endif; ?>
            </td>
            <td>
                <button type="button" id="create-return-page" class="button button-secondary" <?php disabled(!$tcgconnect_return_store_ref_ready) ?>>
                    <span class="return-text"><?php echo $tcgconnect_return_page_exists ? 'Update Return Page' : 'Create Return Page' ?></span>
                    <span class="return-loading" style="display: none;">Processing...</span>
                </button>
            </td>
            </tr>
            </tbody>
            </table>
            
            <?php if (!$tcgconnect_return_page_exists): ?>
            <div class="notice notice-info">
                <p><strong>Return Page:</strong> Nothing is created automatically. Pressing the button creates a new page on your store (an existing page is never overwritten) that explains how returns work and links customers to the TCG Connect returns form, which opens in a new tab on tcgconnect.co.za. The form is not embedded in your site, so customers can always see whose site they are on.</p>
            </div>
            <?php endif; ?>
            
        <?php else: ?>
            <p>No site key generated yet.</p>
        <?php endif; ?>

        <br />
        <hr />
    <?php elseif ($tcgconnect_activeTab === 'diagnostics'): ?>
        <?php
        $tcgconnect_diag          = isset($diagnostics) && is_array($diagnostics) ? $diagnostics : array();
        $tcgconnect_diagEnv       = isset($tcgconnect_diag['environment_credentials']) ? $tcgconnect_diag['environment_credentials'] : array();
        $tcgconnect_diagPerm      = isset($tcgconnect_diag['permalink_htaccess']) ? $tcgconnect_diag['permalink_htaccess'] : array();
        $tcgconnect_diagRoutes    = isset($tcgconnect_diag['route_self_test']) ? $tcgconnect_diag['route_self_test'] : array();
        $tcgconnect_diagOutbound  = isset($tcgconnect_diag['outbound_reachability']) ? $tcgconnect_diag['outbound_reachability'] : null;
        $tcgconnect_diagConflicts = isset($tcgconnect_diag['conflicting_plugins']) ? $tcgconnect_diag['conflicting_plugins'] : array();
        $tcgconnect_diagRecent    = isset($tcgconnect_diag['recent_issues']) ? $tcgconnect_diag['recent_issues'] : array();
        $tcgconnect_diagCheckedAt = isset($tcgconnect_diag['self_test_checked_at']) ? $tcgconnect_diag['self_test_checked_at'] : null;

        $tcgconnect_diagStatusColors = array('ok' => '#008000', 'warning' => '#FFA500', 'skipped' => '#888888', 'error' => '#FF0000');
        $tcgconnect_diagStatusLabels = array('ok' => '✓ OK', 'warning' => '⚠ Warning', 'skipped' => '– Skipped', 'error' => '✗ Error');

        $tcgconnect_diagExportBase    = admin_url('admin-post.php?action=tcgconnect_export_diagnostics');
        $tcgconnect_diagExportJsonUrl = wp_nonce_url($tcgconnect_diagExportBase . '&format=json', 'tcgconnect_export_diagnostics');
        $tcgconnect_diagExportMdUrl   = wp_nonce_url($tcgconnect_diagExportBase . '&format=markdown', 'tcgconnect_export_diagnostics');
        ?>

        <h2>Environment &amp; Credentials</h2>
        <table class="widefat">
            <tbody>
            <tr><td>Active environment</td><td><strong><?php echo esc_html(strtoupper($tcgconnect_diagEnv['api_environment'] ?? 'unknown')) ?></strong></td></tr>
            <tr><td>Site key configured</td><td><?php echo !empty($tcgconnect_diagEnv['has_site_key']) ? '✓ Yes' : '✗ No' ?></td></tr>
            <tr><td>Bearer token configured</td><td><?php echo !empty($tcgconnect_diagEnv['has_bearer_token']) ? '✓ Yes' : '✗ No' ?></td></tr>
            <tr><td>Diagnostic logs shared with TCG</td><td><?php echo !empty($tcgconnect_diag['remote_logging_enabled']) ? 'Yes — opted in' : 'No — local logs only' ?></td></tr>
            <tr><td>Plugin version</td><td><?php echo esc_html($tcgconnect_diag['plugin_version'] ?? '') ?></td></tr>
            </tbody>
        </table>

        <h2>Permalinks</h2>
        <table class="widefat">
            <tbody>
            <tr>
                <td>Permalink structure</td>
                <td>
                    <?php if (!empty($tcgconnect_diagPerm['permalink_structure'])): ?>
                        <code><?php echo esc_html($tcgconnect_diagPerm['permalink_structure']) ?></code>
                    <?php else: ?>
                        <span style="color:red;">Plain (the /tcg-api/v1/ address needs a pretty permalink structure under Settings → Permalinks; /?rest_route=/tcgconnect/v1/… still works)</span>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <td>Old .htaccess block (versions before 3.0.17)</td>
                <td>
                    <?php if (!empty($tcgconnect_diagPerm['htaccess_marker_present'])): ?>
                        <span style="color:#996800;">Still present &mdash; press &ldquo;Recheck &amp; Repair Routes&rdquo; to remove it</span>
                    <?php else: ?>
                        None (this plugin no longer writes .htaccess)
                    <?php endif; ?>
                </td>
            </tr>
            </tbody>
        </table>

        <p>
            <button type="button" id="tcgconnect-recheck-repair-routes" class="button button-secondary">
                <span class="recheck-text">Recheck &amp; Repair Routes</span>
                <span class="recheck-loading" style="display:none;">Processing&hellip;</span>
            </button>
            <button type="button" id="tcgconnect-run-self-test" class="button button-secondary">
                <span class="selftest-text">Run Self-Test</span>
                <span class="selftest-loading" style="display:none;">Running&hellip; (may take up to a minute)</span>
            </button>
        </p>

        <p>
            <a href="<?php echo esc_url($tcgconnect_diagExportJsonUrl) ?>" class="button button-secondary">Export Logs (JSON)</a>
            <a href="<?php echo esc_url($tcgconnect_diagExportMdUrl) ?>" class="button button-secondary">Export Logs (Markdown)</a>
            <span style="color:#555;">Downloads the last self-test result and the recent issues log as a file.</span>
        </p>

        <h2>Diagnostic Log Sharing</h2>
        <?php $tcgconnect_remoteLoggingEnabled = class_exists('TCGConnect_Logger') && TCGConnect_Logger::remote_logging_enabled(); ?>
        <form method="post">
            <?php wp_nonce_field('tcgconnect_admin_action'); ?>
            <input type="hidden" name="tcgconnect_remote_logging_submitted" value="1">
            <p>
                <label for="tcgconnect-remote-logging-enabled">
                    <input
                        type="checkbox"
                        name="tcgconnect_remote_logging_enabled"
                        id="tcgconnect-remote-logging-enabled"
                        value="1"
                        <?php checked($tcgconnect_remoteLoggingEnabled) ?>
                    >
                    <strong>Send diagnostic logs to TCG</strong>
                </label>
            </p>
            <p style="color:#555; max-width:44em;">
                Off by default. Leave this off and the plugin works exactly the same &mdash; log entries are
                still recorded on this site and shown under &ldquo;Recent Issues&rdquo; below, and nothing is
                transmitted anywhere.
            </p>
            <p style="color:#555; max-width:44em;">
                Turn it on only while TCG support is helping you troubleshoot. While it is on, this site sends
                plugin log entries to TCG Connect&rsquo;s store-logging endpoint. Those entries can include the
                API requests and responses behind a failing rate quote or order &mdash; which means customer
                addresses, contact details, and order contents. They are sent under your store&rsquo;s site code
                and handled per the
                <a href="https://thecourierguy.co.za/popia" target="_blank" rel="noopener noreferrer">The Courier Guy Privacy Notice</a>.
                Turn it back off when you are done.
            </p>
            <p>
                <button type="submit" class="button button-secondary">Save log sharing setting</button>
                <span style="color:#555; margin-left:8px;">
                    Currently: <strong><?php echo $tcgconnect_remoteLoggingEnabled ? 'sharing enabled' : 'sharing off (local logs only)' ?></strong>
                </span>
            </p>
        </form>

        <h2>Inbound Route Self-Test</h2>
        <?php if ($tcgconnect_diagCheckedAt): ?>
            <p style="color:#555;">Last checked: <?php echo esc_html($tcgconnect_diagCheckedAt) ?> (site time). Click "Run Self-Test" to refresh.</p>
        <?php else: ?>
            <p style="color:#555;">Not yet run. Click "Run Self-Test" to check whether TCG's inbound routes are reachable from this server.</p>
        <?php endif; ?>
        <?php if (!empty($tcgconnect_diagRoutes)): ?>
        <table class="widefat">
            <thead><tr><th>Route</th><th>Status</th><th>Details</th></tr></thead>
            <tbody>
            <?php foreach ($tcgconnect_diagRoutes as $tcgconnect_route): ?>
            <?php $tcgconnect_routeStatus = $tcgconnect_route['status'] ?? 'error'; ?>
            <tr>
                <td><?php echo esc_html($tcgconnect_route['label'] ?? '') ?></td>
                <td><span style="color:<?php echo esc_attr($tcgconnect_diagStatusColors[$tcgconnect_routeStatus] ?? '#FF0000') ?>;"><?php echo esc_html($tcgconnect_diagStatusLabels[$tcgconnect_routeStatus] ?? '✗ Error') ?></span></td>
                <td><?php echo esc_html($tcgconnect_route['message'] ?? '') ?><?php if (!empty($tcgconnect_route['http_code'])): ?> (HTTP <?php echo (int) $tcgconnect_route['http_code'] ?>)<?php endif; ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <h2>Outbound Reachability</h2>
        <?php if (is_array($tcgconnect_diagOutbound)): ?>
            <?php $tcgconnect_outboundStatus = $tcgconnect_diagOutbound['status'] ?? 'error'; ?>
            <p><span style="color:<?php echo esc_attr($tcgconnect_diagStatusColors[$tcgconnect_outboundStatus] ?? '#FF0000') ?>;"><?php echo esc_html($tcgconnect_diagStatusLabels[$tcgconnect_outboundStatus] ?? '✗ Error') ?></span> — <?php echo esc_html($tcgconnect_diagOutbound['message'] ?? '') ?></p>
        <?php else: ?>
            <p style="color:#555;">Not yet checked. Click "Run Self-Test" above.</p>
        <?php endif; ?>

        <h2>Potentially Conflicting Plugins</h2>
        <?php if (empty($tcgconnect_diagConflicts)): ?>
            <p style="color:green;">✓ No known conflicting plugins detected.</p>
        <?php else: ?>
            <ul>
                <?php foreach ($tcgconnect_diagConflicts as $tcgconnect_issue): ?>
                    <li><?php echo esc_html($tcgconnect_issue) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <h2>Recent Issues</h2>
        <?php if (empty($tcgconnect_diagRecent)): ?>
            <p style="color:#555;">No warnings or errors logged yet.</p>
        <?php else: ?>
        <table class="widefat">
            <thead><tr><th>Time</th><th>Level</th><th>Version</th><th>Message</th></tr></thead>
            <tbody>
            <?php foreach ($tcgconnect_diagRecent as $tcgconnect_entry): ?>
            <tr>
                <td><?php echo esc_html($tcgconnect_entry['timestamp'] ?? '') ?></td>
                <td><span style="color:<?php echo ($tcgconnect_entry['level'] ?? '') === 'error' ? '#FF0000' : '#FFA500' ?>;"><?php echo esc_html(strtoupper($tcgconnect_entry['level'] ?? '')) ?></span></td>
                <?php // Entries buffered before version stamping was added have no version. ?>
                <td><?php echo esc_html(($tcgconnect_entry['plugin_version'] ?? '') !== '' ? $tcgconnect_entry['plugin_version'] : '—') ?></td>
                <td>
                    <?php echo esc_html($tcgconnect_entry['message'] ?? '') ?>
                    <?php if (!empty($tcgconnect_entry['context'])): ?><br><small style="color:#888;"><?php echo esc_html($tcgconnect_entry['context']) ?></small><?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    <?php elseif ($tcgconnect_activeTab === 'export'): ?>
        <h2>Export Orders</h2>
        <p>Download orders as CSV with optional date range and status filters. Dates are based on your site timezone.</p>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')) ?>" style="max-width: 700px;">
            <?php wp_nonce_field('tcgconnect_export_orders_action', 'tcgconnect_export_orders_nonce'); ?>
            <input type="hidden" name="action" value="tcgconnect_export_orders">

            <table class="form-table">
                <tr>
                    <th scope="row"><label for="export_start_date">Start date</label></th>
                    <td><input type="date" id="export_start_date" name="export_start_date" class="regular-text"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="export_end_date">End date</label></th>
                    <td><input type="date" id="export_end_date" name="export_end_date" class="regular-text"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="export_status">Order status</label></th>
                    <td>
                        <select id="export_status" name="export_status">
                            <option value="any">Any status</option>
                            <?php foreach (wc_get_order_statuses() as $tcgconnect_statusKey => $tcgconnect_statusLabel): ?>
                                <option value="<?php echo esc_attr($tcgconnect_statusKey) ?>"><?php echo esc_html($tcgconnect_statusLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
            </table>

            <p>
                <button type="submit" class="button button-primary">Export CSV</button>
            </p>
        </form>
    <?php endif; ?>
</div>
