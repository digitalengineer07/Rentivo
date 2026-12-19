function paymentQrImage(uri) {
    const modules = window.toQR(uri);
    const size = Math.sqrt(modules.length);
    let path = '';
    for (let i = 0; i < modules.length; i++) {
        if (modules[i]) path += 'M' + (i % size + 4) + ' ' + (Math.floor(i / size) + 4) + 'h1v1h-1z';
    }
    const side = size + 8;
    const svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + side + ' ' + side +
        '" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="white"/><path d="' + path + '"/></svg>';
    return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
}
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('img[data-payment-qr]').forEach(image => {
        image.src = paymentQrImage(image.dataset.paymentQr);
    });
});
