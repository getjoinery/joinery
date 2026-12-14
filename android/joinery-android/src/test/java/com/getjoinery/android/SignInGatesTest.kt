package com.getjoinery.android

import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.runBlocking
import okhttp3.Interceptor
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import okio.Buffer
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test

/**
 * The two server gates around an app session (docs/api.md § auth/login,
 * § auth/session, error table): a second factor asked at sign-in
 * (401/429 `SecondFactorRequired` + `totp_code`), and a held account
 * (403 `AccountHold`, `auth/session` `hold`).
 */
class SignInGatesTest {

    // ---- error mapping ------------------------------------------------------

    private fun bareClient() = ApiClient(
        JoineryConfig(baseUrl = "https://example.test", clientApp = "test-app", clientVersion = "0.0.1", appName = "Test"),
    )

    private fun env(json: String) = JsonValue.parse(json)

    @Test
    fun secondFactorMapsWithReason() {
        val error = bareClient().mapError(
            401,
            env("""{"errortype":"SecondFactorRequired","error":"Enter the code","data":{"reason":"second_factor_required"}}"""),
            authenticated = false,
        )
        assertTrue(error is JoineryApiError.SecondFactor)
        error as JoineryApiError.SecondFactor
        assertEquals("second_factor_required", error.reason)
        assertTrue(error.asksForCode)
    }

    @Test
    fun secondFactorLimitedIsNotARateLimitAndAsksNoCode() {
        val error = bareClient().mapError(
            429,
            env("""{"errortype":"SecondFactorRequired","error":"Wait","data":{"reason":"second_factor_limited"}}"""),
            authenticated = false,
        )
        assertTrue(error is JoineryApiError.SecondFactor)
        assertFalse((error as JoineryApiError.SecondFactor).asksForCode)
    }

    @Test
    fun passkeyAccountAsksNoCode() {
        val error = bareClient().mapError(
            401,
            env("""{"errortype":"SecondFactorRequired","error":"Use the website","data":{"reason":"second_factor_unavailable"}}"""),
            authenticated = false,
        ) as JoineryApiError.SecondFactor
        assertFalse(error.asksForCode)
    }

    @Test
    fun secondFactor401DoesNotSignOut() {
        val c = bareClient()
        var invalidated = false
        c.sessionInvalidatedHandler = { invalidated = true }
        c.mapError(401, env("""{"errortype":"SecondFactorRequired","error":"x","data":{"reason":"second_factor_invalid"}}"""), authenticated = true)
        assertFalse(invalidated)
    }

    @Test
    fun accountHoldMapsAndFiresHandlerOnlyForAKey() {
        val c = bareClient()
        var seen: JoineryApiError.AccountHold? = null
        c.accountHoldHandler = { seen = it }
        val body = """{"errortype":"AccountHold","error":"Accept the terms","data":{"owed":"terms","settle":"/terms-accept"}}"""

        val anon = c.mapError(403, env(body), authenticated = false)
        assertTrue(anon is JoineryApiError.AccountHold)
        assertNull(seen)

        val held = c.mapError(403, env(body), authenticated = true) as JoineryApiError.AccountHold
        assertEquals("terms", held.owed)
        assertEquals("/terms-accept", held.settle)
        assertEquals("/terms-accept", seen?.settle)
    }

    // ---- session controller against a scripted server -------------------------

    private class Reply(val status: Int, val body: String)

    /** Answers each request with the next reply queued for its path; records bodies. */
    private class ScriptedServer {
        val replies = HashMap<String, ArrayDeque<Reply>>()
        val bodies = ArrayList<Pair<String, String>>()

        fun on(path: String, status: Int, body: String) {
            replies.getOrPut(path) { ArrayDeque() }.addLast(Reply(status, body))
        }

