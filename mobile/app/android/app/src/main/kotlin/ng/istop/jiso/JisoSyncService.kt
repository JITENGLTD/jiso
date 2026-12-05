package ng.istop.jiso

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.os.Build
import android.os.IBinder
import androidx.core.app.NotificationCompat
import io.flutter.FlutterInjector
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.embedding.engine.dart.DartExecutor

/**
 * The service that keeps the phone in step with the server.
 *
 * Android stops the app as soon as it is in the background, so a service
 * of the type remoteMessaging is needed to keep the synchronisation
 * running with the screen off. The service shows a quiet notification,
 * because Android only lets a foreground service live when the user can
 * see it.
 *
 * The synchronisation itself runs in a Dart isolate without a window, so
 * that the same code does the work in the foreground and in the
 * background.
 */
class JisoSyncService : android.app.Service() {

    private var engine: FlutterEngine? = null

    override fun onCreate() {
        super.onCreate()
        createChannel()
        startForeground(NOTIFICATION_ID, buildNotification())
        startEngine()
    }

    /**
     * Starts the Dart isolate that does the work.
     *
     * The entry point is backgroundMain of lib/background/background_main.dart.
     * The embedding of Flutter moved this API around between the
     * versions; when the build complains, the older form of it is
     *
     *     val callback = DartExecutor.DartCallback(
     *         assets, applicationContext,
     *         DartCallbackInformation.lookupCallbackInformation("backgroundMain"),
     *         engine.dartExecutor.binaryMessenger)
     *     engine.dartExecutor.executeDartCallback(callback)
     */
    private fun startEngine() {
        val loader = FlutterInjector.instance().flutterLoader()
        loader.startInitialization(applicationContext)
        loader.ensureInitializationComplete(applicationContext, null)

        val entrypoint = DartExecutor.DartEntrypoint(loader, BACKGROUND_ENTRYPOINT)
        val executor = DartExecutor(applicationContext, entrypoint)
        val created = FlutterEngine(applicationContext, executor)
        engine = created
    }

    override fun onDestroy() {
        engine?.destroy()
        engine = null
        super.onDestroy()
    }

    override fun onBind(intent: Intent?): IBinder? = null

    private fun createChannel() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
        val manager = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        val channel = NotificationChannel(
            CHANNEL_ID,
            getString(R.string.sync_channel_name),
            NotificationManager.IMPORTANCE_LOW,
        )
        channel.description = getString(R.string.sync_channel_description)
        channel.setShowBadge(false)
        manager.createNotificationChannel(channel)
    }

    private fun buildNotification(): Notification {
        val intent = Intent(this, MainActivity::class.java)
        val pending = PendingIntent.getActivity(
            this,
            0,
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )
        return NotificationCompat.Builder(this, CHANNEL_ID)
            .setContentTitle(getString(R.string.app_name))
            .setContentText(getString(R.string.sync_channel_description))
            .setSmallIcon(android.R.drawable.stat_notify_chat)
            .setContentIntent(pending)
            .setPriority(NotificationCompat.PRIORITY_LOW)
            .setOngoing(true)
            .setShowWhen(false)
            .build()
    }

    companion object {
        private const val CHANNEL_ID = "jiso_messages"
        private const val NOTIFICATION_ID = 4711
        private const val BACKGROUND_ENTRYPOINT = "backgroundMain"

        fun start(context: Context) {
            val intent = Intent(context, JisoSyncService::class.java)
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                context.startForegroundService(intent)
            } else {
                context.startService(intent)
            }
        }

        fun stop(context: Context) {
            context.stopService(Intent(context, JisoSyncService::class.java))
        }
    }
}
