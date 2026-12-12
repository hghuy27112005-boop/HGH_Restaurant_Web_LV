export const displayName = value => {
    const text = String(value || '').trim().normalize('NFC');
    return text ? text.charAt(0).toLocaleUpperCase() + text.slice(1) : '';
};

// Display decimal strings without losing precision or rounding meaningful digits.
export function displayDecimal(value) {
    if (value === null || value === undefined) return '';
    const text = String(value);
    if (!/^-?\d+\.\d+$/.test(text)) return text;
    return text.replace(/0+$/, '').replace(/\.$/, '');
}

export function inventoryMoney(value, english = false, unit = '') {
    const text = displayDecimal(value);
    if (!/^-?\d+(\.\d+)?$/.test(text)) return text;
    const [whole, fraction] = text.split('.');
    const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, english ? ',' : '.');
    return `${grouped}${fraction ? (english ? '.' : ',') + fraction : ''} ${english ? 'VND' : 'đ'}${unit ? '/' + unit : ''}`;
}

export function nextInventorySort(current, field) {
    return {field, direction: current.field === field && current.direction === 'desc' ? 'asc' : 'desc'};
}

export function ingredientCodeMatches(code, digits) {
    const suffix = String(code || '').replace(/^NL-/, '');
    const query = String(digits || '');
    if (query.length >= 6 && query.startsWith('0')) return suffix.startsWith(query);
    return !query || suffix.startsWith(query) || (suffix.replace(/^0+/, '') || '0').startsWith(query.replace(/^0+/, '') || '0');
}

export function compareInventoryRows(a, b, sort) {
    const code = (a.ingredient_code || '').localeCompare(b.ingredient_code || '', undefined, {numeric: true});
    const order = sort.field === 'ingredientCode' ? code : Number(a[{onHand:'on_hand', held:'reserved', available:'available'}[sort.field]]) - Number(b[{onHand:'on_hand', held:'reserved', available:'available'}[sort.field]]);
    return (sort.direction === 'desc' ? -order : order) || -code;
}

export function localizedInventoryText(value, english) {
    const text = String(value || '');
    const parts = text.split(' / ');
    if (parts.length === 2 && /[À-ỹ]/.test(parts[0]) !== /[À-ỹ]/.test(parts[1])) {
        return parts.find(part => /[À-ỹ]/.test(part) !== english) || text;
    }
    return text;
}

// Purchase quantities may be fractions of a package; round money only after multiplication.
function scaled(value, scale) {
    if (!/^\d*(\.\d*)?$/.test(String(value || ''))) return 0n;
    const [whole = '0', fraction = ''] = String(value || '0').split('.');
    return BigInt((whole || '0') + fraction.padEnd(scale, '0').slice(0, scale));
}
export function lineAmount(quantity, price) {
    const cents = (scaled(quantity, 9) * scaled(price, 6) + 5000000000000n) / 10000000000000n;
    return `${cents / 100n}.${String(cents % 100n).padStart(2, '0')}`;
}
export function sumAmounts(values) {
    const cents = values.reduce((sum, value) => sum + scaled(value, 2), 0n);
    return `${cents / 100n}.${String(cents % 100n).padStart(2, '0')}`;
}

export const inventoryIngredientStatus = row => row.is_discontinued ? 'discontinued'
    : row.approval_status !== 'approved' ? 'pending'
    : Number(row.on_hand) <= 0 ? 'outOfStock'
    : Number(row.on_hand) < Number(row.minimum_stock) ? 'stockLow' : 'approved';
