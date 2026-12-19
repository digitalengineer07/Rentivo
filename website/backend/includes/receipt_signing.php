<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/accounting.php';

function generate_payment_hash($user_id, $amount, $sys_tx_id): string {
    if (PAYMENT_SECRET_KEY === '') throw new RuntimeException('Configure the receipt signing secret.');
    $decimal = accounting_decimal(accounting_paise($amount));
    return hash_hmac('sha256', $user_id . '_' . $decimal . '_' . $sys_tx_id, PAYMENT_SECRET_KEY);
}
