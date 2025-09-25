<?php
/**
 * Plugin Name: Satia BTC Metrics
 * Plugin URI: https://massatianagara.github.io/btc-metrics/
 * Description: A lightweight, text-only BTC metrics plugin you can fully style with your theme. Shortcodes for price, NAV, gains, YTD/QTD/baseline yield, and historical & implied volatility. Live refresh, smart caching, and reliable data providers (CoinGecko primary, Binance backup for price; Deribit for IV; Historical Estimate as backup when IV is unavailable).
 * Version: 1.0.0
 * Author: Massatianagara
 * Author URI: https://massatianagara.github.io/btc-metrics/
 * License: GPLv2 or later
 *
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Tested up to: 6.8.2
 * Stable tag: 1.0.0
 * Text Domain: satia-btc-metrics
 * Domain Path: /languages
 *
 * === QUICK START ===
 * 1) Activate the plugin.
 * 2) Open: WP Admin → BTC Metrics → Settings.
 * 3) (Optional) Enter holdings/baseline.
 * 4) Use shortcodes, e.g.: [sbm metric="price"], [sbm metric="nav"], [sbm metric="gain_usd"], [sbm metric="yield" type="ytd"].
 * Auto-refresh: Price, NAV, USD gains, and dynamic yields (YTD/QTD/custom/baseline) update ~every 120s (configurable, min 30s) while a live widget is on the page. Disable via refresh=0 on [sbm metric="price"] or by not placing a live widget.
 *
 * === KEY YIELD MODES (IMPORTANT) ===
 * - type="annual": Jan 1 → today for the current year. For past years, equals the final annual result.
 * - type="annual_final": Jan 1 → Dec 31 of that year (uses day close on Dec 31).
 * - type="annual_ytd": Jan 1 of that year → today (current year only).
 * - type="annual_locked" / "locked": Since Dec 31 of that year → today.
 *
 * This plugin outputs TEXT ONLY (no tables). Style with your theme/CSS.
 */

if (!defined('ABSPATH')) exit;

add_action('init', function(){
  load_plugin_textdomain('satia-btc-metrics', false, dirname(plugin_basename(__FILE__)).'/languages');
});

/* =====================================================================
 * DONATION URL (for footer & coffee letter)
 * ===================================================================== */

// Define constants
define('SBM_VER', '1.0.0');
if(!defined('SBM_DONATE_URL')){
  define('SBM_DONATE_URL', 'https://sociabuzz.com/massatianagara/donate');
}

/* =====================================================================
 * SECTION A — CONSTANTS & DEFAULT OPTIONS
 * ===================================================================== */
function sbm_opt($k, $fb = null){ $v = get_option($k, null); return ($v === null || $v === '') ? $fb : $v; }
function sbm_defaults(){
  return [
    // Display defaults
    'sbm_prefix'            => '$',
    'sbm_suffix'            => '',
    'sbm_decimals'          => '0',
    'sbm_format'            => 'normal',     // normal|compact (compact prints K/M/B/T)
    'sbm_refresh'           => '120',        // seconds (0=off). Client JS clamps to >=30s.
    'sbm_timezone_default'  => 'UTC',

    // Holdings & baseline (BTC units)
    'sbm_holdings_now'      => '0',
    'sbm_holdings_qtd'      => '0',
    'sbm_holdings_ytd'      => '0',
    'sbm_custom_start'      => '',
    'sbm_anchor_date'       => '',           // custom baseline date (YYYY-MM-DD)
    'sbm_holdings_anchor'   => '0',          // BTC units at baseline
    'sbm_unit_symbol'       => '฿',

    // Yield presets
    'sbm_yield_locked_year' => '',           // default year for annual modes (optional)

    // NAV & USD gains scale
    'sbm_nav_gain_scale'    => 'millions',   // millions|full

    // CoinGecko API (optional)
    'sbm_cg_api_key'        => '',

    // Debug
    'sbm_debug'             => '0',
  ];
}

add_filter('cron_schedules', function($s){
  if(!isset($s['sbm_minute'])){
    $s['sbm_minute'] = [
      'interval'=>60,
      'display'=>_x('Every Minute','cron interval label','satia-btc-metrics')
    ];
  }
  return $s;
});

// Safety guard: if the schedule was cleared (e.g. by the host), re-add it on init.
add_action('init', function () {
  if ( ! wp_next_scheduled('sbm_pre_warm') ) {
    wp_schedule_event(time() + 60, 'sbm_minute', 'sbm_pre_warm');
  }
}, 20);

register_activation_hook(__FILE__, function (){
  foreach (sbm_defaults() as $k => $v) {
    if (get_option($k, null) === null) update_option($k, $v);
  }

  // Schedule pre-warm: start 60 seconds from now, then every “minute”.
  if ( ! wp_next_scheduled('sbm_pre_warm') ) {
    wp_schedule_event(time() + 60, 'sbm_minute', 'sbm_pre_warm');
  }
});

/* =====================================================================
 * SECTION B — DEBUG/LOGGING + TIME DRIFT
 * ===================================================================== */
function sbm_dbg($msg){
  if (sbm_opt('sbm_debug','0') !== '1') return;
  $line = gmdate('Y-m-d H:i:s').' UTC - '.$msg;
  error_log('[SatiaBTC] '.$line);
  $buf = get_transient('sbm_debug_log') ?: [];
  $buf[] = $line;
  if (count($buf) > 200) $buf = array_slice($buf, -200);
  set_transient('sbm_debug_log', $buf, 7*24*3600);
}

function sbm_note_http_date($res){
  $date = wp_remote_retrieve_header($res, 'date');
  if (!$date) return;
  $ts = strtotime($date);
  if ($ts && $ts > 0){
    $drift = $ts - time(); // positive: server behind; negative: server ahead
    set_transient('sbm_time_drift', $drift, 12*3600);

    $last_logged = (int) get_transient('sbm_time_drift_logged_at');
    $last_drift  = (int) get_transient('sbm_time_drift_last_val');
    $now         = time();
    $should_log  = (abs($drift - $last_drift) > 1) || ($now - $last_logged > 3600);

    if ($should_log && sbm_opt('sbm_debug','0') === '1'){
      sbm_dbg('Time sync via HTTP Date: drift '.(($drift>=0?'+':'')).$drift.'s');
      set_transient('sbm_time_drift_logged_at', $now, 12*3600);
      set_transient('sbm_time_drift_last_val',  $drift, 12*3600);
    }
  }
}

function sbm_time_now(){
  $drift = (int)get_transient('sbm_time_drift');
  return time() + $drift;
}

function sbm_rel_time($ts){
  $d = max(1, sbm_time_now() - (int)$ts);
  if ($d < 60)    return $d.'s ago';
  if ($d < 3600)  return floor($d/60).'m ago';
  if ($d < 86400) return floor($d/3600).'h ago';
  return floor($d/86400).'d ago';
}

function sbm_is_ymd($s){
  return is_string($s) && (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $s);
}

/* =====================================================================
 * SECTION C — HTTP HELPERS (CoinGecko backoff-aware)
 * ===================================================================== */
function sbm_cg_headers(){
  $h = [];
  $key = trim((string)sbm_opt('sbm_cg_api_key',''));
  if ($key !== '') $h['x-cg-pro-api-key'] = $key;
  return $h;
}
function sbm_cg_note_backoff($sec = 300){
  set_transient('sbm_cg_backoff_until', time() + max(60,(int)$sec), $sec);
}
function sbm_cg_can_call(){
  $u = (int)get_transient('sbm_cg_backoff_until');
  return ($u === 0 || time() >= $u);
}

function sbm_backoff_note($key, $sec=180){ set_transient("sbm_backoff_until_{$key}", time()+max(60,(int)$sec), $sec); }
function sbm_backoff_can($key){ $u=(int)get_transient("sbm_backoff_until_{$key}"); return ($u===0 || time() >= $u); }
// Allow site owners to tune grace TTL by data key (price/chart/daypx/iv)
function sbm_grace_ttl($key, $default){
// Example in theme/mu-plugin:
// add_filter('sbm_grace_ttl', function($ttl,$key){
//   if ($key==='daypx') return 600; // keep day open/close up to 10 min
//   if ($key==='iv')    return 240; // IV slightly longer
//   return $ttl;
// }, 10, 2);
  $ttl = (int) apply_filters('sbm_grace_ttl', (int)$default, (string)$key);
  return max(0, $ttl);
}
// === Grace cache helper (multisite-aware)
// if normal transient is gone but still within grace window,
// read the raw option value so we can show a very recent stale value.
function sbm_get_cache_with_grace($key, $grace_ttl, $site = false){
  // Fresh read first
  $val = $site ? get_site_transient($key) : get_transient($key);
  if ($val !== false) return [$val, false]; // [value, is_stale=false]

  // Decide option keys for site vs non-site transient
  $timeout_key = ($site ? '_site_transient_timeout_' : '_transient_timeout_') . $key;
  $value_key   = ($site ? '_site_transient_'          : '_transient_'         ) . $key;

  // Check original expiration and allow grace read
  $exp = (int) get_option($timeout_key);
  if ($exp > 0 && (time() - $exp) <= (int)$grace_ttl) {
    $stale = get_option($value_key);
    if ($stale !== false) return [$stale, true]; // [value, is_stale=true]
  }
  return [false, false];
}

// === Backoff with jitter + simple circuit breaker ===
function sbm_http_fail($prov, $code){
  // Count consecutive failures per provider
  $cnt_key = "sbm_fail_count_{$prov}";
  $cnt = (int) get_transient($cnt_key);
  $cnt = min(50, $cnt + 1);
  set_transient($cnt_key, $cnt, 30 * 60); // remember for 30 minutes

  // Base backoff: Deribit tends to be heavier → longer
  $base = ($prov==='deribit') ? 180 : 120;

  // Double for auth/rate-limit, 5xx keeps base
  if (in_array((int)$code, [401,403,429], true)) {
    $base *= 2;
  }

  // Circuit breaker: after 5 consecutive failures, back off longer
  if ($cnt >= 5) {
    $base = (int) max($base, 300); // cool down at least 5 minutes
  }
  if ($cnt >= 10) {
    $base = (int) max($base, 600); // cool down 10 minutes after many failures
  }

  // Jitter to avoid stampede
  $jitter = wp_rand(0, (int) min(60, $base/4));
  sbm_backoff_note($prov, $base + $jitter);
}

// Helper to reset failure counter on success
function sbm_http_ok($prov){
  delete_transient("sbm_fail_count_{$prov}");
}

// Soft lock helper to avoid thundering herd on cache miss.
// Simple: set a short transient lock; others skip heavy fetch for a few seconds.
function sbm_with_lock($key, $ttl_lock, $callback) {
  $lock_key = "_sbm_lock_$key";
  if (get_transient($lock_key)) {
    // Another request is doing the heavy work; let this caller read cache later.
    return null;
  }
  set_transient($lock_key, 1, max(2, (int)$ttl_lock));
  try {
    return call_user_func($callback);
  } finally {
    delete_transient($lock_key);
  }
}

/** Generic GET returning JSON (captures Date header for drift) */
function sbm_http_json($url, $timeout=15, $headers = []){
  $host = parse_url($url, PHP_URL_HOST);
  $prov = 'gen';
  if (strpos((string)$host,'deribit')!==false)   $prov='deribit';
  elseif (strpos((string)$host,'binance')!==false) $prov='binance';
  elseif (strpos((string)$host,'bitstamp')!==false) $prov='bitstamp';

  if (!sbm_backoff_can($prov)){ sbm_dbg("Backoff active for {$prov}, skip: {$url}"); return null; }

  // Allow site owners to change timeout and add headers (e.g. through a mu-plugin)
  $timeout = (int) apply_filters('sbm_http_timeout', $timeout, $prov, $url);
  $headers = (array) apply_filters('sbm_http_headers', array_merge([
    'Accept'    => 'application/json',
    'User-Agent'=> 'SatiaBTC/1.0 (+https://massatianagara.github.io/btc-metrics/)'
  ], $headers), $prov, $url);

  $res = wp_remote_get($url, [
    'timeout' => max(5, $timeout),
    'headers' => $headers
  ]);
  if (is_wp_error($res)){
    sbm_dbg('HTTP error: '.$url.' -> '.$res->get_error_message());
    return null;
  }
  sbm_note_http_date($res);
  $code = wp_remote_retrieve_response_code($res);
  if ($code !== 200){
    sbm_dbg('HTTP '.$code.' for '.$url);
    if (in_array($code, [401,403,429]) || $code>=500){
      sbm_http_fail($prov, $code);
    }
    if (sbm_opt('sbm_debug','0')==='1' && $code>=400 && $code<500){
      $body_dbg = wp_remote_retrieve_body($res);
      sbm_dbg('Body '.$code.': '.substr($body_dbg, 0, 200));
    }
    return null;
  }
  $body = wp_remote_retrieve_body($res);
  $j = json_decode($body, true);
  if ($j === null) sbm_dbg('JSON decode failed (len='.strlen($body).') for '.$url);
  sbm_http_ok($prov);
  return $j;
}

