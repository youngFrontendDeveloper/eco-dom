<?php
/**
 * Характеристики текущей записи project.
 *
 * @var array    $attributes
 * @var WP_Block $block
 */
$post_id = (int) ($block->context['postId'] ?? get_queried_object_id());
if (!$post_id) {
    return '';
}

$fields = [];
$area = get_post_meta($post_id, '_project_area', true);
if ('' !== (string) $area) {
    $number = (float) $area;
    $decimals = floor($number) === $number ? 0 : 1;
    $fields[] = [__('Площадь', 'ecodom'), number_format_i18n($number, $decimals) . ' м²'];
}

$floors = get_post_meta($post_id, '_project_floors', true);
if ('' !== (string) $floors) {
    $fields[] = [__('Этажей', 'ecodom'), number_format_i18n((float) $floors, 0)];
}

$rooms = get_post_meta($post_id, '_project_rooms', true);
if ('' !== (string) $rooms) {
    $fields[] = [__('Комнат', 'ecodom'), number_format_i18n((float) $rooms, 0)];
}

$size = get_post_meta($post_id, '_project_size', true);
if ('' !== (string) $size) {
    $fields[] = [__('Размер', 'ecodom'), (string) $size];
}

$price = get_post_meta($post_id, '_project_price', true);
if ('' !== (string) $price) {
    $fields[] = [__('Стоимость работ', 'ecodom'), number_format_i18n((float) $price, 0) . ' ' . __('руб.', 'ecodom')];
}

if (!$fields) {
    return '';
}

$archive_url = get_post_type_archive_link('project');
?>
<section <?= get_block_wrapper_attributes(['class' => 'project-details']) ?> aria-labelledby="project-details-title">
    <h2 class="project-details__title" id="project-details-title"><?= esc_html__('Характеристики проекта', 'ecodom') ?></h2>
    <dl class="project-details__list">
        <?php foreach ($fields as [$label, $value]) : ?>
            <div class="project-details__item">
                <dt><?= esc_html($label) ?></dt>
                <dd><?= esc_html($value) ?></dd>
            </div>
        <?php endforeach; ?>
    </dl>
    <?php if ($archive_url) : ?>
        <a class="btn btn--dark project-details__archive" href="<?= esc_url($archive_url) ?>">
            <?= esc_html__('Все проекты', 'ecodom') ?>
        </a>
    <?php endif; ?>
</section>
