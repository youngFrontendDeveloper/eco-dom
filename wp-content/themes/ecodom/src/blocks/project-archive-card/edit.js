import { __ } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';

export default function Edit() {
    return (
        <div {...useBlockProps()}>
            {__('Карточка выводит изображение, название и стоимость проекта из записи.', 'ecodom')}
        </div>
    );
}
