package ng.istop.jiso

import android.content.Context
import android.os.Build
import android.os.Bundle
import android.view.WindowManager
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

/**
 * The activity of the app.
 *
 * It is the bridge to the few things that the phone has to do itself:
 * the token of the push, the foreground service that keeps the phone
 * synchronising with the screen off, and the information of the device.
 */
class MainActivity : FlutterActivity() {

    private var channel: MethodChannel? = null

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // The chat is easier to read when the screen stays on.
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
    }

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)

        channel = MethodChannel(flutterEngine.dartExecutor.binaryMessenger, CHANNEL)
        channel?.setMethodCallHandler { call, result ->
            when (call.method) {
                "getPushToken" -> result.success(PushTokenStore(applicationContext).token())
                "startBackgroundSync" -> {
                    JisoSyncService.start(applicationContext)
                    result.success(true)
                }
                "stopBackgroundSync" -> {
                    JisoSyncService.stop(applicationContext)
                    result.success(true)
                }
                "keepAwake" -> {
                    val awake = call.argument<Boolean>("awake") ?: false
                    if (awake) {
                        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
                    } else {
                        window.clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
                    }
                    result.success(null)
                }
                "deviceInfo" -> {
                    val info = HashMap<String, Any>()
                    info["model"] = Build.MODEL
                    info["android"] = Build.VERSION.RELEASE
                    info["sdk"] = Build.VERSION.SDK_INT
                    info["brand"] = Build.BRAND
                    result.success(info)
                }
                else -> result.notImplemented()
            }
        }
    }

    override fun onDestroy() {
        channel?.setMethodCallHandler(null)
        channel = null
        super.onDestroy()
    }

    companion object {
        private const val CHANNEL = "jiso/native"
    }
}
