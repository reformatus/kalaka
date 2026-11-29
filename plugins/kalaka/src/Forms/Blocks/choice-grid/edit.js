import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { Button, Flex, FlexBlock, PanelBody, TextControl } from '@wordpress/components';
import { createElement as el, useEffect, useRef, useState } from '@wordpress/element';
import { useFieldCanvas } from '../form/participant-ui';
import { FieldTitle, preview, REQUIRED, useStableKey } from '../form/field';
import { Toggles } from '../form/toggles';
import { Options } from '../choice-field/edit';
import { addRow, moveRow, removeRow, setRow } from './rows';

/**
 * The rows editor: a list of labels, each with its key, add, remove and reorder. A row's key is derived
 * from its label once the label loses focus, or the block is deselected, as a field's key is; typing one
 * sets it. Adding a row, by the button or Enter in a label, moves the focus to its label.
 * [UNAPPROVED strings]
 */
export function Rows({ rows, setAttributes, commit }) {
	const inputs = useRef([]);
	const [focus, setFocus] = useState(null);
	useEffect(() => {
		if (focus !== null) {
			inputs.current[focus]?.focus();
			setFocus(null);
		}
	}, [focus, rows.length]);

	const change = (next) => setAttributes({ rows: next });
	const update = (index, patch) => change(setRow(rows, index, patch));
	const move = (from, to) => change(moveRow(rows, from, to));
	const add = (at) => {
		change(addRow(rows, at));
		setFocus(at);
	};
	return el(
		PanelBody,
		{ title: 'Sorok' },
		rows.map((row, index) =>
			el(
				Flex,
				{ key: index, align: 'flex-end', wrap: true },
				el(
					FlexBlock,
					null,
					el(TextControl, {
						ref: (input) => {
							inputs.current[index] = input;
						},
						label: 'Sor',
						hideLabelFromVision: true,
						placeholder: 'Sor',
						value: row?.label ?? '',
						onChange: (label) => update(index, { label }),
						onBlur: commit,
						onKeyDown: (event) => {
							if (event.key === 'Enter' && !event.nativeEvent?.isComposing) {
								event.preventDefault();
								if ((row?.label ?? '').trim() !== '') {
									add(index + 1);
								}
							}
						},
						__next40pxDefaultSize: true,
						__nextHasNoMarginBottom: true,
					})
				),
				el(
					FlexBlock,
					null,
					el(TextControl, {
						label: 'Azonosító',
						hideLabelFromVision: true,
						placeholder: 'Azonosító',
						value: row?.key ?? '',
						onChange: (key) => update(index, { key }),
						onBlur: commit,
						__next40pxDefaultSize: true,
						__nextHasNoMarginBottom: true,
					})
				),
				el(Button, {
					icon: 'arrow-up-alt2',
					label: 'Sor mozgatása feljebb',
					size: 'small',
					disabled: index === 0,
					accessibleWhenDisabled: true,
					onClick: () => move(index, index - 1),
				}),
				el(Button, {
					icon: 'arrow-down-alt2',
					label: 'Sor mozgatása lejjebb',
					size: 'small',
					disabled: index === rows.length - 1,
					accessibleWhenDisabled: true,
					onClick: () => move(index, index + 1),
				}),
				el(Button, {
					icon: 'trash',
					label: 'Sor törlése',
					size: 'small',
					onClick: () => {
						change(removeRow(rows, index));
						setFocus(rows.length > 1 ? Math.max(0, index - 1) : null);
					},
				})
			)
		),
		el(Button, { variant: 'secondary', onClick: () => add(rows.length) }, 'Sor hozzáadása')
	);
}

/** The choice grid in the editor: its title, its rows and shared options as an inert table, and its settings. */
export default function Edit({ name, attributes, setAttributes, clientId, isSelected }) {
	const commit = useStableKey(clientId, isSelected);
	const canvas = useFieldCanvas(name, clientId, attributes);
	const options = Array.isArray(attributes.options) ? attributes.options : [];
	const rows = Array.isArray(attributes.rows) ? attributes.rows : [];
	return el(
		'div',
		useBlockProps(canvas.props),
		canvas.marker,
		el(
			InspectorControls,
			null,
			el(Toggles, { attributes, setAttributes, toggles: [REQUIRED] }),
			el(Rows, { rows, setAttributes, commit }),
			el(Options, { options, setAttributes, commit })
		),
		el(FieldTitle, { name, attributes, setAttributes, required: attributes.required === true, onBlur: commit }),
		el(
			'table',
			null,
			el(
				'thead',
				null,
				el(
					'tr',
					null,
					el('th', null),
					options.map((option, index) =>
						el('th', { key: index, scope: 'col' }, option?.label || `${index + 1}. lehetőség`)
					)
				)
			),
			el(
				'tbody',
				null,
				rows.map((row, index) =>
					el(
						'tr',
						{ key: index },
						el('th', { scope: 'row' }, row?.label || 'Sor'),
						options.map((option, at) =>
							el(
								'td',
								{ key: at },
								el(
									'label',
									null,
									preview('input', { type: 'radio', name: `kalaka-grid-row-${index}` }),
									' ',
									option?.label || ''
								)
							)
						)
					)
				)
			)
		)
	);
}