        fun http(): OkHttpClient = OkHttpClient.Builder().addInterceptor(Interceptor { chain ->
            val request = chain.request()
            val path = request.url.encodedPath
            val sentBody = request.body?.let { b -> Buffer().also { b.writeTo(it) }.readUtf8() } ?: ""
            bodies.add(path to sentBody)
            val reply = replies[path]?.removeFirstOrNull() ?: Reply(500, """{"errortype":"TransactionError","error":"unscripted $path"}""")
            Response.Builder().request(request).protocol(Protocol.HTTP_1_1).code(reply.status).message("x")
                .body(reply.body.toByteArray().toResponseBody(null)).build()
        }).build()
    }

    private class MemoryStore : CredentialStore {
        var saved: ApiCredentials? = null
        override fun loadCredentials() = saved
        override fun saveCredentials(credentials: ApiCredentials) { saved = credentials }
        override fun deleteCredentials() { saved = null }
    }

    private val user = """{"user_id":7,"first_name":"Ann","last_name":"Lee","display_name":"Ann Lee","email":"ann@example.test","permission":0}"""
    private val minted = """{"success":true,"data":{"public_key":"pub","secret_key":"sec","user":$user}}"""

    private fun controller(server: ScriptedServer, store: MemoryStore = MemoryStore()) = SessionController(
        client = ApiClient(
            JoineryConfig(baseUrl = "https://example.test", clientApp = "test-app", clientVersion = "0.0.1", appName = "Test"),
            server.http(),
        ),
        store = store,
        scope = CoroutineScope(Dispatchers.Unconfined),
    )

    @Test
    fun codeIsAskedThenSentWithTheSameSignIn() = runBlocking {
        val server = ScriptedServer()
        server.on("/api/v1/auth/login", 401, """{"errortype":"SecondFactorRequired","error":"Enter the code","data":{"reason":"second_factor_required"}}""")
        server.on("/api/v1/auth/login", 200, minted)
        server.on("/api/v1/auth/session", 200, """{"success":true,"data":$user}""")
        val session = controller(server)

        try {
            session.login("ann@example.test", "pw", "phone")
            fail("a sign-in that owes a code went through")
        } catch (e: JoineryApiError.SecondFactor) {
            assertTrue(e.asksForCode)
        }
        assertFalse(server.bodies[0].second.contains("totp_code"))

        session.login("ann@example.test", "pw", "phone", totpCode = " 123456 ")
        assertTrue(server.bodies[1].second.contains("\"totp_code\":\"123456\""))
        assertTrue(session.state is SessionController.State.LoggedIn)
    }

    @Test
    fun signInToAHeldAccountShowsTheSettlingPage() = runBlocking {
        val server = ScriptedServer()
        server.on("/api/v1/auth/login", 200, minted)
        server.on("/api/v1/auth/session", 200,
            """{"success":true,"data":${user.dropLast(1)},"hold":{"owed":"terms","settle":"/terms-accept"}}}""")
        val session = controller(server)

        session.login("ann@example.test", "pw", "phone")
        val state = session.state
        assertTrue(state is SessionController.State.Held)
        assertEquals("/terms-accept", (state as SessionController.State.Held).settle)
    }

    @Test
    fun settledTermsEnterTheApp() = runBlocking {
        val server = ScriptedServer()
        server.on("/api/v1/auth/login", 200, minted)
        server.on("/api/v1/auth/session", 200,
            """{"success":true,"data":${user.dropLast(1)},"hold":{"owed":"terms","settle":"/terms-accept"}}}""")
        server.on("/api/v1/auth/session", 200, """{"success":true,"data":${user.dropLast(1)},"hold":null}}""")
        val session = controller(server)

        session.login("ann@example.test", "pw", "phone")
        assertTrue(session.state is SessionController.State.Held)
        session.checkHold()
        assertTrue(session.state is SessionController.State.LoggedIn)
    }

