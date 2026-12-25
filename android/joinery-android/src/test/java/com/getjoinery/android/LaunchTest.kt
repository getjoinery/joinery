package com.getjoinery.android

import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.runBlocking
import okhttp3.Interceptor
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertEquals
import org.junit.Test

/** What an app with a stored session does at launch when the site gives no answer of its own. */
class LaunchTest {
    private class Memory(var saved: ApiCredentials?) : CredentialStore {
        override fun loadCredentials() = saved
        override fun saveCredentials(credentials: ApiCredentials) { saved = credentials }
        override fun deleteCredentials() { saved = null }
    }

    private fun launched(status: Int, body: String): String = runBlocking {
        val http = OkHttpClient.Builder().addInterceptor(Interceptor { chain ->
            Response.Builder().request(chain.request()).protocol(Protocol.HTTP_1_1).code(status).message("x")
                .header("Location", "https://elsewhere.example/").body(body.toResponseBody(null)).build()
        }).build()
        val store = Memory(ApiCredentials("pub", "sec"))
        val session = SessionController(
            ApiClient(JoineryConfig(baseUrl = "https://site.test", clientApp = "t", clientVersion = "1", appName = "t"), http),
            store, CoroutineScope(Dispatchers.Unconfined))
        session.bootstrap()
        session.state.javaClass.simpleName + if (store.saved == null) ", key deleted" else ", key kept"
    }

    @Test fun redirect() = assertEquals("LoggedIn, key kept", launched(302, "<html>moved</html>"))
    @Test fun proxyPage() = assertEquals("LoggedIn, key kept", launched(503, "<html>back soon</html>"))
    @Test fun serverError() = assertEquals("LoggedIn, key kept", launched(500, """{"errortype":"SystemError","error":"x","data":{}}"""))
    @Test fun notTheSitesJson() = assertEquals("LoggedIn, key kept", launched(200, """{"ok":true}"""))
    @Test fun revokedKey() = assertEquals("LoggedOut, key deleted", launched(401, """{"errortype":"AuthenticationError","error":"Invalid key","data":{}}"""))
}
