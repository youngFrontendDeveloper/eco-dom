<?php
/**
 * Общие контакты компании для страницы и подвала.
 *
 * @var array $attributes
 */
$contacts = ecodom_get_contacts();
$phones = [];
foreach (['phone_primary', 'phone_secondary'] as $key) {
    $phone = trim($contacts[$key]);
    $digits = preg_replace('/\D+/', '', $phone);
    if ('' !== $digits) {
        $prefix = 0 === strpos($phone, '+') ? '+' : '';
        $phones[] = ['label' => $phone, 'href' => 'tel:' . $prefix . $digits];
    }
}

$methods = [
    ['label' => 'Telegram', 'url' => $contacts['telegram_url']],
    ['label' => 'MAX', 'url' => $contacts['max_url']],
    ['label' => 'VK', 'url' => $contacts['vk_url']],
    ['label' => 'YouTube', 'url' => $contacts['youtube_url']],
];
$methods = array_values(array_filter($methods, static fn(array $method): bool => '' !== $method['url']));
$email = $contacts['email'];

if ('footer' === ($attributes['variant'] ?? 'page')) :
    ?>
    <div <?= get_block_wrapper_attributes(['class' => 'contact-info contact-info--footer']) ?>>
        <?php if ($phones || $email) : ?>
            <p class="site-footer__phones">
                <?php foreach ($phones as $phone) : ?>
                    <a href="<?= esc_attr($phone['href']) ?>"><?= esc_html($phone['label']) ?></a><br>
                <?php endforeach; ?>
                <?php if ($email) : ?>
                    <a href="<?= esc_url('mailto:' . $email) ?>"><?= esc_html($email) ?></a>
                <?php endif; ?>
            </p>
        <?php endif; ?>
        <?php if ($methods) : ?>
            <ul class="contact-info__footer-links site-footer__social">
                <?php foreach ($methods as $method) : ?>
                    <li><a href="<?= esc_url($method['url']) ?>" target="_blank" rel="noopener noreferrer"><?= esc_html($method['label']) ?></a></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
<?php else : ?>
    <section <?= get_block_wrapper_attributes(['class' => 'contact-info contact-info--page']) ?> aria-label="<?= esc_attr__('Способы связи', 'ecodom') ?>">
        <div class="contact-info__grid">
            <?php foreach ($phones as $phone) : ?>
                <a class="contact-info__card" href="<?= esc_attr($phone['href']) ?>">
                    <span class="contact-info__label"><?= esc_html__('Телефон', 'ecodom') ?></span>
                    <strong><?= esc_html($phone['label']) ?></strong>
                </a>
            <?php endforeach; ?>
            <?php if ($email) : ?>
                <a class="contact-info__card" href="<?= esc_url('mailto:' . $email) ?>">
                    <span class="contact-info__label"><?= esc_html__('Email', 'ecodom') ?></span>
                    <strong><?= esc_html($email) ?></strong>
                </a>
            <?php endif; ?>
            <?php foreach ($methods as $method) : ?>
                <a class="contact-info__card" href="<?= esc_url($method['url']) ?>" target="_blank" rel="noopener noreferrer">
                    <span class="contact-info__label"><?= esc_html__('Написать нам', 'ecodom') ?></span>
                    <strong><?= esc_html($method['label']) ?></strong>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
