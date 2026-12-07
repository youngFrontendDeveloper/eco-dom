import { __ } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';

export default function Edit() {
    return (
        <div {...useBlockProps()}>
            {__('Характеристики будут автоматически взяты из полей текущего проекта.', 'ecodom')}
        </div>
    );
}
