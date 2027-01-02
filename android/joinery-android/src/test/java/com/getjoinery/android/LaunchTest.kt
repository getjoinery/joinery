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

    /** What the app shows, what became of the key, and how many requests carried it. */
    private fun launched(status: Int, body: String, site: String = "", asked: MutableList<String?> = mutableListOf()): String = runBlocking {
        val http = OkHttpClient.Builder().addInterceptor(Interceptor { chain ->
            asked.add(chain.request().header("secret-key"))
            Response.Builder().request(chain.request()).protocol(Protocol.HTTP_1_1).code(status).message("x")
                .header("Location", "https://elsewhere.example/").body(body.toResponseBody(null)).build()
        }).build()
        val store = Memory(ApiCredentials("pub", "sec", site))
        val session = SessionController(
            ApiClient(JoineryConfig(baseUrl = "https://site.test", clientApp = "t", clientVersion = "1", appName = "t"), http),
            store, CoroutineScope(Dispatchers.Unconfined))
        session.bootstrap()
        session.state.javaClass.simpleName + (store.saved?.let { ", key kept" + if (it.site == site) "" else " for ${it.site}" } ?: ", key deleted")
    }

    @Test fun redirect() = assertEquals("LoggedIn, key kept for https://site.test:443", launched(302, "<html>moved</html>"))
    @Test fun proxyPage() = assertEquals("LoggedIn, key kept for https://site.test:443", launched(503, "<html>back soon</html>"))
    @Test fun serverError() = assertEquals("LoggedIn, key kept for https://site.test:443", launched(500, """{"errortype":"SystemError","error":"x","data":{}}"""))
    @Test fun notTheSitesJson() = assertEquals("LoggedIn, key kept for https://site.test:443", launched(200, """{"ok":true}"""))
    @Test fun revokedKey() = assertEquals("LoggedOut, key deleted", launched(401, """{"errortype":"AuthenticationError","error":"Invalid key","data":{}}"""))

    /** A key goes to the site it came from: started with another address, the app is signed out there and keeps the key. */
    @Test fun keyOfAnotherSite() {
        val asked = mutableListOf<String?>()
        assertEquals("LoggedOut, key kept", launched(200, """{"data":{}}""", "https://other.test:443", asked))
        assertEquals(emptyList<String?>(), asked)
        assertEquals("LoggedIn, key kept", launched(503, "x", "https://site.test:443", asked))
        assertEquals("sec", asked.first())
    }

    @Test fun theClientHandsAKeyToNoOtherSite() {
        val asked = mutableListOf<String?>()
        val http = OkHttpClient.Builder().addInterceptor(Interceptor { chain ->
            asked.add(chain.request().header("secret-key"))
            Response.Builder().request(chain.request()).protocol(Protocol.HTTP_1_1).code(200).message("x")
                .body("""{"data":{}}""".toResponseBody(null)).build()
        }).build()
        val client = ApiClient(JoineryConfig(baseUrl = "https://Site.test/", clientApp = "t", clientVersion = "1", appName = "t"), http)
        assertEquals("https://site.test:443", client.site)
        for (site in listOf("", "https://other.test:443", "https://site.test:8443")) {
            client.credentials = ApiCredentials("pub", "sec", site)
            for (send in listOf<suspend () -> Unit>({ client.request("GET", "/x") }, { client.submitMultipart("x", emptyList(), emptyList()) })) {
                val said = try { runBlocking { send() }; "sent" } catch (e: JoineryApiError.InsecureUrl) { "refused" }
                assertEquals(site, "refused", said)
            }
        }
        assertEquals(emptyList<String?>(), asked)
        runBlocking { client.request("GET", "/x", authenticated = false) }
        client.credentials = ApiCredentials("pub", "sec", client.site)
        runBlocking { client.request("GET", "/x") }
        assertEquals(listOf(null, "sec"), asked)
    }
}
