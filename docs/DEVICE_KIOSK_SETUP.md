# Set up an iPhone, iPad or Android visitor kiosk

Use a dedicated device on the approved demo Wi-Fi. On a trusted computer, sign in to Service Desk and open **添加设备 · Add a device**. If the console says setup is unavailable, ask the Windows host operator to [import the site CA and start the demo for the local network](../tools/windows/README.md#site-certificate-authority).

## Check the certificate fingerprint

1. Scan the setup QR on the visitor device while it is on the same approved Wi-Fi as the host. The direct-cable kiosk connection exposes only the HTTPS kiosk and mock form. The QR opens **设备设置 · Device setup**, which provides the certificate, the iOS profile and the HTTPS kiosk link.
2. Compare the SHA-256 fingerprint on the setup page with the fingerprint in the signed-in console. Plain HTTP lets someone on the network alter the setup page and its downloads. Check the fingerprint of the certificate you will install before granting trust.
3. If the device's certificate details do not show a SHA-256 fingerprint, inspect the downloaded file on the trusted computer and transfer the verified file to the device through a trusted channel. For the DER `site-ca.crt`, run `Get-FileHash -Algorithm SHA256 -LiteralPath '<downloaded-certificate>'` in PowerShell. For the unsigned iOS profile, open the file as text and locate the single `com.apple.security.root` payload. Copy its `PayloadContent` base64 text into the command below. Check the resulting SHA-256 against the console, ignoring spaces and letter case. If the fingerprint differs, stop setup and contact the host operator.

   ```powershell
   $certificate = [Convert]::FromBase64String('<certificate base64>')
   [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData($certificate))
   ```

## iPhone and iPad

1. Download the verified `.mobileconfig` profile in Safari. Open **Settings → Profile Downloaded**, select the site profile and tap **Install**. The device may ask for its passcode. [Apple profile installation](https://support.apple.com/en-us/102400)
2. Open **Settings → General → About → Certificate Trust Settings**. Under **Enable Full Trust for Root Certificates**, enable the verified site CA. [Apple certificate trust](https://support.apple.com/en-us/102390)
3. Open the HTTPS kiosk link in Safari and confirm it opens without a certificate warning. In Safari's Share menu, choose **Add to Home Screen**, turn on **Open as Web App** if offered and tap **Add**. Open the Service Desk icon from the Home Screen. Enter a fresh [pairing code](KIOSK_SETUP.md#pairing-and-acceptance) inside the app. [iPhone instructions](https://support.apple.com/guide/iphone/iphea86e5236/ios) · [iPad instructions](https://support.apple.com/guide/ipad/ipad8f1f7a29/ipados)
4. In **Settings → Accessibility → Guided Access**, turn it on and set a Guided Access passcode staff can retrieve. Set **Display Auto-Lock** to **Never** if available and approved for this device, or choose a duration suitable for the desk. Keep the device powered during service.
5. Open the Home Screen app and triple-click the side, top or Home button, depending on the device. Choose **Guided Access** if a menu appears and tap **Start**. Test that staff can end the session with the passcode. After a reboot, reopen the web app and start Guided Access again. If the kiosk requests pairing, issue a new code. [Apple Guided Access instructions](https://support.apple.com/en-us/111795)

## Android

These steps are unverified on physical Android hardware. Menu names vary by manufacturer and Android version.

1. Download the verified `site-ca.crt`. In **Settings → Security & privacy → More security settings → Encryption & credentials → Install a certificate**, select **CA certificate** and choose the verified file. Confirm the prompt with the device's credentials.
2. Open the HTTPS kiosk link in Chrome. Use Android 12 or later for `.local` host names. If the name fails to resolve, ask the host operator for the current LAN IPv4 covered by the server certificate. Use that address in place of the host name, keeping HTTPS, the port and `/kiosk`. [Android local name resolution](https://source.android.com/docs/core/ota/modular-system/dns-resolver#mdns-local-resolution)
3. From Chrome's menu, choose **Install and create shortcut → Install**, or **Add to Home screen → Install** if your version offers it there. Open the installed Service Desk app and pair it using a fresh code. [Chrome web app instructions](https://support.google.com/chromebook/answer/9658361?co=GENIE.Platform%3DAndroid&hl=en)
4. Enable **App pinning** in Settings and require the device PIN to unpin. Open the web app, go to Recents, tap the app icon and select **Pin**. Verify that unpinning requires the PIN. Open and pin the app again after a device restart. [Android app pinning](https://support.google.com/android/answer/9455138)

## Check the kiosk

Wait for the console to show the paired kiosk online. Use a fictional session to confirm that the visitor can tap through the prompts, open the document reader and draw on the signature pad. Open the app online first so its service worker can install. Briefly interrupt its network and navigate or reopen the app. The kiosk shows **正在连接服务台… · Connecting to Service Desk…**. Restore the connection and confirm that the kiosk returns automatically.

For a dedicated Linux kiosk, use the [physical installation and maintenance guide](KIOSK_PHYSICAL_SETUP.md). To move to a different Windows host using the same site CA, select the new host with `sudo tds-kiosk set-host --lan <name>` and issue a fresh pairing code.