/** CoinGecko GET w/ backoff: backs off 5m on 401/429, respects optional API key */
function sbm_http_json_cg($url, $timeout=15){
  if (!sbm_cg_can_call()){
    sbm_dbg('CoinGecko backoff active, skip: '.$url);
    return null;
  }

  // Allow site owners to change timeout and add headers (e.g., via mu-plugin)
  $timeout = (int) apply_filters('sbm_http_timeout', $timeout, 'coingecko', $url);
  $headers = (array) apply_filters('sbm_http_headers', array_merge([
    'Accept'     => 'application/json',
    'User-Agent' => 'SatiaBTC/1.0 (+https://massatianagara.github.io/btc-metrics/)'
  ], sbm_cg_headers()), 'coingecko', $url);

  $res = wp_remote_get($url, [
    'timeout' => max(5, $timeout),
    'headers' => $headers
  ]);
  if (is_wp_error($res)){
    sbm_dbg('HTTP error (CG): '.$url.' -> '.$res->get_error_message());
    return null;
  }

  // Track HTTP Date for time-drift
  sbm_note_http_date($res);

  $code = (int) wp_remote_retrieve_response_code($res);
  if ($code !== 200){
    sbm_dbg('HTTP '.$code.' for '.$url);

    // Rate-limit / auth → pause CG calls ~5m
    if (in_array($code, [401,429], true)){
      sbm_cg_note_backoff(300);         // pause CoinGecko
      sbm_http_fail('coingecko', $code); // bump failure count
    } elseif ($code >= 500){
      sbm_http_fail('coingecko', $code); // transient server error
    }

    // Debug body for 4xx (short)
    if (sbm_opt('sbm_debug','0')==='1' && $code>=400 && $code<500){
      $body_dbg = wp_remote_retrieve_body($res);
      sbm_dbg('Body '.$code.': '.substr($body_dbg, 0, 200));
    }
    return null;
  }

  $body = wp_remote_retrieve_body($res);
  $j = json_decode($body, true);
  if ($j === null){
    sbm_dbg('JSON decode failed (CG, len='.strlen($body).') for '.$url);
    return null;
  }

  // Reset consecutive-failure counter on success
  sbm_http_ok('coingecko');
  return $j;
}

/* =====================================================================
 * SECTION D — PRICE & MARKET SERIES (USD); Binance secondary source
 * ===================================================================== */
function sbm_record_update($what, $source){
  set_transient('sbm_last_updated', sbm_time_now(), 12*3600);
  set_transient('sbm_last_source_'.$what, strtolower($source), 12*3600);
}

function sbm_source_label($what='price'){
  $s = get_transient('sbm_last_source_'.$what);
  if ($s === 'binance')   return 'Binance';
  if ($s === 'coingecko') return 'CoinGecko';
  if ($s === 'bitstamp')  return 'Bitstamp';
  if ($s === 'deribit')   return 'Deribit';
  if ($s === 'proxy')     return 'Historical Estimate';
  return '';
}

function sbm_price_primary_usd(){
  $j = sbm_http_json_cg('https://api.coingecko.com/api/v3/simple/price?ids=bitcoin&vs_currencies=usd');
  return ($j && isset($j['bitcoin']['usd'])) ? floatval($j['bitcoin']['usd']) : null;
}
function sbm_price_failover_usd(){
  $j = sbm_http_json('https://api.binance.com/api/v3/ticker/price?symbol=BTCUSDT');
  return ($j && isset($j['price'])) ? floatval($j['price']) : null;
}
function sbm_price_tertiary_usd(){
  $j = sbm_http_json('https://www.bitstamp.net/api/v2/ticker/btcusd');
  return ($j && isset($j['last'])) ? floatval($j['last']) : null;
}
function sbm_price_usd($ttl = 30, &$source = null){
  // Allow TTL & grace filters
  $ttl    = (int) apply_filters('sbm_price_ttl', $ttl);
  $grace  = sbm_grace_ttl('price', (int) apply_filters('sbm_price_grace_ttl', 300));
  $ck     = 'sbm_price_btc_usd';

  // 1) Try fresh/grace read
  list($cached, $is_stale) = sbm_get_cache_with_grace($ck, $grace);
  if ($cached !== false){ $source = $is_stale ? 'stale' : 'cache'; return $cached; }

  // 2) Single-writer refresh
  $res = sbm_with_lock('price_btc_usd', 8, function(){
    $p = sbm_price_primary_usd();   if ($p !== null) return ['val'=>$p, 'src'=>'coingecko'];
    $p = sbm_price_failover_usd();  if ($p !== null) return ['val'=>$p, 'src'=>'binance'];
    $p = sbm_price_tertiary_usd();  if ($p !== null) return ['val'=>$p, 'src'=>'bitstamp'];
    return null;
  });

  if ($res !== null){
    set_transient($ck, $res['val'], $ttl);
    sbm_record_update('price', $res['src']);
    $source = $res['src'];
    return $res['val'];
  }

  // 3) All providers failed → use grace again if available
  list($stale, $is_stale2) = sbm_get_cache_with_grace($ck, $grace);
  if ($stale !== false){ $source = 'stale'; return $stale; }

  sbm_dbg('Price unavailable (BTC/USD) and no grace cache');
  return null;
}

/** Market chart (close series) */
function sbm_market_chart_usd($days, $ttl = 600){
  $days = (int)$days;
  $days = max(1, min(3650, $days));
  $ttl  = (int) apply_filters('sbm_market_chart_ttl', $ttl);
  $ck   = "sbm_chart_btc_usd_{$days}";

  // Use a real grace window for charts
  $grace = sbm_grace_ttl('chart', 180); // Simple English: allow 3 min stale if providers fail

  // 1) Fresh / grace read
  list($cached, $is_stale) = sbm_get_cache_with_grace($ck, $grace);
  if ($cached !== false) return $cached;

  // 2) Single-writer refresh
  $out = sbm_with_lock("chart_btc_usd_$days", 10, function() use ($days){
    // Primary: CoinGecko
    $j = sbm_http_json_cg('https://api.coingecko.com/api/v3/coins/bitcoin/market_chart?vs_currency=usd&days='.$days);
    if (!empty($j['prices']) && is_array($j['prices'])){
      sbm_record_update('chart','coingecko');
      return $j['prices'];
    }

    // Secondary: Binance klines (use daily close)
    $j2 = sbm_http_json('https://api.binance.com/api/v3/klines?symbol=BTCUSDT&interval=1d&limit='.min(1000,$days));
    $tmp = [];
    if ($j2 && is_array($j2)){
      foreach($j2 as $k){
        // Simple English: [openTime(ms), ..., closePrice]
        $tmp[] = [ (int)$k[0], (float)$k[4] ];
      }
      if (!empty($tmp)) sbm_record_update('chart','binance');
    }
    return $tmp;
  });

  // 3) If we got data, cache and return
  if ($out !== null){
    set_transient($ck, $out, $ttl);
    return $out;
  }

  // 4) All providers failed → try grace again; otherwise return empty array
  list($stale, $is_stale2) = sbm_get_cache_with_grace($ck, $grace);
  return ($stale !== false) ? $stale : [];
}

/**
 * Daily open/close helper (Binance primary, CG backup).
 * $pos = 'first' for OPEN, 'last' for CLOSE of the given UTC day.
 */
function sbm_day_price_usd($dateYmd, $pos='first', $ttl=900){
  $pos = ($pos==='last') ? 'last' : 'first';
  $ttl = (int) apply_filters('sbm_day_price_ttl', $ttl);
  $ck  = "sbm_daypx_{$pos}_{$dateYmd}";

  // Allow short grace for day open/close
  $grace = sbm_grace_ttl('daypx', 300); // default 5 minutes
  list($c, $is_stale) = sbm_get_cache_with_grace($ck, $grace);
  if ($c !== false) return $c;

  $startUtc = strtotime($dateYmd.' 00:00:00 UTC');
  $endUtc   = strtotime($dateYmd.' 23:59:59 UTC');

  if (!$startUtc || !$endUtc) {
    sbm_dbg("Invalid date for sbm_day_price_usd: ".$dateYmd);
    return null;
  }

  $out = sbm_with_lock("daypx_{$pos}_{$dateYmd}", 8, function() use ($startUtc,$endUtc,$pos){
    // 1) Binance exact 1d kline (preferred)
    $qs = http_build_query([
      'symbol'=>'BTCUSDT','interval'=>'1d',
      'startTime'=>$startUtc*1000,'endTime'=>($endUtc+1)*1000,'limit'=>1
    ]);
    $k = sbm_http_json('https://api.binance.com/api/v3/klines?'.$qs, 12);
    if ($k && isset($k[0]) && is_array($k[0])){
      $row = $k[0];
      sbm_record_update('daypx','binance');
      return ($pos==='last') ? (float)$row[4] : (float)$row[1];
    }

    // 2) CoinGecko range with ±2h buffer
    if (sbm_cg_can_call()){
      $from = $startUtc - 7200; $to = $endUtc + 7200;
      $j = sbm_http_json_cg(sprintf(
        'https://api.coingecko.com/api/v3/coins/bitcoin/market_chart/range?vs_currency=usd&from=%d&to=%d', $from, $to
      ), 12);
      if ($j && isset($j['prices']) && is_array($j['prices'])){
        $in=[];
        foreach ($j['prices'] as $p){
          $ts=(int)floor(((int)$p[0])/1000);
          if ($ts>=$startUtc && $ts<=$endUtc) $in[]=$p;
        }
        if (!empty($in)){
          $point = ($pos==='last') ? end($in) : $in[0];
          if (is_array($point) && count($point)>=2){
            sbm_record_update('daypx','coingecko');
            return (float)$point[1];
          }
        }
      }
    }
    return null;
  });

  if ($out !== null){
    set_transient($ck, $out, $ttl);
    return $out;
  }

  // Try grace again before giving up
  list($stale, $is_stale2) = sbm_get_cache_with_grace($ck, $grace);
  if ($stale !== false) return $stale;

  sbm_dbg("Day price unavailable for {$dateYmd} ({$pos})");
  return null;
}

/* =====================================================================
 * SECTION E — YIELD CALCULATIONS (core logic)
 * ===================================================================== */
function sbm_annual_yield_for_year($year){
  $y = (int)$year;
  $cur = (int)gmdate('Y');
  if ($y < 2010 || $y > (int)gmdate('Y')+1) return null;
  $open = sbm_day_price_usd(sprintf('%04d-01-01',$y), 'first');
  if ($open === null || $open <= 0) return null;
  $close = ($y < (int)gmdate('Y'))
    ? sbm_day_price_usd(sprintf('%04d-12-31',$y), 'last')
    : sbm_price_usd();
  if ($close === null || $close <= 0) return null;
  return ($close/$open - 1.0)*100.0;
}

function sbm_yield_ytd_for_year($year){
  $y = (int)$year;
  $cur = (int)gmdate('Y');
  if ($y < 2010 || $y > (int)gmdate('Y')+1) return null;
  $open = sbm_day_price_usd(sprintf('%04d-01-01',$y), 'first');
  if ($open === null || $open <= 0) return null;
  $end = ($y < (int)gmdate('Y'))
    ? sbm_day_price_usd(sprintf('%04d-12-31',$y), 'last')
    : sbm_price_usd();
  if ($end === null || $end <= 0) return null;
  return ($end/$open - 1.0)*100.0;
}

function sbm_yield_since_year_end($year){
  $y = (int)$year;
  if ($y < 2010 || $y > (int)gmdate('Y')+1) return null;
  $start = sbm_day_price_usd(sprintf('%04d-12-31',$y), 'last');
  if ($start === null || $start <= 0){
    $start = sbm_day_price_usd(sprintf('%04d-01-01',$y+1), 'first');
  }
  $now = sbm_price_usd();
  if ($now === null || $start === null || $start <= 0) return null;
  return ($now/$start - 1.0)*100.0;
}

function sbm_percent_change_from($startYmd){
  $open = sbm_day_price_usd($startYmd, 'first');
  $now  = sbm_price_usd();
  if ($open===null || $now===null || $open<=0) return null;
  return ($now/$open - 1.0)*100.0;
}

function sbm_annual_final_for_year($year){
  $y = (int)$year;
  $cur = (int)gmdate('Y');
  if ($y < 2010 || $y > (int)gmdate('Y')+1) return null;
  $open  = sbm_day_price_usd(sprintf('%04d-01-01',$y), 'first');
  $close = sbm_day_price_usd(sprintf('%04d-12-31',$y), 'last');
  if ($open===null || $open<=0 || $close===null || $close<=0) return null;
  return ($close/$open - 1.0)*100.0;
}

/* =====================================================================
 * SECTION F — VOLATILITY (HV and IV with backup proxy)
 * ===================================================================== */
function sbm_market_closes($days){
  $data = sbm_market_chart_usd(max(1,(int)$days));
  if (count($data)<2) return null;
  // Normalize to one close per day
  $perDay=[];
  foreach($data as $pair){
    $ms  = (int)round($pair[0]);
    $sec = intdiv($ms, 1000);
    $d   = gmdate('Y-m-d', $sec);
    $perDay[$d] = (float)$pair[1];
  }
  return array_values($perDay);
}

function sbm_hist_vol_usd($win){
  $cl = sbm_market_closes($win);
  if (!$cl || count($cl)<2) return null;
  $rets=[]; for($i=1;$i<count($cl);$i++) if($cl[$i-1]>0) $rets[] = log($cl[$i]/$cl[$i-1]);
  if (!$rets) return null;
  $mean = array_sum($rets)/count($rets);
  $var  = 0.0; foreach($rets as $r){ $var += ($r-$mean)*($r-$mean); }
  $var /= max(1, (count($rets)-1));
  return sqrt($var)*sqrt(365)*100.0; // calendar-day convention
}

function sbm_proxy_iv_blend(){
  $weights = [30=>0.50, 90=>0.25, 180=>0.15, 365=>0.10];
  $vals = []; $wsum = 0.0;
  foreach($weights as $win=>$w){
    $hv = sbm_hist_vol_usd($win);
    if ($hv !== null){ $vals[$win] = $hv; $wsum += $w; }
  }
  if ($wsum <= 0.0) return null;
  $iv = 0.0; foreach($vals as $win=>$hv){ $iv += $hv * ($weights[$win] / $wsum); }
  return max(10.0, min(250.0, $iv));
}

