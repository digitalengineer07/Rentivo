import React, { useEffect, useRef, useState } from 'react';
import { Pressable, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { AuthButton, AuthField, AuthLayout, AuthNotice } from '../components/AuthLayout';
import { findWorkspace, loginWorkspace, rememberLandlord, rememberedLandlord, selectWorkspace, setSession, workspaceLookupEnabled, localVerification, localEmailSignIn } from '../api';

export default function LoginFormScreen({ route, navigation }) {
  const admin = route.params?.role === 'admin';
  const [landlordId, setLandlordId] = useState(route.params?.landlordId || '');
  const [username, setUsername] = useState(route.params?.username || '');
  const [password, setPassword] = useState('');
  const [visible, setVisible] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const usernameInput = useRef(null);
  const passwordInput = useRef(null);
  const inFlight = useRef(false);
  const landlordEdited = useRef(false);

  useEffect(() => {
    if (route.params?.signupComplete) {
      setUsername(route.params.username || '');
      setLandlordId(route.params.landlordId || '');
      setPassword('');
      setError('');
    }
  }, [route.params]);

  useEffect(() => {
    if (admin || !workspaceLookupEnabled || route.params?.landlordId) return;
    let active = true;
    rememberedLandlord().then(id => {
      if (active && id && !landlordEdited.current) setLandlordId(id);
    });
    return () => { active = false; };
  }, [admin, route.params?.landlordId]);

  const signIn = async () => {
    if (inFlight.current) return;
    if (!username.trim() || !password) {
      setError(localVerification ? 'Enter your email and password.' : 'Enter your username and password.');
      return;
    }
    inFlight.current = true;
    setBusy(true);
    setError('');
    try {
      let workspace = null;
      let result;
      if (localVerification) {
        ({workspace,result} = await localEmailSignIn(username.trim(),password,admin ? 'admin' : 'resident'));
      } else if (workspaceLookupEnabled) {
        try {
          workspace = await findWorkspace(landlordId);
        } catch (failure) {
          if (!failure.response || [400, 404].includes(failure.response.status)) {
            throw new Error('Invalid Landlord ID or credentials');
          }
          throw failure;
        }
      }
      if (!navigation.isFocused()) return;
      if (!result) result = await loginWorkspace(workspace, { username: username.trim(), password, role: admin ? 'admin' : 'resident' });
      if (!navigation.isFocused()) return;
      if (result.status !== 'success' || !result.token) throw new Error(result.message || 'Unable to sign in.');
      selectWorkspace(workspace);
      setSession(result);
      if (!admin && workspace?.id) rememberLandlord(workspace.id);
      if (admin) navigation.replace('AdminDashboard');
      else navigation.replace('ResidentDashboard', { token: result.token });
    } catch (failure) {
      setError(failure.response?.data?.message || failure.message);
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  };

  return (
    <AuthLayout
      admin={admin}
      title={admin ? 'Admin sign-in' : 'Resident sign-in'}
      description={admin ? 'Manage your residents, bills, and payments.' : 'View your bills, payments, and notices.'}
      onBack={() => navigation.goBack()}
    >
      <AuthNotice>{!error && route.params?.signupComplete ? 'Your account is ready. Sign in with your new password.' : ''}</AuthNotice>
      {workspaceLookupEnabled && !localVerification && (
        <AuthField label="Landlord ID" icon="business-outline" placeholder="7K4M2Q"
          value={landlordId} onChangeText={value => { landlordEdited.current = true; setLandlordId(value.toUpperCase()); }} autoCapitalize="characters"
          maxLength={13} editable={!busy} returnKeyType="next" submitBehavior="submit"
          onSubmitEditing={() => usernameInput.current?.focus()} />
      )}
      {!admin && workspaceLookupEnabled && !localVerification && landlordId !== '' && (
        <AuthButton title="Switch Landlord" secondary busy={busy} onPress={() => {
          landlordEdited.current = true;
          setLandlordId('');
          setPassword('');
          setError('');
          rememberLandlord(null);
        }} />
      )}
      <AuthField label={localVerification ? 'Email address' : 'Username'} icon={localVerification ? 'mail-outline' : 'person-outline'} placeholder={localVerification ? 'Enter your email' : 'Enter your username'}
        value={username} onChangeText={setUsername} inputRef={usernameInput} autoComplete="username"
        keyboardType={localVerification ? 'email-address' : 'default'} autoCapitalize="none"
        editable={!busy} returnKeyType="next" submitBehavior="submit"
        onSubmitEditing={() => passwordInput.current?.focus()} />
      <AuthField label="Password" icon="lock-closed-outline" placeholder="Enter your password"
        value={password} onChangeText={setPassword} inputRef={passwordInput} autoComplete="current-password"
        editable={!busy} secureTextEntry={!visible} returnKeyType="go" submitBehavior="submit" onSubmitEditing={signIn}
        action={
          <Pressable accessibilityRole="button" accessibilityLabel={visible ? 'Hide password' : 'Show password'}
            style={styles.showPassword} onPress={() => setVisible(!visible)}>
            <Ionicons name={visible ? 'eye-off-outline' : 'eye-outline'} size={20} color="#625A80" />
          </Pressable>
        } />
      <AuthNotice error>{error}</AuthNotice>
      <AuthButton title="Sign in" onPress={signIn} busy={busy} />
      <AuthButton title={admin ? 'Create landlord account' : 'Set up resident account'} secondary busy={busy}
        onPress={() => navigation.navigate('AccountSetup', { role: admin ? 'admin' : 'resident', landlordId })} />
    </AuthLayout>
  );
}

const styles = StyleSheet.create({
  showPassword: { minWidth: 44, minHeight: 44, alignItems: 'center', justifyContent: 'center', marginRight: -6 },
});
