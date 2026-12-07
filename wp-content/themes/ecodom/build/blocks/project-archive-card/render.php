<?php
/**
 * Карточка проекта внутри архива.
 *
 * @var array    $attributes
 * @var WP_Block $block
 */
$post_id = (int) ($block->context['postId'] ?? get_the_ID());
$post = get_post($post_id);
if (!$post || 'project' !== $post->post_type) {
    return '';
}

$title = get_the_title($post);
$image = get_the_post_thumbnail_url($post, 'large') ?: get_the_post_thumbnail_url($post, 'full');
$price = get_post_meta($post_id, '_project_price', true);
?>
<article class="project-archive-card">
    <a class="project-archive-card__link" href="<?= esc_url(get_permalink($post)) ?>"
        aria-label="<?= esc_attr(sprintf(__('Подробнее: %s', 'ecodom'), wp_strip_all_tags($title))) ?>">
        <div class="project-archive-card__image">
            <?php if ($image) : ?>
                <img src="<?= esc_url($image) ?>" alt="<?= esc_attr(wp_strip_all_tags($title)) ?>" loading="lazy">
            <?php else : ?>
                <span><?= esc_html__('Изображение не добавлено', 'ecodom') ?></span>
            <?php endif; ?>
        </div>
        <div class="project-archive-card__body">
            <h2 class="project-archive-card__title"><?= esc_html($title) ?></h2>
            <p class="project-archive-card__price">
                <span><?= esc_html__('Стоимость работ', 'ecodom') ?></span>
                <?php if ('' !== (string) $price) : ?>
                    <strong><?= esc_html(number_format_i18n((float) $price, 0) . ' ' . __('руб.', 'ecodom')) ?></strong>
                <?php else : ?>
                    <strong><?= esc_html__('По запросу', 'ecodom') ?></strong>
                <?php endif; ?>
            </p>
        </div>
    </a>
</article>
