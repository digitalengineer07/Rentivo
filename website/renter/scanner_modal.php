<script src="../assets/js/vendor/toqr/toqr.js"></script>
<script src="../assets/js/payment-qr.js"></script>
<div id="scannerModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.6); backdrop-filter: blur(4px); z-index: 10000; align-items: center; justify-content: center; padding: 16px;">
    <div class="panel animate-up" style="max-width: 440px; width: 100%; background: white; text-align: center; padding: 32px 24px 24px 24px; border-radius: 24px; box-shadow: 0 24px 60px rgba(0,0,0,0.1);">
        
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px;">
            <h2 style="font-size: 22px; font-weight: 800; color: #1e293b; margin: 0; letter-spacing: -0.5px;">Owner's Scanner</h2>
            <i class='bx bx-x' onclick="closeScannerModal()" style="font-size: 26px; cursor: pointer; color: #64748b; padding: 4px; border-radius: 50%; transition: background 0.2s;"></i>
        </div>

        <div style="background: #f1f5f9; padding: 32px 20px; border-radius: 20px; margin-bottom: 24px;">
            <div style="display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 24px;">
                <span style="font-size: 19px; color: #334155; font-weight: 500; font-family: sans-serif;"><?= htmlspecialchars(HOUSE_NAME, ENT_QUOTES, "UTF-8") ?></span>
            </div>
            
            <div style="background: white; padding: 16px; border-radius: 20px; display: inline-block; margin-bottom: 24px; box-shadow: 0 8px 30px rgba(0,0,0,0.06);">
                <img data-payment-qr="<?= htmlspecialchars("upi://pay?pa=" . rawurlencode(RMS_UPI_PAYEE) . "&cu=INR", ENT_QUOTES, 'UTF-8') ?>" alt="Owner Scanner" style="width: 220px; height: 220px; display: block; border-radius: 12px; object-fit: contain;">
            </div>
            
            <p style="font-size: 15px; color: #475569; font-weight: 500; margin: 0 0 24px 0;">UPI ID: <?= htmlspecialchars(RMS_UPI_PAYEE, ENT_QUOTES, "UTF-8") ?></p>
            <p style="font-size: 15px; color: #64748b; margin: 0; font-weight: 400;">Scan to pay with any UPI app</p>
        </div>

        <p style="font-size: 13px; color: #64748b; margin: 0; font-weight: 500;">Fixed GPay scanner for manual amount entry.</p>
    </div>
</div>

<style>
    .bx-x:hover {
        background: #f1f5f9;
        color: #0f172a !important;
    }

        .mb-nav-center {
            width: 52px;
            height: 52px;
            border-radius: 50%;
            background: #624BFF;
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 28px;
            box-shadow: 0 6px 16px rgba(98, 75, 255, 0.4);
            cursor: pointer;
            margin-top: -24px;
            border: 4px solid var(--white, #FFFFFF);
            transition: transform 0.2s;
        }
        .dark-theme .mb-nav-center {
            border-color: #111827;
        }

</style>
