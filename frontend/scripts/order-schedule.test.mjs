import assert from 'node:assert/strict';
import test from 'node:test';
import { earliestBookingArrival, earliestBookingArrivalForDate, earliestPreparationStart, preparationMinutesForPortions } from '../src/utils/orderSchedule.js';

const localTime = (date) => [date.getFullYear(), date.getMonth() + 1, date.getDate(), date.getHours(), date.getMinutes()];

test('preparation estimate uses 20 minutes plus 10 minutes per portion', () => {
    assert.equal(preparationMinutesForPortions(1), 30);
    assert.equal(preparationMinutesForPortions(3), 50);
    assert.equal(preparationMinutesForPortions(0), 0);
});

test('booking earliest arrival follows the 07:00 operating start before, at and after opening', () => {
    const before = new Date(2026, 11, 4, 6, 30);
    const opening = new Date(2026, 11, 4, 7, 0);
    const after = new Date(2026, 11, 4, 7, 10);

    assert.deepEqual(localTime(earliestPreparationStart(before)), [2026, 12, 4, 7, 0]);
    assert.deepEqual(localTime(earliestPreparationStart(opening)), [2026, 12, 4, 7, 0]);
    assert.deepEqual(localTime(earliestPreparationStart(after)), [2026, 12, 4, 7, 10]);
    assert.deepEqual(localTime(earliestBookingArrival(before, preparationMinutesForPortions(1))), [2026, 12, 4, 7, 30]);
    assert.deepEqual(localTime(earliestBookingArrival(opening, preparationMinutesForPortions(3))), [2026, 12, 4, 7, 50]);
});

test('booking preparation after closing moves to the next operating day', () => {
    const afterClose = new Date(2026, 11, 4, 22, 1);
    assert.deepEqual(localTime(earliestBookingArrival(afterClose, preparationMinutesForPortions(3))), [2026, 12, 5, 7, 50]);
});

test('booking earliest arrival uses the selected date and current time only for today', () => {
    const todayLate = new Date(2026, 11, 4, 21, 5, 0);
    const tomorrow = new Date(2026, 11, 4, 21, 5, 0);
    assert.deepEqual(localTime(earliestBookingArrivalForDate(todayLate, '2026-12-04', 30)), [2026, 12, 4, 21, 35]);
    assert.deepEqual(localTime(earliestBookingArrivalForDate(tomorrow, '2026-12-05', 30)), [2026, 12, 5, 7, 30]);
});
