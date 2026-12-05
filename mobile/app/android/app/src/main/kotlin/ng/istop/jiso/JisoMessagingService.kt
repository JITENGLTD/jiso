package ng.istop.jiso

import com.google.firebase.messaging.FirebaseMessagingService
import com.google.firebase.messaging.RemoteMessage

/**
 * The receiver of the push.
 *
 * The push is only a wake-up signal: it carries the ids of what has
 * changed, never the text of a message. The phone asks the backend for
 * the details itself, so there is only one place where a message is
 * written down and one place where it is shown.
 */
class JisoMessagingService : FirebaseMessagingService() {

    override fun onNewToken(token: String) {
        super.onNewToken(token)
        // The token is kept for the app, which registers it with the
        // backend the next time it starts.
        PushTokenStore(applicationContext).save(token)
    }

    override fun onMessageReceived(message: RemoteMessage) {
        super.onMessageReceived(message)
        // The system shows the notification when the app is in the
        // background. The data itself is read by the app.
    }
}
