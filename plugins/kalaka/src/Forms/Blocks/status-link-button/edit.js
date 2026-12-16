/**
 * The editor of the status-link button block (`kalaka/status-link-button`, #416): a static preview of
 * the button the after-submit section shows after a submit, linking to the registration's status page with
 * the secret link it gets there. In the editor the preview is a span, never a link. No attributes:
 * nothing is stored beyond the block comment in the form's content.
 */
import { useBlockProps } from '@wordpress/block-editor';
import { getBlockType } from '@wordpress/blocks';
import { createElement as el } from '@wordpress/element';

const TEXT = 'Tovább a jelentkezésemre';

export default function Edit({ name }) {
	const blockProps = useBlockProps({ className: 'kalaka-editor-branch kalaka-editor-status-link-button' });
	return el(
		'div',
		blockProps,
		el(
			'div',
			{ className: 'kalaka-editor-control kalaka-editor-branch__label' },
			el('span', null, getBlockType(name)?.title)
		),
		el('p', null, el('span', { className: 'wp-element-button' }, TEXT))
	);
}