function sbm_implied_vol_btc($ttl = 300){
  $ttl   = (int) apply_filters('sbm_iv_ttl', $ttl);
  $ck    = 'sbm_implvol_btc';
  $grace = sbm_grace_ttl('iv', 180); // Simple English: allow 3 min stale when Deribit is down

  // 1) Fresh / grace read first
  list($cached, $is_stale) = sbm_get_cache_with_grace($ck, $grace);
  if ($cached !== false) return $cached;

  // 2) Single-writer refresh
  $out = sbm_with_lock('implvol_btc', 10, function(){
    $end_ms   = (sbm_time_now()) * 1000;
    $start_ms = $end_ms - 48 * 3600 * 1000;
    $qs = http_build_query([
      'currency'=>'BTC','start_timestamp'=>$start_ms,'end_timestamp'=>$end_ms,'resolution'=>3600
    ]);
    $url = 'https://www.deribit.com/api/v2/public/get_volatility_index_data?'.$qs;
    $j = sbm_http_json($url, 12);
    $val = null;
    if ($j && isset($j['result']['data']) && is_array($j['result']['data']) && count($j['result']['data'])>0){
      $last = end($j['result']['data']);
      if (is_array($last) && isset($last[4])) { $v=(float)$last[4]; $val = ($v<=1.0 ? $v*100.0 : $v); }
      elseif (is_array($last) && (isset($last['close']) || isset($last['iv']))){ $v = isset($last['close'])?(float)$last['close']:(float)$last['iv']; $val = ($v<=1.0 ? $v*100.0 : $v); }
    }
    if ($val === null){
      $proxy = sbm_proxy_iv_blend();
      if ($proxy !== null){
  sbm_record_update('iv','proxy');
  sbm_dbg("IV backup used: {$proxy}%");
  $proxy = max(1.0, min(500.0, $proxy)); // safe clamp for proxy
  return $proxy; }
      sbm_dbg("IV unavailable."); return null;
    }
    sbm_record_update('iv','deribit');
    $val = max(1.0, min(500.0, $val));
    return $val;
  });

  // 3) Cache on success
  if ($out !== null){
    set_transient($ck, $out, $ttl);
    return $out;
  }

  // 4) All providers failed → try grace again
  list($stale, $is_stale2) = sbm_get_cache_with_grace($ck, $grace);
  return ($stale !== false) ? $stale : null;
}

/* =====================================================================
 * SECTION G — NUMBER/FORMAT HELPERS
 * ===================================================================== */
// Use i18n number formatting and translatable suffixes
function sbm_compact_suffixes() {
  // Keep them short; translators may keep single letters
  return [
    'T' => _x('T', 'trillion suffix', 'satia-btc-metrics'),
    'B' => _x('B', 'billion  suffix', 'satia-btc-metrics'),
    'M' => _x('M', 'million  suffix', 'satia-btc-metrics'),
    'K' => _x('K', 'thousand suffix', 'satia-btc-metrics'),
  ];
}
function sbm_compact($n){
  $n=(float)$n; $a=abs($n); $sfx = sbm_compact_suffixes();
  if($a>=1e12) return number_format_i18n($n/1e12,1).$sfx['T'];
  if($a>=1e9 ) return number_format_i18n($n/1e9 ,1).$sfx['B'];
  if($a>=1e6 ) return number_format_i18n($n/1e6 ,1).$sfx['M'];
  if($a>=1e3 ) return number_format_i18n($n/1e3 ,1).$sfx['K'];
  return number_format_i18n($n,0);
}
function sbm_format_value($n, $dec, $fmt){
  return ($fmt==='compact') ? sbm_compact($n) : number_format_i18n((float)$n, (int)$dec);
}
function sbm_start_of_year($y=null){ $y=$y?:gmdate('Y'); return "{$y}-01-01"; }
function sbm_start_of_quarter($ts=null){
  $ts=$ts?:time(); $m=(int)gmdate('n',$ts); $y=(int)gmdate('Y',$ts);
  $q=[1,4,7,10][(int)floor(($m-1)/3)];
  return sprintf('%04d-%02d-01',$y,$q);
}
function sbm_scale_mode($attr=''){
  $m=strtolower(trim($attr));
  if($m==='millions'||$m==='m') return 'millions';
  if($m==='full') return 'full';
  $g=strtolower(sbm_opt('sbm_nav_gain_scale','millions'));
  return ($g==='full') ? 'full' : 'millions';
}

function sbm_live_script_once(){
  static $done = false;
  if ($done) return '';
  $done = true;

  // Live refresh endpoints: REST (preferred) and AJAX (fallback)
  $ajax = esc_url_raw( admin_url('admin-ajax.php?action=sbm_price') );
  $rest = esc_url_raw( rest_url('sbm/v1/price') );

  return "<script>
(function(){
  if(window.__sbmLiveOnce) return; window.__sbmLiveOnce = 1;

  function comp(n){var a=Math.abs(n);if(a>=1e12)return(n/1e12).toFixed(1)+'T';if(a>=1e9)return(n/1e9).toFixed(1)+'B';if(a>=1e6)return(n/1e6).toFixed(1)+'M';if(a>=1e3)return(n/1e3).toFixed(1)+'K';return n.toFixed(0);}
  function fmtNumber(v,dec,fmt){if(fmt==='compact') return comp(v);try{return v.toLocaleString(undefined,{maximumFractionDigits:dec});}catch(e){return Number(v).toFixed(dec);}}
  function updateRelTimes(){var now=Date.now()/1000|0;document.querySelectorAll('.sbm-rel[data-updated-ts]').forEach(function(el){var ts=parseInt(el.getAttribute('data-updated-ts')||'0',10);var d=Math.max(1,now-ts);var txt=(d<60)?(d+'s ago'):(d<3600?((d/60|0)+'m ago'):(d<86400?((d/3600|0)+'h ago'):((d/86400|0)+'d ago')));el.textContent=txt;});}
  function tickAllWithPrice(px){
    document.querySelectorAll('.sbm-price').forEach(function(el){var dec=parseInt(el.dataset.dec||'0',10),pre=el.dataset.prefix||'',suf=el.dataset.suffix||'',fmt=el.dataset.format||'normal';el.textContent=pre+fmtNumber(px,dec,fmt)+suf;});
    document.querySelectorAll('.sbm-nav').forEach(function(el){var h=parseFloat(el.getAttribute('data-holdings')||'0'),scale=(el.getAttribute('data-scale')||'millions').toLowerCase(),dec=parseInt(el.getAttribute('data-dec')||'0',10),pre=el.getAttribute('data-prefix')||'',suf=el.getAttribute('data-suffix')||'',fmt=el.getAttribute('data-format')||'normal';var usd=h*px;var val=(scale==='millions')?(usd/1e6):usd;el.textContent=pre+fmtNumber(val,dec,fmt)+suf;});
    document.querySelectorAll('.sbm-gain-usd').forEach(function(el){var gb=parseFloat(el.getAttribute('data-gain-btc')||'0'),scale=(el.getAttribute('data-scale')||'millions').toLowerCase(),dec=parseInt(el.getAttribute('data-dec')||'0',10),pre=el.getAttribute('data-prefix')||'',suf=el.getAttribute('data-suffix')||'',fmt=el.getAttribute('data-format')||'normal';var usd=gb*px;var val=(scale==='millions')?(usd/1e6):usd;el.textContent=pre+fmtNumber(val,dec,fmt)+suf;});
    document.querySelectorAll('.sbm-yield-dyn').forEach(function(el){var anc=parseFloat(el.getAttribute('data-anchor-price')||'0'),dec=parseInt(el.getAttribute('data-dec')||'1',10);if(anc>0){var pct=(px/anc-1)*100;el.textContent=pct.toFixed(dec)+'%';}});
    updateRelTimes();
  }

  var AJAX = " . json_encode($ajax) . ";
  var REST = " . json_encode($rest) . ";

  function fetchJSON(url, ms){
  var ctrl = (typeof AbortController!=='undefined') ? new AbortController() : null;
  var t = null;
  if (ctrl && ms) {
    t = setTimeout(function(){ try{ ctrl.abort(); }catch(e){} }, ms);
  }
  return fetch(url, {
      credentials: 'same-origin',
      cache: 'no-cache', // allow cached copy but always revalidate (enables 304 at client)
      signal: ctrl ? ctrl.signal : undefined
    })
    .then(function(r){
      if (r.status === 304) return null;
      var ct = (r.headers.get('content-type') || '').toLowerCase();
      if (ct.indexOf('application/json') === -1) return null;
      return r.json();
    })
    .finally(function(){ if (t) clearTimeout(t); });
  }


  function fetchAndTick(){
  // 1) Try REST (≤ 1500ms)
  fetchJSON(REST, 1500).then(function(d){
    // fetchJSON() returns null for 304 / not modified
    if (d === null) {
      // No new data; just update relative times
      updateRelTimes();
      return null;
    }
    // If REST is invalid (not a 304), fall back to AJAX once
    if(!d || typeof d.usd === 'undefined' || d.usd == null){
      return fetchJSON(AJAX, 0);
    }
    return d;
  }).then(function(d){
    if (d === null) return; // 304 case
    if(!d || typeof d.usd === 'undefined' || d.usd == null) return;

    var px = Number(d.usd);
    if(!isFinite(px)) return;

    tickAllWithPrice(px);

    var ts = (d.updated ? parseInt(d.updated,10) : (Date.now()/1000|0));
    if(!isFinite(ts)) ts = (Date.now()/1000|0);

    document.querySelectorAll('.sbm-rel').forEach(function(el){
      el.setAttribute('data-updated-ts', String(ts));
    });
    updateRelTimes();
  }).catch(function(){ /* silent */ });
}

  updateRelTimes();
    var el = document.querySelector('.sbm-price');
  var r  = parseInt((el && el.dataset ? el.dataset.refresh : '120') || '120', 10);
  if(!isFinite(r) || r<=0) r=120; if(r<30) r=30;

  var poll = null;
  function startPolling(){
    if (poll) return;
    fetchAndTick();
    poll = setInterval(fetchAndTick, r*1000);
  }
  function stopPolling(){
    if (poll){ clearInterval(poll); poll = null; }
  }

  // Pause polling when tab is not visible to save requests
  document.addEventListener('visibilitychange', function(){
    if (document.hidden) stopPolling(); else startPolling();
  });

  // Kick off
  startPolling();
  setInterval(updateRelTimes, 20000);
})();
</script>";
}

/* =====================================================================
 * SECTION H — SHORTCODES (main entry points for end users)
 * ===================================================================== */
