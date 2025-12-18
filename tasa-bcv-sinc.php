<?php
/**
 * Plugin Name: Tasa BCV Sinc.
 * Description: Sincroniza la tasa oficial BCV USD→VES (y opcional EUR→VES) dentro de una ventana horaria. Sólo persiste si cambia por encima de un delta mínimo. Empuja a FOX/WOOCS y expone REST y prueba visual.
 * Version:     1.1.8
 * Author:      ClubSamsVE – DevOps
 * License:     GPLv2 or later
 */

if (!defined('ABSPATH')) exit;

final class TBCS_Plugin {
    const OPT_KEY     = 'tbcs_options';
    const LIVE_CACHE  = 'tbcs_live_cache_';    // +USD/EUR (5 min)
    const FOX_T_USD   = 'fox_rate_USD_VES';
    const FOX_T_EUR   = 'fox_rate_EUR_VES';
    const LOG_FILE    = 'tbcs.log';
    const CRON_HOOK   = 'tbcs_tick_5min';

    static function boot() {
        add_action('plugins_loaded', [__CLASS__,'maybe_init_logdir'], 1);
        add_action('init',          [__CLASS__,'register_rest']);
        add_action('admin_menu',    [__CLASS__,'admin_menu']);
        add_action('admin_init',    [__CLASS__,'register_settings']);

        add_filter('cron_schedules', [__CLASS__,'schedules']);
        add_action(self::CRON_HOOK,  [__CLASS__,'tick']);
        register_activation_hook(__FILE__,  [__CLASS__,'on_activate']);
        register_deactivation_hook(__FILE__,[__CLASS__,'on_deactivate']);

        add_action('admin_post_tbcs_update_now',  [__CLASS__,'handle_update_now']);
        add_action('admin_post_tbcs_force_manual',[__CLASS__,'handle_force_manual']);
        add_action('admin_post_tbcs_test',        [__CLASS__,'handle_test']);
    }

    /** ====== Opciones ====== */
    static function defaults(){
        $tz = wp_timezone_string();
        if (!$tz || $tz === 'UTC') $tz = 'America/Caracas';
        return [
            'enabled_usd'   => 1,
            'enabled_eur'   => 0,
            'window_start'  => '08:00',
            'window_end'    => '10:00',
            'timezone'      => $tz,
            'push_fox'      => 1,
            'fallback_usd'  => '',
            'fallback_eur'  => '',
            'min_delta'     => '0.01', // no persistir si el cambio es menor
            // guardadas del día:
            'rate_usd'      => '',
            'rate_eur'      => '',
            'rate_usd_time' => 0,
            'rate_eur_time' => 0,
            'rate_src_usd'  => 'bcv',
            'rate_src_eur'  => 'bcv',
        ];
    }
    static function get_opts(){
        return wp_parse_args(get_option(self::OPT_KEY, []), self::defaults());
    }
    static function update_opts($new){
        $opts = self::get_opts();
        $opts = array_merge($opts, $new);
        update_option(self::OPT_KEY, $opts, false);
        return $opts;
    }

    /** ====== Log y util ====== */
    static function log_dir(){ return WP_CONTENT_DIR . '/logs'; }
    static function maybe_init_logdir(){
        $dir = self::log_dir();
        if (!is_dir($dir)) { wp_mkdir_p($dir); @chmod($dir, 0755); }
    }
    static function log($msg){
        $file = trailingslashit(self::log_dir()) . self::LOG_FILE;
        @file_put_contents($file, '['.date_i18n('c').'] '.$msg.PHP_EOL, FILE_APPEND);
    }
    static function log_entries($limit=200, $filterDay=null){
        $file = trailingslashit(self::log_dir()) . self::LOG_FILE;
        if (!file_exists($file)) return ['entries'=>[], 'days'=>[], 'has_more'=>false];
        $raw = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!$raw) return ['entries'=>[], 'days'=>[], 'has_more'=>false];

        // mirar más líneas para poblar días disponibles
        $slice = array_slice($raw, -max($limit*4, 800));
        $days  = [];
        $entries = [];
        $has_more = false;

