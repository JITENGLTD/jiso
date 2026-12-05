import UIKit
import Flutter
import UserNotifications
import PushKit
import CallKit
import AVFoundation

/**
 * The native side of JiSo on iOS.
 *
 * It does the three things that iOS asks of the app itself:
 *
 *   - it asks for the permission of the notifications and hands the
 *     token of APNs to the Dart side, which gives it to the backend;
 *   - it registers for the push of the calls (PushKit) and shows the
 *     call with CallKit, so a call comes in even when the app is not
 *     open;
 *   - it gives the Dart side the information of the device.
 *
 * The push itself is sent by the backend, straight to APNs. There is no
 * vendor in between.
 */
@UIApplicationMain
@objc class AppDelegate: FlutterAppDelegate, PKPushRegistryDelegate {

    private var pushRegistry: PKPushRegistry?
    private var voipRegistry: PKPushRegistry?
    private var callProvider: CXProvider?
    private var channel: FlutterMethodChannel?

    /// The token of APNs, kept so that the Dart side can ask for it.
    private var pushToken: String?

    override func application(
        _ application: UIApplication,
        didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?
    ) -> Bool {
        GeneratedPluginRegistrant.register(with: self)

        if let controller = window?.rootViewController as? FlutterViewController {
            channel = FlutterMethodChannel(
                name: "jiso/native",
                binaryMessenger: controller.binaryMessenger
            )
            channel?.setMethodCallHandler { [weak self] call, result in
                self?.handle(call, result: result)
            }
        }

        askForNotifications()
        registerForPush()
        prepareCalls()

        return super.application(application, didFinishLaunchingWithOptions: launchOptions)
    }

    /// The methods the Dart side calls.
    private func handle(_ call: FlutterMethodCall, result: @escaping FlutterResult) {
        switch call.method {
        case "getPushToken":
            result(pushToken)
        case "startBackgroundSync":
            // iOS gives the app a short window in the background; the
            // push is what wakes it up.
            result(true)
        case "stopBackgroundSync":
            result(true)
        case "keepAwake":
            result(nil)
        case "deviceInfo":
            result([
                "model": UIDevice.current.model,
                "system": UIDevice.current.systemVersion,
                "name": UIDevice.current.name,
            ])
        default:
            result(FlutterMethodNotImplemented)
        }
    }

    // --- The push of the messages -------------------------------------

    private func askForNotifications() {
        UNUserNotificationCenter.current().requestAuthorization(
            options: [.alert, .sound, .badge]
        ) { granted, _ in
            if granted {
                DispatchQueue.main.async {
                    UIApplication.shared.registerForRemoteNotifications()
                }
            }
        }
    }

    private func registerForPush() {
        DispatchQueue.main.async {
            UIApplication.shared.registerForRemoteNotifications()
        }
    }

    override func application(
        _ application: UIApplication,
        didRegisterForRemoteNotificationsWithDeviceToken deviceToken: Data
    ) {
        let token = deviceToken.map { String(format: "%02x", $0) }.joined()
        pushToken = token
        UserDefaults.standard.set(token, forKey: "jiso.apns.token")
        // The Dart side registers the token with the backend.
        channel?.invokeMethod("onPushToken", arguments: token)
    }

    override func application(
        _ application: UIApplication,
        didFailToRegisterForRemoteNotificationsWithError error: Error
    ) {
        NSLog("[JiSo] the push could not be registered: (error.localizedDescription)")
    }

    // --- The push of the calls ----------------------------------------

    private func prepareCalls() {
        let configuration = CXProviderConfiguration()
        configuration.supportsVideo = true
        configuration.maximumCallsPerCallGroup = 1
        configuration.supportedHandleTypes = [.generic]
        callProvider = CXProvider(configuration: configuration)
        callProvider?.setDelegate(self as CXProviderDelegate)

        voipRegistry = PKPushRegistry(queue: .main)
        voipRegistry?.delegate = self
        voipRegistry?.desiredPushTypes = [.voIP]
    }

    /// The token of the push of the calls. It is given to the backend,
    /// which sends the call to it.
    func pushRegistry(_ registry: PKPushRegistry, didUpdate pushCredentials: PKPushCredentials, for type: PKPushType) {
        let token = pushCredentials.token.map { String(format: "%02x", $0) }.joined()
        UserDefaults.standard.set(token, forKey: "jiso.apns.voip.token")
        channel?.invokeMethod("onVoipToken", arguments: token)
    }

    /// The push of the calls arrived.
    func pushRegistry(_ registry: PKPushRegistry, didReceiveIncomingPushWith payload: PKPushPayload, for type: PKPushType, withCompletionHandler completion: @escaping () -> Void) {
        let handle = CXHandle(type: .generic, value: "jiso")
        let update = CXCallUpdate()
        update.remoteHandle = handle
        update.hasVideo = true
        update.localizedCallerName = payload.dictionaryPayload["caller_name"] as? String ?? "JiSo"
        callProvider?.reportNewIncomingCall(with: UUID(), update: update) { [weak self] error in
            if let error = error {
                NSLog("[JiSo] the call could not be reported: (error.localizedDescription)")
            }
            completion()
        }
    }

    func pushRegistry(_ registry: PKPushRegistry, didInvalidatePushTokenFor type: PKPushType) {
        UserDefaults.standard.removeObject(forKey: "jiso.apns.voip.token")
    }
}

/// The calls that are shown by CallKit.
extension AppDelegate: CXProviderDelegate {
    func providerDidReset(_ provider: CXProvider) {
        // The call was put on hold or ended by the system.
    }

    func provider(_ provider: CXProvider, perform action: CXAnswerCallAction) {
        action.fulfill()
        // The Dart side takes the call.
    }

    func provider(_ provider: CXProvider, perform action: CXEndCallAction) {
        action.fulfill()
    }
}
