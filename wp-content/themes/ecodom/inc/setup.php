<?php
defined('ABSPATH') || exit;

add_action('after_setup_theme', function () {
    add_theme_support('post-thumbnails');
    add_theme_support('title-tag');
    add_theme_support('responsive-embeds');
});

add_action('wp_enqueue_scripts', function () {
    $stylesheet = 'assets/css/global.css';
    wp_enqueue_style('ecodom-global', get_theme_file_uri($stylesheet), [], filemtime(get_theme_file_path($stylesheet)));
});

add_action('after_setup_theme', function () {
    add_editor_style('assets/css/global.css');
});

// Блоки в .html-шаблонах не знают динамические URL — подставляем их в плейсхолдеры.
add_filter('render_block', function ($content) {
    if (false !== strpos($content, '{{theme_uri}}')) {
        $content = str_replace('{{theme_uri}}', untrailingslashit(get_theme_file_uri()), $content);
    }

    $contacts_tokens = ['{{contacts_url}}', 'http://contacts_url', 'https://contacts_url'];
    foreach ($contacts_tokens as $token) {
        if (false !== strpos($content, $token)) {
            $contacts_page = get_page_by_path('contacts', OBJECT, 'page');
            $contacts_url = $contacts_page ? get_permalink($contacts_page) : home_url('/contacts/');
            return str_replace($contacts_tokens, esc_url($contacts_url), $content);
        }
    }

    return $content;
});
