// Render the PHP modal and load dashboard scripts in browser order.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '..');
const php = process.env.PHP_BINARY || (process.platform === 'win32' ? 'C:/xampp/php/php.exe' : 'php');
const dashboard = fs.readFileSync(path.join(root, 'website/renter/dashboard.php'), 'utf8');
assert(dashboard.includes("include 'payment_modal.php'") && dashboard.includes('assets/js/renter.js'));
assert(dashboard.indexOf("include 'payment_modal.php'") < dashboard.indexOf('assets/js/renter.js'));
for (const [slug, payee, amount] of [['north', 'north-house@upi', '123.45'], ['south', 'south-house@upi', '40.00']]) {
    const html = execFileSync(php, ['-r', "$dashboardPaymentModal=true; $_SESSION=['csrf'=>'test']; $_SERVER['REQUEST_URI']='/renter/dashboard.php'; require 'website/config.php'; include 'website/renter/payment_modal.php';"], {
        cwd: root, encoding: 'utf8', env: { ...process.env, RMS_WORKSPACE: slug, RMS_UPI_PAYEE: payee },
    });
    const nodes = new Map();
    const document = { body: { style: {} }, addEventListener() {}, getElementById(id) {
        if (!nodes.has(id)) nodes.set(id, { style: {}, parentElement: { style: {} } });
        return nodes.get(id);
    }};
    const context = vm.createContext({ TextEncoder, document, window: { innerWidth: 400, addEventListener() {} }, localStorage: { getItem() { return null; }, setItem() {} }, setInterval() {} });
    for (const file of ['vendor/toqr/toqr.js','payment-qr.js']) {
        vm.runInContext(fs.readFileSync(path.join(root, 'website/assets/js', file), 'utf8'), context);
    }
    for (const [, script] of html.matchAll(/<script>([\s\S]*?)<\/script>/g)) {
        if (/function (openPaymentModal|showOwnerScannerInline)\(/.test(script)) vm.runInContext(script, context);
    }
    vm.runInContext(fs.readFileSync(path.join(root, 'website/assets/js/renter.js'), 'utf8'), context);
    context.openPaymentModal(amount, 'Outstanding', 'total');
    const link = new URL(nodes.get('upiDeepLinkBtn').href);
    assert.equal(link.protocol, 'upi:');
    assert.equal(link.searchParams.get('pa'), payee);
    assert.equal(link.searchParams.get('am'), amount);
    for (const ownerScanner of [false, true]) {
        if (ownerScanner) context.showOwnerScannerInline();
        const encoded = nodes.get('dynamicQR').src;
        assert(encoded.startsWith('data:image/svg+xml;'));
        assert.equal(encoded, context.paymentQrImage(link.href));
    }
}
console.log('Dashboard QR, alternate scanner and deep link passed for two landlords.');
