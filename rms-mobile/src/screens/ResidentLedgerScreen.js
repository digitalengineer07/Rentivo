import React, { useCallback, useState } from 'react';
import { Alert, Linking, SafeAreaView, ScrollView, StyleSheet, Text, TextInput, TouchableOpacity } from 'react-native';
import { useFocusEffect } from '@react-navigation/native';
import api, { serverUrl } from '../api';

const endpoint = () => serverUrl('/api/resident/ledger.php');

export default function ResidentLedgerScreen({ navigation, route }) {
  const isPayment = route.name === 'ResidentPay';
  const [ledger, setLedger] = useState(null);
  const [error, setError] = useState('');
  const [amount, setAmount] = useState('');
  const [utr, setUtr] = useState('');
  const [busy, setBusy] = useState(false);

  const refresh = useCallback(async () => {
    setError('');
    try {
      const { data } = await api.get(endpoint());
      setLedger(data);
    } catch (failure) {
      setLedger(null);
      setError(failure.response?.data?.message || 'Could not load the ledger.');
    }
  }, []);
  useFocusEffect(useCallback(() => { refresh(); }, [refresh]));

  const valid = /^\d+(\.\d{1,2})?$/.test(amount) && Number(amount) > 0 && Number(amount) <= Number(ledger?.due);
  const openUpi = async () => {
    const uri = 'upi://pay?pa=' + encodeURIComponent(ledger.payee)
      + '&pn=' + encodeURIComponent(ledger.payee_name) + '&cu=INR&am=' + encodeURIComponent(amount);
    try { await Linking.openURL(uri); }
    catch { Alert.alert('UPI app unavailable', 'Use the displayed UPI ID in your payment app.'); }
  };
  const submit = async () => {
    if (busy || !valid || !/^\d{12}$/.test(utr)) return;
    setBusy(true);
    try {
      const { data } = await api.post(endpoint(), { amount, utr });
      setUtr('');
      setAmount('');
      Alert.alert('Claim submitted', data.reference + ' is pending admin verification.');
      await refresh();
    } catch (failure) {
      Alert.alert('Unable to submit', failure.response?.data?.message || 'Check your connection and retry.');
    } finally { setBusy(false); }
  };

  return (
    <SafeAreaView style={styles.screen}>
      <ScrollView contentContainerStyle={styles.content}>
        <TouchableOpacity onPress={() => navigation.goBack()}><Text style={styles.link}>Back</Text></TouchableOpacity>
        <Text style={styles.title}>{isPayment ? 'Pay Dues' : 'My Bills'}</Text>
        {!!error && <Text accessibilityRole="alert">{error}</Text>}
        <TouchableOpacity onPress={refresh}><Text style={styles.link}>Refresh</Text></TouchableOpacity>
        {ledger && <Text style={styles.title}>Outstanding ₹{ledger.due}</Text>}
        {!isPayment && ledger?.bills.map(bill => (
          <Text key={bill.type + bill.id} style={styles.card}>{bill.month} · {bill.status}{'\n'}Bill ₹{bill.amount} · Remaining ₹{bill.due}</Text>
        ))}
        {!isPayment && ledger?.bills.length === 0 && <Text>No bills yet.</Text>}
        {isPayment && ledger && <>
          <Text>Pay to {ledger.payee} and submit the reference after sending payment.</Text>
          <TextInput style={styles.card} accessibilityLabel="Payment amount" placeholder="Amount in rupees" keyboardType="decimal-pad" value={amount} onChangeText={setAmount} />
          <TouchableOpacity disabled={!valid || busy} onPress={openUpi}><Text style={valid ? styles.link : styles.disabled}>Open UPI app</Text></TouchableOpacity>
          <TextInput style={styles.card} accessibilityLabel="UPI transaction reference" placeholder="12-digit transaction reference" keyboardType="number-pad" maxLength={12} value={utr} onChangeText={setUtr} />
          <TouchableOpacity disabled={!valid || busy || !/^\d{12}$/.test(utr)} onPress={submit}>
            <Text style={valid && !busy && /^\d{12}$/.test(utr) ? styles.link : styles.disabled}>{busy ? 'Submitting…' : 'Submit payment claim'}</Text>
          </TouchableOpacity>
          <Text style={styles.title}>Recent claims</Text>
          {ledger.claims.map(claim => <Text key={claim.sys_tx_id || claim.transaction_id} style={styles.card}>₹{claim.amount} · {claim.status}{'\n'}Reference {claim.transaction_id}</Text>)}
        </>}
      </ScrollView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: '#F8FAFC' },
  content: { padding: 24, gap: 14 },
  title: { color: '#0F172A', fontSize: 21, fontWeight: '700' },
  card: { padding: 14, backgroundColor: '#FFFFFF', borderRadius: 12, color: '#0F172A' },
  link: { color: '#5E4BF5', fontWeight: '700', paddingVertical: 8 },
  disabled: { color: '#64748B', paddingVertical: 8 },
});
