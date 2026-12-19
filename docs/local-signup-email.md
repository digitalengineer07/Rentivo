# MalikSync local signup email

Open http://127.0.0.1:8790/sign-in.php?mode=create with the local development launcher running.

By default codes are saved to %LOCALAPPDATA%\MalikSync\development\outbox. This only simulates inbox access.

To deliver real verification emails from this local launcher, save the following JSON as %LOCALAPPDATA%\MalikSync\development\smtp.json using your mail provider's settings. Keep the file private, outside the repository. Use a dedicated sender and an app password. Never paste credentials into chat.

```json
{
  "host": "smtp.example.com",
  "port": 587,
  "username": "sender@example.com",
  "password": "replace-with-app-password",
  "from": "sender@example.com"
}
```

Use port 587 for STARTTLS or 465 for implicit TLS. The provider must authorize the From address. The launcher reads this file on each request. No restart is required. A failed SMTP attempt does not fall back to writing a code on disk. For local testing only, host 127.0.0.1 selects an unauthenticated loopback mail catcher.

Request a code for an inbox you control. Verify delivery, including the spam folder. Resending invalidates previous codes. Each code has a ten-minute lifetime and five attempts. Five requests per email are allowed in fifteen minutes. Remove the configuration file to return to outbox testing.
