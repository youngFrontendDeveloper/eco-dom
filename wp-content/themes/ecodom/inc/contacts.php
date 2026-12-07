<?php
defined('ABSPATH') || exit;

function ecodom_contact_defaults(): array
{
    return [
        'phone_primary'   => '+7 (474) 24 24 24',
        'phone_secondary' => '8 (930) 014 24 78',
        'email'           => '',
        'telegram_url'    => '',
        'max_url'         => '',
        'vk_url'          => '',
        'youtube_url'     => '',
    ];
}

function ecodom_get_contacts(): array
{
    $contacts = get_option('ecodom_contacts', []);
    return wp_parse_args(is_array($contacts) ? $contacts : [], ecodom_contact_defaults());
}

function ecodom_sanitize_contacts($input): array
{
    $input = is_array($input) ? $input : [];
    $contacts = [
        'phone_primary'   => sanitize_text_field(is_scalar($input['phone_primary'] ?? null) ? (string) $input['phone_primary'] : ''),
        'phone_secondary' => sanitize_text_field(is_scalar($input['phone_secondary'] ?? null) ? (string) $input['phone_secondary'] : ''),
        'email'           => sanitize_email(is_scalar($input['email'] ?? null) ? (string) $input['email'] : ''),
    ];

    foreach (['telegram_url', 'max_url', 'vk_url', 'youtube_url'] as $key) {
        $contacts[$key] = esc_url_raw(is_scalar($input[$key] ?? null) ? (string) $input[$key] : '', ['http', 'https']);
    }

    return $contacts;
}

function ecodom_render_contact_setting(array $args): void
{
    $contacts = ecodom_get_contacts();
    $key = $args['key'];
    $value = $contacts[$key] ?? '';

    printf(
        '<input type="%1$s" id="%2$s" name="ecodom_contacts[%3$s]" value="%4$s" class="regular-text" autocomplete="off">',
        esc_attr($args['type']),
        esc_attr('ecodom_contacts_' . $key),
        esc_attr($key),
        esc_attr($value)
    );

    if (!empty($args['help'])) {
        printf('<p class="description">%s</p>', esc_html($args['help']));
    }
}

function ecodom_render_contacts_settings_page(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('У вас недостаточно прав для изменения контактов.', 'ecodom'));
    }
    ?>
    <div class="wrap">
        <h1><?= esc_html__('Контакты компании', 'ecodom') ?></h1>
        <p><?= esc_html__('Эти данные используются на странице контактов и в подвале сайта.', 'ecodom') ?></p>
        <form action="options.php" method="post">
            <?php
            settings_fields('ecodom_contacts_group');
            do_settings_sections('ecodom-contacts');
            submit_button(__('Сохранить контакты', 'ecodom'));
            ?>
        </form>
    </div>
    <?php
}

add_action('admin_menu', function () {
    add_options_page(
        __('Контакты компании', 'ecodom'),
        __('Контакты компании', 'ecodom'),
        'manage_options',
        'ecodom-contacts',
        'ecodom_render_contacts_settings_page'
    );
});

add_action('admin_init', function () {
    register_setting('ecodom_contacts_group', 'ecodom_contacts', [
        'type'              => 'array',
        'sanitize_callback' => 'ecodom_sanitize_contacts',
        'default'           => ecodom_contact_defaults(),
    ]);

    add_settings_section(
        'ecodom_contacts_section',
        __('Данные для сайта', 'ecodom'),
        '__return_false',
        'ecodom-contacts'
    );

    $fields = [
        'phone_primary'   => [__('Основной телефон', 'ecodom'), 'tel', ''],
        'phone_secondary' => [__('Дополнительный телефон', 'ecodom'), 'tel', ''],
        'email'           => [__('Email', 'ecodom'), 'email', ''],
        'telegram_url'    => [__('Telegram', 'ecodom'), 'url', __('Полная ссылка, например https://t.me/название', 'ecodom')],
        'max_url'         => [__('MAX', 'ecodom'), 'url', __('Полная ссылка на профиль или канал MAX', 'ecodom')],
        'vk_url'          => [__('VK', 'ecodom'), 'url', __('Полная ссылка, например https://vk.com/название', 'ecodom')],
        'youtube_url'     => [__('YouTube', 'ecodom'), 'url', __('Необязательно. Если заполнено, ссылка также появится в подвале.', 'ecodom')],
    ];

    foreach ($fields as $key => [$label, $type, $help]) {
        add_settings_field(
            'ecodom_contacts_' . $key,
            $label,
            'ecodom_render_contact_setting',
            'ecodom-contacts',
            'ecodom_contacts_section',
            [
                'label_for' => 'ecodom_contacts_' . $key,
                'key'       => $key,
                'type'      => $type,
                'help'      => $help,
            ]
        );
    }
});
