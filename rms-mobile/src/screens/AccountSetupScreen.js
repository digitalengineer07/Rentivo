import React, { useRef, useState } from 'react';
import { Keyboard, StyleSheet, Text } from 'react-native';
import * as Clipboard from 'expo-clipboard';
import { AuthButton, AuthField, AuthLayout, AuthNotice } from '../components/AuthLayout';
import { localVerification, verifyLandlord, activateResident, findWorkspace, normalizeLandlordId, rememberLandlord, selectWorkspace, setSession, signupWorkspace, workspaceLookupEnabled } from '../api';

export default function AccountSetupScreen({ route, navigation }) {
  const admin = route.params?.role === 'admin';
  const [landlordId, setLandlordId] = useState(route.params?.landlordId || '');
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [delivery, setDelivery] = useState('');
  const [challenge, setChallenge] = useState('');
  const [otp, setOtp] = useState('');
  const verify = async () => {
    if (inFlight.current) return;
    inFlight.current = true;
    setBusy(true);
    setError('');
    try {
      const result = await verifyLandlord(challenge ? { challenge, otp } : { email });
      if (result.challenge) { setDelivery(result.delivery); setChallenge(result.challenge); }
      else setCode(result.activation_code);
    } catch (failure) {
      setError(failure.response?.data?.message || failure.message);
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  };
  const [code, setCode] = useState('');
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [created, setCreated] = useState(null);
  const [copied, setCopied] = useState(false);
  const inFlight = useRef(false);
  const confirmationInput = useRef(null);

  const submit = async () => {
    if (inFlight.current) return;
    let id;
    try {
      if (!admin) id = normalizeLandlordId(landlordId);
    } catch (failure) {
      setError(failure.message);
      return;
    }
    const secret = code.trim().toLowerCase();
    if (!/^[a-f0-9]{48}$/.test(secret)) {
      setError(admin ? 'Enter the private activation code.' : 'Enter the one-time invite code.');
      return;
    }
    if (admin && !/^[A-Za-z0-9_.-]{3,50}$/.test(username.trim())) {
      setError('Choose a username of 3–50 letters, numbers, periods, underscores or hyphens.');
      return;
    }
    if (password.length < 12 || password !== confirmation) {
      setError('Use at least 12 characters and enter the same password twice.');
      return;
    }
    inFlight.current = true;
    setBusy(true);
    setError('');
    try {
      if (admin) {
        const result = await signupWorkspace({ activation_code: secret, ...(localVerification ? {phone} : {}), username: username.trim(), password });
        if (navigation.isFocused()) {
          Keyboard.dismiss();
          setCode('');
          setPassword('');
          setConfirmation('');
          setCreated(result);
        }
        return;
      }
      const workspace = workspaceLookupEnabled ? await findWorkspace(id) : null;
      if (!navigation.isFocused()) return;
      const result = await activateResident(workspace, { id, invite_code: secret, password });
      if (navigation.isFocused()) {
        selectWorkspace(workspace);
        setSession(result);
        rememberLandlord(id);
        navigation.reset({ index: 1, routes: [{ name: 'Login' }, { name: 'ResidentDashboard', params: { token: result.token } }] });
      }
    } catch (failure) {
      setError(failure.response?.data?.message || failure.message);
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  };

  if (admin && localVerification && !code && !created) {
    return <AuthLayout admin title="Verify landlord account" onBack={() => navigation.goBack()}
      description={challenge ? (delivery === 'email' ? 'Check your email for the six-digit code.' : 'Read the six-digit code in your local MalikSync outbox.') : 'Enter your development email.'}>
      {challenge ? <AuthField label="Verification code" icon="key-outline" maxLength={6} value={otp} onChangeText={setOtp} />
        : <AuthField label="Email" icon="mail-outline" autoCapitalize="none" value={email} onChangeText={setEmail} />}
      <AuthNotice error>{error}</AuthNotice>
      <AuthButton busy={busy} title={challenge ? 'Verify' : 'Request code'} onPress={verify} />
      {!!challenge && <AuthButton secondary title="Start again" onPress={() => { setOtp(''); setChallenge(''); }} />}
    </AuthLayout>;
  }

  if (created) {
    const continueToDashboard = () => {
      selectWorkspace(created.workspace);
      setSession(created);
      navigation.reset({ index: 1, routes: [{ name: 'Login' }, { name: 'AdminDashboard' }] });
    };
    const copy = async () => {
      try {
        if (!await Clipboard.setStringAsync(created.id)) throw new Error();
        setCopied(true);
        setError('');
      } catch {
        setError('Unable to copy. Press and hold the ID to select it.');
      }
    };
    return (
      <AuthLayout admin title="Landlord account ready"
        description="Share this ID with renters so they can find your workspace." onBack={continueToDashboard}>
        <Text style={styles.label}>Your Landlord ID</Text>
        <Text selectable style={styles.id}>{created.id}</Text>
        <AuthNotice error>{error}</AuthNotice>
        <AuthButton title={copied ? 'Copied' : 'Copy Landlord ID'} secondary onPress={copy} />
        <AuthButton title="Continue to dashboard" onPress={continueToDashboard} />
      </AuthLayout>
    );
  }

  return (
    <AuthLayout
      admin={admin}
      title={admin ? 'Create landlord account' : 'Set up resident account'}
      description={admin && localVerification ? 'Choose your credentials.' : admin ? 'Use the private activation code issued for your workspace.' : 'Use the one-time invite code from your landlord to set your password.'}
      onBack={() => navigation.goBack()}
    >
      {!admin && (
        <AuthField label="Landlord ID" icon="business-outline" placeholder="7K4M2Q"
          value={landlordId} onChangeText={setLandlordId} autoCapitalize="characters" maxLength={13} editable={!busy} />
      )}
      {!(admin && localVerification) && <AuthField label={admin ? 'Private activation code' : 'One-time invite code'} icon="key-outline"
        value={code} onChangeText={setCode} maxLength={48} secureTextEntry editable={!busy} />}
      {admin && localVerification && <AuthField label="Mobile number" icon="call-outline" value={phone}
        onChangeText={setPhone} keyboardType="phone-pad" editable={!busy} />}
      {admin && (
        <AuthField label="Username" icon="person-outline" value={username} onChangeText={setUsername}
          autoComplete="username" maxLength={50} editable={!busy} />
      )}
      <AuthField label="New password" icon="lock-closed-outline" placeholder="At least 12 characters"
        value={password} onChangeText={setPassword} secureTextEntry autoComplete="new-password"
        editable={!busy} returnKeyType="next" submitBehavior="submit" onSubmitEditing={() => confirmationInput.current?.focus()} />
      <AuthField label="Confirm password" icon="lock-closed-outline"
        value={confirmation} onChangeText={setConfirmation} inputRef={confirmationInput}
        secureTextEntry autoComplete="new-password" editable={!busy} returnKeyType="go" submitBehavior="submit" onSubmitEditing={submit} />
      <AuthNotice error>{error}</AuthNotice>
      <AuthButton title={admin ? 'Create account' : 'Activate account'} onPress={submit} busy={busy} />
    </AuthLayout>
  );
}

const styles = StyleSheet.create({
  label: { textAlign: 'center', color: '#3C3458', fontWeight: '700', fontSize: 15 },
  id: { textAlign: 'center', color: '#3730A3', fontWeight: '800', fontSize: 30, letterSpacing: 4 },
});
