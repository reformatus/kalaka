import { addRow, moveRow, removeRow, setRow } from '../../src/Forms/Blocks/choice-grid/rows';
import { beforeSave, copied, createKeeper, eventKeys, loadEventKeys } from '../../src/Forms/Blocks/form/keys';

/**
 * A block-editor store over a list of blocks in document order, as `keys.test.js`'s: the selectors the key
 * keeper reads, and the updates the editor makes.
 */
const flatten = (blocks) =>
	blocks.flatMap(({ innerBlocks = [], ...block }) => [{ ...block }, ...flatten(innerBlocks)]);
const editor = (blocks = []) => {
	const list = flatten(blocks);
	return {
		getClientIdsWithDescendants: () => list.map((block) => block.clientId),
		getBlockName: (id) => list.find((block) => block.clientId === id)?.name ?? null,
		getBlockAttributes: (id) => list.find((block) => block.clientId === id)?.attributes ?? null,
		insert(block, at = list.length) {
			list.splice(at, 0, { ...block });
		},
		update(id, patch) {
			const block = list.find((b) => b.clientId === id);
			if (patch) {
				block.attributes = { ...block.attributes, ...patch };
			}
		},
		attributes(id) {
			return this.getBlockAttributes(id);
		},
	};
};

const grid = (clientId, rows, more = {}) => ({
	clientId,
	name: 'kalaka/choice-grid',
	attributes: { label: 'Részvétel', required: false, options: [], rows, ...more },
});

/** Mounts a block as the editor does: the keeper's answer is set into its attributes. */
const mount = (keeper, store, id) => store.update(id, keeper.mount(store, id));

describe('the rows editor', () => {
	const rows = [{ key: 'pentek', label: 'Péntek' }, { key: 'szombat', label: 'Szombat' }];

	test('adds an empty row at the end and between rows', () => {
		expect(addRow(rows, 2)).toEqual([...rows, { label: '' }]);
		expect(addRow(rows, 1)).toEqual([rows[0], { label: '' }, rows[1]]);
	});

	test('removes the chosen row and keeps the others in order', () => {
		expect(removeRow(rows, 0)).toEqual([rows[1]]);
		expect(removeRow(rows, 1)).toEqual([rows[0]]);
	});

	test('moves a row up and down', () => {
		expect(moveRow(rows, 1, 0)).toEqual([rows[1], rows[0]]);
		expect(moveRow(rows, 0, 1)).toEqual([rows[1], rows[0]]);
	});

	test('renames a row without touching its key', () => {
		expect(setRow(rows, 0, { label: 'Péntek délután' })).toEqual([
			{ key: 'pentek', label: 'Péntek délután' },
			rows[1],
		]);
	});
});

describe('the rows’ keys', () => {
	test('a row key is derived from its label, like a field’s', () => {
		const store = editor([grid('g', [{ label: 'Péntek' }, { label: 'Szombat' }, { label: 'Vasárnap' }])]);
		mount(createKeeper(), store, 'g');
		expect(store.attributes('g').rows.map((row) => row.key)).toEqual(['pentek', 'szombat', 'vasarnap']);
	});

	test('a derived row key avoids the form’s fields and the other rows', () => {
		const store = editor([
			{ clientId: 'f', name: 'kalaka/text-field', attributes: { label: 'Péntek', key: 'pentek' } },
			grid('g', [{ label: 'Péntek' }, { label: 'Szombat' }]),
		]);
		mount(createKeeper(), store, 'g');
		expect(store.attributes('g').rows.map((row) => row.key)).toEqual(['pentek_1', 'szombat']);
	});

	test('a typed row key stays as it is', () => {
		const store = editor([grid('g', [{ key: 'hetfo', label: 'Péntek' }])]);
		mount(createKeeper(), store, 'g');
		expect(store.attributes('g').rows).toEqual([{ key: 'hetfo', label: 'Péntek' }]);
	});

	test('a copied grid gets fresh row keys and fresh option values, with no join question', () => {
		const keeper = createKeeper();
		const store = editor([
			grid('g', [{ key: 'pentek', label: 'Péntek' }, { key: 'szombat', label: 'Szombat' }], {
				options: [{ value: 'igen', label: 'Igen' }],
			}),
		]);
		mount(keeper, store, 'g');
		// The duplicate arrives with the original's attributes, above it.
		store.insert(
			{ ...grid('copy', [], {}), attributes: { ...store.attributes('g') } },
			0
		);
		mount(keeper, store, 'copy');
		expect(store.attributes('g').rows.map((row) => row.key)).toEqual(['pentek', 'szombat']);
		expect(store.attributes('copy').rows.map((row) => row.key)).toEqual(['pentek_1', 'szombat_1']);
		expect(store.attributes('copy').options).toEqual([{ value: 'igen', label: 'Igen' }]);
	});

	test('before a save every row without a key gets one from its label', () => {
		const store = editor([grid('g', [{ label: 'Péntek' }, { key: 'szombat', label: 'Szombat' }])]);
		const patches = beforeSave(store);
		expect(patches.get('g')).toEqual({ rows: [{ label: 'Péntek', key: 'pentek' }, { key: 'szombat', label: 'Szombat' }] });
	});
});

describe('a grid from another form', () => {
	afterEach(() => eventKeys.none());

	test('while the event’s keys are unknown, a copied grid loses its row keys', async () => {
		expect(await loadEventKeys(() => Promise.reject(new Error('offline')))).toBeNull();
		const store = editor([
			grid('g', [{ key: 'pentek', label: 'Péntek' }], { options: [{ value: 'igen', label: 'Igen' }] }),
		]);

		expect(copied(store, 'g').rows).toEqual([{ label: 'Péntek' }]);
	});

	test('a remount with only one overlapping row key is no copy and keeps its rows', () => {
		const keeper = createKeeper();
		const store = editor([
			grid('a', [{ key: 'pentek', label: 'Péntek' }, { key: 'szombat', label: 'Szombat' }]),
			grid('b', [{ key: 'pentek', label: 'Péntek' }, { key: 'uj', label: 'Új' }]),
		]);
		mount(keeper, store, 'a');
		mount(keeper, store, 'b');

		expect(store.attributes('b').rows.map((row) => row.key)).toEqual(['pentek', 'uj']);
	});
});
