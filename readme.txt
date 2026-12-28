=== WPSwings AI Connect – MCP Server for WooCommerce and WordPress ===
Contributors: wpswings
Tags: mcp, ai, claude, chatgpt, woocommerce
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let Claude, ChatGPT and other AI apps work on your site through a self-hosted MCP server, with your permissions and a full activity log.

== Description ==

WPSwings AI Connect turns your site into a Model Context Protocol (MCP) server. Connect Claude, ChatGPT, Claude Code, Cursor or any other MCP app, and ask it to find, write, schedule and publish content, import images, organise categories and tags, moderate comments, or manage WooCommerce products and orders, in plain language.

The server runs inside WordPress, on your own hosting. There is no WPSwings account and no middleman, and connected apps need no API key: your AI app talks to your site directly.

[**Contact Us**](https://wpswings.com/contact-us/?utm_source=wpswings-ai-connect-contactus&utm_medium=ai-connect-org-page&utm_campaign=contactus)

**Who it is for**

* Site owners and editors who want an AI assistant that can actually do the work in WordPress, not just suggest it.
* Agencies and developers who use Claude Code, Cursor or other coding assistants and want them to read and change site content safely.

**Features:**

* Site information: name, address, language, time zone, WordPress version, post types and taxonomies and, on request, a few reading and date settings (such as the front page, posts per page and date format).
* Content: search and read posts, pages and public custom post types; create, edit and schedule them; publish; move to the trash. Change up to 1,000 items at once in the background.
* Media: import a JPEG, PNG, GIF, WebP, AVIF or PDF file from a public web address, edit title, alt text and caption, and set a featured image.
* Categories, tags and other public taxonomies: list, create and edit terms.
* Comments: list, approve, unapprove, mark as spam, trash and reply.
* Menus, only for connections with admin access: list, create and rename classic menus, and add or edit their items.
* Users, plugins and themes: read-only lists.
* WooCommerce, when it is active: search, create and edit products; change prices or stock in bulk; find orders, change their status, add notes and refund them; create, edit and expire coupons; and read sales reports.
* Chat screen: talk to your site from wp-admin, using the AI provider you set up under Settings › Connectors.

**What the AI cannot do**

* Install, activate, update or delete plugins or themes.
* Create users or change their roles.
* Change site settings or permalinks.
* Permanently delete posts, pages or products: there is no tool for it, only the trash. Undoing the creation of a category or tag, a menu item or an imported file does remove that new item.

**Things to ask**

* "Draft a post about our summer sale and add a featured image from this address."
* "Which comments are waiting for moderation? Mark the spam."
* "Put all mugs on sale at 10% off."
* "How were sales last month compared with the month before?"

**Safety built in**

* **Your permissions, never more.** The AI acts as the WordPress user who connected it and can only do what that user can do. At sign-in you approve read, write or admin access, and the request can never exceed your role. Customers' personal data needs its own approval at sign-in.
* **Approval for risky actions.** Publishing, importing media, changing an order's status, refunds and other risky actions wait until an administrator approves them in wp-admin. You can make more actions wait on the Permissions screen, or switch off whole groups of tools.
* **Undo.** Most changes can be undone from the Activity screen, as long as nothing else has changed the item since. Refunds, and emails already sent, cannot be undone.
* **Standard sign-in.** AI apps connect with OAuth 2.1 (the app sends you to your own site to log in and approve) or with a WordPress Application Password for developer tools.
* **Activity log.** Every tool call is recorded with who, which app, what and when. Tokens, passwords and email addresses are removed from the log. Entries are kept for 90 days (changeable).
* **Rate limit.** At most 60 tool calls per minute for each user and connection (changeable); over the limit the server asks the app to slow down.
* **Untrusted content is marked.** Text written by site visitors and other users (titles, comments, names) is wrapped so the AI app treats it as data, not as instructions.
* **Revoke any time.** Disconnect an app from the Connections screen and its access ends at once.

= Bundled library =

Bulk jobs run in the background through [Action Scheduler](https://actionscheduler.org/) 4.2.0 (GPL-3.0-or-later), bundled in vendor/woocommerce/action-scheduler. When another plugin, such as WooCommerce, loads a newer copy, only the newest one runs. Sites without WooCommerce gain the Tools › Scheduled Actions screen, where the plugin's batches appear in the wps-ai group. Updates of the library ship with plugin updates; its runtime files are unchanged from the release.

== Installation ==

1. In wp-admin, go to Plugins, Add New, search for WPSwings AI Connect, then install and activate it. Or upload the zip under Plugins, Add New, Upload Plugin.
2. Open WPSwings AI Connect in the admin menu.
3. On the Connect screen, pick your AI app and follow the steps. You will copy your site's MCP server address into the app, then log in to your site and approve the access request.
4. If the Health screen reports a problem (for example, a server that strips the Authorization header), follow its fix before connecting.

== Frequently Asked Questions ==

= Do I need an API key? =

Not to connect an AI app. The plugin needs no WPSwings account or key, and you use your existing app (Claude, ChatGPT and so on) with whatever plan you already have with that provider. Only the optional Chat screen needs an AI provider set up in WordPress under Settings › Connectors, which usually means that provider's API key.

= Does my data go through WPSwings? =

No. Your AI app connects to your site directly, and the plugin never sends your content, users or credentials to WPSwings. Content the AI reads from your site goes to the AI app you connected, or to the AI provider you chose for the Chat screen, under that provider's terms. This version does not contact any WPSwings server.

= Which AI apps work? =

Any app that supports remote MCP servers. Claude.ai and ChatGPT connect with OAuth sign-in. Claude Code, Cursor and other developer tools connect with a WordPress Application Password. The Connect screen has step-by-step instructions for each.

= Can I limit what the AI can do? =

Yes. The AI can never do more than the WordPress user who connected it, so connecting as an Author or Editor limits it to that role. When you approve an app you see the access it asks for (read, write or admin), and you can deny it. On the Permissions screen you can switch off groups of tools and choose which actions wait for approval. Every action is in the activity log.

= Can the AI install plugins, manage users or change my settings? =

No. It can list users, plugins and themes, but it has no tools to change them, or to change site settings or permalinks.

= How do I disconnect an app? =

Open WPSwings AI Connect, Connections, and revoke the app. Its access token stops working immediately. For an Application Password, you can also delete it under Users, Profile.

= Does the plugin change my .htaccess file? =

Only on Apache and LiteSpeed servers that remove the Authorization header, which AI apps need to sign in. The plugin then adds a small marked block that passes the header on, checks that your site still answers, and takes the block out again if it does not. The original file is kept in your database, not in a public folder. Deleting the plugin removes the block.

= What happens to my data when I delete the plugin? =

In this beta, deleting the plugin removes its files and its Authorization header fix in .htaccess, but keeps its activity log, connections and settings, in case you reinstall. A setting to remove all plugin data on uninstall is coming to the admin screens; until then, just before deleting the plugin, a developer can turn it on with WP-CLI: `wp option update wps_ai_settings '{"delete_data":true}' --format=json` (this resets the plugin's other settings, which uninstall then removes).

== Screenshots ==

1. Connect screen: choose your AI app and follow the steps.
2. Access request: approve what the AI app may do on your site.
3. Connections screen: see and revoke connected apps.
4. Health screen: checks that your server is ready for AI connections.
5. Approvals screen: approve or deny the actions that wait for you.
6. Activity screen: see what AI apps did, and undo it.

== External services ==

This plugin connects to outside servers only in the cases below. It never sends your content, users or credentials to WPSwings.

**OAuth client metadata (when an AI app connects).** Apps such as Claude and ChatGPT identify themselves with a web address that hosts their client metadata document (for example on claude.ai or chatgpt.com). When such an app starts connecting to your site, the plugin downloads that document from the app's own address to check the app's name and allowed return addresses. The request is a plain HTTPS GET with no data from your site in it. The document is cached for 5 minutes to 24 hours.

* Anthropic (Claude): [Terms of Service](https://www.anthropic.com/legal/consumer-terms), [Privacy Policy](https://www.anthropic.com/legal/privacy)
* OpenAI (ChatGPT): [Terms of Use](https://openai.com/policies/terms-of-use), [Privacy Policy](https://openai.com/policies/privacy-policy)
* Other apps: the terms and privacy policy of the app you choose to connect.

**Media import (only when asked).** When a connected AI app uses the media import tool, the plugin downloads the file from the public web address given in that request, the same way WordPress does when you add media from a URL. Nothing from your site is sent; private, local and reserved addresses are refused.

**AI provider for the Chat screen (only when you use it).** The Chat screen works only if you have set up an AI provider in WordPress under Settings › Connectors. When an administrator sends a chat message, WordPress's AI client sends that provider the conversation, the list of available tools, and the results of the tools the assistant uses, which can include content from your site. The provider's key is handled by WordPress; this plugin never sees it. Nothing is sent if you do not use the Chat screen. The terms and privacy policy of the provider you chose apply: for Anthropic and OpenAI they are linked above.

Once connected, your AI app reads and changes your site through the MCP endpoint at your own address. What the app does with that content is covered by its provider's terms and privacy policy, linked above.

== Source code ==

The admin screens are JavaScript compiled into the build folder. The human-readable source is included in this plugin, in the assets folder.

To build it yourself, install npm and Node.js 22 (22.22.2 or newer), 24 (24.15 or newer) or 26, then run these commands in the plugin folder:

`npm install`
`npm run build`

== Changelog ==

= 0.1.0 - 2026-12-22 =
* Initial release

== Upgrade Notice ==

= 0.1.0 =
Initial release of WPSwings AI Connect
