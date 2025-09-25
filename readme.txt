=== Satia BTC Metrics ===
Contributors: massatianagara
Donate link: https://sociabuzz.com/massatianagara/donate
Tags: bitcoin, crypto, btc, tracker, metrics, shortcode
Requires at least: 5.8
Tested up to: 6.8.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

BTC-only metrics as lightweight text shortcodes: price, NAV, gains, yields, and volatility.

== Description ==

**Satia BTC Metrics** is a lightweight WordPress plugin to display Bitcoin metrics on your site.  
It outputs data as **text-only shortcodes**, so you can style them with your theme or page builder.

**Features**
* Shortcodes for BTC price, NAV, holdings, gains, yield, and volatility
* Yield types: YTD, QTD, custom, baseline, annual final, annual YTD, annual locked
* NAV and gains in BTC or USD (full or millions)
* Historical & implied volatility (Deribit IV with HV-blend fallback)
* Update Bar with timezone-aware “last updated”
* Admin panel with Settings, Docs, and Coffee (donation) tabs
* Debug mode with logging, demo data loader, uninstall cleanup

**Why text-only?**  
No heavy widgets or tables — just pure data you can drop anywhere (posts, pages, widgets) and style freely.

⚠️ Disclaimer: This plugin is for informational purposes only and does **not** provide financial advice.

== Installation ==

1. Upload the `satia-btc-metrics` folder to `/wp-content/plugins/`.
2. Activate through **Plugins → Installed Plugins**.
3. Go to **BTC Metrics → Settings** in your admin sidebar.
4. Add shortcodes in posts or pages, for example:

[sbm metric="price"]
[sbm metric="yield" type="annual" year="2024"]
[sbm metric="nav" scale="millions"]
[sbm_update_bar style="long" tz="Asia/Jakarta"]

== Usage ==

**Core shortcodes**

[sbm metric="price" decimals="0" format="compact" refresh="60"]  
[sbm metric="holdings"]  
[sbm metric="nav" scale="millions|full"]  
[sbm metric="gain_btc" type="ytd|qtd|baseline"]  
[sbm metric="gain_usd" type="ytd|qtd|baseline" scale="full"]  
[sbm metric="yield" type="ytd|qtd|custom|baseline|annual|annual_final|annual_ytd|annual_locked" year="2024"]  
[sbm metric="histvol" window="30"]  
[sbm metric="implvol"]  
[sbm metric="compare" lookback="7"]  
[sbm_vols] ; prints 30D | 90D | 365D  
[sbm_update_bar style="full|long|short" tz="Asia/Jakarta"]

**Tips**
- Turn off live updates: set `refresh="0"` on the `price` shortcode (or set global Refresh to `0` in Settings). Minimum effective interval ≈ **30s**.
- `annual_locked` measures since **Dec 31** of that year → today. Default year can be set in Settings.
- `nav`/`gain_usd` can be shown as **full USD** or **in millions** via `scale`.

== Frequently Asked Questions ==

= Does this support other coins besides BTC? =
No. It’s **BTC-only**, by design, for simplicity and reliability.

= Which APIs are used? =
* Price & history: CoinGecko (primary), Binance (fallback)  
* Implied volatility: Deribit (primary)  
* Volatility fallback: weighted blend of 30D/90D/180D/365D HV

= Does it show charts? =
No. The output is **text-only**, lightweight, and fast.

= How do I turn off live updates? =
Set `refresh="0"` on the `price` shortcode or set the global Refresh interval to `0` in Settings.

= Why does my % move without refreshing the page? =
The plugin listens for new prices and recalculates NAV, USD gains, and dynamic yield on the fly.

= Time zone looks wrong. =
Set **Default Timezone** in Settings, or pass `tz="Your/City"` in `[sbm_update_bar]`.

= Multisite? =
Yes. Uninstalling on a site removes that site’s options and cached data only.

== Caching & Fallbacks (Quick View) ==

- **Price (USD):** cache ~30s, grace ~5m; sources: CoinGecko → Binance → Bitstamp  
- **Market history:** cache ~10m, grace ~3m; sources: CoinGecko → Binance (daily candles)  
- **Day open/close:** cache ~15m, grace ~5m; sources: Binance → CoinGecko (range)  
- **Implied Volatility:** cache ~5m, grace ~3m; sources: Deribit → Historical Estimate (HV blend)

“Grace” means if providers pause briefly, a very recent cached value can be shown so the page stays usable.

== Security & Access ==

- The price JSON endpoint is **public and read-only**: `/wp-json/sbm/v1/price`  
- It returns **price and timing info only** (no personal data).  
- Need to read it from another site/app? A developer can enable CORS safely if required.

== Using with Page Cache / CDN ==

- The REST endpoint sends smart cache headers and an ETag.  
- Full-page cache is OK; the small browser refresh keeps numbers fresh.  
- Do **not** force long cache on the JSON endpoint; let its headers control freshness.

== Cron (if your host disables WP-Cron) ==

Add a real cron on your server (example):

*/2 * * * * php /path/to/wordpress/wp-cron.php >/dev/null 2>&1

== Simple Styling (optional) ==

Add to your theme’s CSS:

/* Keep numbers aligned neatly /
.sbm-price,.sbm-nav,.sbm-gain-usd,.sbm-yield-dyn{font-variant-numeric:tabular-nums;}
/ Softer time text */
.sbm-rel{opacity:.8}

== Privacy ==

This plugin **does not collect or store personal data** about your visitors.  
It uses public market data from third-party APIs (CoinGecko, Binance, Deribit).

- Server-side requests fetch prices/volatility without sending user identifiers.  
- When a live widget is on the page, the **browser fetches price from your site’s REST/AJAX endpoint**, not from 3rd-party APIs.  
- Caching uses WordPress Transients. No tracking pixels or telemetry.

Site owners remain responsible for their own privacy/cookie notices as required by local laws.

== Screenshots ==

1. Example shortcode output inside a post  
2. Settings page with holdings and global options  
3. Update Bar output (full styles)  
4. Coffee Letter donation tab

== Changelog ==

= 1.0.0 =
* Initial release 🎉  
* BTC-only metrics: price, NAV, holdings, gains  
* Yield: YTD, QTD, annual final, annual YTD, annual locked, custom, baseline  
* Historical volatility + Implied volatility (Deribit IV / HV blend)  
* Update Bar with timezone conversion  
* Admin Settings + Docs + Coffee Letter  
* Demo data loader & debug logging  
* Clean uninstall hook

== Upgrade Notice ==

= 1.0.0 =
First stable release.  
Please update regularly for bug fixes and new features.

== Credits ==

Made with ❤️ by Satia.  
Powered by CoinGecko, Binance & Deribit APIs.  
If you enjoy this plugin, consider [buying me a coffee](https://sociabuzz.com/massatianagara/donate).
