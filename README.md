# Conviro AI Chat for WooCommerce

The official WordPress plugin. Loads the [Conviro](https://useconviro.com) chat widget on your WooCommerce store and wires it into customer, order, and product data — so the bot can answer "where's my order?" with real values instead of "please check your email."

## What it does

- Installs the widget on every page (admin toggle for opt-out).
- Sends order status changes (`processing`, `shipped`, `cancelled`, etc) to Conviro as webhook events, so the bot has up-to-date context when customers ask follow-ups.
- Exposes two REST endpoints (`/wp-json/conviro/v1/order-lookup` and `/products`) that the bot's tool-use layer calls when a visitor asks about a specific order or product. Authenticated via a per-store secret negotiated on first connection.
- Triggers an "abandoned cart" prompt after configurable idle time on cart/checkout pages.
- Optional one-click sync of your product catalog into the Conviro knowledge base.

## Install

1. Download or clone this repo into `wp-content/plugins/conviro-ai-chat/`.
2. Activate **Conviro AI Chat** under **Plugins** in WP admin.
3. Go to **Conviro Chat** in the admin sidebar, paste your API key from [app.conviro.io/dashboard/settings/api-keys](https://app.conviro.io/dashboard/settings/api-keys), and the public key from your widget channel.
4. Click **Test Connection** — green checkmark means you're done.

Once you're ready, hit **Load FAQ Templates** to seed common e-commerce questions, then **Sync Products to KB** to push your catalog. Customers can now ask "do you ship to Germany?" or "is the Wave Lamp in stock?" and get real answers.

## How the REST endpoints stay safe

The plugin registers two custom REST routes the Conviro flow engine calls during chat:

| Route | Used for |
| ----- | -------- |
| `GET /wp-json/conviro/v1/order-lookup?order_number=…` | "Where's my order #1234?" |
| `GET /wp-json/conviro/v1/products?search=…` | "Do you have the wave lamp in red?" |

Authentication is two-tiered. On first `Test Connection`, the Conviro backend returns a `pluginSecret` which the plugin stores in `wp_options`. Subsequent requests must present that secret via `X-Conviro-Secret`. As a fallback, an `Authorization: Bearer <api_key>` header also works.

If neither matches, the route returns `401`. Standard WP REST permission callback, no shortcut.

## Settings reference

| Option | Default | Purpose |
| ------ | ------- | ------- |
| API key | (empty) | Server-to-server identity. Needed for webhooks and tool calls. |
| Public key | (empty) | Widget channel identifier. Safe to ship in HTML. |
| Widget enabled | on | Master toggle. Off = no script injected anywhere. |
| Position | `bottom-right` | Or `bottom-left`. |
| Primary color | `#2563eb` | Hex code. Validated; falls back to default if malformed. |
| Greeting message | (empty) | Bubble shown before widget is opened. Synced to Conviro on save. |
| Greeting delay | 3 | Seconds before greeting appears. |
| Order notifications | on | Forwards order status changes to Conviro. |
| Abandoned cart | off | When on, opens the chat with a contextual prompt if a cart page is idle. |
| Abandoned cart delay | 5 | Minutes of idle before triggering. |

## Compatibility

- PHP 7.4+
- WordPress 5.8+
- WooCommerce 5.0+ (8.5+ tested)

Tested with the standard Storefront theme and most popular page builders (Elementor, Divi, Bricks). The widget loads via `wp_footer` so any theme that calls `wp_footer()` works.

## Building the distribution zip

For WordPress.org submission or manual install via the **Plugins → Add New → Upload** route:

```
zip -r conviro-ai-chat.zip conviro-ai-chat.php admin.css readme.txt languages -x "*.DS_Store"
```

The resulting `conviro-ai-chat.zip` is what you upload.

## Reporting issues

Open an issue here on GitHub. Pull requests are welcome — please test against a real WooCommerce + Conviro setup before submitting, and include the WP/WC versions you tested with.
