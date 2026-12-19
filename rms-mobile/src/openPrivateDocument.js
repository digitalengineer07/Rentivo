import { Alert } from 'react-native';
import { Directory, File, Paths } from 'expo-file-system';
import * as Sharing from 'expo-sharing';
import api, { profileImageSource, serverUrl } from './api';

// Refresh the grant on tap so a profile left open for a minute still works.
export async function openPrivateDocument(endpoint, field, rowId) {
  let directory;
  try {
    const response = await api.get(serverUrl(endpoint));
    const data = response.data.data;
    const record = rowId == null ? data : data.find(row => String(row.id) === String(rowId));
    const source = profileImageSource(record?.[field]);
    if (!source || !(await Sharing.isAvailableAsync())) {
      throw new Error('Document unavailable');
    }
    directory = new Directory(Paths.cache, 'rms-doc-' + Date.now() + '-' + Math.random().toString(36).slice(2));
    directory.create();
    const file = await File.downloadFileAsync(source.uri, directory, { headers: source.headers });
    await Sharing.shareAsync(file.uri, { dialogTitle: 'Open document', mimeType: file.type || undefined });
  } catch {
    Alert.alert('Document unavailable', 'Refresh the screen and try again.');
  } finally {
    if (directory?.exists) directory.delete();
  }
}
