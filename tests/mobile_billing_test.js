const assert = require('node:assert/strict');
const test = require('node:test');
const { previewBill, formatPaise, cashTrend } = require('../rms-mobile/src/billingAmounts');

test('unchanged meter including zero has no consumption', () => {
  for (const reading of ['0', '501']) {
    const bill = previewBill(reading, reading, '8.00', '10000.01', '500.25', '');
    assert.equal(bill.electricityCost, 0);
    assert.equal(bill.totalPayable, 1050026);
    assert.equal(bill.currentReadingVal, Number(reading));
  }
});

test('reject invalid readings before submitting', () => {
  for (const value of ['', '-1', '501.9', '501x', '5e3', '2147483648', '499']) {
    assert.ok(previewBill(500, value, '8', '10', '1', '').error);
  }
});

test('exact paise for fractional rates and extras', () => {
  const bill = previewBill(500, '503', '8.01', '10000.01', '500.25', '0.03');
  assert.equal(bill.electricityCost, 2403);
  assert.equal(bill.totalPayable, 1052432);
  assert.equal(formatPaise(bill.totalPayable), '10,524.32');
  assert.equal(formatPaise(1), '0.01');
});

test('invalid amounts or excessive invoice totals cannot be submitted', () => {
  for (const value of ['100.999', '-1', '1e4', '9x', '99999999.99']) {
    assert.ok(previewBill(0, '2', value, '10', '1', '').error);
  }
});

test('cash comparison follows API data and handles absent baseline', () => {
  assert.match(cashTrend(8.3), /^\+8\.3%/);
  assert.match(cashTrend(-20), /^-20\.0%/);
  assert.match(cashTrend(0), /^0\.0%/);
  assert.doesNotMatch(cashTrend(null), /%/);
});
