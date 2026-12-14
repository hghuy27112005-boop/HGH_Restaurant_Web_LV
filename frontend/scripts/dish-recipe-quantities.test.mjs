import test from 'node:test';
import assert from 'node:assert/strict';
import { mergeRecipeQuantities, hasCompleteRecipeQuantities, fixedQuantityMismatches } from '../src/pages/Admin/dishRecipeQuantities.js';

const beef = { ingredient_id: 12, name_vi: 'Nạm bò', quantity_unit: 'g', quantity_category: 'protein' };

test('saved blank fields receive AI suggestions when a draft is reopened', () => {
    const merged = mergeRecipeQuantities([beef], [beef], { 12: { low: '', standard: '', high: '' } }, { 12: { low: 50, standard: 80, high: 120 } });
    assert.deepEqual(merged[12], { low: 50, standard: 80, high: 120 });
    assert.equal(hasCompleteRecipeQuantities([beef], merged), true);
});

test('confirming again preserves entered amounts and fills only missing cells', () => {
    const merged = mergeRecipeQuantities([beef], [beef], { 12: { low: '55', standard: '90', high: '' } }, { 12: { low: 50, standard: 80, high: 120 } });
    assert.deepEqual(merged[12], { low: '55', standard: '90', high: 120 });
});

test('a newly created inventory ID keeps the amounts entered under its draft key', () => {
    const old = { name_vi: 'Nạm bò', ingredient_id: null, _quantityKey: 'draft-2', quantity_unit: 'g' };
    const merged = mergeRecipeQuantities([beef], [old], { 'draft-2': { low: 30, standard: 60, high: 90 } });
    assert.deepEqual(merged[12], { low: 30, standard: 60, high: 90 });
});

test('AI failure leaves existing values and a manual editor for missing amounts', () => {
    const noodles = { ingredient_id: 20, name_vi: 'Hủ tiếu', quantity_unit: 'g', quantity_category: 'starch' };
    const merged = mergeRecipeQuantities([beef, noodles], [beef], { 12: { low: 40, standard: 60, high: 80 } });
    assert.deepEqual(merged[12], { low: 40, standard: 60, high: 80 });
    assert.deepEqual(merged[20], { low: '', standard: '', high: '' });
    assert.equal(hasCompleteRecipeQuantities([beef, noodles], merged), false);
});

test('fixed-price dishes use one standard amount and incompatible units are not carried over', () => {
    assert.deepEqual(mergeRecipeQuantities([beef], [beef], {}, { 12: { low: 50, standard: 80, high: 120 } }, true)[12], { low: 80, standard: 80, high: 80 });
    const changed = { ...beef, quantity_unit: 'ml' };
    assert.deepEqual(mergeRecipeQuantities([changed], [beef], { 12: { low: 40, standard: 60, high: 80 } })[12], { low: '', standard: '', high: '' });
});

test('a fixed broth with 260/270/280 is named as a fixed-quantity mismatch, not a missing draft', () => {
    const broth = {ingredient_id:108,quantity_category:'fixed',name_vi:'Nước hầm xương'};
    assert.deepEqual(fixedQuantityMismatches([broth],{108:{low:260,standard:270,high:280}}),[broth]);
    assert.deepEqual(fixedQuantityMismatches([broth],{108:{low:'270',standard:270,high:'270'}}),[]);
    assert.deepEqual(fixedQuantityMismatches([{...broth,quantity_category:'other'}],{108:{low:260,standard:270,high:280}}),[]);
});
