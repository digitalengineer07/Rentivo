const MAX_PAISE = 9999999999;

function paise(value) {
  const match = /^(\d{1,10})(?:\.(\d{1,2}))?$/.exec(String(value).trim());
  return match ? Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0')) : null;
}

function formatPaise(amount) {
  if (amount == null) return '—';
  return Math.floor(amount / 100).toLocaleString('en-IN') + '.' + String(amount % 100).padStart(2, '0');
}

function previewBill(previous, current, rate, rent, maintenance, extras) {
  const readings = [previous, current].map(value => String(value).trim());
  if (readings.some(v => !/^\d{1,10}$/.test(v) || Number(v) > 2147483647)) {
    return { error: 'Enter a whole meter reading, including zero if applicable.' };
  }
  const unitsConsumed = Number(current) - Number(previous);
  if (unitsConsumed < 0) return { error: 'Reading cannot be lower than the previous reading.' };
  const amounts = [rate, rent, maintenance, extras === '' ? '0' : extras].map(paise);
  if (amounts.some(v => v == null || v > MAX_PAISE)) {
    return { error: 'Enter non-negative amounts with up to two decimal places.' };
  }
  const [unitPrice, rentAmount, maintenanceAmount, extraVal] = amounts;
  const electricityCost = unitsConsumed * unitPrice;
  const fixed = rentAmount + maintenanceAmount;
  const totalPayable = electricityCost + fixed + extraVal;
  if (!Number.isSafeInteger(totalPayable) || totalPayable > MAX_PAISE) {
    return { error: 'The invoice exceeds the supported amount.' };
  }
  return { currentReadingVal: Number(current), unitsConsumed, electricityCost, fixed, extraVal, totalPayable };
}

function cashTrend(value) {
  if (!Number.isFinite(value)) return 'No previous month comparison';
  return (value > 0 ? '+' : '') + value.toFixed(1) + '% cash this month vs last month';
}

module.exports = { previewBill, formatPaise, cashTrend };