add_shortcode('sbm_tracker', function($atts){
  $a = shortcode_atts([
    'metric'   => 'price',
    'type'     => 'ytd',
    'year'     => '',
    'window'   => '',
    'lookback' => '7',
    'scale'    => '',
    'decimals' => sbm_opt('sbm_decimals','0'),
    'prefix'   => sbm_opt('sbm_prefix','$'),
    'suffix'   => sbm_opt('sbm_suffix',''),
    'format'   => sbm_opt('sbm_format','normal'),
    'refresh'  => sbm_opt('sbm_refresh','120'),
    'show'     => 'month,quarter,year',
    'labels'   => 'short',
    'separator'=> ' | ',
  ], $atts);

  $dec = (int)$a['decimals'];
  $pre = sanitize_text_field($a['prefix']);
  $suf = sanitize_text_field($a['suffix']);
  $fmt = ($a['format']==='compact' ? 'compact' : 'normal');

  $metric = strtolower($a['metric']);
  $type   = strtolower($a['type']);
  $val = '—';

  if ($metric === 'price'){
    $p = sbm_price_usd();
    if($p!==null) $val = $pre . sbm_format_value($p,$dec,$fmt) . $suf;

  } elseif ($metric === 'holdings'){
    $now = (float)sbm_opt('sbm_holdings_now','0');
    $val = sbm_opt('sbm_unit_symbol','฿').number_format_i18n($now,0);

  } elseif ($metric === 'nav'){
  $p = sbm_price_usd();
  if($p!==null){
    $now = (float)sbm_opt('sbm_holdings_now','0');
    $usd = $now * $p;
    $mode= sbm_scale_mode($a['scale']);
    $val = $pre . sbm_format_value($mode==='millions' ? $usd/1e6 : $usd, $dec, $fmt) . $suf;

    // Render a live-updating <span>; value is recomputed client-side from the latest price
    $scale_attr = esc_attr($mode);
    $pre_attr   = esc_attr($pre);
    $suf_attr   = esc_attr($suf);
    $fmt_attr   = esc_attr($fmt);
    $dec_attr   = (int)$dec;
    return "<span class='sbm-nav' data-holdings='{$now}' data-scale='{$scale_attr}' data-dec='{$dec_attr}' data-prefix='{$pre_attr}' data-suffix='{$suf_attr}' data-format='{$fmt_attr}'>".esc_html($val)."</span>"
     . sbm_live_script_once();
    }

    } elseif ($metric === 'yield'){
  $pct = null;

  if ($type==='annual_final'){
    // final: requires the Dec 31 close
    $yy = trim($a['year'])!=='' ? (int)$a['year'] : (int)gmdate('Y');
    $pct = sbm_annual_final_for_year($yy);

  } elseif ($type==='annual'){
    // annual: for the current year uses the live price (effectively YTD)
    $yy = trim($a['year'])!=='' ? (int)$a['year'] : (int)sbm_opt('sbm_yield_locked_year','');
    if(!$yy) $yy = (int)gmdate('Y');
    $pct = sbm_annual_yield_for_year($yy);

  } elseif ($type==='annual_ytd'){
    $yy = trim($a['year'])!=='' ? (int)$a['year'] : (int)gmdate('Y');
    $pct = sbm_yield_ytd_for_year($yy);

  } elseif ($type==='annual_locked' || $type==='locked'){
    $yy = trim($a['year'])!=='' ? (int)$a['year'] : (int)sbm_opt('sbm_yield_locked_year','');
    if(!$yy) $yy = (int)gmdate('Y')-1;
    $pct = sbm_yield_since_year_end($yy);

  } else {
    // ytd / qtd / custom / baseline (with date validation)
if ($type === 'qtd') {
  $start = sbm_start_of_quarter();
} elseif ($type === 'custom') {
  $raw = sbm_opt('sbm_custom_start','');
  $start = sbm_is_ymd($raw) ? $raw : sbm_start_of_year();
} elseif ($type === 'baseline') {
  $raw = sbm_opt('sbm_anchor_date','');
  $start = sbm_is_ymd($raw) ? $raw : sbm_start_of_year();
} else {
  $start = sbm_start_of_year(); // ytd
}

    $anchor_px = sbm_day_price_usd($start, 'first');
    $pct       = sbm_percent_change_from($start);

    if ($pct !== null && $anchor_px !== null && $anchor_px > 0){
      $dec_attr  = (int)max(1,$dec);
      $type_attr = esc_attr($type);
      $txt       = number_format_i18n($pct, $dec_attr).'%';
      return "<span class='sbm-yield-dyn' data-type='{$type_attr}' data-anchor-date='".esc_attr($start)."' data-anchor-price='{$anchor_px}' data-dec='{$dec_attr}'>".esc_html($txt)."</span>"
     . sbm_live_script_once();
    }
  }

  if ($pct !== null){
    $val = number_format_i18n($pct, max(1,$dec)).'%';
  }

  } elseif ($metric === 'gain_btc'){
    $now = (float)sbm_opt('sbm_holdings_now','0');
    if     ($type==='baseline') $start=(float)sbm_opt('sbm_holdings_anchor','0');
    elseif ($type==='qtd')      $start=(float)sbm_opt('sbm_holdings_qtd','0');
    else                        $start=(float)sbm_opt('sbm_holdings_ytd','0');
    $val = sbm_opt('sbm_unit_symbol','฿').number_format_i18n($now - $start,0);

  } elseif ($metric === 'gain_usd'){
  $p = sbm_price_usd();
  if($p!==null){
    $now = (float)sbm_opt('sbm_holdings_now','0');
    if     ($type==='baseline') $start=(float)sbm_opt('sbm_holdings_anchor','0');
    elseif ($type==='qtd')      $start=(float)sbm_opt('sbm_holdings_qtd','0');
    else                        $start=(float)sbm_opt('sbm_holdings_ytd','0');
    $gain_btc = $now - $start;
    $usd = $gain_btc * $p;
    $mode= sbm_scale_mode($a['scale']);
    $val = $pre . sbm_format_value($mode==='millions' ? $usd/1e6 : $usd, $dec, $fmt) . $suf;

    // Render a live-updating <span>; value is recomputed client-side from the latest price
    $scale_attr = esc_attr($mode);
    $pre_attr   = esc_attr($pre);
    $suf_attr   = esc_attr($suf);
    $fmt_attr   = esc_attr($fmt);
    $dec_attr   = (int)$dec;
    return "<span class='sbm-gain-usd' data-gain-btc='{$gain_btc}' data-scale='{$scale_attr}' data-dec='{$dec_attr}' data-prefix='{$pre_attr}' data-suffix='{$suf_attr}' data-format='{$fmt_attr}'>".esc_html($val)."</span>"
     . sbm_live_script_once();
    }

  } elseif ($metric === 'histvol'){
    $win = (int)$a['window']; if($win<=0) $win=30;
    $vol = sbm_hist_vol_usd($win);
    if($vol!==null) $val = number_format_i18n($vol,0).'%';

  } elseif ($metric === 'histvol_group'){
    $order = array_map('trim', explode(',', strtolower($a['show'])));
    $labels= strtolower($a['labels']);
    $sep   = $a['separator'];
    $map   = ['month'=>30, 'quarter'=>90, 'year'=>365];
    $parts = [];
    foreach($order as $key){
      if(!isset($map[$key])) continue;
      $win=$map[$key];
      $vol=sbm_hist_vol_usd($win);
      if($vol===null){ $parts[]='—'; continue; }
      $label='';
      if($labels==='short') $label = ($key==='month'?'30D':($key==='quarter'?'90D':'365D')).': ';
      elseif($labels==='long') $label = ucfirst($key)." ({$win}D): ";
      $parts[] = $label . number_format_i18n($vol,0).'%';
    }
    $val = implode($sep, $parts);

  } elseif ($metric === 'implvol'){
    $iv = sbm_implied_vol_btc();
    if($iv!==null) $val = number_format_i18n($iv,0).'%';

  } elseif ($metric === 'compare'){
  $lb  = max(1,(int)$a['lookback']); // days
  $now = sbm_price_usd();
  if ($now!==null){
    // anchor = UTC CLOSE from N days ago
    $anchorYmd = gmdate('Y-m-d', sbm_time_now() - $lb * 86400);
    $anchor    = sbm_day_price_usd($anchorYmd, 'last');
    if ($anchor!==null && $anchor>0){
      $chg = ($now/$anchor - 1.0)*100.0;
      $val = ($chg>=0?'+':'') . number_format_i18n($chg, 2) . '%';
    }
  }
}

  $refresh = (int)$a['refresh'];
  if ($refresh>0 && $metric==='price'){
    $pre_attr = esc_attr($pre);
    $suf_attr = esc_attr($suf);
    $fmt_attr = esc_attr($fmt);
    $dec_attr = (int)$dec;
    return "<span class='sbm-price' data-dec='{$dec_attr}' data-prefix='{$pre_attr}' data-suffix='{$suf_attr}' data-format='{$fmt_attr}' data-refresh='{$refresh}'>".esc_html($val)."</span>"
         . sbm_live_script_once();
}

  return esc_html($val);
});

add_shortcode('sbm', function($atts){
  $pairs=[]; foreach($atts as $k=>$v){ $pairs[]=$k.'="'.esc_attr($v).'"'; }
  return do_shortcode('[sbm_tracker '.implode(' ',$pairs).']');
});
add_shortcode('sbm_vols', function($atts){
  $a = shortcode_atts([ 'show'=>'month,quarter,year','labels'=>'short','separator'=>' | ' ], $atts);
  $pairs=[]; foreach($a as $k=>$v){ $pairs[]=$k.'="'.esc_attr($v).'"'; }
  return do_shortcode('[sbm_tracker metric="histvol_group" '.implode(' ',$pairs).']');
});

/* =====================================================================
 * SECTION I — DIAGNOSTIC SHORTCODES (for troubleshooting)
 * ===================================================================== */
add_shortcode('sbm_diag_annual', function($atts){
  $a = shortcode_atts(['year'=>gmdate('Y')], $atts);
  $y = (int)$a['year'];
  $open  = sbm_day_price_usd(sprintf('%04d-01-01',$y), 'first');
  $close = ($y<(int)gmdate('Y')) ? sbm_day_price_usd(sprintf('%04d-12-31',$y), 'last') : sbm_price_usd();
  $pct   = ($open && $close) ? (($close/$open - 1.0)*100.0) : null;
  $parts = [
    'year='.$y,
    'open='  .( $open  !==null ? number_format_i18n($open,2)  : '—'),
    'close=' .( $close !==null ? number_format_i18n($close,2) : '—'),
    'pct='   .( $pct   !==null ? number_format_i18n($pct,2).'%' : '—'),
  ];
  return esc_html(implode(' | ', $parts));
});
add_shortcode('sbm_diag_locked', function($atts){
  $a = shortcode_atts(['year'=>gmdate('Y')-1], $atts);
  $y = (int)$a['year'];
  $start = sbm_day_price_usd(sprintf('%04d-12-31',$y),'last');
  if ($start===null) $start = sbm_day_price_usd(sprintf('%04d-01-01',$y+1),'first');
  $now = sbm_price_usd();
  $pct = ($start && $now) ? (($now/$start - 1.0)*100.0) : null;
  $parts = [
    'year='.$y,
    'anchor='.sprintf('%04d-12-31',$y),
    'start='.( $start!==null ? number_format_i18n($start,2) : '—'),
    'now='  .( $now  !==null ? number_format_i18n($now,2)   : '—'),
    'pct='  .( $pct  !==null ? number_format_i18n($pct,2).'%' : '—'),
  ];
  return esc_html(implode(' | ', $parts));
});

function sbm_normalize_tz($tz){
  $tz = trim((string)$tz);
  if ($tz === '') return 'UTC';

  // Use the WordPress site timezone
  if (strtolower($tz) === 'site'){
    if (function_exists('wp_timezone_string')){
      $site = wp_timezone_string();
      return $site !== '' ? $site : 'UTC';
    }
    $site = get_option('timezone_string');
    return $site !== '' ? $site : 'UTC';
  }

  // IANA timezone validation
  static $valid = null;
  if ($valid === null) $valid = timezone_identifiers_list();
  return in_array($tz, $valid, true) ? $tz : 'UTC';
}

/* =====================================================================
 * SECTION J — UPDATE BAR (timezone via API)
 * ===================================================================== */

function sbm_tz_convert_api($utcTs, $tz){
  try {
    $dt = new DateTime('@'.(int)$utcTs);
    $dt->setTimezone(new DateTimeZone($tz));
    
    return [
      'date'   => $dt->format('Y-m-d'),
      'time'   => $dt->format('H:i'),
      'abbr'   => $dt->format('T'),
      'ymd_hi' => $dt->format('Y-m-d H:i'),
    ];
  } catch (Exception $e) {
    return null;
  }
}

add_shortcode('sbm_update_bar', function($atts){
  $a = shortcode_atts([
  'style'  => 'full', // full|long|short
  'tz'     => '',
  'prefix' => __('Bitcoin market data last updated:','satia-btc-metrics')
  ], $atts);

  $tz_input = ($a['tz'] !== '' ? $a['tz'] : sbm_opt('sbm_timezone_default','UTC'));
$tz = sbm_normalize_tz($tz_input);
  $ts = (int)get_transient('sbm_last_updated');
  $style = strtolower($a['style']);

  if ($ts <= 0){
    if ($style==='short') return sprintf('%s —', esc_html__('Updated','satia-btc-metrics'));
    if ($style==='long')  return sprintf('%s —', esc_html__('Last updated','satia-btc-metrics'));
    return esc_html($a['prefix'].' —');
  }

  $conv = sbm_tz_convert_api($ts, $tz);
  if ($conv){
    $stamp_iso = $conv['ymd_hi'];  // "YYYY-MM-DD HH:MM"
    $abbr      = $conv['abbr'];
  } else {
    try {
      $dt = new DateTime('@'.$ts);
      $dt->setTimezone(new DateTimeZone($tz));
    } catch (Exception $e) {
      $dt = new DateTime('@'.$ts);
    }
    $stamp_iso = $dt->format('Y-m-d H:i');
    $abbr      = $dt->format('T');
  }

  $rel = sbm_rel_time($ts);
  $srcPrice = sbm_source_label('price');
  $srcIV    = sbm_source_label('iv');

  if ($style==='short'){
  $rel_html = '<span class="sbm-rel" aria-live="polite" data-updated-ts="'.(int)$ts.'">'.esc_html($rel).'</span>';  return sprintf('%s %s', esc_html__('Updated','satia-btc-metrics'), $rel_html) . sbm_live_script_once();
  }

  if ($style==='long'){
  $rel_html = '<span class="sbm-rel" aria-live="polite" data-updated-ts="'.(int)$ts.'">'.esc_html($rel).'</span>';
  $srcPriceLabel = ($srcPrice !== '' ? $srcPrice : '—');
  $srcIVLabel    = ($srcIV    !== '' ? $srcIV    : '—');

  $txt = sprintf(
    '%s %s %s (≈ %s) • %s: %s • %s: %s',
    esc_html__('Last updated','satia-btc-metrics'),
    esc_html($stamp_iso),
    esc_html($abbr),
    $rel_html,
    esc_html__('Market data source','satia-btc-metrics'),
    esc_html($srcPriceLabel),
    esc_html__('Volatility source','satia-btc-metrics'),
    esc_html($srcIVLabel)
  );

  return $txt . sbm_live_script_once();
  }

  // FULL: show only date + "Updated xx ago"
try {
  $tz_obj = new DateTimeZone($tz);
} catch (Exception $e) {
  $tz_obj = new DateTimeZone('UTC');
}

if (function_exists('wp_date')) {
  $date_disp = wp_date( get_option('date_format','Y-m-d'), $ts, $tz_obj );
} else {
  $d = DateTime::createFromFormat('Y-m-d H:i', $stamp_iso, $tz_obj);
  $date_disp = $d ? $d->format('Y-m-d') : substr($stamp_iso, 0, 10);
}

$rel_html = '<span class="sbm-rel" aria-live="polite" data-updated-ts="'.(int)$ts.'">'.esc_html($rel).'</span>';
// Short note (translatable)
$note = __('Daily returns use day close while price data updates live.', 'satia-btc-metrics');

$main = sprintf(
  '%s %s — Updated %s. %s',
  esc_html(rtrim($a['prefix'])),
  $date_disp,
  $rel_html,
  esc_html($note)
);

$srcPriceLabel = ($srcPrice !== '' ? $srcPrice : '—');
$srcIVLabel    = ($srcIV    !== '' ? $srcIV    : '—');

$tail = ' • ' . sprintf(
  '%s: %s',
  esc_html__('Market data source','satia-btc-metrics'),
  esc_html($srcPriceLabel)
) . ' • ' . sprintf(
  '%s: %s',
  esc_html__('Volatility source','satia-btc-metrics'),
  esc_html($srcIVLabel)
);

return $main . $tail . sbm_live_script_once(); // keep the <span class="sbm-rel"> auto-updating via the live script

});

