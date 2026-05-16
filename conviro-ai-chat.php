<?php
/**
 * Plugin Name: Conviro AI Chat
 * Plugin URI: https://useconviro.com/integrations/woocommerce
 * Description: AI-powered live chat for WooCommerce. Automates customer support, tracks orders, and captures leads.
 * Version: 1.2.0
 * Author: Conviro
 * Author URI: https://useconviro.com
 * License: GPL v2 or later
 * Text Domain: conviro-ai-chat
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 5.0
 * WC tested up to: 8.5
 */

if (!defined('ABSPATH')) exit;

define('CONVIRO_VERSION', '1.2.0');
define('CONVIRO_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('CONVIRO_PLUGIN_URL', plugin_dir_url(__FILE__));
define('CONVIRO_API_BASE', 'https://api.conviro.io');

class Conviro_AI_Chat {

    private static $instance = null;

    public static function instance() {
        if (self::$instance === null) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        // Core hooks
        add_action('init', [$this, 'load_textdomain']);
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'admin_scripts']);

        // Widget injection — requires valid API key
        add_action('wp_footer', [$this, 'inject_widget']);

        // REST API endpoints (flow engine calls these)
        add_action('rest_api_init', [$this, 'register_rest_routes']);

        // WooCommerce hooks — only when connected
        if ($this->is_woocommerce_active() && $this->is_connected()) {
            add_action('woocommerce_order_status_changed', [$this, 'on_order_status_changed'], 10, 4);
            add_action('woocommerce_new_customer_note', [$this, 'on_customer_note']);
            // Abandoned cart: track on checkout + cart pages
            if (get_option('conviro_abandoned_cart', 0)) {
                add_action('wp_footer', [$this, 'inject_abandoned_cart_tracker']);
            }
        }

        // AJAX handlers
        add_action('wp_ajax_conviro_test_connection', [$this, 'ajax_test_connection']);
        add_action('wp_ajax_conviro_seed_kb', [$this, 'ajax_seed_kb']);
        add_action('wp_ajax_conviro_sync_products', [$this, 'ajax_sync_products']);
        add_action('wp_ajax_conviro_save_greeting', [$this, 'ajax_save_greeting']);

        register_activation_hook(__FILE__, [$this, 'on_activate']);
    }

    public function load_textdomain() {
        load_plugin_textdomain('conviro-ai-chat', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }

    private function is_woocommerce_active() { return class_exists('WooCommerce'); }
    private function get_api_key() { return get_option('conviro_api_key', ''); }
    private function get_public_key() { return get_option('conviro_public_key', ''); }
    private function is_connected() { return !empty($this->get_api_key()) && !empty($this->get_public_key()); }

    private function api_request($method, $endpoint, $body = null) {
        $api_key = $this->get_api_key();
        if (empty($api_key)) return new WP_Error('no_key', 'API key not configured');

        $args = [
            'method' => $method, 'timeout' => 15,
            'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
            'sslverify' => (strpos(CONVIRO_API_BASE, 'localhost') === false),
        ];
        if ($body !== null) $args['body'] = wp_json_encode($body);

        $response = wp_remote_request(CONVIRO_API_BASE . $endpoint, $args);
        if (is_wp_error($response)) return $response;

        $code = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($code >= 400) return new WP_Error('api_error', $data['message'] ?? "HTTP $code");
        return $data;
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // REST API — Conviro flow engine calls these (no WC API keys needed)
    // ═══════════════════════════════════════════════════════════════════════════

    public function register_rest_routes() {
        register_rest_route('conviro/v1', '/order-lookup', [
            'methods' => 'GET', 'callback' => [$this, 'rest_order_lookup'],
            'permission_callback' => [$this, 'rest_verify_secret'],
            'args' => ['order_number' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field']],
        ]);
        register_rest_route('conviro/v1', '/products', [
            'methods' => 'GET', 'callback' => [$this, 'rest_product_list'],
            'permission_callback' => [$this, 'rest_verify_secret'],
            'args' => ['limit' => ['default' => 50, 'type' => 'integer'], 'search' => ['default' => '', 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field']],
        ]);
    }

    public function rest_verify_secret($request) {
        $secret = $request->get_header('X-Conviro-Secret');
        $stored = get_option('conviro_plugin_secret', '');
        if ($secret && $stored && hash_equals($stored, $secret)) return true;

        // Fallback: API key
        $auth = $request->get_header('Authorization');
        if ($auth) {
            $key = str_replace('Bearer ', '', $auth);
            $stored_key = $this->get_api_key();
            if ($stored_key && $key === $stored_key) return true;
        }

        return new WP_Error('unauthorized', 'Unauthorized', ['status' => 401]);
    }

    public function rest_order_lookup($request) {
        if (!$this->is_woocommerce_active()) return new WP_REST_Response(['error' => 'woocommerce_not_active'], 400);

        $order_number = $request->get_param('order_number');

        // Try exact match by order number or ID
        $found_order = null;
        $all_statuses = array_keys(wc_get_order_statuses());

        // Method 1: by ID
        $by_id = wc_get_order(absint($order_number));
        if ($by_id && $by_id->get_id()) $found_order = $by_id;

        // Method 2: search
        if (!$found_order) {
            $results = wc_get_orders(['limit' => 3, 's' => $order_number, 'status' => $all_statuses, 'orderby' => 'date', 'order' => 'DESC']);
            foreach ($results as $o) {
                if ((string)$o->get_order_number() === (string)$order_number || (string)$o->get_id() === (string)$order_number) {
                    $found_order = $o;
                    break;
                }
            }
            if (!$found_order && !empty($results)) $found_order = $results[0];
        }

        if (!$found_order) return new WP_REST_Response(['found' => false, 'orderNumber' => $order_number], 200);

        $order = $found_order;
        $status = $order->get_status();
        $labels = wc_get_order_statuses();

        // Tracking info from popular plugins
        $tracking_number = $tracking_url = null;
        $tracking_items = $order->get_meta('_wc_shipment_tracking_items');
        if (is_array($tracking_items) && !empty($tracking_items)) {
            $latest = end($tracking_items);
            $tracking_number = $latest['tracking_number'] ?? null;
            $tracking_url = $latest['custom_tracking_link'] ?? null;
        }
        if (!$tracking_number) $tracking_number = $order->get_meta('_tracking_number') ?: $order->get_meta('_shipment_tracking_number') ?: null;

        $items = [];
        foreach ($order->get_items() as $item) $items[] = $item->get_name();

        return new WP_REST_Response([
            'found' => true,
            'orderId' => $order->get_id(),
            'orderNumber' => $order->get_order_number(),
            'status' => $status,
            'statusLabel' => $labels['wc-' . $status] ?? $status,
            'total' => $order->get_total(),
            'currency' => $order->get_currency(),
            'dateCreated' => $order->get_date_created() ? $order->get_date_created()->format('c') : null,
            'trackingNumber' => $tracking_number,
            'trackingUrl' => $tracking_url,
            'lineItems' => implode(', ', array_slice($items, 0, 5)),
            'customerName' => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'customerEmail' => $order->get_billing_email(),
            'paymentMethod' => $order->get_payment_method_title(),
            'shippingMethod' => $order->get_shipping_method(),
        ], 200);
    }

    public function rest_product_list($request) {
        if (!$this->is_woocommerce_active()) return new WP_REST_Response(['error' => 'woocommerce_not_active'], 400);
        $args = ['limit' => $request->get_param('limit'), 'status' => 'publish'];
        $search = $request->get_param('search');
        if ($search) $args['s'] = $search;

        $products = wc_get_products($args);
        $result = array_map(function($p) {
            return [
                'id' => $p->get_id(), 'name' => $p->get_name(),
                'price' => $p->get_price(), 'regularPrice' => $p->get_regular_price(),
                'salePrice' => $p->get_sale_price(), 'stockStatus' => $p->get_stock_status(),
                'permalink' => $p->get_permalink(),
                'categories' => array_map(function($t) { return $t->name; }, wp_get_post_terms($p->get_id(), 'product_cat')),
            ];
        }, $products);
        return new WP_REST_Response(['products' => $result, 'total' => count($result)], 200);
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // Admin Settings
    // ═══════════════════════════════════════════════════════════════════════════

    public function admin_menu() {
        add_menu_page('Conviro AI Chat', 'Conviro Chat', 'manage_options', 'conviro-ai-chat', [$this, 'render_settings_page'], 'dashicons-format-chat', 58);
    }

    public function register_settings() {
        register_setting('conviro_settings', 'conviro_api_key', ['sanitize_callback' => 'sanitize_text_field']);
        register_setting('conviro_settings', 'conviro_public_key', ['sanitize_callback' => 'sanitize_text_field']);
        register_setting('conviro_settings', 'conviro_widget_enabled', ['sanitize_callback' => 'absint', 'default' => 1]);
        register_setting('conviro_settings', 'conviro_widget_position', ['sanitize_callback' => 'sanitize_text_field', 'default' => 'bottom-right']);
        register_setting('conviro_settings', 'conviro_primary_color', ['sanitize_callback' => 'sanitize_hex_color', 'default' => '#2563eb']);
        register_setting('conviro_settings', 'conviro_greeting_message', ['sanitize_callback' => 'sanitize_text_field', 'default' => '']);
        register_setting('conviro_settings', 'conviro_greeting_delay', ['sanitize_callback' => 'absint', 'default' => 3]);
        register_setting('conviro_settings', 'conviro_wc_order_hook', ['sanitize_callback' => 'absint', 'default' => 1]);
        register_setting('conviro_settings', 'conviro_abandoned_cart', ['sanitize_callback' => 'absint', 'default' => 0]);
        register_setting('conviro_settings', 'conviro_abandoned_cart_delay', ['sanitize_callback' => 'absint', 'default' => 5]);
        register_setting('conviro_settings', 'conviro_abandoned_cart_message', ['sanitize_callback' => 'sanitize_textarea_field', 'default' => '']);
    }

    public function admin_scripts($hook) {
        if ($hook !== 'toplevel_page_conviro-ai-chat') return;
        wp_enqueue_style('conviro-admin', CONVIRO_PLUGIN_URL . 'admin.css', [], CONVIRO_VERSION);
    }

    public function render_settings_page() {
        $connected = false;
        $tenant_name = '';
        $api_key = $this->get_api_key();
        if (!empty($api_key)) {
            $result = $this->api_request('GET', '/v1/api/woocommerce/verify');
            if (!is_wp_error($result) && !empty($result['connected'])) {
                $connected = true;
                $tenant_name = $result['tenantName'] ?? '';
            }
        }

        $greeting_msg = get_option('conviro_greeting_message', '');
        $greeting_delay = get_option('conviro_greeting_delay', 3);
        $cart_delay = get_option('conviro_abandoned_cart_delay', 5);
        $cart_message = get_option('conviro_abandoned_cart_message', '');
        ?>
        <div class="wrap conviro-settings">
            <h1>Conviro AI Chat</h1>

            <?php if ($connected): ?>
                <div class="notice notice-success inline"><p>
                    <strong>&#10003;</strong> Connected to <strong><?php echo esc_html($tenant_name); ?></strong>'s Workspace
                    &mdash; <span style="color:#16a34a">API active, webhooks ready</span>
                </p></div>
            <?php elseif (!empty($api_key)): ?>
                <div class="notice notice-error inline"><p><strong>&#10007;</strong> Connection failed — check your API key.</p></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields('conviro_settings'); ?>

                <!-- 1. API Connection -->
                <div class="conviro-card">
                    <h2>1. API Connection</h2>
                    <table class="form-table">
                        <tr>
                            <th><label for="conviro_api_key">API Key</label></th>
                            <td>
                                <input type="password" id="conviro_api_key" name="conviro_api_key" value="<?php echo esc_attr($api_key); ?>" class="regular-text" placeholder="cvr_live_..." />
                                <p class="description">Get your API key from <a href="https://app.conviro.io/dashboard/settings/api-keys" target="_blank">Conviro Dashboard</a></p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="conviro_public_key">Widget Public Key</label></th>
                            <td>
                                <input type="text" id="conviro_public_key" name="conviro_public_key" value="<?php echo esc_attr($this->get_public_key()); ?>" class="regular-text" placeholder="pk_..." />
                                <p class="description">Found in Chatbot &gt; Channels &gt; Public Key</p>
                            </td>
                        </tr>
                    </table>
                    <button type="button" class="button" id="conviro-test-btn">Test Connection</button>
                    <span id="conviro-test-result"></span>
                </div>

                <!-- 2. Chat Widget -->
                <div class="conviro-card">
                    <h2>2. Chat Widget</h2>
                    <table class="form-table">
                        <tr>
                            <th>Enable Widget</th>
                            <td><label><input type="checkbox" name="conviro_widget_enabled" value="1" <?php checked(get_option('conviro_widget_enabled', 1)); ?> /> Show chat widget on all pages</label></td>
                        </tr>
                        <tr>
                            <th><label for="conviro_widget_position">Position</label></th>
                            <td>
                                <select id="conviro_widget_position" name="conviro_widget_position">
                                    <option value="bottom-right" <?php selected(get_option('conviro_widget_position', 'bottom-right'), 'bottom-right'); ?>>Bottom Right</option>
                                    <option value="bottom-left" <?php selected(get_option('conviro_widget_position'), 'bottom-left'); ?>>Bottom Left</option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="conviro_primary_color">Primary Color</label></th>
                            <td><input type="color" id="conviro_primary_color" name="conviro_primary_color" value="<?php echo esc_attr(get_option('conviro_primary_color', '#2563eb')); ?>" /></td>
                        </tr>
                        <tr>
                            <th><label for="conviro_greeting_message">Greeting Message</label></th>
                            <td>
                                <input type="text" id="conviro_greeting_message" name="conviro_greeting_message" value="<?php echo esc_attr($greeting_msg); ?>" class="regular-text" placeholder="Hello! How can I help you today?" />
                                <p class="description">Shown as a bubble before the widget is opened. Leave empty to disable.</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="conviro_greeting_delay">Greeting Delay (seconds)</label></th>
                            <td><input type="number" id="conviro_greeting_delay" name="conviro_greeting_delay" value="<?php echo esc_attr($greeting_delay); ?>" min="0" max="60" style="width:80px" /></td>
                        </tr>
                    </table>
                    <button type="button" class="button" id="conviro-save-greeting-btn">Sync Greeting to Conviro</button>
                    <span id="conviro-greeting-result">
                        <?php
                        $last_sync = get_option('conviro_greeting_last_sync', '');
                        if ($last_sync) {
                            echo '<span style="color:#64748b;font-size:12px;margin-left:8px">Last synced: ' . esc_html(human_time_diff(strtotime($last_sync))) . ' ago</span>';
                        }
                        ?>
                    </span>
                    <p class="description" style="margin-top:6px">Widget greeting is loaded from Conviro at runtime. Changes made in Conviro Dashboard will take effect immediately without re-syncing here.</p>
                </div>

                <!-- 3. WooCommerce -->
                <?php if ($this->is_woocommerce_active()): ?>
                <div class="conviro-card">
                    <h2>3. WooCommerce Integration</h2>
                    <table class="form-table">
                        <tr>
                            <th>Order Notifications</th>
                            <td><label><input type="checkbox" name="conviro_wc_order_hook" value="1" <?php checked(get_option('conviro_wc_order_hook', 1)); ?> /> Send order status changes to Conviro (lead capture + contact sync)</label></td>
                        </tr>
                        <tr>
                            <th>Abandoned Cart Recovery</th>
                            <td>
                                <label><input type="checkbox" name="conviro_abandoned_cart" value="1" <?php checked(get_option('conviro_abandoned_cart', 0)); ?> /> Open chat when cart is idle on checkout/cart pages</label>
                                <div style="margin-top:8px">
                                    <label>Delay: <input type="number" name="conviro_abandoned_cart_delay" value="<?php echo esc_attr($cart_delay); ?>" min="1" max="30" style="width:60px" /> minutes</label>
                                </div>
                                <div style="margin-top:8px">
                                    <label>Message:<br>
                                    <textarea name="conviro_abandoned_cart_message" rows="2" class="regular-text" placeholder="I noticed you have items in your cart. Need any help?"><?php echo esc_textarea($cart_message); ?></textarea>
                                    </label>
                                </div>
                            </td>
                        </tr>
                    </table>
                    <p>
                        <button type="button" class="button" id="conviro-seed-btn">Load FAQ Templates</button>
                        <button type="button" class="button" id="conviro-sync-btn">Sync Products to KB</button>
                        <span id="conviro-wc-result"></span>
                    </p>
                </div>
                <?php endif; ?>

                <?php submit_button(); ?>
            </form>
        </div>

        <script>
        jQuery(function($) {
            // Test Connection
            $('#conviro-test-btn').on('click', function() {
                var $btn = $(this), $res = $('#conviro-test-result');
                $btn.prop('disabled', true).text('Testing...');
                $res.html('');
                $.post(ajaxurl, { action: 'conviro_test_connection', api_key: $('#conviro_api_key').val(), public_key: $('#conviro_public_key').val(), _wpnonce: '<?php echo wp_create_nonce('conviro_ajax'); ?>' }, function(r) {
                    if (r.success) {
                        var msg = '<span style="color:#16a34a;font-weight:600">&#10003; Connected to ' + (r.data.tenantName || 'Conviro') + '</span>';
                        if (r.data.publicKeyAutoFixed) { msg += '<br><span style="color:#d97706">&#9888; Widget key corrected to ' + r.data.fixedPublicKey + '</span>'; $('#conviro_public_key').val(r.data.fixedPublicKey); }
                        else if (r.data.publicKeyValid === true) msg += ' <span style="color:#16a34a">&#10003; Widget key OK</span>';
                        $res.html(msg);
                        $btn.text('Connected').css({background:'#16a34a',color:'#fff',borderColor:'#16a34a'});
                    } else {
                        $res.html('<span style="color:#dc2626;font-weight:600">&#10007; ' + (r.data || 'Failed') + '</span>');
                        $btn.text('Test Connection');
                    }
                    $btn.prop('disabled', false);
                }).fail(function() { $res.html('<span style="color:#dc2626">&#10007; Network error</span>'); $btn.prop('disabled', false).text('Test Connection'); });
            });

            // Sync Greeting
            $('#conviro-save-greeting-btn').on('click', function() {
                var $btn = $(this), $res = $('#conviro-greeting-result');
                $btn.prop('disabled', true);
                $.post(ajaxurl, {
                    action: 'conviro_save_greeting',
                    greeting_message: $('#conviro_greeting_message').val(),
                    greeting_delay: $('#conviro_greeting_delay').val(),
                    _wpnonce: '<?php echo wp_create_nonce('conviro_ajax'); ?>'
                }, function(r) {
                    $res.html(r.success ? '<span style="color:#16a34a">&#10003; Synced</span>' : '<span style="color:#dc2626">&#10007; ' + (r.data || 'Error') + '</span>');
                    $btn.prop('disabled', false);
                });
            });

            // Seed KB
            $('#conviro-seed-btn').on('click', function() {
                var $btn = $(this), $res = $('#conviro-wc-result');
                $btn.prop('disabled', true); $res.text('Loading...');
                $.post(ajaxurl, { action: 'conviro_seed_kb', _wpnonce: '<?php echo wp_create_nonce('conviro_ajax'); ?>' }, function(r) {
                    $res.text(r.success ? r.data.seeded + ' FAQ templates loaded' : 'Error: ' + (r.data || 'Unknown'));
                    $btn.prop('disabled', false);
                });
            });

            // Sync Products
            $('#conviro-sync-btn').on('click', function() {
                var $btn = $(this), $res = $('#conviro-wc-result');
                $btn.prop('disabled', true); $res.text('Syncing...');
                $.post(ajaxurl, { action: 'conviro_sync_products', _wpnonce: '<?php echo wp_create_nonce('conviro_ajax'); ?>' }, function(r) {
                    $res.text(r.success ? r.data.synced + ' products synced' : 'Error: ' + (r.data || 'Unknown'));
                    $btn.prop('disabled', false);
                });
            });
        });
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // Widget Injection
    // ═══════════════════════════════════════════════════════════════════════════

    public function inject_widget() {
        if (!get_option('conviro_widget_enabled', 1)) return;
        if (!$this->is_connected()) return; // No API key = no widget

        $pk = esc_js($this->get_public_key());
        $api_url = esc_url(CONVIRO_API_BASE);
        $position = esc_js(get_option('conviro_widget_position', 'bottom-right'));
        $color = esc_js(get_option('conviro_primary_color', '#2563eb'));
        $greeting = esc_js(get_option('conviro_greeting_message', ''));
        $greeting_delay = absint(get_option('conviro_greeting_delay', 3));

        // Validate color format
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#2563eb';
        // Validate position
        if (!in_array($position, ['bottom-right', 'bottom-left'], true)) $position = 'bottom-right';
        // Validate public key format
        if (!preg_match('/^pk_[a-f0-9]{20,}$/', $pk)) return;
        ?>
        <script>
        (function(w,d,s,o,f,js,fjs){
            if(d.getElementById(o))return;
            w['ChatWidget']=o;w[o]=w[o]||function(){(w[o].q=w[o].q||[]).push(arguments)};
            js=d.createElement(s);fjs=d.getElementsByTagName(s)[0];
            js.id=o;js.src=f;js.async=1;fjs.parentNode.insertBefore(js,fjs);
        }(window,document,'script','cw','https://cdn.conviro.io/widget/widget.iife.js'));
        cw('init',{
            publicKey:'<?php echo $pk; ?>',
            apiUrl:'<?php echo esc_js($api_url); ?>',
            position:'<?php echo $position; ?>',
            primaryColor:'<?php echo $color; ?>'
            <?php if ($greeting): ?>,greetingMessage:'<?php echo $greeting; ?>',greetingDelay:<?php echo $greeting_delay; ?><?php endif; ?>
        });
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // Abandoned Cart Recovery
    // ═══════════════════════════════════════════════════════════════════════════

    public function inject_abandoned_cart_tracker() {
        // Only inject on cart and checkout pages
        if (!function_exists('is_cart') || (!is_cart() && !is_checkout())) return;
        if (!$this->is_connected()) return;

        $delay_ms = absint(get_option('conviro_abandoned_cart_delay', 5)) * 60 * 1000;
        $message = esc_js(get_option('conviro_abandoned_cart_message', 'I noticed you have items in your cart. Need any help completing your purchase?'));
        if (empty($message)) $message = 'I noticed you have items in your cart. Need any help completing your purchase?';

        // Get cart info for context
        $cart_total = '';
        $cart_items = '';
        if (function_exists('WC') && WC()->cart) {
            $cart_total = WC()->cart->get_total();
            $items = [];
            foreach (WC()->cart->get_cart() as $item) {
                $product = $item['data'];
                if ($product) $items[] = $product->get_name();
            }
            $cart_items = esc_js(implode(', ', array_slice($items, 0, 3)));
        }
        ?>
        <script>
        (function(){
            var fired = false;
            var delay = <?php echo $delay_ms; ?>;

            function triggerAbandonedCart() {
                if (fired) return;
                if (typeof cw === 'undefined') return;
                fired = true;

                var msg = '<?php echo $message; ?>';
                <?php if ($cart_items): ?>
                msg += '\n\nYour cart: <?php echo $cart_items; ?>';
                <?php endif; ?>

                // Open widget first, wait for session to initialize, then send
                cw('open');
                setTimeout(function() { cw('send', msg); }, 1500);
            }

            var timer = setTimeout(triggerAbandonedCart, delay);

            // Reset timer on user interaction (they're still active)
            var resetTimer = function() {
                if (fired) return;
                clearTimeout(timer);
                timer = setTimeout(triggerAbandonedCart, delay);
            };
            document.addEventListener('click', resetTimer);
            document.addEventListener('keypress', resetTimer);
            document.addEventListener('scroll', resetTimer);
        })();
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // WooCommerce Order Hooks
    // ═══════════════════════════════════════════════════════════════════════════

    public function on_order_status_changed($order_id, $old_status, $new_status, $order) {
        if (!get_option('conviro_wc_order_hook', 1)) return;

        $this->api_request('POST', '/v1/api/woocommerce/webhook/order', [
            'event' => 'order.status_changed',
            'payload' => [
                'id' => $order_id,
                'order_number' => $order->get_order_number(),
                'status' => $new_status,
                'previous_status' => $old_status,
                'total' => $order->get_total(),
                'currency' => $order->get_currency(),
                'billing' => [
                    'first_name' => $order->get_billing_first_name(),
                    'last_name' => $order->get_billing_last_name(),
                    'email' => $order->get_billing_email(),
                    'phone' => $order->get_billing_phone(),
                ],
                'line_items' => array_map(function($item) {
                    return ['name' => $item->get_name(), 'quantity' => $item->get_quantity(), 'total' => $item->get_total()];
                }, $order->get_items()),
                'date_created' => $order->get_date_created() ? $order->get_date_created()->format('c') : '',
            ],
        ]);
    }

    public function on_customer_note($data) {
        $order = wc_get_order($data['order_id'] ?? 0);
        if (!$order) return;

        $this->api_request('POST', '/v1/api/woocommerce/webhook/order', [
            'event' => 'order.customer_note',
            'payload' => [
                'id' => $order->get_id(),
                'order_number' => $order->get_order_number(),
                'status' => $order->get_status(),
                'total' => $order->get_total(),
                'currency' => $order->get_currency(),
                'billing' => [
                    'first_name' => $order->get_billing_first_name(),
                    'last_name' => $order->get_billing_last_name(),
                    'email' => $order->get_billing_email(),
                ],
                'date_created' => $order->get_date_created() ? $order->get_date_created()->format('c') : '',
            ],
        ]);
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // AJAX Handlers
    // ═══════════════════════════════════════════════════════════════════════════

    public function ajax_test_connection() {
        check_ajax_referer('conviro_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');

        $api_key = isset($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : $this->get_api_key();
        $public_key = isset($_POST['public_key']) ? sanitize_text_field(wp_unslash($_POST['public_key'])) : $this->get_public_key();

        if (empty($api_key)) { wp_send_json_error('API key is empty'); return; }

        $verify_body = ['storeUrl' => home_url()];
        if (!empty($public_key)) $verify_body['publicKey'] = $public_key;

        $response = wp_remote_request(CONVIRO_API_BASE . '/v1/api/woocommerce/verify', [
            'method' => 'POST', 'timeout' => 15,
            'headers' => ['Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json'],
            'body' => wp_json_encode($verify_body),
            'sslverify' => (strpos(CONVIRO_API_BASE, 'localhost') === false),
        ]);

        if (is_wp_error($response)) { wp_send_json_error($response->get_error_message()); return; }

        $code = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($code >= 400) { wp_send_json_error($data['message'] ?? "HTTP $code"); return; }

        // Save everything
        update_option('conviro_api_key', $api_key);
        if (!empty($data['pluginSecret'])) update_option('conviro_plugin_secret', $data['pluginSecret']);
        if (isset($data['publicKeyValid']) && !$data['publicKeyValid'] && !empty($data['validPublicKey'])) {
            update_option('conviro_public_key', $data['validPublicKey']);
            $data['publicKeyAutoFixed'] = true;
            $data['fixedPublicKey'] = $data['validPublicKey'];
        } elseif (!empty($public_key)) {
            update_option('conviro_public_key', $public_key);
        }

        wp_send_json_success($data);
    }

    /** Sync greeting message to Conviro chatbot widget config */
    public function ajax_save_greeting() {
        check_ajax_referer('conviro_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');

        $greeting = isset($_POST['greeting_message']) ? sanitize_text_field(wp_unslash($_POST['greeting_message'])) : '';
        $delay = isset($_POST['greeting_delay']) ? absint($_POST['greeting_delay']) : 3;

        // Save locally
        update_option('conviro_greeting_message', $greeting);
        update_option('conviro_greeting_delay', $delay);
        update_option('conviro_greeting_last_sync', gmdate('Y-m-d H:i:s'));

        // Sync to Conviro chatbot widget config
        $result = $this->api_request('POST', '/v1/api/woocommerce/widget-config', [
            'greetingMessage' => $greeting,
            'greetingDelay' => $delay,
            'publicKey' => $this->get_public_key(),
        ]);

        if (is_wp_error($result)) wp_send_json_error($result->get_error_message());
        wp_send_json_success(['synced' => true]);
    }

    public function ajax_seed_kb() {
        check_ajax_referer('conviro_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
        $result = $this->api_request('POST', '/v1/api/woocommerce/kb/seed', ['storeUrl' => home_url(), 'publicKey' => $this->get_public_key()]);
        if (is_wp_error($result)) wp_send_json_error($result->get_error_message());
        wp_send_json_success($result);
    }

    public function ajax_sync_products() {
        check_ajax_referer('conviro_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
        if (!$this->is_woocommerce_active()) { wp_send_json_error('WooCommerce not active'); return; }

        $products = wc_get_products(['limit' => 50, 'status' => 'publish']);
        $payload = array_map(function($p) {
            return [
                'id' => $p->get_id(), 'name' => $p->get_name(),
                'description' => $p->get_description(), 'short_description' => $p->get_short_description(),
                'price' => $p->get_price(), 'regular_price' => $p->get_regular_price(), 'sale_price' => $p->get_sale_price(),
                'categories' => array_map(function($t) { return ['name' => $t->name]; }, wp_get_post_terms($p->get_id(), 'product_cat')),
                'stock_status' => $p->get_stock_status(), 'permalink' => $p->get_permalink(),
            ];
        }, $products);

        $result = $this->api_request('POST', '/v1/api/woocommerce/products/sync', ['products' => $payload, 'publicKey' => $this->get_public_key()]);
        if (is_wp_error($result)) wp_send_json_error($result->get_error_message());
        wp_send_json_success($result);
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // Activation
    // ═══════════════════════════════════════════════════════════════════════════

    public function on_activate() {
        if (!get_option('conviro_widget_enabled')) update_option('conviro_widget_enabled', 1);
        flush_rewrite_rules();
    }
}

Conviro_AI_Chat::instance();
