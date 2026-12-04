# Set up an iPhone, iPad or Android visitor kiosk

Use a dedicated device on the approved demo Wi-Fi. On a trusted computer, sign in to Service Desk and open **添加设备 · Add a device**. If the console says setup is unavailable, ask the Windows host operator to [import the site CA and start the demo for the local network](../tools/windows/README.md#site-certificate-authority).

> **Install the site CA only on dedicated kiosk devices.** Keep it off personal phones and tablets except for the owner's brief iPhone test below. Remove the site CA when retiring a kiosk. Chrome on Android ignores the name limits in a user-installed root, and iOS enforcement is unverified. A leaked site CA key could let someone impersonate public websites on those devices. Keep the key and backup private.

## Check the certificate fingerprint

1. Scan the setup QR on the visitor device while it is on the same approved Wi-Fi as the host. The direct-cable kiosk connection exposes only the HTTPS kiosk and mock form. The QR opens **设备设置 · Device setup**, with the public site CA certificate and HTTPS kiosk link.
2. Plain HTTP lets someone on the network alter the page and its download. Compare the downloaded certificate's SHA-256 fingerprint with the one in the signed-in console, ignoring spaces, colons and letter case. If they differ, stop setup and contact the host operator.
3. To check the downloaded DER file on the trusted computer, run `Get-FileHash -Algorithm SHA256 -LiteralPath '<downloaded-certificate>'`. Transfer the verified file to the kiosk through a trusted channel if it cannot display the certificate fingerprint.

## iPhone and iPad

1. In Safari, use the device setup page to download the public certificate at `/device-setup/site-ca.crt`. iOS prepares a single-certificate profile on the device. Open **Settings → Profile Downloaded**, select the profile and tap **Install**. The device may ask for its passcode. [Apple profile installation](https://support.apple.com/en-us/102400)
2. Open the installed profile in **Settings → General → VPN & Device Management**. In **More Details**, compare the certificate's SHA-256 fingerprint with the signed-in console. After they match, go to **Settings → General → About → Certificate Trust Settings** and enable the verified site CA under **Enable Full Trust for Root Certificates**. [Apple certificate trust](https://support.apple.com/en-us/102390)
3. Open the HTTPS kiosk link in Safari and confirm it opens without a certificate warning. In Safari's Share menu, choose **Add to Home Screen**, turn on **Open as Web App** if offered and tap **Add**. Open the Service Desk icon from the Home Screen. Enter a fresh [pairing code](KIOSK_SETUP.md#pairing-and-acceptance) inside the app. [iPhone instructions](https://support.apple.com/guide/iphone/iphea86e5236/ios) · [iPad instructions](https://support.apple.com/guide/ipad/ipad8f1f7a29/ipados)
4. In **Settings → Accessibility → Guided Access**, turn it on and set a Guided Access passcode staff can retrieve. Set **Display Auto-Lock** to **Never** if available and approved for this device, or choose a duration suitable for the desk. Keep the device powered during service.
5. Open the Home Screen app and triple-click the side, top or Home button, depending on the device. Choose **Guided Access** if a menu appears and tap **Start**. Test that staff can end the session with the passcode. After a reboot, reopen the web app and start Guided Access again. If the kiosk requests pairing, issue a new code. [Apple Guided Access instructions](https://support.apple.com/en-us/111795)

For the owner's brief iPhone test, use fictional data and remove the certificate immediately afterward. Open **Settings → General → VPN & Device Management**, select the site CA profile and tap **Remove Profile**. Confirm that the profile and its full-trust entry are gone. Use the same removal procedure when retiring a dedicated iPhone or iPad kiosk.

## Android

These steps are unverified on physical Android hardware. Menu names vary by manufacturer and Android version.

1. Download the verified `site-ca.crt`. In **Settings → Security & privacy → More security settings → Encryption & credentials → Install a certificate**, select **CA certificate** and choose the verified file. Confirm the prompt with the device's credentials.
2. Open the HTTPS kiosk link in Chrome. Use Android 12 or later for `.local` host names. If the name fails to resolve, ask the host operator for the current LAN IPv4 covered by the server certificate. Use that address in place of the host name, keeping HTTPS, the port and `/kiosk`. [Android local name resolution](https://source.android.com/docs/core/ota/modular-system/dns-resolver#mdns-local-resolution)
3. From Chrome's menu, choose **Install and create shortcut → Install**, or **Add to Home screen → Install** if your version offers it there. Open the installed Service Desk app and pair it using a fresh code. [Chrome web app instructions](https://support.google.com/chromebook/answer/9658361?co=GENIE.Platform%3DAndroid&hl=en)
4. Enable **App pinning** in Settings and require the device PIN to unpin. Open the web app, go to Recents, tap the app icon and select **Pin**. Verify that unpinning requires the PIN. Open and pin the app again after a device restart. When retiring the device, remove the site CA from the user certificates in Settings. [Android app pinning](https://support.google.com/android/answer/9455138)

## Check the kiosk

Wait for the console to show the paired kiosk online. Use a fictional session to confirm that the visitor can tap through the prompts, open the document reader and draw on the signature pad. On a real iPhone, draw with a finger in Safari and check that the rest of the page stays in place. Open the app online first so its service worker can install. Briefly interrupt its network and navigate or reopen the app. The kiosk shows **正在连接服务台… · Connecting to Service Desk…**. Restore the connection and confirm that the kiosk returns automatically.

For a dedicated Linux kiosk, use the [physical installation and maintenance guide](KIOSK_PHYSICAL_SETUP.md). To move to a different Windows host using the same site CA, select the new host with `sudo tds-kiosk set-host --lan <name>` and issue a fresh pairing code.