/* =====================================================================
 * SECTION K — ADMIN PAGES (Settings / Docs / Coffee)
 * ===================================================================== */
add_action('admin_menu', function (){
  add_menu_page(
    __('Satia BTC Metrics','satia-btc-metrics'),
    __('BTC Metrics','satia-btc-metrics'),
    'manage_options',
    'satia-btc-metrics',
    'sbm_admin_page',
    'dashicons-chart-line',
    81
  );
});

// Add "Settings" action link on the Plugins list row
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function($links){
  $url = admin_url('admin.php?page=satia-btc-metrics');
  array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings','satia-btc-metrics') . '</a>');
  return $links;
});

// extra row meta links (Docs / Coffee)
add_filter('plugin_row_meta', function($links, $file){
  if ($file === plugin_basename(__FILE__)) {
    $links[] = '<a href="' . esc_url(admin_url('admin.php?page=satia-btc-metrics&tab=docs')) . '">' . esc_html__('Docs','satia-btc-metrics') . '</a>';
    $links[] = '<a href="' . esc_url(SBM_DONATE_URL) . '" target="_blank" rel="noopener">' . esc_html__('Buy me a Coffee','satia-btc-metrics') . '</a>';
  }
  return $links;
}, 10, 2);

function sbm_admin_page(){
  if (!current_user_can('manage_options')) return;
  $tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'settings';

  echo '<div class="wrap"><h1>'.esc_html__( 'Satia BTC Metrics', 'satia-btc-metrics' ).'</h1><h2 class="nav-tab-wrapper">';
  $tabs = [
  'settings'=>__('Settings','satia-btc-metrics'),
  'docs'=>__('Docs','satia-btc-metrics'),
  'coffee'=>__('A Coffee Letter','satia-btc-metrics')
];

  foreach($tabs as $slug=>$label){
    $active = ($tab===$slug)?' nav-tab-active':'';
    echo '<a class="nav-tab'.$active.'" href="?page=satia-btc-metrics&tab='.$slug.'">'.esc_html( $label ).'</a>';
  }
  echo '</h2>';

  if      ($tab==='settings'){ sbm_admin_settings_page(); }
  elseif  ($tab==='docs')    { sbm_admin_docs_page(); }
  else                       { sbm_admin_coffee_page(); }

  if (function_exists('sbm_render_admin_footer_block')) sbm_render_admin_footer_block();
  echo '</div>';
}

