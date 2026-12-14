const names = (row) => [row.name_vi, row.name_en, row.name, row.ingredient_name_vi, row.ingredient_name]
    .filter(Boolean).map(value => String(value).trim().normalize('NFC').toLocaleLowerCase());

export const matchesRecipeIngredient = (left, right) => Boolean(
    (left.ingredient_id && right.ingredient_id && Number(left.ingredient_id) === Number(right.ingredient_id))
    || names(left).some(name => names(right).includes(name))
);

export const sameRecipeIngredients = (left, right) => left.length === right.length
    && left.every(row => right.some(other => matchesRecipeIngredient(row, other)));

const firstValue = (...values) => values.find(value => value != null && String(value).trim() !== '') ?? '';

/** Saved empty strings are missing amounts, so they must not hide fresh AI suggestions. */
export const mergeRecipeQuantities = (rows, previousRows, previousQuantities = {}, suggestions = {}, fixedPrice = false) => (
    Object.fromEntries(rows.map((row, index) => {
        const previous = previousRows.find(candidate => matchesRecipeIngredient(row, candidate)) || row;
        const previousKey = previous._quantityKey ?? previous.ingredient_id ?? `draft-${index}`;
        const compatibleUnits = !previous.quantity_unit || !row.quantity_unit || previous.quantity_unit === row.quantity_unit;
        const old = compatibleUnits ? previousQuantities[previousKey] || previous.quantities || previous.saved_measurement || {} : {};
        const suggestion = suggestions[row.ingredient_id] || {};
        const standard = firstValue(old.standard, old.quantity_standard, row.fixed_stock_quantity, suggestion.standard);
        const fixed = fixedPrice || row.quantity_category === 'fixed';
        const quantities = fixed ? { low: standard, standard, high: standard } : {
            low: firstValue(old.low, old.quantity_low, suggestion.low, standard),
            standard,
            high: firstValue(old.high, old.quantity_high, suggestion.high, standard),
        };
        return [row._quantityKey ?? row.ingredient_id ?? `draft-${index}`, quantities];
    }))
);

export const hasCompleteRecipeQuantities = (rows, quantities, fixedPrice = false) => rows.length > 0 && rows.every((row) => {
    const amounts = quantities[row._quantityKey ?? row.ingredient_id] || {};
    const values = ['low', 'standard', 'high'].map(tier => Number(amounts[tier]));
    return values.every(value => Number.isFinite(value) && value > 0 && value <= 99999999.99)
        && values[0] <= values[1] && values[1] <= values[2]
        && (!(fixedPrice || row.quantity_category === 'fixed') || values[0] === values[1] && values[1] === values[2]);
});

/** Name the fixed rows whose positive amounts differ; do not silently overwrite user input. */
export const fixedQuantityMismatches = (rows, quantities, fixedPrice = false) => rows.filter(row => {
    if (!fixedPrice && row.quantity_category !== 'fixed') return false;
    const amounts = quantities[row._quantityKey ?? row.ingredient_id] || {};
    const values = ['low','standard','high'].map(tier => Number(amounts[tier]));
    return values.every(value => Number.isFinite(value) && value > 0) && new Set(values).size > 1;
});
