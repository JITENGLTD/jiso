package ng.istop.jiso

import android.content.Context
import android.content.SharedPreferences

/**
 * The place where the token of the push is kept.
 *
 * The native service receives the token of FCM even when the app is not
 * running. It writes it here, and the app reads it the next time it
 * starts and hands it to the backend. That way the token never depends
 * on the Dart side being awake.
 */
class PushTokenStore(context: Context) {

    private val preferences: SharedPreferences =
        context.getSharedPreferences(NAME, Context.MODE_PRIVATE)

    fun save(token: String) {
        preferences.edit().putString(KEY_TOKEN, token).apply()
    }

    fun token(): String? = preferences.getString(KEY_TOKEN, null)

    fun clear() {
        preferences.edit().remove(KEY_TOKEN).apply()
    }

    companion object {
        private const val NAME = "jiso_push"
        private const val KEY_TOKEN = "token"
    }
}