function sbm_admin_settings_page(){
  // Handle POST saves
  if(isset($_POST['sbm_save_global'])){
  check_admin_referer('sbm_save_global');

  // strings
  if(isset($_POST['sbm_prefix']))           update_option('sbm_prefix', sanitize_text_field( wp_unslash($_POST['sbm_prefix']) ) );
  if(isset($_POST['sbm_suffix']))           update_option('sbm_suffix', sanitize_text_field( wp_unslash($_POST['sbm_suffix']) ) );
  if(isset($_POST['sbm_format']))           update_option('sbm_format', sanitize_text_field( wp_unslash($_POST['sbm_format']) ) );
  if(isset($_POST['sbm_unit_symbol']))      update_option('sbm_unit_symbol', sanitize_text_field( wp_unslash($_POST['sbm_unit_symbol']) ) );
  if(isset($_POST['sbm_cg_api_key']))       update_option('sbm_cg_api_key', sanitize_text_field( wp_unslash($_POST['sbm_cg_api_key']) ) );
  if(isset($_POST['sbm_nav_gain_scale']))   update_option('sbm_nav_gain_scale', sanitize_text_field( wp_unslash($_POST['sbm_nav_gain_scale']) ) );
  if(isset($_POST['sbm_timezone_default'])){
  $raw = sanitize_text_field( wp_unslash($_POST['sbm_timezone_default']) );
  update_option('sbm_timezone_default', sbm_normalize_tz($raw));
}

  // numbers
  if(isset($_POST['sbm_decimals']))         update_option('sbm_decimals', max(0, absint($_POST['sbm_decimals'])));
  if(isset($_POST['sbm_refresh']))          update_option('sbm_refresh',  max(0, absint($_POST['sbm_refresh'])));
  // Keep the year in a safe range to avoid mistakes.
  if(isset($_POST['sbm_yield_locked_year'])){
    $yy = absint($_POST['sbm_yield_locked_year']);
    if ($yy > 0) {
      // Keep year between 2010 and 2100
      $yy = max(2010, min(2100, $yy));
      update_option('sbm_yield_locked_year', $yy);
    } else {
      update_option('sbm_yield_locked_year', 0);
    }
  }
  
  update_option('sbm_debug', isset($_POST['sbm_debug']) ? '1' : '0');
  echo '<div class="updated"><p>'.esc_html__('General settings saved.','satia-btc-metrics').'</p></div>';
  }
  if(isset($_POST['sbm_save_holdings'])){
  check_admin_referer('sbm_save_holdings');

  // floats
  if(isset($_POST['sbm_holdings_now']))    update_option('sbm_holdings_now',    floatval($_POST['sbm_holdings_now']));
  if(isset($_POST['sbm_holdings_qtd']))    update_option('sbm_holdings_qtd',    floatval($_POST['sbm_holdings_qtd']));
  if(isset($_POST['sbm_holdings_ytd']))    update_option('sbm_holdings_ytd',    floatval($_POST['sbm_holdings_ytd']));
  if(isset($_POST['sbm_holdings_anchor'])) update_option('sbm_holdings_anchor', floatval($_POST['sbm_holdings_anchor']));

  // date string (YYYY-MM-DD)
  if(isset($_POST['sbm_anchor_date'])){
  $d = sanitize_text_field( wp_unslash($_POST['sbm_anchor_date']) );
  update_option('sbm_anchor_date', sbm_is_ymd($d) ? $d : '');
}


  echo '<div class="updated"><p>'.esc_html__('Holdings & baseline saved.','satia-btc-metrics').'</p></div>';
  }
  if(isset($_POST['sbm_save_custom_start'])){
  check_admin_referer('sbm_save_custom_start');
  if(isset($_POST['sbm_custom_start'])){
  $d = sanitize_text_field( wp_unslash($_POST['sbm_custom_start']) );
  update_option('sbm_custom_start', sbm_is_ymd($d) ? $d : '');
}

  echo '<div class="updated"><p>'.esc_html__('Custom start saved.','satia-btc-metrics').'</p></div>';
  }
  if(isset($_POST['sbm_load_demo'])){
    check_admin_referer('sbm_demo');
    update_option('sbm_prefix','$');
    update_option('sbm_suffix','');
    update_option('sbm_decimals','0');
    update_option('sbm_format','normal');
    update_option('sbm_refresh','120');
    update_option('sbm_unit_symbol','฿');
    update_option('sbm_holdings_now','639835');
    update_option('sbm_holdings_qtd','608355');
    update_option('sbm_holdings_ytd','523500');
    update_option('sbm_anchor_date','2024-01-01');
    update_option('sbm_holdings_anchor','499297');
    update_option('sbm_custom_start','2024-06-01');
    echo '<div class="updated"><p>'.esc_html__('Demo data loaded.','satia-btc-metrics').'</p></div>';
  }
  if(isset($_POST['sbm_clear_logs'])){
    check_admin_referer('sbm_debug_ops');
    delete_transient('sbm_debug_log');
    echo '<div class="updated"><p>'.esc_html__('Debug logs cleared.','satia-btc-metrics').'</p></div>';
  }

  if(isset($_POST['sbm_clear_cache'])){
  check_admin_referer('sbm_cache_ops');
  sbm_clear_runtime_caches();
  $src = null;
  sbm_price_usd(30, $src);
  sbm_implied_vol_btc();
  sbm_day_price_usd(gmdate('Y-m-d'), 'last');
  echo '<div class="updated"><p>'.esc_html__('Data cache cleared.','satia-btc-metrics').'</p></div>';
  }

  $o = []; foreach (sbm_defaults() as $k=>$v) $o[$k]=sbm_opt($k,$v);
  ?>
  <style>
    .sbm-card{background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:16px;margin-bottom:16px;max-width:980px}
    .sbm-flex{display:flex;gap:12px;align-items:center;flex-wrap:wrap}
    .sbm-inline{display:flex;align-items:center;gap:8px;margin:6px 0}
    .sbm-inline-code{background:#f8fafc;border:1px solid #e5e7eb;border-radius:6px;padding:8px 10px;font-family:ui-monospace,Menlo,monospace}
    .sbm-help{color:#555;margin-top:8px}
    .sbm-log{background:#0b1220;color:#e6edf3;padding:10px;border-radius:6px;max-height:240px;overflow:auto;font-family:ui-monospace,Menlo,monospace;font-size:12px}
    .sbm-copy{margin-left:6px}
  </style>

  <div class="sbm-card">
    <h2><?php echo esc_html__( 'General', 'satia-btc-metrics' ); ?></h2>
    <form method="post">
      <?php wp_nonce_field('sbm_save_global'); ?>
      <table class="form-table">
  <tr>
    <th>Currency format</th>
    <td class="sbm-flex">
      <input name="sbm_prefix" value="<?php echo esc_attr($o['sbm_prefix']); ?>" placeholder="$" style="width:120px">
      <input name="sbm_suffix" value="<?php echo esc_attr($o['sbm_suffix']); ?>" placeholder="" style="width:120px">
    </td>
  </tr>

  <tr>
    <th>Decimals, number style &amp; auto-refresh</th>
    <td class="sbm-flex">
      <input type="number" min="0" max="8" name="sbm_decimals" value="<?php echo esc_attr($o['sbm_decimals']); ?>" style="width:100px">
      <select name="sbm_format">
        <option value="normal"  <?php selected($o['sbm_format'],'normal');  ?>>Normal</option>
        <option value="compact" <?php selected($o['sbm_format'],'compact'); ?>>Compact (K/M/B/T)</option>
      </select>
      <input type="number" min="0" name="sbm_refresh" value="<?php echo esc_attr($o['sbm_refresh']); ?>" style="width:120px">
      <small><?php echo esc_html__( 'In seconds (0 = off). Applies to live price widgets.', 'satia-btc-metrics' ); ?></small>
    </td>
  </tr>

  <tr>
    <th>Default timezone</th>
    <td>
      <input name="sbm_timezone_default"
       value="<?php echo esc_attr($o['sbm_timezone_default']); ?>"
       placeholder="UTC (e.g. Europe/London, America/New_York, Asia/Tokyo, or site)"
       style="width:320px">
<span class="sbm-help">
  <?php echo esc_html__( "Used by [sbm_update_bar] when tz isn't set. Accepts any IANA timezone or 'site' to use your WordPress timezone.", 'satia-btc-metrics' ); ?>
</span>
    </td>
  </tr>

  <tr>
    <th>Holdings unit symbol</th>
    <td>
      <input name="sbm_unit_symbol" value="<?php echo esc_attr($o['sbm_unit_symbol']); ?>" style="width:120px">
      <span class="sbm-help"><?php echo esc_html__( 'Shown in holdings & BTC gains (default: ฿).', 'satia-btc-metrics' ); ?></span>
    </td>
  </tr>

  <tr>
    <th>NAV &amp; gains unit</th>
    <td class="sbm-flex">
      <select name="sbm_nav_gain_scale">
        <option value="millions" <?php selected($o['sbm_nav_gain_scale'],'millions'); ?>>USD (millions)</option>
        <option value="full"     <?php selected($o['sbm_nav_gain_scale'],'full');     ?>>USD (full value)</option>
      </select>
      <span class="sbm-help"><?php echo esc_html__( 'Affects NAV & USD gains. Override per shortcode via scale="millions|full".', 'satia-btc-metrics' ); ?></span>
    </td>
  </tr>

  <tr>
    <th>Locked year (for annual modes)</th>
    <td class="sbm-flex">
      <input type="number" min="2010" max="2100" name="sbm_yield_locked_year" value="<?php echo esc_attr($o['sbm_yield_locked_year']); ?>" style="width:140px" placeholder="e.g. 2024">
      <span class="sbm-help">
  <?php echo sprintf( esc_html__( "Used when a shortcode doesn’t set %s.", 'satia-btc-metrics' ), '<code>year</code>' ); ?>
</span>
    </td>
  </tr>

  <tr>
    <th>CoinGecko API key (optional)</th>
    <td class="sbm-flex">
      <input type="text" name="sbm_cg_api_key" value="<?php echo esc_attr($o['sbm_cg_api_key']); ?>" style="width:280px" placeholder="x-cg-pro-api-key">
      <span class="sbm-help">
  <?php echo esc_html__( 'Optional. If rate-limited, calls pause ~5 minutes automatically.', 'satia-btc-metrics' ); ?>
</span>
    </td>
  </tr>

  <tr>
    <th>Debug mode</th>
    <td>
      <label><input type="checkbox" name="sbm_debug" value="1" <?php checked($o['sbm_debug'],'1'); ?>> Enable debug logging</label>
    </td>
  </tr>
</table>
      <p><input type="submit" class="button button-primary" name="sbm_save_global" value="<?php echo esc_attr__( 'Save General Defaults', 'satia-btc-metrics' ); ?>"></p>
    </form>

    <form method="post" style="margin-top:12px">
      <?php wp_nonce_field('sbm_demo'); ?>
      <button class="button button-secondary" name="sbm_load_demo" value="1"><?php echo esc_html__( 'Load Demo Data', 'satia-btc-metrics' ); ?></button>
    </form>

    <hr>
    <h3><?php echo esc_html__( 'Debug Logs', 'satia-btc-metrics' ); ?></h3>
    <p class="sbm-help"><?php echo esc_html__( 'Last ≤ 200 entries.', 'satia-btc-metrics' ); ?></p>
    <div class="sbm-log">
      <?php
        $logs = get_transient('sbm_debug_log') ?: [];
        echo empty($logs) ? esc_html__( '— no logs —', 'satia-btc-metrics' ) : esc_html(implode("\n", array_slice($logs, -200)));
      ?>
    </div>
    <form method="post" style="margin-top:8px">
      <?php wp_nonce_field('sbm_debug_ops'); ?>
      <button class="button" name="sbm_clear_logs" value="1"><?php echo esc_html__( 'Clear Logs', 'satia-btc-metrics' ); ?></button>
    </form>
  </div>

  <div class="sbm-card">
  <?php
    // Health panel in plain language (visible to admins)
    sbm_admin_health_card();

    $is_stale = (int) get_transient('sbm_price_is_stale') === 1;
    if ($is_stale) {
      echo '<p class="sbm-help" style="color:#92400e"><strong>Note:</strong> Showing a recent cached price while a data provider recovers.</p>';
    }
  ?>
  <form method="post" style="margin-top:8px">
      <?php wp_nonce_field('sbm_cache_ops'); ?>
      <button class="button" name="sbm_clear_cache" value="1"><?php echo esc_html__( 'Clear Data Cache', 'satia-btc-metrics' ); ?></button>
    </form>
  </div>

  <div class="sbm-card">
    <h2><?php echo esc_html__( 'Holdings & NAV', 'satia-btc-metrics' ); ?></h2>
    <p class="sbm-help"><strong>Custom Baseline</strong> lets you define your own anchor date & BTC amount. Gains & yield can use this instead of YTD/QTD.</p>
    <form method="post">
      <?php wp_nonce_field('sbm_save_holdings'); ?>
      <table class="form-table">
        <tr><th>Current Holdings (฿)</th><td><input name="sbm_holdings_now" value="<?php echo esc_attr($o['sbm_holdings_now']); ?>"></td></tr>
        <tr><th>Quarter Start (฿)</th><td><input name="sbm_holdings_qtd" value="<?php echo esc_attr($o['sbm_holdings_qtd']); ?>"></td></tr>
        <tr><th>Year Start (฿)</th><td><input name="sbm_holdings_ytd" value="<?php echo esc_attr($o['sbm_holdings_ytd']); ?>"></td></tr>
        <tr><th>Custom Baseline Date (YYYY-MM-DD)</th><td><input name="sbm_anchor_date" value="<?php echo esc_attr($o['sbm_anchor_date']); ?>" placeholder="YYYY-MM-DD"></td></tr>
        <tr><th>BTC at Baseline (฿)</th><td><input name="sbm_holdings_anchor" value="<?php echo esc_attr($o['sbm_holdings_anchor']); ?>"></td></tr>
      </table>
      <p><input type="submit" class="button button-primary" name="sbm_save_holdings" value="Save Holdings & Baseline"></p>
    </form>
    <div><strong>Quick shortcodes:</strong>
      <div class="sbm-inline"><div class="sbm-inline-code">[sbm metric="holdings"]</div><button class="button sbm-copy" data-copy='[sbm metric="holdings"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button></div>
      <div class="sbm-inline"><div class="sbm-inline-code">[sbm metric="nav" scale="millions"]</div><button class="button sbm-copy" data-copy='[sbm metric="nav" scale="millions"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button></div>
      <div class="sbm-inline"><div class="sbm-inline-code">[sbm metric="gain_btc" type="baseline"]</div><button class="button sbm-copy" data-copy='[sbm metric="gain_btc" type="baseline"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button></div>
      <div class="sbm-inline"><div class="sbm-inline-code">[sbm metric="gain_usd" type="baseline" scale="full"]</div><button class="button sbm-copy" data-copy='[sbm metric="gain_usd" type="baseline" scale="full"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button></div>
    </div>
  </div>

  <div class="sbm-card">
    <h2><?php echo esc_html__( 'Yield', 'satia-btc-metrics' ); ?></h2>
    <p class="sbm-help">
      <code>annual / annual_final</code> = Jan 1 → Dec 31 (final) •
      <code>annual_ytd</code> = Jan 1 → today (current year) •
      <code>annual_locked</code> = Since Dec 31 (that year) → today
    </p>

    <div><strong>Quick shortcodes:</strong>
      <div class="sbm-inline"><div class="sbm-inline-code">[sbm metric="yield" type="ytd"]</div><button class="button sbm-copy" data-copy='[sbm metric="yield" type="ytd"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button></div>
      <div class="sbm-inline"><div class="sbm-inline-code">[sbm metric="yield" type="annual" year="2024"]</div><button class="button sbm-copy" data-copy='[sbm metric="yield" type="annual" year="2024"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button></div>
      <div class="sbm-inline"><div class="sbm-inline-code">[sbm metric="yield" type="annual_locked" year="2024"]</div><button class="button sbm-copy" data-copy='[sbm metric="yield" type="annual_locked" year="2024"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button></div>
      <div class="sbm-inline"><div class="sbm-inline-code">[sbm metric="yield" type="annual_ytd" year="2024"]</div><button class="button sbm-copy" data-copy='[sbm metric="yield" type="annual_ytd" year="2024"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button></div>
    </div>
  </div>

  <div class="sbm-card">
    <h2><?php echo esc_html__( 'Volatility', 'satia-btc-metrics' ); ?></h2>
    <p class="sbm-help">Historical Volatility (HV) uses daily log returns, annualized. Implied Volatility (IV) comes from Deribit. If IV is unavailable, a blended HV estimate is used: 30D (50%) + 90D (25%) + 180D (15%) + 365D (10%).</p>
  <div class="sbm-inline"><div class="sbm-inline-code">[sbm metric="histvol" window="30"]</div><button class="button sbm-copy" data-copy='[sbm metric="histvol" window="30"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button></div>
  <div class="sbm-inline"><div class="sbm-inline-code">[sbm_vols] <!-- 30D | 90D | 365D --></div><button class="button sbm-copy" data-copy='[sbm_vols]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button></div>
  <div class="sbm-inline"><div class="sbm-inline-code">[sbm metric="implvol"]</div><button class="button sbm-copy" data-copy='[sbm metric="implvol"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button></div>
  </div>

  <div class="sbm-card">
    <h2><?php echo esc_html__( 'Update Bar', 'satia-btc-metrics' ); ?></h2>
    <?php $tzDefault = esc_attr($o['sbm_timezone_default']); ?>
    <div class="sbm-inline">
      <div class="sbm-inline-code">[sbm_update_bar style="full" tz="<?php echo $tzDefault; ?>"]</div>
      <button class="button sbm-copy" data-copy='[sbm_update_bar style="full" tz="<?php echo $tzDefault; ?>"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button>
    </div>
    <div class="sbm-inline">
      <div class="sbm-inline-code">[sbm_update_bar style="long" tz="<?php echo $tzDefault; ?>"]</div>
      <button class="button sbm-copy" data-copy='[sbm_update_bar style="long" tz="<?php echo $tzDefault; ?>"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button>
    </div>
    <div class="sbm-inline">
      <div class="sbm-inline-code">[sbm_update_bar style="short" tz="<?php echo $tzDefault; ?>"]</div>
      <button class="button sbm-copy" data-copy='[sbm_update_bar style="short" tz="<?php echo $tzDefault; ?>"]'><?php echo esc_html__( 'Copy', 'satia-btc-metrics' ); ?></button>
    </div>
        <p class="sbm-help" style="margin-top:8px">
  <?php echo esc_html__( 'Shows a timezone-aware “last updated” plus data sources. The “Updated Xm ago” text auto-refreshes while any live widget is on the page.', 'satia-btc-metrics' ); ?>
</p>
  </div>

  <script>
  (function(){
    // Copy-to-clipboard for inline shortcode examples
    document.querySelectorAll('.sbm-copy').forEach(function(btn){
      btn.addEventListener('click', function(){
        const t=this.getAttribute('data-copy');
        navigator.clipboard.writeText(t).then(()=>{
          const prev=this.textContent; this.textContent='Copied!';
          setTimeout(()=>this.textContent=prev,1200);
        });
      });
    });
  })();
  </script>
  <?php
}

// This small panel helps users understand current data status in plain language.
function sbm_admin_health_card(){
  $ts     = (int) ( get_transient('sbm_last_updated') ?: 0 );
  $age    = $ts ? max(0, sbm_time_now() - $ts) : null;
  $age_txt= $ts ? sbm_rel_time($ts) : '—';
  $src_px = sbm_source_label('price') ?: '—';
  $src_iv = sbm_source_label('iv')    ?: '—';

  // Backoff timers (if any)
  $prov_keys = ['coingecko','binance','bitstamp','deribit'];
  $pauses = [];
  foreach ($prov_keys as $p){
    $u = (int) get_transient("sbm_backoff_until_{$p}");
    if ($u && time() < $u){
      $left = $u - time();
      $pauses[] = ucfirst($p) . ' paused about ' . max(1, $left) . 's';
    }
  }
  $pause_line = $pauses ? implode(' • ', $pauses) : 'No provider pause active';

  // WP-Cron status
  $next = wp_next_scheduled('sbm_pre_warm');
  $cron_txt = $next ? ('Next background refresh in ~' . max(1, $next - time()) . 's') : 'Background refresh is not scheduled';

  echo '<div class="sbm-card">';
  echo '<h2>Data Status</h2>';
  echo '<ul>';
  echo '<li><strong>Last price update:</strong> ' . esc_html($age_txt) . '</li>';
  echo '<li><strong>Price source:</strong> ' . esc_html($src_px) . '</li>';
  echo '<li><strong>Volatility source:</strong> ' . esc_html($src_iv) . '</li>';
  echo '<li><strong>Providers:</strong> ' . esc_html($pause_line) . '</li>';
  echo '<li><strong>Background refresh:</strong> ' . esc_html($cron_txt) . '</li>';
  echo '</ul>';
  echo '<p class="sbm-help">If something looks stuck, click “Clear Data Cache” below to fetch fresh data.</p>';
  echo '</div>';
}

/* =====================================================================
 * SECTION L — REST ENDPOINT FOR LIVE PRICE (uses server cache)
 * ===================================================================== */

add_action('rest_api_init', function(){
  register_rest_route('sbm/v1', '/price', [
    'methods'  => 'GET',
    'permission_callback' => '__return_true',
    'callback' => function(){
      // Reads from server transient via sbm_price_usd(); only the server calls providers.
      $src   = null;
      $price = sbm_price_usd(30, $src); // 30s TTL inside sbm_price_usd()
      set_transient('sbm_price_is_stale', ($src === 'stale') ? 1 : 0, 10*60);
      $ts    = (int) ( get_transient('sbm_last_updated') ?: time() );

      $payload = [
  'usd'     => $price,
  'updated' => $ts, // UNIX seconds
  'source'  => sbm_source_label('price'),
  'stale'   => ($src === 'stale'),
  'age'     => max(0, sbm_time_now() - (int)$ts),
];

      $resp = new WP_REST_Response($payload, 200);

      // --- Short, safe caching at edge/CDN ---
// public cache for a few seconds; still near real-time.
// Use filters to tune if needed.
$max_age = (int) apply_filters('sbm_rest_max_age', 3);              // default 3s
$swr     = (int) apply_filters('sbm_rest_stale_while_revalidate', 27); // default 27s

$resp->header('Cache-Control', sprintf(
  'public, max-age=%d, stale-while-revalidate=%d',
  max(0, $max_age), max(0, $swr)
));
// Some CDNs honor Surrogate-Control (optional).
$resp->header('Surrogate-Control', sprintf(
  'max-age=%d, stale-while-revalidate=%d',
  max(0, $max_age), max(0, $swr)
));

// Keep ETag and Last-Modified for bandwidth-friendly 304.
$etag = '"' . md5(json_encode([$price, $ts])) . '"';
$resp->header('ETag', $etag);
$resp->header('Last-Modified', gmdate('D, d M Y H:i:s', $ts) . ' GMT');

if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
  // If nothing changed, return 304 with empty body.
  $resp->set_status(304);
  $resp->set_data(null);
}

// Optional CORS (read-only) if your frontend is on another origin.
if (apply_filters('sbm_rest_cors', false)) {
  $resp->header('Access-Control-Allow-Origin', '*'); // simple public read
}

// Standard meta headers.
$resp->header('Content-Type', 'application/json; charset=utf-8');
$resp->header('X-Plugin-Version', SBM_VER);
$resp->header('X-Robots-Tag', 'noindex');
$resp->header('Vary', 'Accept, Origin'); // keep vary hints

      return $resp;
    }
  ]);
});

/* Optional AJAX endpoint (bypasses most page caches) */
add_action('wp_ajax_nopriv_sbm_price', 'sbm_ajax_price');
add_action('wp_ajax_sbm_price',        'sbm_ajax_price');
function sbm_ajax_price(){
  $src   = null;
  $price = sbm_price_usd(30, $src);
  $ts    = (int) ( get_transient('sbm_last_updated') ?: time() );

// Short, safe caching at edge/CDN (optional, matches REST).
$max_age = (int) apply_filters('sbm_rest_max_age', 3);
$swr     = (int) apply_filters('sbm_rest_stale_while_revalidate', 27);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=' . max(0, $max_age) . ', stale-while-revalidate=' . max(0, $swr));
header('Surrogate-Control: max-age=' . max(0, $max_age) . ', stale-while-revalidate=' . max(0, $swr));
header('X-Plugin-Version: ' . SBM_VER);
header('X-Robots-Tag: noindex');
// Vary hints for caches (same as REST).
header('Vary: Accept, Origin');

  echo wp_json_encode([
  'usd'     => $price,
  'updated' => $ts,
  'source'  => sbm_source_label('price'),
  'stale'   => ($src === 'stale'),
  'age'     => max(0, sbm_time_now() - (int)$ts),
]);
  wp_die();
}

/* =====================================================================
 * SECTION M — PREWARM CACHE (reduces cold-start latency)
 * ===================================================================== */
add_action('sbm_pre_warm', function(){
  $src = null;
  // Price is used by many widgets
  sbm_price_usd(30, $src);
  // IV & day close are useful for yield/volatility
  sbm_implied_vol_btc();
  sbm_day_price_usd(gmdate('Y-m-d'),'last');
}, 10);

/* -------------------------------------------------------------------------
   DOCS PAGE
   ------------------------------------------------------------------------- */
function sbm_admin_docs_page(){ ?>
  <div class="sbm-card" style="background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:16px;max-width:980px">
    <h2><?php echo esc_html__('Docs','satia-btc-metrics'); ?></h2>

    <!-- Overview -->
    <h3><?php echo esc_html__( 'Overview', 'satia-btc-metrics' ); ?></h3>
    <p><strong>Satia BTC Metrics</strong> is a lightweight, BTC-only WordPress plugin. It outputs crypto metrics as
  <em>text-only shortcodes</em> so you can fully control the look with your own theme, page builder, or CSS.</p>
    <p><strong>Why text-only?</strong> No locked tables or heavy widgets — just clean data you can drop anywhere and style your way.</p>

    <div style="margin:12px 0;padding:12px;border:1px solid #fde68a;background:#fffbeb;border-radius:6px;color:#92400e">
      ⚠️ <strong>Disclaimer:</strong> For informational purposes only and <em>not</em> financial advice.
         Always do your own research before making financial or trading decisions.
    </div>

    <!-- Data Sources -->
    <h3><?php echo esc_html__( 'Data Sources & Caching', 'satia-btc-metrics' ); ?></h3>
    <ul>
      <li><strong>BTC Price & History:</strong> CoinGecko (primary) • Binance (secondary)</li>
      <li><strong>Implied Volatility (IV):</strong> Deribit (primary). If IV is unavailable, the plugin shows a <em>Historical Estimate</em> (a blended HV from 30D/90D/180D/365D).</li>
      <li><strong>Typical cache windows:</strong> Price ≈ 30s • Market history ≈ 10m • Day open/close ≈ 15m • IV ≈ 5m</li>
    </ul>
    <p class="sbm-help">The live price also refreshes in your browser at your chosen interval (default 120s). NAV, USD gains, and dynamic yield recalculate instantly on each price tick.</p>

    <!-- Quick Start Shortcodes -->
    <h3><?php echo esc_html__( 'Quick Start Shortcodes', 'satia-btc-metrics' ); ?></h3>
    <p><?php echo esc_html__( 'All metrics use [sbm_tracker metric="..."]. You can also use the alias [sbm] which forwards to [sbm_tracker].', 'satia-btc-metrics' ); ?></p>
<pre>[sbm_tracker metric="price" prefix="$" decimals="0" format="compact" refresh="120"]
[sbm_tracker metric="holdings"]
[sbm_tracker metric="nav" scale="millions"]
[sbm_tracker metric="yield" type="ytd"]
[sbm_tracker metric="yield" type="annual" year="2024"]
[sbm_tracker metric="yield" type="annual_locked" year="2024"]
[sbm_tracker metric="gain_btc" type="baseline"]
[sbm_tracker metric="gain_usd" type="baseline" scale="full"]
[sbm_tracker metric="histvol" window="30"]
[sbm_vols]   <!-- outputs 30D | 90D | 365D -->
[sbm_tracker metric="implvol"]
[sbm_tracker metric="compare" lookback="7"]
[sbm_update_bar style="long" tz="Asia/Jakarta"]</pre>

    <!-- Full Shortcode Reference -->
    <h3><?php echo esc_html__( 'Full Shortcode Reference', 'satia-btc-metrics' ); ?></h3>
<pre>
[sbm metric="price" prefix="$" suffix="" decimals="0" format="normal|compact" refresh="120"]
• Live price (USD). Set refresh="0" to turn off the on-page auto-refresh (minimum effective refresh is ~30s).

[sbm metric="holdings"]
• Prints your current BTC holdings (฿), from Settings.

[sbm metric="nav" scale="millions|full" prefix="$" decimals="0" format="compact"]
• NAV = holdings × live price. Recalculates in the page on every price tick.
• scale="millions" shows USD in millions; "full" shows the full USD value.

[sbm metric="gain_btc" type="ytd|qtd|baseline"]
• BTC change = current holdings – anchor (Year/Quarter/Baseline).

[sbm metric="gain_usd" type="ytd|qtd|baseline" scale="millions|full"]
• USD change = (gain_btc × live price). Recalculates on every price tick.

[sbm metric="yield" type="ytd|qtd|custom|baseline|annual|annual_final|annual_ytd|annual_locked" year="2024"]
• ytd / qtd / custom / baseline → uses the day’s opening price (UTC) on the start date as the anchor, then compares to live price.
• annual → Jan 1 → today (for the current year). For past years it equals the final annual result.
• annual_final → Jan 1 → Dec 31 (uses the day close on Dec 31).
• annual_ytd → Jan 1 of that year → today (current year only).
• annual_locked (alias "locked") → since Dec 31 of the selected year → today.

[sbm metric="histvol" window="30"]
• Historical Volatility (HV) from daily log returns, annualized using a 365-day convention.

[sbm_vols]
• Convenience output for 30D | 90D | 365D HV in one line.

[sbm metric="implvol"]
• Implied Volatility (IV) via Deribit. If unavailable, shows "Historical Estimate" (HV blend).

[sbm metric="compare" lookback="7"]
• Percentage change vs the UTC daily close N days ago (e.g., 7D).
</pre>

    <!-- Yield Modes -->
    <h3><?php echo esc_html__( 'Yield Modes Explained', 'satia-btc-metrics' ); ?></h3>
    <ul>
      <li><code>type="annual"</code> — Jan&nbsp;1 → today (current year). For past years it equals the final annual result.</li>
      <li><code>type="annual_final"</code> — Jan&nbsp;1 → Dec&nbsp;31 (uses the day close on Dec 31).</li>
      <li><code>type="annual_ytd"</code> — Jan&nbsp;1 of that year → today (current year only).</li>
      <li><code>type="annual_locked"</code> / <code>"locked"</code> — performance since Dec&nbsp;31 of the selected year → today.</li>
      <li><code>type="ytd" / "qtd" / "custom" / "baseline"</code> — starts at Year/Quarter start, your custom date, or your Baseline anchor.</li>
    </ul>

    <!-- Holdings, Baseline & Dynamic Yield -->
    <h3><?php echo esc_html__( 'Holdings, Baseline & Dynamic Yield', 'satia-btc-metrics' ); ?></h3>
    <ul>
      <li><strong>Anchors you control:</strong> YTD/QTD use the BTC amounts you set in Settings. <em>Baseline</em> uses your <em>Custom Baseline Date</em> and <em>BTC at Baseline</em>.</li>
      <li><strong>Start price:</strong> For dynamic yield (ytd/qtd/custom/baseline), the plugin uses the opening price of that UTC day as the starting point and compares it to the live price.</li>
      <li><strong>Live recompute:</strong> NAV, USD gains, and dynamic yield update on the fly as the price updates—no page reload needed.</li>
    </ul>

    <!-- Volatility Details -->
    <h3><?php echo esc_html__( 'Volatility Details (HV & IV)', 'satia-btc-metrics' ); ?></h3>
    <ul>
      <li><strong>Historical Volatility (HV):</strong> calculated from daily log returns and annualized using 365 days.</li>
      <li><strong>Implied Volatility (IV):</strong> fetched from Deribit. If IV isn’t available, the plugin shows a <em>Historical Estimate</em> (a simple blend: 30D 50% + 90D 25% + 180D 15% + 365D 10%).</li>
    </ul>

    <!-- Live Refresh & Caching -->
    <h3><?php echo esc_html__( 'Live Refresh & Caching', 'satia-btc-metrics' ); ?></h3>
    <ul>
      <li><strong>On-page refresh:</strong> only the price widget triggers the page auto-refresh. Set <code>refresh="0"</code> to disable. The minimum effective interval is about 30 seconds.</li>
      <li><strong>Server-side caching:</strong> keeps data snappy and reduces provider calls (see typical cache windows above).</li>
      <li><strong>Graceful fallbacks:</strong> if a data source is temporarily unavailable, the plugin may display a very recent cached value so your site remains stable.</li>
      <li><strong>Smart backoff:</strong> when providers rate-limit or have issues, calls are automatically paused briefly to avoid getting blocked.</li>
    </ul>

    <!-- Update Bar -->
    <h3><?php echo esc_html__( 'Update Bar Styles', 'satia-btc-metrics' ); ?></h3>
    <ul>
      <li><code>full</code> — prefix + date (uses your site’s Date Format) + “Updated xx ago” + data sources</li>
      <li><code>long</code> — ISO-like time + relative time + volatility source</li>
      <li><code>short</code> — relative time only (e.g., <em>Updated 3m ago</em>)</li>
    </ul>
    <p class="sbm-help">
      <?php echo esc_html__( 'Timezone comes from the shortcode attribute tz or the Default Timezone in Settings. Accepts any IANA timezone (e.g., UTC, Europe/London, America/New_York, Asia/Tokyo) or use tz="site" to use your WordPress timezone. The “Updated Xm ago” text auto-updates while any live widget is on the page.', 'satia-btc-metrics' ); ?>
    </p>

    <!-- Settings -->
    <h3><?php echo esc_html__( 'Settings Summary', 'satia-btc-metrics' ); ?></h3>
    <ul>
      <li><strong>Currency format:</strong> prefix / suffix / decimals / compact number style</li>
      <li><strong>Auto-refresh:</strong> applies to live price widgets (default 120s; 0 = off; minimum effective interval ≈ 30s)</li>
      <li><strong>Default Timezone:</strong> used by <code>[sbm_update_bar]</code> when <code>tz</code> isn’t set</li>
      <li><strong>Holdings & Baseline:</strong> set current BTC, quarter/year start, and an optional custom anchor (date & amount)</li>
      <li><strong>NAV & Gains scale:</strong> show USD in millions or full value (override per shortcode via <code>scale="millions|full"</code>)</li>
      <li><strong>Locked year:</strong> default year when a shortcode omits <code>year</code> for annual modes</li>
      <li><strong>CoinGecko API key (optional):</strong> may improve reliability; when rate-limited, requests pause for ~5 minutes</li>
      <li><strong>Debug mode:</strong> logs API calls and time-drift adjustments (see Debug Logs section)</li>
    </ul>

    <!-- Diagnostics -->
    <h3><?php echo esc_html__( 'Diagnostics Shortcodes', 'satia-btc-metrics' ); ?></h3>
<pre>
[sbm_diag_annual year="2024"]
• Prints the Jan 1 open, Dec 31 (or live) close, and the % result for that year.

[sbm_diag_locked year="2024"]
• Prints the Dec 31 anchor, the current live price, and the % since that anchor.
</pre>

    <!-- REST & AJAX (Advanced) -->
    <h3><?php echo esc_html__( 'REST & AJAX Endpoints (Advanced)', 'satia-btc-metrics' ); ?></h3>
    <p><?php echo esc_html__( 'You can fetch the server-cached live price as JSON for custom front-ends or scripts.', 'satia-btc-metrics' ); ?></p>
<pre>
REST:
GET /wp-json/sbm/v1/price

Response:
{
  "usd":     XXXXX.X,
  "updated": 1700000000,  // UNIX seconds
  "source":  "CoinGecko|Binance|Bitstamp",
  "stale":   false,       // true if a recent cached value is shown
  "age":     12           // seconds since the last update
}

AJAX (fallback):
GET /wp-admin/admin-ajax.php?action=sbm_price
</pre>
    <p class="sbm-help"><?php echo esc_html__( 'Responses use short public caching with stale-while-revalidate and ETag. Prefer the REST route; the AJAX route is a compatibility fallback.', 'satia-btc-metrics' ); ?></p>

    <!-- Cron & Pre-Warm -->
    <h3><?php echo esc_html__( 'Cron & Pre-Warm', 'satia-btc-metrics' ); ?></h3>
    <p><?php echo esc_html__( 'The plugin pre-warms key data roughly every minute to reduce cold-start delays. If your host disables WordPress’s scheduled tasks, first loads after a cache clear may feel slower. Enabling WP-Cron or scheduling a real cron to call wp-cron.php will help.', 'satia-btc-metrics' ); ?></p>
<pre>
# If your host disables WP-Cron, add a real cron on your server (example):
*/2 * * * * php /path/to/wordpress/wp-cron.php >/dev/null 2>&1
</pre>

    <!-- Uninstall & Cleanup -->
    <h3><?php echo esc_html__( 'Uninstall & Cleanup', 'satia-btc-metrics' ); ?></h3>
    <ul>
      <li><?php echo esc_html__( 'On deactivation: the plugin’s scheduled task is cleared and runtime caches can be purged.', 'satia-btc-metrics' ); ?></li>
      <li><?php echo esc_html__( 'On uninstall: all plugin options and transients are removed for a clean slate.', 'satia-btc-metrics' ); ?></li>
    </ul>

    <!-- Localization -->
    <h3><?php echo esc_html__( 'Localization', 'satia-btc-metrics' ); ?></h3>
    <p><?php echo esc_html__( 'All interface text uses the satia-btc-metrics text domain and can be translated. Compact number suffixes (K/M/B/T) are translatable as well.', 'satia-btc-metrics' ); ?></p>

    <!-- Quick Examples -->
    <h3><?php echo esc_html__( 'Quick Examples', 'satia-btc-metrics' ); ?></h3>
<pre>
Price:          [sbm_tracker metric="price" format="compact" refresh="120"]
NAV (millions): [sbm_tracker metric="nav" prefix="$" decimals="0"]
YTD Yield:      [sbm_tracker metric="yield" type="ytd"]
Annual 2024:    [sbm_tracker metric="yield" type="annual" year="2024"]
Locked 2024:    [sbm_tracker metric="yield" type="annual_locked" year="2024"]
Baseline Gains: [sbm_tracker metric="gain_usd" type="baseline" scale="full"]
Vols line:      [sbm_vols]
Update Bar:     [sbm_update_bar style="long" tz="UTC"]
                [sbm_update_bar style="long" tz="Europe/London"]
                [sbm_update_bar style="short" tz="site"]
</pre>

    <!-- Troubleshooting -->
    <h3><?php echo esc_html__( 'Troubleshooting', 'satia-btc-metrics' ); ?></h3>
    <ul>
      <li><strong><?php echo esc_html__( 'Data looks old?', 'satia-btc-metrics' ); ?></strong> <?php echo esc_html__( 'Check cache windows (price ≈ 30s) or click “Clear Data Cache” in Settings.', 'satia-btc-metrics' ); ?></li>
      <li><strong><?php echo esc_html__( 'Timezone off?', 'satia-btc-metrics' ); ?></strong> <?php echo esc_html__( 'Set the correct Default Timezone (e.g., Asia/Jakarta) or pass tz in the shortcode.', 'satia-btc-metrics' ); ?></li>
      <li><strong><?php echo esc_html__( 'IV shows “Historical Estimate”?', 'satia-btc-metrics' ); ?></strong> <?php echo esc_html__( 'Deribit IV is temporarily unavailable; the blended HV estimate is shown instead. Try again later.', 'satia-btc-metrics' ); ?></li>
      <li><strong><?php echo esc_html__( 'No output?', 'satia-btc-metrics' ); ?></strong> <?php echo esc_html__( 'Make sure a shortcode is present and your server can reach CoinGecko / Binance / Deribit.', 'satia-btc-metrics' ); ?></li>
    </ul>

    <!-- Cache & Fallbacks (Quick View) -->
    <h3>Cache &amp; Fallbacks (Quick View)</h3>
    <table style="border-collapse:collapse;width:100%;max-width:920px">
      <thead>
        <tr>
          <th style="border:1px solid #e5e7eb;padding:6px;text-align:left">Data</th>
          <th style="border:1px solid #e5e7eb;padding:6px;text-align:left">Default cache</th>
          <th style="border:1px solid #e5e7eb;padding:6px;text-align:left">Grace window</th>
          <th style="border:1px solid #e5e7eb;padding:6px;text-align:left">Sources (order)</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td style="border:1px solid #e5e7eb;padding:6px">Price (USD)</td>
          <td style="border:1px solid #e5e7eb;padding:6px">~30 seconds</td>
          <td style="border:1px solid #e5e7eb;padding:6px">~5 minutes</td>
          <td style="border:1px solid #e5e7eb;padding:6px">CoinGecko → Binance → Bitstamp</td>
        </tr>
        <tr>
          <td style="border:1px solid #e5e7eb;padding:6px">Market history</td>
          <td style="border:1px solid #e5e7eb;padding:6px">~10 minutes</td>
          <td style="border:1px solid #e5e7eb;padding:6px">~3 minutes</td>
          <td style="border:1px solid #e5e7eb;padding:6px">CoinGecko → Binance (daily candles)</td>
        </tr>
        <tr>
          <td style="border:1px solid #e5e7eb;padding:6px">Day open/close</td>
          <td style="border:1px solid #e5e7eb;padding:6px">~15 minutes</td>
          <td style="border:1px solid #e5e7eb;padding:6px">~5 minutes</td>
          <td style="border:1px solid #e5e7eb;padding:6px">Binance → CoinGecko (range)</td>
        </tr>
        <tr>
          <td style="border:1px solid #e5e7eb;padding:6px">Implied Volatility</td>
          <td style="border:1px solid #e5e7eb;padding:6px">~5 minutes</td>
          <td style="border:1px solid #e5e7eb;padding:6px">~3 minutes</td>
          <td style="border:1px solid #e5e7eb;padding:6px">Deribit → Historical Estimate</td>
        </tr>
      </tbody>
    </table>
    <p class="sbm-help">If a source is briefly down, the plugin can show a very recent cached value so your page stays usable.</p>

    <!-- Security & Access -->
    <h3>Security &amp; Access</h3>
    <ul>
      <li>The price endpoint (<code>/wp-json/sbm/v1/price</code>) is public and read-only. It only returns price and timing info.</li>
      <li>Need to read it from another website/app? Ask your developer to enable public access (CORS) safely if required.</li>
    </ul>

    <!-- Simple Styling (optional) -->
    <h3>Simple Styling (optional)</h3>
    <p>Paste this into your theme’s CSS if you want cleaner numbers:</p>
<pre><code>/* Keep numbers aligned nicely */
.sbm-price,.sbm-nav,.sbm-gain-usd,.sbm-yield-dyn{font-variant-numeric:tabular-nums;}
/* Softer time text */
.sbm-rel{opacity:.8}
</code></pre>

    <!-- Using with Page Cache/CDN -->
    <h3>Using with Page Cache / CDN</h3>
    <ul>
      <li>Use the REST endpoint whenever possible. It already sends smart cache headers and an ETag.</li>
      <li>Aggressive page cache is fine; the small live refresh in the browser keeps the numbers fresh.</li>
      <li>Do not force long caching for the JSON endpoint on your server/CDN — let the built-in headers do the job.</li>
    </ul>

    <!-- FAQ (Short) -->
    <h3>FAQ (Short)</h3>
    <ul>
      <li><strong>Why does my % move without refreshing?</strong> The page listens for new prices and recalculates in place.</li>
      <li><strong>Why “Historical Estimate” for IV?</strong> The main source is temporarily unavailable; a safe estimate is shown.</li>
      <li><strong>Can I hide auto-refresh?</strong> Yes, set <code>refresh="0"</code> on the price shortcode.</li>
      <li><strong>Wrong time zone?</strong> Set the default time zone in Settings or pass <code>tz="Your/City"</code> in the shortcode.</li>
    </ul>

    <!-- Multisite note -->
    <h3>Multisite Note</h3>
    <p>If you run a WordPress Multisite, uninstalling the plugin from a site removes its settings and cached data for that site. This keeps each site clean.</p>

    <!-- Changelog -->
    <h3><?php echo esc_html__( 'Changelog', 'satia-btc-metrics' ); ?></h3>
    <ul>
      <li><strong>1.0.0 – Initial Release 🎉</strong>
        <ul>
          <li>Price, NAV, Holdings, Yield, Gains</li>
          <li>Annual YTD, Locked, Final Annual</li>
          <li>Historical & Implied Volatility (uses Historical Estimate when IV is unavailable)</li>
          <li>Historical Compare</li>
          <li>Update Bar (timezone aware)</li>
          <li>Settings UI + Demo + Debug logs</li>
        </ul>
      </li>
    </ul>
  </div>
<?php }

/* -------------------------------------------------------------------------
   Coffee Letter page
   ------------------------------------------------------------------------- */
function sbm_admin_coffee_page(){ ?>
  <div class="sbm-card" style="background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:16px;max-width:980px">
    <h2><?php echo esc_html__('A Coffee Letter','satia-btc-metrics'); ?></h2>

    <p>Hi there 👋</p>

    <p>First of all, thank you so much for installing <strong>Satia BTC Metrics</strong>.
    This project was born out of my own need for a crypto tracker that’s simple, reliable, and free from clutter.
    Instead of overwhelming charts or heavy dashboards, I chose to build it around shortcodes that output text only.</p>

    <p><strong>Why text only?</strong> Because I believe every user should have the freedom to design their own presentation.
    With shortcodes, you can drop the data anywhere — into posts, widgets, landing pages, or even page builders —
    and style it in your own way. This makes your site more personal, creative, and unique to you.</p>

    <div style="margin:12px 0;padding:12px;border:1px solid #fde68a;background:#fffbeb;border-radius:6px;color:#92400e">
      <strong>Disclaimer:</strong> Everything this plugin provides is for informational purposes only.
      It’s not financial advice. Please do your own research and trade or invest responsibly.
    </div>

    <p>This plugin will always be free to use, because I believe in open access to useful tools.
    But if you find it valuable and want to support its ongoing development, you can
    <em>buy me a coffee</em> ☕. Every bit of support helps me cover costs, improve stability,
    and add new features in the future.</p>

    <p>Your coffee keeps the code alive, and your trust keeps me motivated ❤️
    Thank you for being part of this journey, and for letting Satia BTC Metrics live on your WordPress site.</p>

    <p>With gratitude,<br>– <strong>Satia</strong></p>

    <div style="text-align:center;margin-top:16px">
      <a href="<?php echo esc_url(SBM_DONATE_URL); ?>" target="_blank" class="button button-primary" style="min-width:200px">
        ☕ Buy me a Coffee
      </a>
    </div>
  </div>
<?php }

/* -------------------------------------------------------------------------
   Footer block renderer
   ------------------------------------------------------------------------- */
function sbm_render_admin_footer_block(){ ?>
  <div style="margin-top:24px;text-align:center;">
    <p style="color:#666;font-size:13px;">
      Made with ❤️ by <strong>Satia</strong> • Powered by CoinGecko, Binance &amp; Deribit.<br>
      This plugin is free to use, but your coffee keeps it alive ☕
    </p>
    <p style="margin-top:8px;">
      <a href="<?php echo esc_url(SBM_DONATE_URL); ?>" target="_blank" class="button button-primary" style="min-width:180px">
        ☕ Buy me a Coffee
      </a>
    </p>
  </div>
<?php }

/* -------------------------------------------------------------------------
   Clear runtime caches (manual)
   ------------------------------------------------------------------------- */
function sbm_clear_runtime_caches(){
  // Key transients fixed-name
  $keys = [
  'sbm_debug_log','sbm_time_drift','sbm_time_drift_logged_at','sbm_time_drift_last_val',
  'sbm_cg_backoff_until','sbm_last_updated','sbm_price_is_stale', // add stale flag
  'sbm_last_source_price','sbm_last_source_chart','sbm_last_source_daypx','sbm_last_source_iv',
  'sbm_price_btc_usd','sbm_implvol_btc'
];
  foreach ($keys as $k) delete_transient($k);

  // Wildcards (series & daypx)
  global $wpdb;
  if (isset($wpdb->options)) {
    $like_keys = [
      '_transient_sbm_chart_btc_usd_%',
      '_transient_timeout_sbm_chart_btc_usd_%',
      '_transient_sbm_daypx_first_%',
      '_transient_timeout_sbm_daypx_first_%',
      '_transient_sbm_daypx_last_%',
      '_transient_timeout_sbm_daypx_last_%',
    ];
    foreach ($like_keys as $lk){
      $wpdb->query( $wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $lk) );
    }
    // Also clear provider backoff & fail-count wildcards
$like_keys2 = [
  '_transient_sbm_backoff_until_%',
  '_transient_timeout_sbm_backoff_until_%',
  '_transient_sbm_fail_count_%',
  '_transient_timeout_sbm_fail_count_%',
];
foreach ($like_keys2 as $lk){
  $wpdb->query( $wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $lk) );
}
  }
}

