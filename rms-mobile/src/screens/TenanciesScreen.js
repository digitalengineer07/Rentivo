import React, { useEffect, useRef, useState } from 'react';
import { Alert, Pressable, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import api, { serverUrl } from '../api';

function Button({ title, onPress, disabled }) {
  return <Pressable accessibilityRole="button" disabled={disabled} onPress={onPress}
    style={[styles.button, disabled && { opacity: 0.5 }]}><Text style={styles.buttonText}>{title}</Text></Pressable>;
}

function Field({ label, value, change, numeric }) {
  return <View><Text style={styles.label}>{label}</Text>
    <TextInput accessibilityLabel={label} style={styles.input} value={value} onChangeText={change}
      keyboardType={numeric ? 'decimal-pad' : 'default'} /></View>;
}

function Departure({ row, save, busy }) {
  const [form, setForm] = useState({ reading: '', rate: '8', charges: '0', reason: '', reference: '' });
  const field = (key, label, numeric = false) => <Field label={label} value={form[key]} numeric={numeric}
    change={value => setForm(old => ({ ...old, [key]: value }))} />;
  const confirm = () => Alert.alert('Confirm completed refund', 'Apply ₹' + row.applied +
    ' to invoices and record ₹' + row.refund + ' already refunded externally?', [
    { text: 'Cancel', style: 'cancel' },
    { text: 'Record settlement', onPress: () => save({ action: 'settle', resident: row.id,
      reference: form.reference, confirmed: true, applied: row.applied, refund: row.refund }) },
  ]);
  return <View style={styles.card}>
    <Text style={styles.title}>{row.name} · {row.room_no}</Text>
    <Text>{row.move_out_date}</Text>
    {row.refunded != null ? <Text>Settled · Refunded ₹{row.refunded}</Text> : <>
      <Text>Deposit ₹{row.deposit} · Wallet ₹{row.wallet} · Due ₹{row.applied}</Text>
      {row.needs_bill ? <>
        {field('reading', 'Closing reading', true)}{field('rate', 'Rate per unit', true)}
        {field('charges', 'Deductions (₹)', true)}{field('reason', 'Reason')}
        <Button disabled={busy} title="Issue final bill" onPress={() => save({ ...form, action: 'final', resident: row.id })} />
      </> : row.pending_claim ? <Text>Review pending payments on the website before collecting or refunding money.</Text>
        : Number(row.refund) < 0 ? <Text>Collect ₹{row.refund.slice(1)} in Properties &amp; Settlements on the website.</Text> : <>
        {field('reference', 'Completed refund reference')}
        <Button title={'Record refund · ₹' + row.refund} disabled={busy} onPress={confirm} />
      </>}
    </>}
  </View>;
}

export default function TenanciesScreen({ navigation }) {
  const [portfolio, setPortfolio] = useState({ properties: [], units: [], departures: [] });
  const [name, setName] = useState('');
  const [rooms, setRooms] = useState({});
  const [busy, setBusy] = useState(false);
  const locked = useRef(false);
  const load = async action => {
    if (locked.current) return;
    locked.current = true;
    setBusy(true);
    const url = serverUrl('/api/admin/tenancies.php');
    try {
      if (action) {
        await api.post(url, action);
        setName('');
        setRooms({});
      }
      setPortfolio((await api.get(url)).data);
    } catch (error) {
      Alert.alert('Properties', error.response?.data?.message || 'Refresh to check the latest records.');
    } finally {
      locked.current = false;
      setBusy(false);
    }
  };
  useEffect(() => { load(); }, []);
  return <SafeAreaView style={{ flex: 1, backgroundColor: '#F6F6FC' }}>
    <ScrollView contentContainerStyle={styles.page} keyboardShouldPersistTaps="handled" automaticallyAdjustKeyboardInsets>
      <Pressable onPress={() => navigation.goBack()}><Text style={styles.label}>‹ Dashboard</Text></Pressable>
      <Text style={styles.heading}>Properties &amp; settlements</Text>
      <View style={styles.card}>
        <Field label="Property name" value={name} change={setName} />
        <Text>Default deposit · One month of rent</Text>
        <Button title="Add property" disabled={busy || !name.trim()} onPress={() => load({ action: 'property', name, policy: 'rent' })} />
      </View>
      {portfolio.properties.map(p => <View style={styles.card} key={p.id}>
        <Text style={styles.title}>{p.name}</Text>
        {portfolio.units.filter(u => u.property_id === p.id).map(u =>
          <Text key={u.id}>{u.room_no} · {u.occupant || 'Available'}</Text>)}
        <Field label="Flat number" numeric value={rooms[p.id] || ''} change={room => setRooms({ ...rooms, [p.id]: room })} />
        <Button title="Add unit" disabled={busy || !rooms[p.id]} onPress={() => load({ action: 'unit', property: p.id, room: rooms[p.id] })} />
      </View>)}
      {portfolio.departures.map(row => <Departure key={row.id} row={row} busy={busy} save={load} />)}
      <Button title="Refresh" disabled={busy} onPress={() => load()} />
    </ScrollView>
  </SafeAreaView>;
}

const styles = StyleSheet.create({
  page: { padding: 20, gap: 16 },
  heading: { fontSize: 25, fontWeight: '800', color: '#191934' },
  title: { fontSize: 18, fontWeight: '700', color: '#191934' },
  card: { padding: 18, borderRadius: 18, backgroundColor: 'white', gap: 12 },
  label: { color: '#5134CB', fontWeight: '700', paddingVertical: 8 },
  input: { minHeight: 48, borderWidth: 1, borderColor: '#D7D5EA', borderRadius: 12, padding: 12, color: '#191934' },
  button: { padding: 14, backgroundColor: '#6045E8', borderRadius: 12, alignItems: 'center' },
  buttonText: { color: 'white', fontWeight: '700' },
});
