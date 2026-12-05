# JiSo Android APK

This folder documents the native Android APK build. The app source is the existing Flutter app in [`mobile/app`](../mobile/app): it includes native Android integrations, device permissions, encrypted chat, local outbox, calls, and API-based messaging. It is a native Flutter application, **not** a WebView wrapper.

## Build without Android tools on your computer

GitHub Actions installs Flutter, Java 17, and Android build tools, runs the app checks, and builds the release APK with these live service URLs:

- API: `https://jiso.istop.com.ng/api/v1`
- Website links: `https://jiso.istop.com.ng`

Open **Actions → Native Android APK → Run workflow** on the branch you want to build. When it completes, download the **JiSo-Android-APK** artifact. It contains `JiSo.apk`; the workflow creates the `mobileAPK/` output folder on the runner. The binary is uploaded as a workflow artifact, not committed to git.

Pushes and pull requests that touch `mobile/app/`, `mobileAPK/`, or the workflow also trigger a build.

## Firebase push notifications

The app can build and use the live API without Firebase configuration. Android push-token registration requires a Firebase project config. Add a repository Actions secret named `GOOGLE_SERVICES_JSON_BASE64` with the base64-encoded `google-services.json` for Android package `ng.istop.jiso`. The corresponding FCM credentials must also be set up on the backend. If the secret is absent, Firebase push is not configured; other native functionality and API polling remain available.

The release APK from this workflow is signed with the standard debug key so it can be installed for testing. Set up a private release keystore via GitHub Actions secrets before distributing through an app store. Never commit signing keys or passwords.
