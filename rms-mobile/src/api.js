import axios from 'axios';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { Platform } from 'react-native';

const configuredUrl = process.env.EXPO_PUBLIC_RMS_URL?.replace(/\/+$/, '');
const directoryUrl = process.env.EXPO_PUBLIC_RMS_DIRECTORY_URL?.replace(/\/+$/, '') ||
  (__DEV__ && !configuredUrl ? (Platform.OS === 'android' ? 'http://10.0.2.2:8790' : 'http://127.0.0.1:8790') : '');
const developmentUrl = Platform.OS === 'android'
  ? 'http://10.0.2.2/renter-system/website'
  : 'http://127.0.0.1/renter-system/website';
export const localVerification = __DEV__ && /^http:\/\/(127\.0\.0\.1|10\.0\.2\.2):8790$/.test(directoryUrl || '');

export async function verifyLandlord(payload) {
  if (!localVerification) throw new Error('Local verification is unavailable.');
  return (await axios.post(directoryUrl + '/api/workspaces/verify.php', payload, { timeout: 65000 })).data;
}

export async function localEmailSignIn(email, password, role) {
  const { data } = await axios.post(directoryUrl + '/api/workspaces/email-lookup.php', { email, role });
  if (!validBaseUrl(data?.url)) throw new Error('Workspace lookup is unavailable.');
  const workspace = { url: deviceUrl(data.url) };
  return { workspace, result: await loginWorkspace(workspace, { email, password, role }) };
}

export async function localMobileSignup(workspace, details) {
  return postAccountSetup(workspace, 'mobile-signup.php', details);
}

export function localSignupWorkspace(url) {
  if (!validBaseUrl(url)) throw new Error('Workspace setup is unavailable.');
  return { url: deviceUrl(url) };
}

function deviceUrl(url) {
  return localVerification && directoryUrl.startsWith('http://10.0.2.2:') ? url.replace('http://127.0.0.1:', 'http://10.0.2.2:') : url;
}

export const workspaceLookupEnabled = Boolean(directoryUrl);
let workspaceUrl;
let session;
const landlordStorageKey = 'rms.lastResidentLandlordId';

export function rememberLandlord(id) {
  const write = id ? AsyncStorage.setItem(landlordStorageKey, id) : AsyncStorage.removeItem(landlordStorageKey);
  return write.catch(() => {});
}

export function rememberedLandlord() {
  return AsyncStorage.getItem(landlordStorageKey).catch(() => null);
}

function validBaseUrl(url) {
  return typeof url === 'string'
    && /^https?:\/\/[A-Za-z0-9.-]+(?::[0-9]{1,5})?(?:\/[A-Za-z0-9_-]+)*$/.test(url)
    && (__DEV__ || url.startsWith('https://'));
}

export function normalizeLandlordId(input) {
  const id = input.trim().toUpperCase();
  const short = /^[2-9A-HJ-NP-Z]{6}$/.test(id) && /[A-Z]/.test(id) && /[2-9]/.test(id);
  if (!short && !/^[0-9]{6}$/.test(id) && !/^LL-[2-9A-HJ-NP-Z]{10}$/.test(id)) throw new Error('Enter a valid Landlord ID.');
  return id;
}

export async function findWorkspace(input) {
  const id = normalizeLandlordId(input);
  if (!validBaseUrl(directoryUrl)) throw new Error('Workspace lookup is unavailable in this app build.');
  // Use an unauthenticated client. The directory never receives account credentials.
  const { data } = await axios.get(directoryUrl + '/api/workspaces/lookup.php', { params: { id }, timeout: 10000 });
  if (data?.id !== id || !validBaseUrl(data.url)) throw new Error('The directory returned an invalid workspace.');
  return { ...data, url: deviceUrl(data.url) };
}

async function postAccountSetup(workspace, action, details) {
  const base = workspace?.url || defaultBaseUrl();
  if (!validBaseUrl(base)) throw new Error('Connect to a rental workspace before setting up an account.');
  const { data } = await axios.post(base + '/api/workspaces/' + action, details, { timeout: 15000 });
  return data;
}

