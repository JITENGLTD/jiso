# JiSo - the mobile app

The native client of JiSo. It talks to the same JSON API as the web
client, with the same envelope and the same end-to-end encryption.

## What it needs

* Flutter 3.19 or newer (Dart 3.3 or newer).
* For Android: a JDK 17, the Android SDK, and the file
  `android/app/google-services.json` of the Firebase project. The file
  is **not** in the archive: it holds the keys of the project.
* For iOS: Xcode, and the two capabilities in the Apple developer
  portal: *Push Notifications* and *Associated Domains*.

## The first run

```
cd app
flutter pub get
flutter run --dart-define=API_BASE_URL=https://jiso.istop.com.ng/api/v1
```

The default of `API_BASE_URL` is the address of the installation, so
the flag is only needed for another host:

```
flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8080/api/v1
```

## The other flags

| Flag | Meaning | Default |
|---|---|---|
| `API_BASE_URL` | The base of the JSON API | `https://jiso.istop.com.ng/api/v1` |
| `WEB_BASE_URL` | The address of the installation, for the links that are shared | `https://jiso.istop.com.ng` |
| `REQUEST_TIMEOUT_SECONDS` | How long a request may take | `20` |
| `FOREGROUND_SYNC_SECONDS` | The interval of the synchronisation while the app is open | `25` |
| `APP_VERSION` | The version that is sent with the push token | `1.0.0` |

## The checks

```
flutter analyze
flutter test
```

The parity of the encryption with the web client is checked by the
backend: `tests/e2e_parity.mjs` compares the algorithm of the phone
with the WebCrypto of Node, byte for byte.

## The parts that are not in the archive

* `android/app/google-services.json` - the keys of the Firebase
  project.
* The certificates of the signing of Android and of iOS.
* The `.p8` of APNs and the service account of FCM: they belong in the
  `.env` of the server, never in the app.
