# Sign-in without a password – plan (approved 20-12)

1. First-time wizard: e-mail, phone, fingerprint / face (passkey); no password to remember.
2. Sign-in link by e-mail: one-time, 15 minutes, works once; same answer whether the e-mail exists or not; rate limited.
3. Owner approval for a new device: unknown device waits until the owner says Yes (WhatsApp + app).
4. Owner's reset link: one-time link made by the owner for a stuck user; the owner never sees a password.
5. New-device alert: the user and the owner are told; one click throws the device out.
6. Two keys for the owner: phone passkey + a backup (second passkey or one-time recovery codes, stored hashed).

Order: practice first, then the real app. Tokens and codes are stored hashed only; nothing secret in logs.
