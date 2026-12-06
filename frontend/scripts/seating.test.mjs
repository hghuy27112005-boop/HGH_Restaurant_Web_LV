import assert from 'node:assert/strict';
import test from 'node:test';
import { selectionDetails } from '../src/utils/seating.js';

const tables = [
    { table_number: 1, capacity: 5, floor: 0, zone_code: 'A', cluster_code: '1' },
    { table_number: 2, capacity: 5, floor: 0, zone_code: 'A', cluster_code: '1' },
    { table_number: 3, capacity: 10, floor: 1, zone_code: 'A', cluster_code: '1' },
    { table_number: 4, capacity: 15, floor: 0, zone_code: 'A', cluster_code: '2' },
];
test('seating needs enough seats and an explicitly shared location for nearby seating', () => {
    assert.equal(selectionDetails([1], tables, 8, true).valid, false);
    assert.equal(selectionDetails([1, 2], tables, 8, true).valid, true);
    assert.equal(selectionDetails([1, 3], tables, 8, true).valid, false);
    assert.equal(selectionDetails([1, 4], tables, 8, true).valid, false);
    assert.equal(selectionDetails([1, 3], tables, 8, false).valid, false);
    assert.equal(selectionDetails([1, 3], tables, 12, false).valid, true);
    assert.equal(selectionDetails([1, 2], tables, 8, true, 1).valid, false);
    assert.equal(selectionDetails([1, 2], tables, 8, true, 0).valid, true);
});

test('redundant tables are blocked, but unavoidable unused seats remain valid', () => {
    const group = [10, 10, 15].map((capacity, index) => ({ table_number: index + 1, capacity, floor: 0, zone_code: 'A', cluster_code: 'A' }));
    const redundant = selectionDetails([1, 2, 3], group, 20, true);
    assert.equal(redundant.redundant, true);
    assert.equal(redundant.valid, false);
    assert.deepEqual(redundant.reductions[0].tables, [1, 2]);
    assert.equal(selectionDetails([1, 3], group, 20, true).valid, true);
    assert.equal(selectionDetails([3], group, 6, true).valid, true);
    const roundTables = group.map((table) => ({ ...table, capacity: 10 }));
    assert.equal(selectionDetails([1, 2, 3], roundTables, 20, true).valid, false);
    assert.equal(selectionDetails([1, 2, 3], roundTables, 21, true).valid, true);
});

test('reduction suggestions respect cluster and floor constraints and prefer keeping the group close', () => {
    const group = [
        { table_number: 31, capacity: 10, floor: 1, zone_code: 'A', cluster_code: 'A' },
        { table_number: 33, capacity: 10, floor: 1, zone_code: 'B', cluster_code: 'B' },
        { table_number: 47, capacity: 15, floor: 1, zone_code: 'A', cluster_code: 'A' },
    ];
    const split = selectionDetails([31, 33, 47], group, 20, false);
    assert.deepEqual(split.reductions[0].tables, [31, 47]);
    assert.deepEqual(selectionDetails([31, 33, 47], group, 20, true).reductions.map((option) => option.tables), [[31, 47]]);
    assert.equal(selectionDetails([31, 33, 47], group, 20, true, 0).reductions.length, 0);
    for (const option of split.reductions) assert.equal(selectionDetails(option.tables, group, 20, false).valid, true);
});
test('unknown or duplicate tables, invalid guest counts and over three tables are rejected', () => {
    for (const numbers of [[], [999], [1, 1], [1, 2, 3, 4]]) assert.equal(selectionDetails(numbers, tables, 1, false).valid, false);
    for (const count of ['', 0, -1, 1.5, 46]) assert.equal(selectionDetails([4], tables, count, false).valid, false);
});