/* -------------------------------------------------------------------------
   Deactivation and Uninstall cleanup
   ------------------------------------------------------------------------- */

// Clear caches on plugin deactivation
function sbm_deactivate_cleanup(){
  // Stop the plugin cron event
  wp_clear_scheduled_hook('sbm_pre_warm');

  if (function_exists('sbm_clear_runtime_caches')) {
    sbm_clear_runtime_caches();
  }
}
register_deactivation_hook(__FILE__, 'sbm_deactivate_cleanup');

// Remove all options & transients on uninstall
function sbm_uninstall_cleanup(){

  // Ensure the plugin’s cron event is also cleared on uninstall
  if (function_exists('wp_clear_scheduled_hook')) {
    wp_clear_scheduled_hook('sbm_pre_warm');
  }

  $opts = array_keys(sbm_defaults());
  foreach ($opts as $k) {
    delete_option($k);
  }

  $transients = [
  'sbm_debug_log','sbm_time_drift','sbm_time_drift_logged_at','sbm_time_drift_last_val',
  'sbm_cg_backoff_until','sbm_last_updated','sbm_price_is_stale', // add
  'sbm_last_source_price','sbm_last_source_chart','sbm_last_source_daypx','sbm_last_source_iv',
  'sbm_price_btc_usd','sbm_implvol_btc'
];
  foreach ($transients as $t){
    delete_transient($t);
  }

  global $wpdb;
  if (isset($wpdb->options)) {
    $like_keys = [
      '_transient_sbm_chart_btc_usd_%',
      '_transient_timeout_sbm_chart_btc_usd_%',
      '_transient_sbm_daypx_first_%',
      '_transient_timeout_sbm_daypx_first_%',
      '_transient_sbm_daypx_last_%',
      '_transient_timeout_sbm_daypx_last_%',
      '_transient_sbm_backoff_until_%',
      '_transient_timeout_sbm_backoff_until_%',
      '_transient_sbm_fail_count_%',
      '_transient_timeout_sbm_fail_count_%',
    ];
    foreach ($like_keys as $lk){
      $wpdb->query( $wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $lk) );
    }
  }
}
register_uninstall_hook(__FILE__, 'sbm_uninstall_cleanup');
