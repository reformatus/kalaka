import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { Button, Flex, FlexBlock, Notice, PanelBody, TextControl } from '@wordpress/components';
import { createElement as el, useEffect, useRef, useState } from '@wordpress/element';
import { useFieldCanvas } from '../form/participant-ui';
import { useParticipant } from '../form/participant-store';
import { FieldTitle, preview, REQUIRED, useStableKey } from '../form/field';
import { Toggles } from '../form/toggles';
import { Options } from '../choice-field/edit';
import { isKey } from '../form/keys';
import { draftText, problemOf, verdict } from '../form/participant';
import { addRow, moveRow, removeRow, setRow } from './rows';

/**
 * A row's key, the way a field's key panel shows it: closed, with „Szerkesztés”, then a text control whose
 * verdict is checked as it is typed, and „Kész”/„Mégsem”. A copied or pasted grid never joins silently.
 * [UNAPPROVED strings, existing ones reused]
 */
function RowKey({ rows, index, options, setAttributes, clientId, commit }) {
	const [draft, setDraft] = useState(null);
	const edit = useRef(null);
	const wasEditing = useRef(false);
	const { fields, formId, formKeys } = useParticipant('kalaka/choice-field', clientId);
	const key = rows[index]?.key ?? '';
	const others = new Set(formKeys);
	rows.forEach((row, at) => {
		if (at !== index && isKey(row?.key)) {
			others.add(row.key);
		}
	});
	const result =
		draft === null ? null : verdict({ key: draft, type: 'kalaka/choice-field', fields, formId, formKeys: others });
	const problem = result && problemOf(result);
	const blocked = result !== null && ['invalid', 'duplicate'].includes(result.state);
	const done = () => {
		if (draft !== key) {
			const patch = { rows: setRow(rows, index, { key: draft }) };
			// A grid without options starts from the joined field's, as a choice field's join does; the grid's own
			// options are never replaced.
			const joined = (fields ?? []).find((field) => field.key === draft);
			if (joined && options.length === 0 && Array.isArray(joined.options)) {
				patch.options = joined.options
					.filter((option) => !option.retired)
					.map(({ value, label }) => ({ value, label }));
			}
			setAttributes(patch);
		}
		setDraft(null);
		commit();
	};
	useEffect(() => {
		if (draft === null && wasEditing.current) {
			edit.current?.focus();
		}
		wasEditing.current = draft !== null;
	}, [draft]);

	return draft === null
		? el(
				'div',
				null,
				el('code', null, key || '–'),
				' ',
				el(Button, { ref: edit, variant: 'link', onClick: () => setDraft(key) }, 'Szerkesztés')
		  )
		: el(
				'div',
				null,
				el(TextControl, {
					label: 'Azonosító',
					value: draft,
					onChange: setDraft,
					help: problem ? undefined : draftText(result),
					autoFocus: true,
					'aria-invalid': problem ? true : undefined,
					onKeyDown: (event) => {
						if (event.key === 'Enter' && !blocked) {
							event.preventDefault();
							done();
						} else if (event.key === 'Escape') {
							event.preventDefault();
							event.stopPropagation();
							setDraft(null);
						}
					},
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
				}),
				problem && el(Notice, { status: 'warning', isDismissible: false }, problem),
				el(
					Flex,
					{ justify: 'flex-start' },
					el(Button, { variant: 'primary', disabled: blocked, accessibleWhenDisabled: true, onClick: done }, 'Kész'),
					el(Button, { variant: 'tertiary', onClick: () => setDraft(null) }, 'Mégsem')
				)
		  );
}

/**
 * The rows editor: a list of labels, each with its key, add, remove and reorder. A row's key is derived
 * from its label once the label loses focus, or the block is deselected, as a field's key is; typing one
 * sets it. Adding a row, by the button or Enter in a label, moves the focus to its label.
 * [UNAPPROVED strings]
 */
export function Rows({ rows, options = [], setAttributes, commit, clientId }) {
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
					el(RowKey, { rows, index, options, setAttributes, clientId, commit })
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
			el(Rows, { rows, options, setAttributes, commit, clientId }),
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
						el(
							'th',
							{ key: index, scope: 'col' },
							el(
								'span',
								{ className: 'kalaka-field__option-label' },
								option?.label || `${index + 1}. lehetőség`
							),
							typeof option?.description === 'string' && option.description.trim() !== ''
								? el(
										'span',
										{ className: 'kalaka-field__option-description' },
										option.description
								  )
								: null
						)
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
									el('span', { className: 'kalaka-field__option-label' }, option?.label || '')
								)
							)
						)
					)
				)
			)
		)
	);
}
