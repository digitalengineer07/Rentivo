<?php
declare(strict_types=1);
require_once __DIR__ . '/accounting_store.php';
require_once __DIR__ . '/receipt_signing.php';

final class AccountingReconciler {
    public static function toPaise(string $amount): int {
        if ($amount !== trim($amount)) throw new InvalidArgumentException('Invalid decimal amount.');
        return accounting_paise($amount);
    }

    public static function fromPaise(int $paise): string {
        // Divide before taking the absolute value, including for PHP_INT_MIN.
        return ($paise < 0 ? '-' : '') . abs(intdiv($paise, 100)) . '.' .
            str_pad((string)abs($paise % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function reconcileRenter(mysqli $conn, int $renterId): array {
        return accounting_atomic($conn, static function () use ($conn, $renterId) {
            $user = accounting_query($conn, "SELECT advance_payment FROM users WHERE id=$renterId FOR UPDATE")->fetch_assoc();
            if (!$user) throw new InvalidArgumentException('Resident not found.');
            $invoices = $mismatches = $receiptPostings = $receiptBills = [];
            $signatureIssues = [];
            $wallet = $total = $applied = $outstanding = 0;
            $possibleLegacyDeposit = $postedDeposit = 0;
            foreach (['rent', 'electricity'] as $table) {
                $rows = accounting_query($conn, "SELECT * FROM $table WHERE user_id=$renterId ORDER BY id FOR UPDATE");
                foreach ($rows as $bill) {
                    $id = (int)$bill['id'];
                    $stored = self::toPaise($bill[$table === 'rent' ? 'rent_amount' : 'total_amount']);
                    $charge = $stored;
                    if ($table === 'electricity') {
                        $charge = 0;
                        foreach (['amount','rent_amount','maintenance','extra_charges','dues'] as $field) {
                            $charge += self::toPaise($bill[$field] ?? '0');
                        }
                        if ($stored !== $charge) $mismatches[] = ['bill_id'=>$id, 'bill_type'=>$table,
                            'field'=>'invoice total', 'drift_paise'=>$stored - $charge];
                    }
                    $invoices["$table-$id"] = ['bill_id'=>$id, 'bill_type'=>$table, 'status'=>$bill['status'],
                        'total_paise'=>$stored, 'charge_paise'=>$charge, 'paid_paise'=>0];
                }
            }

            // Adjustments modify the invoice in place. Replay the immutable deltas from the first
            // before-image, so a matching change to both the components and total is detectable.
            $adjusted = [];
            $events = accounting_query($conn, "SELECT reference,detail FROM accounting_events WHERE user_id=$renterId
                AND event_type='invoice_adjustment' ORDER BY id");
            foreach ($events as $event) {
                if (!preg_match('/^adjust-(rent|electricity)-(\d+)-[a-f0-9]{32}$/D', $event['reference'], $parts)) {
                    throw new UnexpectedValueException('Invalid invoice adjustment reference.');
                }
                $detail = json_decode($event['detail'], true, 512, JSON_THROW_ON_ERROR);
                $key = "$parts[1]-$parts[2]";
                $adjusted[$key] = ($adjusted[$key] ?? $detail['before']['total_paise']) + $detail['request']['delta_paise'];
            }
            foreach ($adjusted as $key=>$expected) {
                [$type, $id] = explode('-', $key);
                $stored = $invoices[$key]['total_paise'] ?? 0;
                if (!isset($invoices[$key]) || $stored !== $expected) $mismatches[] = ['bill_id'=>(int)$id,
                    'bill_type'=>$type, 'field'=>'adjusted total', 'drift_paise'=>$stored - $expected];
                if (isset($invoices[$key])) $invoices[$key]['charge_paise'] = $expected;
            }

            // Only posted ledger entries count. Submitted and rejected claims live in a separate table.
            $receipts = array_column(accounting_query($conn, "SELECT reference,received FROM accounting_receipts
                WHERE user_id=$renterId")->fetch_all(MYSQLI_ASSOC), 'received', 'reference');
            $reversals = accounting_query($conn, "SELECT h.original_reference, h.reversal_reference
                FROM accounting_reversals h WHERE EXISTS (
                    SELECT 1 FROM payments p WHERE p.user_id=$renterId AND
                    (p.sys_tx_id IN (h.original_reference,h.reversal_reference) OR
                    (COALESCE(p.sys_tx_id,'')='' AND h.original_reference=CONCAT('legacy-row-',p.id)))
                ) OR EXISTS (SELECT 1 FROM accounting_events e WHERE e.user_id=$renterId
                    AND e.event_type='receipt_reversed' AND e.reference=h.reversal_reference)");
            $reverseByOriginal = array_column($reversals->fetch_all(MYSQLI_ASSOC), 'reversal_reference', 'original_reference');
            $legCounts = $depositEvidence = [];
            $depositEvents = accounting_query($conn, "SELECT reference,detail,event_type FROM accounting_events
                WHERE user_id=$renterId AND event_type IN ('joining_split','security_deposit')");
            foreach ($depositEvents as $event) {
                $detail = json_decode($event['detail'], true, 512, JSON_THROW_ON_ERROR);
                $depositEvidence[$event['reference']] = self::toPaise($detail[$event['event_type'] === 'joining_split' ? 'security' : 'amount']);
            }
            $expectedDeposit = array_sum($depositEvidence);
            $payments = accounting_query($conn, "SELECT * FROM payments WHERE user_id=$renterId ORDER BY id");
            foreach ($payments as $payment) {
                $type = $payment['bill_type'];
                $id = (int)$payment['bill_id'];
                $reference = (string)$payment['sys_tx_id'];
                $amount = self::toPaise($payment['paid_amount'] ?? '0');
                $mode = strtolower($payment['payment_mode'] ?? '');
                $original = $reference !== '' ? $reference : 'legacy-row-' . $payment['id'];
                if ($mode === 'reversal' || str_starts_with($reference, 'REV-')) {
                    $key = json_encode([$payment['transaction_id'], $reference, $type, $id, $amount], JSON_THROW_ON_ERROR);
                    $legCounts[$key] = ($legCounts[$key] ?? 0) + 1;
                } else {
                    if ($type === 'security_deposit' && !isset($depositEvidence[$original])) $expectedDeposit += $amount;
                    if (isset($reverseByOriginal[$original])) {
                        foreach (accounting_reversal_legs($payment) as [$component, $billId, , $delta]) {
                            $key = json_encode([$original, $reverseByOriginal[$original], $component, $billId, $delta], JSON_THROW_ON_ERROR);
                            $legCounts[$key] = ($legCounts[$key] ?? 0) - 1;
                            if ($component === 'security_deposit') $expectedDeposit += $delta;
                        }
                    }
                }
                if (!empty($payment['verification_hash']) || isset($receipts[$reference])) {
                    $signature = generate_payment_hash($renterId, self::fromPaise($amount), $reference);
                    if (!hash_equals($signature, (string)$payment['verification_hash'])) {
                        // A signature alone cannot tell us the original amount. Keep this apart from numerical differences.
                        $signatureIssues[] = ['payment_id'=>(int)$payment['id'], 'bill_id'=>$id, 'bill_type'=>$type];
                    }
                }
                if ($type === 'advance') {
                    $wallet += $amount;
                    if (!isset($receipts[$reference]) && str_starts_with($reference, 'SYS_REC_') &&
                        $id === 0 && strpos($mode, 'extra') === false) {
                        $possibleLegacyDeposit += $amount;
                    }
                } elseif ($type === 'security_deposit') {
                    $postedDeposit += $amount;
                } elseif (in_array($type, ['rent','elec_rent','electricity'], true)) {
                    $table = $type === 'rent' ? 'rent' : 'electricity';
                    $key = "$table-$id";
                    $allocated = accounting_applied($payment);
                    if (isset($invoices[$key])) {
                        $invoices[$key]['paid_paise'] += $allocated;
                        if (isset($receipts[$reference]) && !isset($adjusted[$key]) && !isset($invoices[$key]['receipt_total_paise'])) {
                            $invoices[$key]['receipt_total_paise'] = self::toPaise($payment['total_amount']);
                        }
                    } else $mismatches[] = ['bill_id'=>$id, 'bill_type'=>$table, 'field'=>'posting without invoice',
                        'drift_paise'=>$allocated];
                    $receiptBills[$reference][$key] = ['bill_id'=>$id, 'bill_type'=>$table];
                }
                if ($reference !== '') {
                    // The negative wallet leg funds this transfer. The positive allocations must sum to the receipt.
                    if (!($type === 'advance' && $amount < 0 && $mode === 'advance wallet auto-deduction')) {
                        $receiptPostings[$reference] = ($receiptPostings[$reference] ?? 0) + $amount;
                    }
                }
            }
            foreach ($legCounts as $key => $count) {
                if ($count === 0) continue;
                [$original, $reverse, $type, $id, $delta] = json_decode($key, true, 512, JSON_THROW_ON_ERROR);
                $mismatches[] = ['field'=>$count < 0 ? 'missing reversal leg' : 'excess reversal leg',
                    'original_reference'=>$original, 'reference'=>$reverse, 'bill_type'=>$type,
                    'bill_id'=>$id, 'count'=>abs($count), 'drift_paise'=>$count * $delta];
            }
            if ($postedDeposit !== $expectedDeposit) $mismatches[] = ['field'=>'deposit liability',
                'drift_paise'=>$postedDeposit - $expectedDeposit];
            foreach ($receipts as $reference=>$received) {
                $drift = ($receiptPostings[$reference] ?? 0) - self::toPaise($received);
                if ($drift !== 0) {
                    $bills = array_values($receiptBills[$reference] ?? []);
                    $mismatches[] = ['field'=>'receipt allocations', 'reference'=>$reference,
                        'drift_paise'=>$drift, 'bills'=>$bills] + (count($bills) === 1 ? $bills[0] : []);
                }
            }
            foreach ($invoices as $invoice) {
                $charge = $invoice['charge_paise'];
                $paid = $invoice['paid_paise'];
                $expected = accounting_status($charge, $paid);
                $scope = ['bill_id'=>$invoice['bill_id'], 'bill_type'=>$invoice['bill_type']];
                if (isset($invoice['receipt_total_paise']) && $invoice['total_paise'] !== $invoice['receipt_total_paise']) {
                    $mismatches[] = $scope + ['field'=>'invoice total at posting',
                        'drift_paise'=>$invoice['total_paise'] - $invoice['receipt_total_paise']];
                }
                if ($invoice['status'] !== $expected) {
                    $implied = $invoice['status'] === 'Paid' ? $charge : ($invoice['status'] === 'Due' ? 0 : $paid);
                    $mismatches[] = $scope + ['field'=>'payment status', 'stored'=>$invoice['status'],
                        'expected'=>$expected, 'drift_paise'=>$implied - $paid];
                }
                if ($paid < 0 || $paid > $charge) $mismatches[] = $scope +
                    ['field'=>'payment outside invoice balance', 'drift_paise'=>$paid - max(0, min($charge, $paid))];
                $total += $charge;
                $applied += $paid;
                $outstanding += max(0, $charge - $paid);
            }
            $storedWallet = self::toPaise($user['advance_payment'] ?? '0');
            // Match the existing deposit fallback only in the absence of explicit deposit postings.
            $legacyDeposit = $postedDeposit === 0 ? max(0, $possibleLegacyDeposit) : 0;
            $wallet -= $legacyDeposit;
            if ($storedWallet !== $wallet) $mismatches[] = ['field'=>'wallet credit', 'drift_paise'=>$storedWallet - $wallet];
            if ($wallet < 0) $mismatches[] = ['field'=>'negative wallet balance', 'drift_paise'=>$wallet];
            $net = max(0, $outstanding - max(0, $storedWallet));
            return ['is_balanced'=>!$mismatches && !$signatureIssues, 'mismatches'=>$mismatches,
                'signature_issues'=>$signatureIssues, 'invoices'=>$invoices,
                'total_paise'=>$total, 'paid_paise'=>$applied, 'gross_due_paise'=>$outstanding,
                'deposit_liability_paise'=>$expectedDeposit + $legacyDeposit, 'posted_deposit_paise'=>$postedDeposit + $legacyDeposit,
                'wallet_paise'=>$wallet, 'stored_wallet_paise'=>$storedWallet, 'legacy_deposit_paise'=>$legacyDeposit,
                'posting_net_payable_paise'=>max(0, $outstanding - max(0, $wallet)), 'net_payable_paise'=>$net,
                'net_payable'=>self::fromPaise($net)];
        });
    }
}
