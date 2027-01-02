package com.getjoinery.android

import android.content.Context
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch

/**
 * App-wide session events for layered modules that keep state of their own
 * beyond the session key (the mail module's new-mail check and search index).
 * Listeners register once at launch; the controller fires them.
 */
object SessionEvents {
    private val signOut = ArrayList<(Context?) -> Unit>()
    private val signedIn = ArrayList<(Context?, ApiClient, String?) -> Unit>()

    fun onSignOut(listener: (Context?) -> Unit) = synchronized(this) { signOut.add(listener) }
    /** [listener] gets the session key store's file name too, so background
     *  work (the new-mail check) can read the key where the app keeps it. */
    fun onSignedIn(listener: (Context?, ApiClient, String?) -> Unit) = synchronized(this) { signedIn.add(listener) }

    internal fun fireSignOut(context: Context?) {
        synchronized(this) { signOut.toList() }.forEach { try { it(context) } catch (_: Exception) {} }
    }

    internal fun fireSignedIn(context: Context?, client: ApiClient, storeFileName: String?) {
        synchronized(this) { signedIn.toList() }.forEach { try { it(context, client, storeFileName) } catch (_: Exception) {} }
    }
}

/** Session-key persistence. EncryptedCredentialStore is the production
 *  implementation; tests inject a fake. */
interface CredentialStore {
    fun loadCredentials(): ApiCredentials?
    fun saveCredentials(credentials: ApiCredentials)
    fun deleteCredentials()
}

/**
 * App-level auth state machine: one instance per app, owned by the root
 * composition. Holds the session key (encrypted-storage-backed), the signed-in
 * user summary, and the global upgrade gate.
 */
