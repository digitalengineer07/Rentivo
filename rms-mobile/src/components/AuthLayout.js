import React, { useEffect, useState } from 'react';
import {
  ActivityIndicator, Keyboard, KeyboardAvoidingView, Platform, Pressable, ScrollView,
  StyleSheet, Text, TextInput, View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { LinearGradient } from 'expo-linear-gradient';
import { Ionicons } from '@expo/vector-icons';

export function AuthLayout({ admin, title, description, onBack, children }) {
  const accent = admin ? '#42328D' : '#3730A3';
  const [keyboardOpen, setKeyboardOpen] = useState(() => Keyboard.isVisible());
  useEffect(() => {
    const shown = Keyboard.addListener('keyboardDidShow', () => setKeyboardOpen(true));
    const hidden = Keyboard.addListener('keyboardDidHide', () => setKeyboardOpen(false));
    return () => {
      shown.remove();
      hidden.remove();
    };
  }, []);
  return (
    <SafeAreaView style={styles.screen}>
      <KeyboardAvoidingView style={styles.screen} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={styles.scroll} keyboardShouldPersistTaps="handled" keyboardDismissMode="on-drag">
          <View style={styles.column}>
            <Pressable accessibilityRole="button" onPress={onBack} style={styles.back}>
              <Ionicons name="arrow-back" size={19} color={accent} />
              <Text style={[styles.backText, { color: accent }]}>Back</Text>
            </Pressable>
            {keyboardOpen ? (
              <Text accessibilityRole="header" style={styles.compactTitle}>{title}</Text>
            ) : (
            <LinearGradient
              colors={admin ? ['#29194E', '#6342A3'] : ['#272064', '#5144C7']}
              start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }}
              style={styles.banner}
            >
              <View style={styles.roleIcon}>
                <Ionicons name={admin ? 'shield-outline' : 'home-outline'} size={23} color="#fff" />
              </View>
              <Text accessibilityRole="header" style={styles.title}>{title}</Text>
              <Text style={styles.description}>{description}</Text>
            </LinearGradient>
            )}
            <View style={styles.card}>{children}</View>
          </View>
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

export function AuthField({ label, icon, action, inputRef, ...input }) {
  return (
    <View>
      <Text style={styles.label}>{label}</Text>
      <View style={styles.field}>
        <Ionicons name={icon} size={19} color="#625A80" />
        <TextInput
          ref={inputRef}
          accessibilityLabel={label}
          placeholderTextColor="#68617B"
          autoCorrect={false}
          autoCapitalize="none"
          style={styles.input}
          {...input}
        />
        {action}
      </View>
    </View>
  );
}

export function AuthButton({ title, onPress, busy, secondary = false }) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={title}
      accessibilityState={{ busy: Boolean(busy), disabled: Boolean(busy) }}
      disabled={busy}
      onPress={onPress}
      style={({ pressed }) => [styles.button, secondary && styles.secondary, pressed && styles.pressed]}
    >
      {busy && !secondary
        ? <ActivityIndicator color="#fff" />
        : <Text style={[styles.buttonText, secondary && styles.secondaryText]}>{title}</Text>}
    </Pressable>
  );
}

export function AuthNotice({ error, children }) {
  if (!children) return null;
  return <Text accessibilityRole={error ? 'alert' : undefined} style={[styles.notice, error && styles.error]}>{children}</Text>;
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: '#F6F5FB' },
  scroll: { flexGrow: 1, paddingHorizontal: 16, paddingTop: 8, paddingBottom: 24 },
  column: { width: '100%', maxWidth: 480, alignSelf: 'center', gap: 12 },
  back: { flexDirection: 'row', alignItems: 'center', alignSelf: 'flex-start', gap: 8, minHeight: 44, paddingHorizontal: 5 },
  backText: { fontSize: 15, fontWeight: '700' },
  banner: { borderRadius: 22, padding: 19, gap: 7 },
  roleIcon: {
    width: 42, height: 42, borderRadius: 12, backgroundColor: '#FFFFFF25',
    alignItems: 'center', justifyContent: 'center',
  },
  title: { color: '#fff', fontSize: 27, fontWeight: '800', letterSpacing: -0.4 },
  compactTitle: { color: '#25213B', fontSize: 20, fontWeight: '800' },
  description: { color: '#F0EDFF', fontSize: 14 },
  card: { gap: 13, padding: 17, backgroundColor: '#fff', borderRadius: 20, borderWidth: 1, borderColor: '#E8E3F2' },
  label: { color: '#25213B', fontSize: 14, fontWeight: '700', marginBottom: 6 },
  field: {
    flexDirection: 'row', alignItems: 'center', minHeight: 50, paddingHorizontal: 12, gap: 9,
    borderWidth: 1, borderColor: '#DCD8E8', backgroundColor: '#FAF9FE', borderRadius: 12,
  },
  input: { flex: 1, color: '#211D35', fontSize: 16, paddingVertical: 11 },
  button: { minHeight: 50, justifyContent: 'center', alignItems: 'center', borderRadius: 12, padding: 12, backgroundColor: '#493BAE' },
  buttonText: { color: '#fff', fontWeight: '700', fontSize: 16, textAlign: 'center' },
  secondary: { backgroundColor: '#F0ECFF' },
  secondaryText: { color: '#42328D' },
  pressed: { opacity: 0.78 },
  notice: { color: '#3B3181', backgroundColor: '#F0ECFF', padding: 10, borderRadius: 10, fontSize: 14 },
  error: { color: '#98243D', backgroundColor: '#FFF0F3' },
});
