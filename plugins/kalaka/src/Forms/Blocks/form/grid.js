/**
 * The choice grid (`kalaka/choice-grid`): a layout only, each row an ordinary choice field of its own key
 * with the grid's shared options (events-and-forms.md, "Fields"). The block is no field type, so its row keys
 * and shared option values are derived here as a field's and an option's, and every key collector counts its
 * rows as fields.
 */

export const GRID = 'kalaka/choice-grid';

export const isGrid = (name) => name === GRID;

export const rowsOf = (attributes) => (Array.isArray(attributes?.rows) ? attributes.rows : []);

export const optionsOf = (attributes) => (Array.isArray(attributes?.options) ? attributes.options : []);