class SessionController(
    val client: ApiClient,
    private val store: CredentialStore,
    private val scope: CoroutineScope,
    /** Application context, for the sign-in and sign-out hooks (null in tests). */
    private val appContext: Context? = null,
    /** The encrypted store's file name, for background work that needs the key. */
    private val storeFileName: String? = null,
) {
    sealed class State {
        /** Checking storage / refreshing on launch. */
        object Launching : State()
        object LoggedOut : State()
        data class LoggedIn(val user: UserSummary) : State()
        /** Blocking 426 upgrade screen; `message` is the server's text. */
        data class UpgradeRequired(val message: String) : State()
        /** The person owes a password change or terms (403 `AccountHold`):
         *  the app shows [settle], the website page that settles it, and
         *  nothing else until [checkHold] finds it settled. */
        data class Held(val owed: String, val settle: String, val message: String) : State()
    }

    private var stateValue by mutableStateOf<State>(State.Launching)

    var state: State
        get() = stateValue
        private set(value) {
            val wasIn = stateValue is State.LoggedIn
            stateValue = value
            if (value is State.LoggedIn && !wasIn) SessionEvents.fireSignedIn(appContext, client, storeFileName)
        }

    /** Runs on every sign-out path (user action or 401 invalidation) — the
     *  navigation shell hooks this to drop the bridged webview session (cookies)
     *  along with the API key. */
    var onSignOut: (() -> Unit)? = null

    init {
        client.upgradeRequiredHandler = { message ->
            state = State.UpgradeRequired(message)
        }
        client.sessionInvalidatedHandler = {
            if (client.credentials != null) signOutLocally()
        }
        client.accountHoldHandler = { hold ->
            if (client.credentials != null) state = State.Held(hold.owed, hold.settle, hold.text)
        }
    }

    // MARK: Lifecycle

    /** Call once at launch: restores stored credentials and validates them with
     *  `auth/session`. A key of another site is neither sent nor deleted: this
     *  app is signed out here. One stored without an address is this site's, for
     *  only a debug build can be started with another ([testExtras]). */
    suspend fun bootstrap() {
        val stored = store.loadCredentials()?.let { key ->
            if (key.site.isEmpty()) key.copy(site = client.site).also(store::saveCredentials) else key
        }
        if (stored == null || stored.site != client.site) {
            state = State.LoggedOut
            return
        }
        client.credentials = stored
        try {
            val envelope = client.request("GET", "/api/v1/auth/session")
            val user = UserSummary.from(envelope["data"])
            // No user in it: not the site's answer (a portal's JSON).
            if (user == null) enterAndAskAgain() else enterUnlessHeld(envelope, user)
        } catch (e: Exception) {
            when {
                signsOut(e) -> signOutLocally() // key revoked while away
                e is JoineryApiError.UpgradeRequired -> state = State.UpgradeRequired(e.text)
                // Offline, a redirect, a proxy's page, a server error: none of
                // them says the key is bad, so the session stays.
                else -> enterAndAskAgain()
            }
        }
    }

    /** Enter with a placeholder; the next successful call brings the summary. */
    private fun enterAndAskAgain() {
        state = State.LoggedIn(UserSummary.offlinePlaceholder)
        scope.launch { refreshUser() }
    }

    /** `auth/login`: mints a session key, stores it, enters the app. An
     *  account that proves a second factor at every sign-in is refused with
     *  [JoineryApiError.SecondFactor] until [totpCode] (an authenticator or
     *  backup code) rides along. */
    suspend fun login(email: String, password: String, deviceLabel: String, totpCode: String? = null) {
        val fields = mutableListOf<Pair<String, JsonValue>>(
            "email" to JsonValue.Str(email),
            "password" to JsonValue.Str(password),
            "device_label" to JsonValue.Str(deviceLabel),
        )
        if (!totpCode.isNullOrBlank()) fields.add("totp_code" to JsonValue.Str(totpCode.trim()))
        val body = JsonValue.obj(*fields.toTypedArray())
        val envelope = client.request("POST", "/api/v1/auth/login", body = body, authenticated = false)
        val result = LoginResult.from(envelope["data"]) ?: throw JoineryApiError.Malformed
        keep(result.credentials)
        // A held person's key still answers auth/session, which says what is owed.
        refreshUser(result.user)
    }

    /** A key just handed out is used and stored with the site that gave it. */
    private fun keep(key: ApiCredentials) {
        val ours = key.copy(site = client.site)
        client.credentials = ours
        store.saveCredentials(ours)
    }

    /**
     * Passkey sign-in (`auth/passkey_options` then `auth/passkey_login`): the
     * server's options go to [ceremony] (the phone's passkey prompt,
     * [PasskeySignIn.assert] in the app), whose signed answer comes back with
     * the one-time ceremony token. A user-verified passkey is the second
     * factor, so no code is asked. Success is entered exactly as a password
     * sign-in is.
     */
    suspend fun loginWithPasskey(deviceLabel: String, ceremony: suspend (String) -> String) {
        val begun = client.request("POST", "/api/v1/auth/passkey_options", body = JsonValue.Obj(emptyList()), authenticated = false)
        val options = begun["data"]?.get("options") ?: throw JoineryApiError.Malformed
        val token = begun["data"]?.get("ceremony_token")?.stringValue ?: throw JoineryApiError.Malformed
        val assertion = ceremony(String(options.encodedBytes(), Charsets.UTF_8))
        val credential = try { JsonValue.parse(assertion) } catch (e: Exception) { throw JoineryApiError.Malformed }
        val body = JsonValue.obj(
            "ceremony_token" to JsonValue.Str(token),
            "credential" to credential,
            "device_label" to JsonValue.Str(deviceLabel),
        )
        val envelope = client.request("POST", "/api/v1/auth/passkey_login", body = body, authenticated = false)
        val result = LoginResult.from(envelope["data"]) ?: throw JoineryApiError.Malformed
        keep(result.credentials)
        refreshUser(result.user)
    }

    /**
     * Ask the server whether a hold is over: `auth/session` carries `hold`
     * (null, or what is owed and the page that settles it). Settled terms
     * enter the app; a settled password change revoked this key, so the call
     * answers 401 and the client's handler signs the app out to sign in again.
     */
    suspend fun checkHold() {
        if (client.credentials == null) return
        try {
            val envelope = client.request("GET", "/api/v1/auth/session")
            val user = UserSummary.from(envelope["data"]) ?: return
            enterUnlessHeld(envelope, user)
        } catch (_: Exception) {
            // 401 already signed out; anything else leaves the hold showing.
        }
    }

    /** Enter the app, or the hold screen when `auth/session` says one is owed. */
    private fun enterUnlessHeld(envelope: JsonValue, user: UserSummary) {
        val hold = envelope["data"]?.get("hold")
        val settle = hold?.get("settle")?.stringValue
        state = if (settle.isNullOrEmpty()) {
            State.LoggedIn(user)
        } else {
            State.Held(
                hold?.get("owed")?.stringValue ?: "",
                settle,
                holdMessage(hold?.get("owed")?.stringValue ?: ""),
            )
        }
    }

    /** `auth/logout` (revokes the key server-side), then clears local state.
     *  Local sign-out proceeds even if the revoke call fails — the user asked to
     *  leave, and a dead key is inert server-side anyway. */
    suspend fun logout() {
        try {
            client.request("POST", "/api/v1/auth/logout", body = JsonValue.Obj(emptyList()))
        } catch (_: Exception) {
        }
        signOutLocally()
    }

    /** Re-fetch the user summary (e.g. after account_edit changes the name).
     *  [fallback] is entered with when the fetch fails (sign-in already
     *  handed one over). */
    suspend fun refreshUser(fallback: UserSummary? = null) {
        if (client.credentials == null) return
        try {
            val envelope = client.request("GET", "/api/v1/auth/session")
            UserSummary.from(envelope["data"])?.let { enterUnlessHeld(envelope, it) }
        } catch (e: Exception) {
            // A refused key has signed the app out, and an app too old shows
            // the upgrade screen: neither enters.
            if (signsOut(e) || e is JoineryApiError.UpgradeRequired) return
            if (fallback != null && state !is State.Held) state = State.LoggedIn(fallback)
        }
    }

    private fun signOutLocally() {
        client.credentials = null
        store.deleteCredentials()
        // Every vault secret this phone was handed goes with the session: a
        // signed-out phone opens nothing (specs/fortress_mobile_apps.md § R9).
        // The device key stays, so the next enrollment approves the same key.
        appContext?.let { com.getjoinery.android.vault.DeviceKeys.shared(it).onSignOut() }
        SessionEvents.fireSignOut(appContext)
        onSignOut?.invoke()
        state = State.LoggedOut
    }

    companion object {
        /** Only the site's own authentication error signs a stored session out. */
        fun signsOut(error: Exception): Boolean = error is JoineryApiError.Authentication

        /** What the hold screen says for what is owed (`auth/session` `hold.owed`). */
        fun holdMessage(owed: String): String = when (owed) {
            "terms" -> "Please accept the terms to continue."
            "password_change" -> "Please choose a new password to continue."
            "second_factor" -> "Please set up a second sign-in step (an authenticator app or a passkey) to continue."
            else -> "Please finish this step on the website to continue."
        }

        /** Production wiring: encrypted storage keyed to the app's package. */
        fun create(
            context: Context,
            config: JoineryConfig,
            storeFileName: String,
            scope: CoroutineScope,
        ): SessionController = SessionController(
            client = ApiClient(config),
            store = EncryptedCredentialStore(context, storeFileName),
            scope = scope,
            appContext = context.applicationContext,
            storeFileName = storeFileName,
        )
    }
}
