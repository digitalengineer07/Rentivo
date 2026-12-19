"""Decode the locally rendered QR modules with an independent offline scanner (OpenCV)."""
import re
import subprocess
from pathlib import Path
from urllib.parse import unquote

import cv2
import numpy as np

root = Path(__file__).resolve().parents[1]
render = """
global.window = global;
global.document = {addEventListener() {}};
const fs = require('node:fs');
require('./website/assets/js/vendor/toqr/toqr.js');
require('node:vm').runInThisContext(fs.readFileSync('website/assets/js/payment-qr.js','utf8'));
console.log(paymentQrImage(process.argv[1]));
"""
for payee, amount in [('north-house@upi','123.45'), ('south-house@upi','40.00')]:
    uri = f'upi://pay?pa={payee}&pn=Test%20House&cu=INR&am={amount}'
    svg = unquote(subprocess.check_output(['node','-e',render,uri], cwd=root, text=True))
    side = int(re.search(r'viewBox="0 0 (\d+) \d+"',svg)[1])
    pixels = np.full((side,side), 255, dtype=np.uint8)
    for x, y in re.findall(r'M(\d+) (\d+)h1v1h-1z',svg):
        pixels[int(y),int(x)] = 0
    image = cv2.resize(pixels,None,fx=8,fy=8,interpolation=cv2.INTER_NEAREST)
    decoded, _, _ = cv2.QRCodeDetector().detectAndDecode(image)
    assert decoded == uri, f'QR payload differs for {payee}'
print('Two local UPI images decoded with correct payees and amounts.')