        foreach (array_reverse($slice) as $line) { // recientes primero
            if (!preg_match('/\[(.*?)\]\s*(.*)/', $line, $m)) continue;
            $ts  = $m[1];
            $msg = $m[2];
            $day = substr($ts, 0, 10);
            $days[$day] = true;
            if ($filterDay && $day !== $filterDay) continue;
            $entries[] = ['ts'=>$ts, 'msg'=>$msg, 'day'=>$day, 'kind'=>self::log_kind($msg)];
            if (count($entries) >= $limit) {
                $has_more = true;
                break;
            }
        }
        krsort($days);
        return ['entries'=>$entries, 'days'=>array_keys($days), 'has_more'=>$has_more];
    }
    private static function log_kind($msg){
        $m = strtoupper($msg);
        if (strpos($m, 'SYNC') !== false) return 'SYNC';
        if (strpos($m, 'NOCHANGE') !== false) return 'NOCHANGE';
        if (strpos($m, 'FALLBACK') !== false) return 'FALLBACK';
        if (strpos($m, 'ERROR') !== false) return 'ERROR';
        if (strpos($m, 'HTTP') !== false || strpos($m, 'STATUS') !== false) return 'HTTP';
        if (strpos($m, 'WOOCS') !== false) return 'WOOCS';
        return 'INFO';
    }
    static function get_saved_rate($symbol){
        $o = self::get_opts();
        return (float)( $symbol==='EUR' ? ($o['rate_eur'] ?: 0) : ($o['rate_usd'] ?: 0) );
    }
    private static function woocs_get_currencies(){
        if (class_exists('WOOCS')) {
            global $WOOCS;
            if (is_object($WOOCS) && method_exists($WOOCS, 'get_currencies')) {
                return $WOOCS->get_currencies();
            }
        }
        $opt = get_option('woocs');
        return is_array($opt) ? $opt : [];
    }
    private static function woocs_find_bolivar_code(){
        $currs = self::woocs_get_currencies();
        foreach (['VES','VEF'] as $code) {
            if (isset($currs[$code])) return $code;
        }
        foreach ($currs as $code => $meta) {
            $name = strtoupper($meta['name'] ?? $code);
            if (strpos($name, 'VEF') !== false || strpos($name, 'VES') !== false || strpos($name, 'BOLIVAR') !== false) {
                return $code;
            }
        }
        return null;
    }
    private static function woocs_update_rate($bolivarCode, $rate){
        $currs = self::woocs_get_currencies();
        if (!$bolivarCode || !isset($currs[$bolivarCode])) return false;

        $currs[$bolivarCode]['rate'] = (float)$rate;

        if (class_exists('WOOCS')) {
            global $WOOCS;
            if (is_object($WOOCS) && method_exists($WOOCS, 'set_currencies')) {
                $WOOCS->set_currencies($currs);
            } else {
                update_option('woocs', $currs, false);
            }
        } else {
            update_option('woocs', $currs, false);
        }
        return true;
    }
    private static function woocs_update_currency_rate($code, $rate){
        $currs = self::woocs_get_currencies();
        if (!$code || !isset($currs[$code])) return false;
        $currs[$code]['rate'] = (float)$rate;
        if (class_exists('WOOCS')) {
            global $WOOCS;
            if (is_object($WOOCS) && method_exists($WOOCS, 'set_currencies')) {
                $WOOCS->set_currencies($currs);
            } else {
                update_option('woocs', $currs, false);
            }
        } else {
            update_option('woocs', $currs, false);
        }
        return true;
    }
    private static function woocs_read_rate($bolivarCode){
        $currs = self::woocs_get_currencies();
        if ($bolivarCode && isset($currs[$bolivarCode]) && isset($currs[$bolivarCode]['rate'])) {
            return (float)$currs[$bolivarCode]['rate'];
        }
        return null;
    }
    private static function woocs_read_currency_rate($code){
        $currs = self::woocs_get_currencies();
        if ($code && isset($currs[$code]) && isset($currs[$code]['rate'])) {
            return (float)$currs[$code]['rate'];
        }
        return null;
    }
    private static function round_rate($rate){
        return round((float)$rate, 4);
    }
    static function get_fox_rate($symbol){
        if ($symbol === 'USD') {
            $bolivar = self::woocs_find_bolivar_code();
            $woocs = self::woocs_read_rate($bolivar);
            if (!is_null($woocs)) return $woocs;
        } elseif ($symbol === 'EUR') {
            $eur = self::woocs_read_currency_rate('EUR');
            if (!is_null($eur)) return $eur;
        }

        $t = ($symbol==='EUR') ? get_transient(self::FOX_T_EUR) : get_transient(self::FOX_T_USD);
        return (is_array($t) && isset($t['rate'])) ? (float)$t['rate'] : null;
    }

    /** ====== REST ====== */
    static function register_rest(){
        register_rest_route('tbcs/v1','/rates',[
            'methods'  => 'GET',
            'callback' => function(){
                $o = self::get_opts();
                return [
                    'usd' => ['rate'=>$o['rate_usd'], 'updated'=>$o['rate_usd_time'], 'source'=>$o['rate_src_usd']],
                    'eur' => ['rate'=>$o['rate_eur'], 'updated'=>$o['rate_eur_time'], 'source'=>$o['rate_src_eur']],
                ];
            },
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('tbcs/v1','/live',[
            'methods'=>'GET',
            'callback'=>function($req){
                if (!current_user_can('manage_options')) return new WP_Error('forbidden','Solo administradores', ['status'=>403]);
                $symbol = strtoupper(sanitize_text_field($req->get_param('symbol') ?: 'USD'));
                if (!in_array($symbol, ['USD','EUR'], true)) return new WP_Error('bad_symbol','Use USD o EUR', ['status'=>400]);
                $v = self::get_live_cached($symbol);
                if (is_wp_error($v)) return $v;
                return ['symbol'=>$symbol, 'rate'=>$v['rate'], 'cached'=>$v['cached']];
            },
            'permission_callback' => '__return_true',
        ]);

        // Test: live vs saved vs fox (solo admin)
        register_rest_route('tbcs/v1','/test',[
            'methods'=>'GET',
            'callback'=>function($req){
                if (!current_user_can('manage_options')) return new WP_Error('forbidden','Solo administradores', ['status'=>403]);
                $symbol = strtoupper(sanitize_text_field($req->get_param('symbol') ?: 'USD'));
                if (!in_array($symbol, ['USD','EUR'], true)) return new WP_Error('bad_symbol','Use USD o EUR', ['status'=>400]);
                $live  = self::get_live_cached($symbol);
                if (is_wp_error($live)) return $live;
                $saved = self::get_saved_rate($symbol);
                $fox   = self::get_fox_rate($symbol);
                return [
                    'symbol' => $symbol,
                    'live'   => $live['rate'],
                    'saved'  => (float)$saved,
                    'fox'    => $fox,
                    'delta_live_saved' => is_numeric($saved) ? (float)$live['rate'] - (float)$saved : null,
                    'delta_saved_fox'  => (is_null($fox) ? null : ( (float)$saved - (float)$fox ) ),
                ];
            },
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('tbcs/v1','/status',[
            'methods'  => 'GET',
            'callback' => function(){
                if (!current_user_can('manage_options')) return new WP_Error('forbidden','Solo administradores', ['status'=>403]);
                $o    = self::get_opts();
                $tz   = $o['timezone'];
                $nowT = self::now_in_tz($tz);
                $inW  = self::in_window($nowT, $o['window_start'], $o['window_end']);
                $next = wp_next_scheduled(self::CRON_HOOK);

                return [
                    'server_time_utc'   => gmdate('c'),
                    'server_time_local' => date('c'),
                    'wp_timezone'       => wp_timezone_string(),
                    'plugin_timezone'   => $tz,
                    'window_start'      => $o['window_start'],
                    'window_end'        => $o['window_end'],
                    'in_window'         => (bool) $inW,
                    'last_tick'         => (int) get_option('tbcs_last_tick', 0),
                    'next_scheduled'    => [
                        'epoch' => $next ?: 0,
                        'iso'   => $next ? wp_date('c', $next) : null,
                    ],
                ];
            },
            'permission_callback' => '__return_true',
        ]);
    }

    /** ====== Fetch API con cache 5 min para UI ====== */
    static function get_live_cached($symbol){
        $tkey = self::LIVE_CACHE . $symbol;
        $hit  = get_transient($tkey);
        if ($hit && isset($hit['rate'])) {
            return ['rate'=>(float)$hit['rate'],'cached'=>true];
        }
        $rate = self::fetch_bcv($symbol);
        if (is_wp_error($rate)) return $rate;
        set_transient($tkey, ['rate'=>$rate], 5*MINUTE_IN_SECONDS);
        return ['rate'=>$rate,'cached'=>false];
    }

    /** ====== HTTP a DolarAPI / fallback BCV HTML ====== */
    static function fetch_bcv($symbol='USD'){
        $symbol = strtoupper($symbol);
        if ($symbol !== 'USD' && $symbol !== 'EUR') {
            return new WP_Error('bad_symbol','Use USD o EUR');
        }

        // EUR no tiene soporte en DolarAPI; vamos directo a HTML BCV.
        if ($symbol === 'EUR') {
            $html = self::fetch_bcv_from_bcv_html($symbol);
            if (is_wp_error($html)) self::log("BCV HTML error $symbol: ".$html->get_error_message());
            return $html;
        }

        // USD: 1) API, 2) Fallback HTML BCV.
        $api = self::fetch_bcv_dolarapi($symbol);
        if (!is_wp_error($api) && $api > 0) {
            return $api;
        } else {
            self::log("DolarAPI $symbol falló, usando fallback HTML BCV: ".(is_wp_error($api)?$api->get_error_message():'valor vacío'));
        }

        $html = self::fetch_bcv_from_bcv_html($symbol);
        if (is_wp_error($html)) {
            self::log("BCV HTML error $symbol: ".$html->get_error_message());
        }
        return $html;
    }

    private static function fetch_bcv_dolarapi($symbol){
        $base    = 'https://ve.dolarapi.com/v1';
        $endpoint= ($symbol === 'EUR') ? "$base/euros/oficial" : "$base/dolares/oficial";
        $res = wp_remote_get($endpoint, [
            'timeout' => 12,
            'headers' => ['User-Agent'=>'tbcs/1.1'],
        ]);
        if (is_wp_error($res)) {
            self::log("HTTP error $symbol: ".$res->get_error_message());
            return $res;
        }
        $code = wp_remote_retrieve_response_code($res);
        $body = wp_remote_retrieve_body($res);
        if ($code !== 200) {
            self::log("Bad status $code $symbol body: ".substr($body,0,200));
            return new WP_Error('bad_status',"Status $code");
        }
        $data = json_decode($body, true);
        if (!isset($data['promedio'])) {
            self::log("JSON inesperado $symbol: ".$body);
            return new WP_Error('bad_json','JSON inesperado');
        }
        $val = self::round_rate($data['promedio']); // VES por 1 USD/EUR
        if ($val <= 0) {
            return new WP_Error('bad_value','Promedio vacío');
        }
        return $val;
    }

    private static function fetch_bcv_from_bcv_html($symbol){
        $symbol = strtoupper($symbol);
        $rates = self::fetch_bcv_from_bcv_html_batch([$symbol]);
        if (is_wp_error($rates)) return $rates;
        if (!isset($rates[$symbol])) return new WP_Error('parse_fail', "No se pudo obtener tasa BCV ($symbol)");
        return $rates[$symbol];
    }

    private static function fetch_bcv_from_bcv_html_batch($symbols){
        $symbols = array_values(array_unique(array_map('strtoupper', (array)$symbols)));
        if (empty($symbols)) return new WP_Error('bad_symbol', 'Sin símbolos');
        foreach ($symbols as $s) {
            if ($s !== 'USD' && $s !== 'EUR') return new WP_Error('bad_symbol', 'Use USD o EUR');
        }

        // Memo en-request (evita múltiples descargas en el mismo tick/página).
        static $memo = [];
        $memo_key = implode('|', $symbols);
        if (isset($memo[$memo_key])) return $memo[$memo_key];

        $candidates = [
            ['url'=>'https://www.bcv.org.ve/', 'sslverify'=>true],
            // fallback si el servidor no tiene CA actualizada
            ['url'=>'https://www.bcv.org.ve/', 'sslverify'=>false],
            // último recurso: http plano
            ['url'=>'http://www.bcv.org.ve/', 'sslverify'=>false],
        ];
        $errors = [];

        foreach ($candidates as $c) {
            $res = wp_remote_get($c['url'], [
                'timeout'   => 12,
                'headers'   => ['User-Agent'=>'tbcs/1.1.8 (bcv html)'],
                'sslverify' => $c['sslverify'],
            ]);
            if (is_wp_error($res)) {
                $errors[] = $c['url'].' => '.$res->get_error_message();
                continue;
            }
            $code = wp_remote_retrieve_response_code($res);
            $body = wp_remote_retrieve_body($res);
            if ($code !== 200 || !$body) {
                $errors[] = $c['url']." => Status $code";
                continue;
            }

            $rates = [];
            $ok = true;

            foreach ($symbols as $symbol) {
                $pattern = ($symbol === 'EUR')
                    ? '#<div id="euro"[^>]*>.*?<strong>\s*([0-9\.,]+)\s*</strong>#si'
                    : '#<div id="dolar"[^>]*>.*?<strong>\s*([0-9\.,]+)\s*</strong>#si';

                if (!preg_match($pattern, $body, $m)) {
                    $errors[] = $c['url']." [$symbol] => no se encontró tasa";
                    $ok = false;
                    break;
                }

                $rate = self::normalize_latam_number($m[1]);
                if ($rate <= 0) {
                    $errors[] = $c['url']." [$symbol] => tasa inválida";
                    $ok = false;
                    break;
                }
                $rates[$symbol] = $rate;
            }

            if ($ok) {
                $memo[$memo_key] = $rates;
                return $memo[$memo_key];
            }
        }

        $memo[$memo_key] = new WP_Error('parse_fail','No se pudo obtener tasa BCV: '.implode(' | ', $errors));
        return $memo[$memo_key];
    }

    private static function normalize_latam_number($str){
        $clean = preg_replace('/[^0-9\.,]/', '', (string)$str);
        if ($clean === '') return 0;
        if (strpos($clean, ',') !== false) {
            $clean = str_replace('.', '', $clean); // quitar separadores de miles
            $clean = str_replace(',', '.', $clean); // decimal a punto
        }
        return self::round_rate($clean);
    }

    /** ====== Empuje a FOX/WOOCS (transient estilo FOX) ====== */
    static function push_to_fox($symbol, $rate){
        $payload = [
            'mode'    => 'fox',
            'rate'    => self::round_rate($rate),
            'from'    => $symbol,
            'to'      => 'VES',
            'ttl'     => 0,
            'updated' => time(),
            'source'  => 'bcv',
        ];
        $key = ($symbol === 'EUR') ? self::FOX_T_EUR : self::FOX_T_USD;
        set_transient($key, $payload, DAY_IN_SECONDS);

        if ($symbol === 'USD') {
            $bolivar = self::woocs_find_bolivar_code();
            if ($bolivar) {
                $ok = self::woocs_update_rate($bolivar, $payload['rate']);
                self::log('WOOCS push '.$bolivar.'='.$payload['rate'].' ok='.($ok ? '1' : '0'));
            } else {
                self::log('WOOCS push: no se encontró código VES/VEF en la configuración');
            }
        } elseif ($symbol === 'EUR') {
            $ok = self::woocs_update_currency_rate('EUR', $payload['rate']);
            self::log('WOOCS push EUR='.$payload['rate'].' ok='.($ok ? '1' : '0'));
        }

        do_action('tbcs_pushed_rate', $symbol, $payload);
        return $payload;
    }

    /** ====== Persistencia ====== */
    static function save_daily($symbol, $rate, $source='bcv'){
        $symbol = strtoupper($symbol);
        $now    = time();
        $opt    = [];
        if ($symbol === 'EUR') {
            $opt['rate_eur']      = (string) self::round_rate($rate);
            $opt['rate_eur_time'] = $now;
            $opt['rate_src_eur']  = $source;
        } else {
            $opt['rate_usd']      = (string) self::round_rate($rate);
            $opt['rate_usd_time'] = $now;
            $opt['rate_src_usd']  = $source;
        }
        self::update_opts($opt);
    }

    /** ====== Ventana y tick ====== */
    static function schedules($s){
        if (!isset($s['tbcs_5min'])) $s['tbcs_5min'] = ['interval'=>5*60, 'display'=>__('Cada 5 minutos','tbcs')];
        return $s;
    }
    static function on_activate(){
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time()+60, 'tbcs_5min', self::CRON_HOOK);
        }
    }
    static function on_deactivate(){
        $ts = wp_next_scheduled(self::CRON_HOOK);
        if ($ts) wp_unschedule_event($ts, self::CRON_HOOK);
    }
    static function now_in_tz($tz){
        try { $tzobj = new DateTimeZone($tz); } catch (\Throwable $e) { $tzobj = wp_timezone(); }
        return new DateTime('now', $tzobj);
    }
    static function in_window(DateTime $now, $start='08:00', $end='10:00'){
        [$sh,$sm] = array_map('intval', explode(':',$start));
        [$eh,$em] = array_map('intval', explode(':',$end));
        $s = clone $now; $s->setTime($sh,$sm,0);
        $e = clone $now; $e->setTime($eh,$em,0);
        return ($now >= $s && $now <= $e);
    }

    static function tick(){
        $o  = self::get_opts();
        $now = self::now_in_tz($o['timezone']);
        if (!self::in_window($now, $o['window_start'], $o['window_end'])) return;

        $min_delta = (float)$o['min_delta'];
        if (!empty($o['enabled_usd'])) self::sync_if_changed('USD', $min_delta);
        if (!empty($o['enabled_eur'])) self::sync_if_changed('EUR', $min_delta);
        update_option('tbcs_last_tick', time(), false);
    }

    /** Solo persiste si cambia por encima del delta */
    static function sync_if_changed($symbol, $min_delta){
        $o = self::get_opts();
        $live = self::fetch_bcv($symbol);
        if (is_wp_error($live) || !$live) {
            $fb = ($symbol==='EUR') ? (float)$o['fallback_eur'] : (float)$o['fallback_usd'];
            if ($fb > 0) {
                self::log("FALLBACK $symbol usando tasa manual $fb (API falló)");
                $live = $fb;
                $src  = 'manual';
            } else {
                self::log("ERROR $symbol sin fallback: ".(is_wp_error($live)?$live->get_error_message():'valor vacío'));
                return false;
            }
        } else {
            $src = 'bcv';
        }

        return self::sync_if_changed_with_live($symbol, (float)$live, $src, $min_delta);
    }

    private static function sync_if_changed_with_live($symbol, $live, $src, $min_delta){
        $o = self::get_opts();
        $saved = self::get_saved_rate($symbol);
        $delta = abs( (float)$live - (float)$saved );
        if ($saved > 0 && $delta < $min_delta) {
            self::log("NOCHANGE $symbol live={$live} saved={$saved} delta={$delta} < {$min_delta}");
            return true; // sin escribir
        }

        if (!empty($o['push_fox'])) self::push_to_fox($symbol, $live);
        self::save_daily($symbol, $live, $src);
        self::log("SYNC $symbol={$live} src={$src}");
        return true;
    }

    /** ====== Admin ====== */
    static function admin_menu(){
        add_options_page('Tasa BCV Sinc.','Tasa BCV Sinc.','manage_options','tbcs-settings',[__CLASS__,'render_settings']);
    }
    static function register_settings(){
        register_setting('tbcs_group', self::OPT_KEY, [
            'type'              => 'array',
            'sanitize_callback' => [__CLASS__,'sanitize_opts'],
            'default'           => self::defaults(),
            'show_in_rest'      => false,
        ]);
    }
    static function sanitize_opts($in){
        $d = self::defaults();
        $g = get_option(self::OPT_KEY, []);
        $out = [
            'enabled_usd'   => empty($in['enabled_usd']) ? 0 : 1,
            'enabled_eur'   => empty($in['enabled_eur']) ? 0 : 1,
            'window_start'  => preg_match('/^\d{2}:\d{2}$/', $in['window_start'] ?? '') ? $in['window_start'] : $d['window_start'],
            'window_end'    => preg_match('/^\d{2}:\d{2}$/', $in['window_end'] ?? '') ? $in['window_end']   : $d['window_end'],
            'timezone'      => sanitize_text_field($in['timezone'] ?? $d['timezone']),
            'push_fox'      => empty($in['push_fox']) ? 0 : 1,
            'fallback_usd'  => is_numeric($in['fallback_usd'] ?? '') ? (string)$in['fallback_usd'] : '',
            'fallback_eur'  => is_numeric($in['fallback_eur'] ?? '') ? (string)$in['fallback_eur'] : '',
            'min_delta'     => (is_numeric($in['min_delta'] ?? '') && (float)$in['min_delta'] >= 0)
                                ? (string)$in['min_delta']
                                : $d['min_delta'],
            // mantener últimas guardadas
            'rate_usd'      => $g['rate_usd']      ?? '',
            'rate_eur'      => $g['rate_eur']      ?? '',
            'rate_usd_time' => $g['rate_usd_time'] ?? 0,
            'rate_eur_time' => $g['rate_eur_time'] ?? 0,
            'rate_src_usd'  => $g['rate_src_usd']  ?? 'bcv',
            'rate_src_eur'  => $g['rate_src_eur']  ?? 'bcv',
        ];
        return $out;
    }

    static function handle_update_now(){
        if (!current_user_can('manage_options')) wp_die('No autorizado');
        check_admin_referer('tbcs_update_now');
        $symbol = strtoupper(sanitize_text_field($_REQUEST['symbol'] ?? 'USD'));
        if (!in_array($symbol,['USD','EUR'],true)) $symbol='USD';
        $o = self::get_opts();
        $min_delta = (float)$o['min_delta'];
        $ok = self::sync_if_changed($symbol, $min_delta);
        $msg = $ok ? "Sincronización $symbol OK" : "Fallo al sincronizar $symbol";
        add_settings_error('tbcs_notices','tbcs_ok',$msg, $ok?'updated':'error');
        wp_redirect(add_query_arg(['page'=>'tbcs-settings'], admin_url('options-general.php')));
        exit;
    }
    static function handle_force_manual(){
        if (!current_user_can('manage_options')) wp_die('No autorizado');
        check_admin_referer('tbcs_force_manual');
        $symbol = strtoupper(sanitize_text_field($_REQUEST['symbol'] ?? 'USD'));
        $rate   = (float)($_REQUEST['manual_rate'] ?? 0);
        if ($rate > 0) {
            if (self::get_opts()['push_fox']) self::push_to_fox($symbol, $rate);
            self::save_daily($symbol, $rate, 'manual');
            self::log("FORCE-MANUAL $symbol={$rate}");
            add_settings_error('tbcs_notices','tbcs_manual',"Forzada tasa $symbol={$rate}", 'updated');
        } else {
            add_settings_error('tbcs_notices','tbcs_manual_err',"Valor manual inválido", 'error');
        }
        wp_redirect(add_query_arg(['page'=>'tbcs-settings'], admin_url('options-general.php')));
        exit;
    }
    static function handle_test(){
        if (!current_user_can('manage_options')) wp_die('No autorizado');
        $symbol = strtoupper(sanitize_text_field($_REQUEST['symbol'] ?? 'USD'));
        if (!in_array($symbol,['USD','EUR'],true)) $symbol='USD';
        $live  = self::get_live_cached($symbol);
        if (is_wp_error($live)) {
            add_settings_error('tbcs_notices','tbcs_test_err',"Test $symbol error: ".$live->get_error_message(),'error');
        } else {
            $saved = self::get_saved_rate($symbol);
            $fox   = self::get_fox_rate($symbol);
            $msg = sprintf('Test %s → live=%s, saved=%s, fox=%s, Δlive-saved=%s, Δsaved-fox=%s',
                $symbol,
                $live['rate'],
                ($saved ?: '—'),
                (is_null($fox)?'—':$fox),
                (is_numeric($saved)? number_format((float)$live['rate']-(float)$saved, 4, '.', '') : '—'),
                (is_null($fox)||!is_numeric($saved)? '—' : number_format((float)$saved-(float)$fox, 4, '.', ''))
            );
            add_settings_error('tbcs_notices','tbcs_test',$msg,'updated');
        }
        wp_redirect(add_query_arg(['page'=>'tbcs-settings'], admin_url('options-general.php')));
        exit;
    }

    static function render_settings(){
        if (!current_user_can('manage_options')) return;
        settings_errors('tbcs_notices');
        $opts = self::get_opts();
        $tz_plugin = $opts['timezone'];
        $nowT = self::now_in_tz($tz_plugin);
        $inW  = self::in_window($nowT, $opts['window_start'], $opts['window_end']);
        $next = wp_next_scheduled(self::CRON_HOOK);
        $last = (int) get_option('tbcs_last_tick', 0);
        $usd_live = self::get_live_cached('USD');
        $eur_live = self::get_live_cached('EUR');
        $today     = wp_date('Y-m-d');
        $yesterday = wp_date('Y-m-d', strtotime('-1 day'));
        $log_quick = sanitize_text_field($_GET['tbcs_log_quick'] ?? 'today');
        $log_day_input  = sanitize_text_field($_GET['tbcs_log_day'] ?? '');

        if ($log_day_input !== '') {
            $log_day = $log_day_input;
            $log_quick = (!in_array($log_day_input, [$today, $yesterday], true)) ? 'custom' : ($log_day_input === $yesterday ? 'yesterday' : 'today');
        } else {
            if ($log_quick === 'yesterday') $log_day = $yesterday;
            elseif ($log_quick === 'all')  $log_day = '';
            else $log_day = $today; // default hoy
        }

        $log_limit = isset($_GET['tbcs_log_limit']) ? max(5, (int)$_GET['tbcs_log_limit']) : 10;
        $log_data = self::log_entries($log_limit, $log_day);
        if ($log_day && !in_array($log_day, $log_data['days'], true)) {
            $log_data['days'][] = $log_day;
        }
        rsort($log_data['days']);
        ?>
        <div class="wrap">
            <h1>Tasa BCV Sinc.</h1>
            <p>El plugin actualiza dentro de la ventana (<strong><?php echo esc_html($opts['window_start'].' - '.$opts['window_end'].' '.$tz_plugin);?></strong>) cada 5 minutos. Sólo persiste si la variación supera <code>min_delta</code>.</p>

            <style>
            .tbcs-badge{display:inline-block;padding:3px 7px;border-radius:6px;font-size:11px;font-weight:600;line-height:1;color:#0c1a2a;background:#e9eef6;border:1px solid #cfd9e6;}
            .tbcs-kind-OFF{color:#444;background:#f3f4f6;border-color:#d0d5dd;}
            .tbcs-kind-SYNC{color:#0b4124;background:#d8f1e3;border-color:#b8e1c8;}
            .tbcs-kind-NOCHANGE{color:#5a5a00;background:#f4f3d6;border-color:#e1de9c;}
            .tbcs-kind-FALLBACK{color:#5d2b00;background:#ffe8d6;border-color:#ffc89e;}
            .tbcs-kind-ERROR{color:#7a0413;background:#ffe3e6;border-color:#f5b6bf;}
            .tbcs-kind-HTTP{color:#0c1f45;background:#e3edff;border-color:#c3d7ff;}
            .tbcs-kind-WOOCS{color:#3a0b58;background:#f2e4ff;border-color:#d6baff;}
            .tbcs-kind-INFO{color:#0c1a2a;background:#e9eef6;border-color:#cfd9e6;}
            .tbcs-log-table td, .tbcs-log-table th {vertical-align:top;}
            </style>

            <?php
              $woocs_currs = self::woocs_get_currencies();
              $has_eur_currency = is_array($woocs_currs) && isset($woocs_currs['EUR']);
              if (empty($opts['enabled_eur']) && $has_eur_currency):
            ?>
              <div class="notice notice-warning" style="padding:10px;">
                <p><strong>Atención:</strong> La moneda <code>EUR</code> existe en WOOCS pero <strong>“Activar EUR→VES”</strong> está desactivado. El cron sólo actualizará EUR si lo habilitas.</p>
              </div>
            <?php endif; ?>

            <div class="notice notice-info" style="padding:10px;">
              <p><strong>Hora del servidor:</strong> <?php echo esc_html(date('Y-m-d H:i:s')); ?> (<?php echo esc_html(date_default_timezone_get()); ?>)</p>
              <p><strong>Unix time:</strong> <?php echo esc_html(time()); ?> &nbsp; <strong>TZ PHP:</strong> <?php echo esc_html(date_default_timezone_get()); ?></p>
              <p><strong>Hora local (plugin):</strong> <?php echo esc_html($nowT->format('Y-m-d H:i:s')); ?> (<?php echo esc_html($tz_plugin); ?>)</p>
              <p><strong>Ventana:</strong> <?php echo esc_html($opts['window_start'].' – '.$opts['window_end']); ?> —
                 <strong>¿en ventana?</strong> <?php echo $inW ? '<span style="color:green;">Sí</span>' : '<span style="color:#a00;">No</span>'; ?></p>
              <p><strong>Último tick:</strong> <?php echo $last ? esc_html(wp_date('Y-m-d H:i:s', $last).' ('.$tz_plugin.')') : '—'; ?> &nbsp;
                 <strong>Próximo WP-Cron:</strong> <?php echo $next ? esc_html(wp_date('Y-m-d H:i:s', $next).' ('.$tz_plugin.')') : '—'; ?></p>
            </div>

            <form method="post" action="options.php">
                <?php settings_fields('tbcs_group'); ?>

                <table class="form-table" role="presentation">
                    <tr><th scope="row">Activar USD→VES</th>
                        <td><label><input type="checkbox" name="<?php echo self::OPT_KEY;?>[enabled_usd]" value="1" <?php checked($opts['enabled_usd']);?>> Habilitado</label></td>
                    </tr>
                    <tr><th scope="row">Activar EUR→VES</th>
                        <td><label><input type="checkbox" name="<?php echo self::OPT_KEY;?>[enabled_eur]" value="1" <?php checked($opts['enabled_eur']);?>> Habilitado</label></td>
                    </tr>
                    <tr><th scope="row">Ventana diaria</th>
                        <td>
                            Desde <input type="time" name="<?php echo self::OPT_KEY;?>[window_start]" value="<?php echo esc_attr($opts['window_start']);?>">
                            hasta <input type="time" name="<?php echo self::OPT_KEY;?>[window_end]"   value="<?php echo esc_attr($opts['window_end']);?>">
                            &nbsp;TZ: <input type="text" name="<?php echo self::OPT_KEY;?>[timezone]" value="<?php echo esc_attr($opts['timezone']);?>" size="20">
                        </td>
                    </tr>
                    <tr><th scope="row">Delta mínimo para persistir</th>
                        <td>
                            <input type="number" step="0.0001" min="0" name="<?php echo self::OPT_KEY;?>[min_delta]" value="<?php echo esc_attr($opts['min_delta']);?>">
                            <p class="description">Si la variación absoluta es menor a este valor, no escribe ni empuja a FOX.</p>
                        </td>
                    </tr>
                    <tr><th scope="row">Integración FOX/WOOCS</th>
                        <td><label><input type="checkbox" name="<?php echo self::OPT_KEY;?>[push_fox]" value="1" <?php checked($opts['push_fox']);?>> Escribir transients de FOX (recomendado)</label></td>
                    </tr>
                    <tr><th scope="row">Fallback manual</th>
                        <td>
                            USD: <input type="number" step="0.0001" min="0" name="<?php echo self::OPT_KEY;?>[fallback_usd]" value="<?php echo esc_attr($opts['fallback_usd']);?>">
                            &nbsp;&nbsp; EUR: <input type="number" step="0.0001" min="0" name="<?php echo self::OPT_KEY;?>[fallback_eur]" value="<?php echo esc_attr($opts['fallback_eur']);?>">
                            <p class="description">Sólo si la API falla.</p>
                        </td>
                    </tr>
                </table>

                <?php submit_button('Guardar cambios'); ?>
            </form>

            <hr>

            <h2>Estado del día</h2>
            <table class="widefat striped" style="max-width:980px;">
                <thead><tr><th>Símbolo</th><th>Tasa guardada</th><th>Actualizado</th><th>Fuente</th><th>Tasa en vivo (BCV)</th><th>Δ live-saved</th><th>FOX actual</th><th>Δ saved-FOX</th><th>Acciones</th></tr></thead>
                <tbody>
                <?php foreach (['USD','EUR'] as $sym):
                    $is_enabled = ($sym==='EUR') ? !empty($opts['enabled_eur']) : !empty($opts['enabled_usd']);
                    $saved  = ($sym==='EUR') ? $opts['rate_eur'] : $opts['rate_usd'];
                    $stime  = ($sym==='EUR') ? $opts['rate_eur_time'] : $opts['rate_usd_time'];
                    $ssrc   = ($sym==='EUR') ? $opts['rate_src_eur'] : $opts['rate_src_usd'];
                    $ssrc_display = ($saved ? ($ssrc ?: '—') : '—');
                    $live   = ($sym==='EUR') ? $eur_live : $usd_live;
                    $fox    = self::get_fox_rate($sym);
                    $dl     = (is_wp_error($live) || !$saved) ? '—' : number_format(((float)$live['rate']-(float)$saved),4,'.','');
                    $dsf    = (is_null($fox) || !$saved)      ? '—' : number_format(((float)$saved-(float)$fox),4,'.','');
                ?>
                  <tr>
                    <td>
                      <strong><?php echo $sym;?></strong>
                      <?php if (!$is_enabled): ?>
                        &nbsp;<span class="tbcs-badge tbcs-kind-OFF">OFF</span>
                      <?php endif; ?>
                    </td>
                    <td><?php echo esc_html($saved ?: '—');?></td>
                    <td><?php echo $stime ? esc_html( wp_date('Y-m-d H:i',$stime)." ($tz_plugin)" ) : '—';?></td>
                    <td><?php echo esc_html($ssrc_display);?></td>
                    <td><?php
                      if (is_wp_error($live)) echo '<span style="color:#a00;">ERR '.esc_html($live->get_error_message()).'</span>';
                      else echo esc_html(number_format((float)$live['rate'], 4, '.', '')).($live['cached']?' (cache 5m)':'');
                    ?></td>
                    <td><?php echo $dl;?></td>
                    <td><?php echo is_null($fox)?'—':esc_html($fox);?></td>
                    <td><?php echo $dsf;?></td>
                    <td>
                      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>" style="display:inline-block;">
                        <?php wp_nonce_field('tbcs_update_now'); ?>
                        <input type="hidden" name="action" value="tbcs_update_now">
                        <input type="hidden" name="symbol" value="<?php echo $sym;?>">
                        <button class="button button-primary">Actualizar ahora</button>
                      </form>
                      &nbsp;
                      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>" style="display:inline-block;">
                        <?php wp_nonce_field('tbcs_force_manual'); ?>
                        <input type="hidden" name="action" value="tbcs_force_manual">
                        <input type="hidden" name="symbol" value="<?php echo $sym;?>">
                        <input type="number" step="0.0001" min="0" name="manual_rate" placeholder="Tasa manual" style="width:120px;">
                        <button class="button">Forzar manual</button>
                      </form>
                      &nbsp;
                      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>" style="display:inline-block;">
                        <?php wp_nonce_field('tbcs_update_now'); ?>
                        <input type="hidden" name="action" value="tbcs_test">
                        <input type="hidden" name="symbol" value="<?php echo $sym;?>">
                        <button class="button">Probar (<?php echo $sym;?>)</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach;?>
                </tbody>
            </table>
            <p style="margin-top:8px;">Log: <code><?php echo esc_html( trailingslashit(self::log_dir()).self::LOG_FILE ); ?></code></p>

            <hr>
            <h2 style="margin-top:24px;">Log diario</h2>
            <form method="get" style="margin-bottom:12px; display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
              <input type="hidden" name="page" value="tbcs-settings">
              <label for="tbcs_log_day" style="margin:0;">Día:</label>
              <input type="date" name="tbcs_log_day" id="tbcs_log_day" value="<?php echo esc_attr($log_day ?: $today);?>">
              <select name="tbcs_log_quick" onchange="if(this.value==='all'){document.getElementById('tbcs_log_day').value='';}else if(this.value==='today'){document.getElementById('tbcs_log_day').value='<?php echo esc_attr($today);?>';}else if(this.value==='yesterday'){document.getElementById('tbcs_log_day').value='<?php echo esc_attr($yesterday);?>';}" style="min-width:140px;">
                <option value="today" <?php selected($log_quick,'today');?>>Hoy</option>
                <option value="yesterday" <?php selected($log_quick,'yesterday');?>>Ayer</option>
                <option value="all" <?php selected($log_quick,'all');?>>(todos)</option>
                <option value="custom" <?php selected($log_quick,'custom');?>>Personalizado</option>
              </select>
              <label for="tbcs_log_limit" style="margin:0;">Máx. items:</label>
              <input type="number" name="tbcs_log_limit" id="tbcs_log_limit" value="<?php echo esc_attr($log_limit);?>" min="5" max="300" style="width:90px;">
              <button class="button">Ver</button>
            </form>
            <table class="widefat striped tbcs-log-table" style="max-width:980px;">
              <thead>
                <tr>
                  <th style="width:180px;">Fecha</th>
                  <th style="width:90px;">Tipo</th>
                  <th>Mensaje</th>
                </tr>
              </thead>
              <tbody>
              <?php if (empty($log_data['entries'])): ?>
                <tr><td colspan="3">Sin entradas.</td></tr>
              <?php else:
                foreach ($log_data['entries'] as $e):
                  $ts_h = esc_html( wp_date('Y-m-d H:i:s', strtotime($e['ts'])) );
                  $msg  = esc_html($e['msg']);
                  $kind = esc_html($e['kind']);
                  $badge_class = 'tbcs-kind-'.$kind;
              ?>
                <tr>
                  <td><?php echo $ts_h;?></td>
                  <td><span class="tbcs-badge <?php echo $badge_class;?>"><?php echo $kind;?></span></td>
                  <td><?php echo $msg;?></td>
                </tr>
              <?php endforeach; endif;?>
              </tbody>
            </table>
            <?php if ($log_data['has_more']): 
              $next_limit = min($log_limit + 10, 500);
              $query = [
                'page' => 'tbcs-settings',
                'tbcs_log_day' => $log_day,
                'tbcs_log_quick' => $log_quick,
                'tbcs_log_limit' => $next_limit,
              ];
              $more_url = add_query_arg($query, admin_url('options-general.php'));
            ?>
              <p><a class="button" href="<?php echo esc_url($more_url);?>">Mostrar más (+10)</a></p>
            <?php endif;?>
        </div>
        <?php
    }
}

TBCS_Plugin::boot();
