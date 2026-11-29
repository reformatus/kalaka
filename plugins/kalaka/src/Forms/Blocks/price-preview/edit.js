/**
 * The editor of the price preview block (`kalaka/price-preview`, S75): a static placeholder box. Its content is
 * the server's, for the form's current answers, so the editor shows none of it. No attributes: nothing is stored
 * beyond the block comment in the form's content.
 */
import { useBlockProps } from '@wordpress/block-editor';
import { getBlockType } from '@wordpress/blocks';
import { createElement as el } from '@wordpress/element';

// [UNAPPROVED T1345]
const PLACEHOLDER = 'Árelőnézet: a jelentkezés után fizetendő összeg.';

export default function Edit({ name }) {
	const blockProps = useBlockProps({ className: 'kalaka-editor-branch kalaka-editor-price-preview' });
	return el(
		'div',
		blockProps,
		el(
			'div',
			{ className: 'kalaka-editor-control kalaka-editor-branch__label' },
			el('span', null, getBlockType(name)?.title)
		),
		el('p', null, PLACEHOLDER)
	);
}
