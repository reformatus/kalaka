/**
 * The row list of the choice grid's editor: pure edits, so the add, remove and reorder rules are testable
 * without the block editor. A row is `{ key?, label }`.
 */

/** A new, empty row at `at`. */
export const addRow = (rows, at) => [...rows.slice(0, at), { label: '' }, ...rows.slice(at)];

/** The rows without the one at `at`. */
export const removeRow = (rows, at) => rows.filter((row, index) => index !== at);

/** The rows with the one at `from` moved to `to`. */
export const moveRow = (rows, from, to) => {
	const next = [...rows];
	next.splice(to, 0, next.splice(from, 1)[0]);
	return next;
};

/** The rows with a patch on the one at `at`. */
export const setRow = (rows, at, patch) => rows.map((row, index) => (index === at ? { ...row, ...patch } : row));
