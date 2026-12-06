export const zoneKey = (table) => table?.floor != null && table?.zone_code
    ? `${table.floor}:${table.zone_code}` : null;

export function selectionDetails(numbers, tables, guests, together, requiredFloor = null) {
    const selected = numbers.map((number) => tables.find((table) => table.table_number === number)).filter(Boolean);
    const capacity = selected.reduce((total, table) => total + (table.capacity || 0), 0);
    const nearby = selected.length > 0 && zoneKey(selected[0]) !== null && selected.every((table) => zoneKey(table) === zoneKey(selected[0]));
    const knownSelection = Number.isInteger(Number(guests)) && Number(guests) >= 1 && Number(guests) <= 40
        && numbers.length >= 1 && numbers.length <= 3 && new Set(numbers).size === numbers.length
        && selected.length === numbers.length;
    const fits = (group) => group.length > 0 && group.reduce((sum, table) => sum + table.capacity, 0) >= Number(guests)
        && (!together || (zoneKey(group[0]) !== null && group.every((table) => zoneKey(table) === zoneKey(group[0]))))
        && (requiredFloor === null || group.every((table) => table.floor === requiredFloor));
    const candidates = [];
    if (knownSelection) {
        for (let mask = 1; mask < (1 << selected.length) - 1; mask++) {
            const group = selected.filter((_, index) => mask & (1 << index));
            if (fits(group)) candidates.push(group);
        }
    }
    const reductions = candidates.filter((group) => !candidates.some((other) => other.length < group.length && other.every((table) => group.includes(table))))
        .map((group) => ({ tables: group.map((table) => table.table_number).sort((a, b) => a - b),
            capacity: group.reduce((sum, table) => sum + table.capacity, 0),
            nearby: zoneKey(group[0]) !== null && group.every((table) => zoneKey(table) === zoneKey(group[0])) }))
        .sort((a, b) => Number(b.nearby) - Number(a.nearby) || a.capacity - b.capacity || a.tables.length - b.tables.length);
    return { selected, capacity, nearby, reductions, redundant: reductions.length > 0,
        valid: knownSelection && fits(selected) && reductions.length === 0 };
}
