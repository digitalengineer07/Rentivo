# Rental management mobile app

The Expo app uses the same PHP API and MariaDB ledger as the website. Set `EXPO_PUBLIC_RMS_URL` to the website root, including any installation subdirectory and omitting the trailing `/api`. This is a public address bundled with the app. Keep database passwords and signing keys on the PHP server.

For local Android emulator development, the default is `http://10.0.2.2/renter-system/website`. A physical phone needs a reachable host URL. Configure an HTTPS URL before creating a release bundle:

```powershell
$env:EXPO_PUBLIC_RMS_URL = 'https://your-rental-site.example'
npm run android
```

Admin billing accepts the consumption month as `YYYY-MM`. Residents see the current ledger balance and bill history. The Pay Dues screen opens a UPI app or displays the payee ID for manual entry. The backend uses `RMS_UPI_ID` when configured and otherwise uses the website's existing payee. Check the intended payee on staging before release. Submitting a transaction reference creates a claim for **Admin → Payment Verifications**. The balance updates after approval, and the claim status is visible in the app.

Use a staging database and synthetic accounts to test bill generation and payment claims. The automated localhost test exercises the API and admin approval workflow without sending a UPI payment. Test the app on an Android device or emulator separately, including opening the installed UPI app.
