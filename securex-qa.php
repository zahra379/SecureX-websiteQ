<?php
/*
Plugin Name: Secure X Q&A
Description: صفحة سؤال وجواب مستقلة على /qa
Version: 1.0
*/
if (!defined('ABSPATH')) exit;

add_action('init', function () {
    register_post_type('sxqa', array(
        'labels' => array('name' => 'سؤال وجواب', 'menu_name' => 'سؤال وجواب'),
        'public' => false,
        'show_ui' => true,
        'menu_icon' => 'dashicons-format-chat',
        'supports' => array('title'),
    ));
});

add_filter('manage_sxqa_posts_columns', function ($c) { $c['sxtype'] = 'النوع'; return $c; });
add_action('manage_sxqa_posts_custom_column', function ($col, $id) {
    if ($col !== 'sxtype') return;
    $p = wp_get_post_parent_id($id);
    echo $p ? esc_html('رد على: ' . get_post_field('post_title', $p)) : 'سؤال';
}, 10, 2);

add_action('template_redirect', function () {
    $path = trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
    $base = trim((string) parse_url(home_url('/'), PHP_URL_PATH), '/');
    if ($path !== ltrim($base . '/qa', '/')) return;
    status_header(200);
    header('Content-Type: text/html; charset=utf-8');
    $api = '<script>window.SXQA=' . wp_json_encode(rest_url('sxqa/v1/items')) . ';</script></head>';
    echo str_replace('</head>', $api, file_get_contents(__DIR__ . '/page.html'));
    exit;
});

function sxqa_rows() {
    $posts = get_posts(array('post_type' => 'sxqa', 'post_status' => 'publish', 'numberposts' => 2000, 'orderby' => 'ID', 'order' => 'ASC'));
    $rows = array();
    foreach ($posts as $p) {
        $rows[] = array(
            'id' => (string) $p->ID,
            'q' => $p->post_parent ? (string) $p->post_parent : '',
            'text' => html_entity_decode($p->post_title, ENT_QUOTES, 'UTF-8'),
        );
    }
    return $rows;
}

function sxqa_norm($x) {
    $x = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', mb_strtolower($x, 'UTF-8'));
    $x = str_replace(array('أ', 'إ', 'آ', 'ة', 'ى'), array('ا', 'ا', 'ا', 'ه', 'ي'), $x);
    return preg_replace('/[^\p{L}\p{N}]/u', '', $x);
}

function sxqa_response($data) {
    $r = new WP_REST_Response($data);
    $r->header('Cache-Control', 'no-store');
    return $r;
}

function sxqa_add($req) {
    if ($req->get_param('website')) return new WP_Error('spam', 'تم رفض الرسالة.', array('status' => 400));
    $text = sanitize_text_field((string) $req->get_param('text'));
    $len = mb_strlen($text, 'UTF-8');
    if ($len < 2 || $len > 500) return new WP_Error('len', 'اكتب من حرفين لـ 500 حرف.', array('status' => 400));
    if (preg_match('~https?:|www\.|\.(com|net|org|ru|xyz|info|top|shop)\b~i', $text)) {
        return new WP_Error('link', 'ممنوع كتابة روابط.', array('status' => 400));
    }
    $key = 'sxqa_' . md5(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '');
    $count = (int) get_transient($key);
    if ($count >= 10) return new WP_Error('rate', 'بعت رسايل كتير، جرّب بعد شوية.', array('status' => 429));

    $parent = (int) $req->get_param('q');
    if ($parent && (get_post_type($parent) !== 'sxqa' || get_post_status($parent) !== 'publish' || wp_get_post_parent_id($parent))) {
        return new WP_Error('gone', 'السؤال ده اتمسح.', array('status' => 400));
    }
    if (!$parent) {
        foreach (sxqa_rows() as $r) {
            if ($r['q'] === '' && sxqa_norm($r['text']) === sxqa_norm($text)) {
                return sxqa_response(array('rows' => sxqa_rows(), 'duplicate' => $r['text']));
            }
        }
    }
    set_transient($key, $count + 1, 10 * MINUTE_IN_SECONDS);
    $id = wp_insert_post(wp_slash(array('post_type' => 'sxqa', 'post_status' => 'publish', 'post_title' => $text, 'post_parent' => $parent)), true);
    if (is_wp_error($id)) return $id;
    return sxqa_response(array('rows' => sxqa_rows()));
}

add_action('rest_api_init', function () {
    register_rest_route('sxqa/v1', '/items', array(
        array('methods' => 'GET', 'permission_callback' => '__return_true',
              'callback' => function () { return sxqa_response(array('rows' => sxqa_rows())); }),
        array('methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => 'sxqa_add'),
    ));
});