    @Test
    fun settledPasswordChangeReturnsToSignIn() = runBlocking {
        val server = ScriptedServer()
        val store = MemoryStore()
        server.on("/api/v1/auth/login", 200, minted)
        server.on("/api/v1/auth/session", 200,
            """{"success":true,"data":${user.dropLast(1)},"hold":{"owed":"password_change","settle":"/change-password-required"}}}""")
        // The password change revoked every session key, this one too.
        server.on("/api/v1/auth/session", 401, """{"errortype":"AuthenticationError","error":"Invalid key","data":{}}""")
        val session = controller(server, store)

        session.login("ann@example.test", "pw", "phone")
        assertTrue(session.state is SessionController.State.Held)
        session.checkHold()
        assertTrue(session.state is SessionController.State.LoggedOut)
        assertNull(store.saved)
    }

    @Test
    fun aHoldMetMidSessionSwitchesToTheSettlingPage() = runBlocking {
        val server = ScriptedServer()
        server.on("/api/v1/auth/login", 200, minted)
        server.on("/api/v1/auth/session", 200, """{"success":true,"data":$user}""")
        server.on("/api/v1/app/navigation", 403,
            """{"errortype":"AccountHold","error":"Choose a new password","data":{"owed":"password_change","settle":"/change-password-required"}}""")
        val session = controller(server)

        session.login("ann@example.test", "pw", "phone")
        assertTrue(session.state is SessionController.State.LoggedIn)
        try {
            session.client.request("GET", "/api/v1/app/navigation")
            fail("a held call answered")
        } catch (e: JoineryApiError.AccountHold) {
        }
        val state = session.state
        assertTrue(state is SessionController.State.Held)
        assertEquals("Choose a new password", (state as SessionController.State.Held).message)
    }
    @Test
    fun passkeySignInSendsThePromptsAnswerWithItsToken() = runBlocking {
        val server = ScriptedServer()
        server.on("/api/v1/auth/passkey_options", 200,
            """{"success":true,"data":{"options":{"challenge":"abc","rpId":"example.test","userVerification":"required"},"ceremony_token":"tok123"}}""")
        server.on("/api/v1/auth/passkey_login", 200, minted)
        server.on("/api/v1/auth/session", 200, """{"success":true,"data":$user}""")
        val session = controller(server)

        var promptSaw = ""
        session.loginWithPasskey("phone") { request ->
            promptSaw = request
            """{"id":"cred","type":"public-key","response":{"signature":"sig"}}"""
        }
        assertTrue(promptSaw.contains("\"challenge\":\"abc\"") && promptSaw.contains("\"userVerification\":\"required\""))
        val sent = server.bodies.first { it.first == "/api/v1/auth/passkey_login" }.second
        assertTrue(sent.contains("\"ceremony_token\":\"tok123\""))
        assertTrue(sent.contains("\"credential\":{\"id\":\"cred\""))
        assertTrue(session.state is SessionController.State.LoggedIn)
    }

    @Test
    fun aRefusedPasskeySignInStaysSignedOut() = runBlocking {
        val server = ScriptedServer()
        server.on("/api/v1/auth/passkey_options", 200,
            """{"success":true,"data":{"options":{"challenge":"abc"},"ceremony_token":"tok123"}}""")
        server.on("/api/v1/auth/passkey_login", 403,
            """{"errortype":"AuthenticationError","error":"This account signs in with a password","data":{}}""")
        val store = MemoryStore()
        val session = controller(server, store)
        try {
            session.loginWithPasskey("phone") { """{"id":"cred"}""" }
            fail("a refused passkey signed in")
        } catch (e: JoineryApiError.Authentication) {
            assertEquals("This account signs in with a password", e.text)
        }
        assertNull(store.saved)
    }
    @Test
    fun aSecondFactorHoldGetsItsOwnWords() {
        assertTrue(SessionController.holdMessage("second_factor").contains("second sign-in step"))
        assertEquals("Security", holdTitle("second_factor"))
        assertTrue(SessionController.holdMessage("something_new").isNotEmpty())
    }
}
