import test from 'node:test';
import assert from 'node:assert/strict';
import {budgetThousandsCeil} from '../src/pages/Admin/dishBudgetFormat.js';
test('budget display uses exact upward rounding in thousands with at most two decimals', () => {
    assert.equal(budgetThousandsCeil('23000'), '23');
    assert.equal(budgetThousandsCeil('23000.000001'), '23,01');
    assert.equal(budgetThousandsCeil('23450.000000'), '23,45');
    assert.equal(budgetThousandsCeil('23450.000001',true), '23.46');
    assert.equal(budgetThousandsCeil('23999.99',true), '24');
    assert.equal(budgetThousandsCeil('0'), '0');
    assert.equal(budgetThousandsCeil(null), null);
});