export async function signupWorkspace(details) {
  let workspace = null;
  if (workspaceLookupEnabled) {
    if (!validBaseUrl(directoryUrl)) throw new Error('Workspace lookup is unavailable in this app build.');
    const { data } = await axios.post(directoryUrl + '/api/workspaces/signup-directory.php',
      { activation_code: details.activation_code }, { timeout: 10000 });
    if (!validBaseUrl(data?.url)) throw new Error('The directory returned an invalid workspace.');
    workspace = { url: deviceUrl(data.url) };
  }
  const result = await postAccountSetup(workspace, 'signup.php', details);
  const { id } = result;
  if (typeof id !== 'string' || id.length !== 6) throw new Error('The workspace could not be verified.');
  return { ...result, id: normalizeLandlordId(id), workspace };
}

export async function activateResident(workspace, details) {
  const result = await postAccountSetup(workspace, 'claim-resident.php', details);
  const { username } = result;
  if (typeof username !== 'string' || !username) throw new Error('The account could not be verified.');
  return result;
}

export async function loginWorkspace(workspace, credentials) {
  const base = workspace?.url || defaultBaseUrl();
  if (!validBaseUrl(base)) throw new Error('Connect to a rental workspace before signing in.');
  const { data } = await axios.post(base + '/api/auth/login.php', credentials, { timeout: 15000 });
  return data;
}

function defaultBaseUrl() {
  return configuredUrl || (__DEV__ ? developmentUrl : '');
}

export function selectWorkspace(workspace) {
  workspaceUrl = workspace?.url;
  session = undefined;
}

export function serverUrl(path = '') {
  const base = workspaceUrl || defaultBaseUrl();
  if (!validBaseUrl(base)) return path;
  return base + path;
}

export function profileImageSource(path) {
  if (!/^view_document\.php\?t=[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}$/.test(path || '')) return undefined;
  const uri = serverUrl('/' + path);
  const token = session?.apiRoot === serverUrl('/api/') ? session.token : null;
  return token ? { uri, cache: 'reload', headers: { Authorization: 'Bearer ' + token } } : undefined;
}

export function setSession(result) {
  session = result?.token ? {
    token: result.token,
    refresh: result.refresh_token,
    expiresAt: Date.now() + result.expires_in * 1000,
    apiRoot: serverUrl('/api/'),
  } : undefined;
}

const api = axios.create({ timeout: 15000 });
api.interceptors.request.use(async config => {
  const url = config.url || '';
  const apiRoot = serverUrl('/api/');
  if (!/^https?:\/\//i.test(apiRoot) || !url.startsWith(apiRoot)) {
    throw new Error('Connect to a rental workspace before making API requests.');
  }
  config.headers.delete('Authorization');
  const current = session;
  if (current?.apiRoot === apiRoot && !url.endsWith('/auth/login.php')) {
    if (current.refresh && Date.now() >= current.expiresAt - 20000) {
      if (!current.pending) {
        current.pending = axios.post(apiRoot + 'auth/refresh.php', { refresh_token: current.refresh }, { timeout: 10000 })
          .then(({ data }) => {
            if (session !== current) throw new Error('Workspace session changed.');
            current.token = data.token;
            current.refresh = data.refresh_token;
            current.expiresAt = Date.now() + data.expires_in * 1000;
          }).finally(() => { current.pending = undefined; });
      }
      await current.pending;
    }
    if (session !== current) throw new Error('Workspace session changed.');
    config.headers.Authorization = 'Bearer ' + current.token;
  }
  return config;
});

export async function endSession() {
  try {
    const current = session;
    if (!current) return;
    if (current.pending) {
      try { await current.pending; } catch { /* Logout can revoke using the last refresh token. */ }
    }
    await axios.post(current.apiRoot + 'auth/logout.php', { refresh_token: current.refresh }, {
      headers: { Authorization: 'Bearer ' + current.token }, timeout: 10000,
    });
  } finally {
    selectWorkspace(null);
  }
}

export default api;
