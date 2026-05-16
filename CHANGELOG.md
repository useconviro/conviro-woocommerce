# Changelog

## 1.0.0 — 2026-05-16

Initial public release.

- Widget injection (`wp_footer`) with public key + position + color config.
- Admin settings page under **Conviro Chat** menu item.
- WooCommerce order status webhook forwarding (`woocommerce_order_status_changed`, `woocommerce_new_customer_note`).
- Abandoned cart trigger on cart/checkout pages with configurable delay and message.
- REST endpoints for order lookup and product list (`/wp-json/conviro/v1/order-lookup`, `/products`) — used by the Conviro flow engine for tool calls during chat.
- AJAX handlers: Test Connection, Sync Greeting, Load FAQ Templates, Sync Products to KB.
- Two-tier auth on REST routes: plugin secret (preferred) with API key fallback.
- Color hex / public key format validation before widget render.
