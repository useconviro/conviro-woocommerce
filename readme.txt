=== Conviro AI Chat for WooCommerce ===
Contributors: conviro
Tags: chatbot, ai, woocommerce, live chat, customer support
Requires at least: 5.8
Tested up to: 6.5
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-powered live chat for WooCommerce. Automates customer support with order tracking, product knowledge, and lead capture.

== Description ==

Conviro AI Chat adds an intelligent AI chatbot to your WooCommerce store that can:

* Answer product questions using your catalog data
* Track order status automatically
* Handle returns and shipping inquiries
* Capture leads from conversations
* Escalate to human agents when needed
* Provide 24/7 customer support

**Features:**

* One-click widget installation on all pages
* WooCommerce order status webhooks
* Automatic product catalog sync to AI knowledge base
* Pre-built FAQ templates for e-commerce
* Abandoned cart recovery prompts
* Multi-language support (EN, TR)
* Customizable widget colors and position

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu
3. Go to Conviro Chat in the admin menu
4. Enter your API Key from [Conviro Dashboard](https://app.conviro.io/dashboard/settings/api-keys)
5. Enter your Widget Public Key from Chatbot > Channels
6. Click "Test Connection" to verify
7. Optionally click "Load FAQ Templates" to pre-populate your knowledge base

== Frequently Asked Questions ==

= Do I need a Conviro account? =
Yes, sign up at [useconviro.com](https://useconviro.com) to get your API key.

= Does it work without WooCommerce? =
Yes. The chat widget loads on any WordPress site. WooCommerce features (order tracking, product sync, abandoned cart) are only active when WooCommerce is installed.

= How many messages are included? =
Plan limits and pricing are listed at [useconviro.com/pricing](https://useconviro.com/pricing).

= Where do I report bugs or request features? =
Open an issue at the [GitHub repository](https://github.com/useconviro/conviro-woocommerce).

== Changelog ==

= 1.0.0 =
* Initial public release
* Widget injection with admin configuration
* WooCommerce order status webhooks
* Product catalog sync to knowledge base
* FAQ template seeding
* Abandoned cart trigger on cart/checkout pages
* REST API endpoints for order lookup and product list (for chat-side tool calls)
