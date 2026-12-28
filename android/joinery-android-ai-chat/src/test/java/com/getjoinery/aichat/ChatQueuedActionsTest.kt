package com.getjoinery.aichat

import com.getjoinery.android.ApiClient
import com.getjoinery.android.JoineryConfig
import com.getjoinery.android.JsonValue
import java.io.IOException
import java.util.Collections
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import okio.Buffer
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** What waits for the person in a chat: the cards come after a turn, an answer
 *  goes to ai_action_resolve, and the chat goes on by itself once the last
 *  card that brings something back has been answered. The server is a stand-in
 *  that keeps its own pending list. */
class ChatQueuedActionsTest {

    private class Server {
        /** action id → whether the chat goes on once it is approved. */
        val pending = Collections.synchronizedMap(LinkedHashMap<Int, Boolean>())
        val calls: MutableList<Pair<String, JsonValue>> = Collections.synchronizedList(ArrayList())
        var loseNextAnswer = false
        var vaultLocked = false
        var nextStatus = "approved"

        fun count(action: String) = synchronized(calls) { calls.count { it.first == action } }
        fun goOns() = synchronized(calls) {
            calls.count { it.first == "chat_send" && it.second["continue"]?.boolValue == true }
        }

        private fun card(id: Int, continues: Boolean, status: String) =
            """{"action_id":$id,"status":"$status","locked":false,"facts":["Do $id"],"fields":null,""" +
                """"why":null,"model_note":"","continues":$continues,"conversation_id":29,""" +
                """"result":${if (status == "pending") "null" else "\"Result $id\""}}"""

        private fun answer(action: String, body: JsonValue): String = when (action) {
            "ai_actions_list" -> synchronized(pending) {
                """{"actions":[${pending.entries.joinToString(",") { card(it.key, it.value, "pending") }}]}"""
            }
            "ai_action_resolve" -> {
                val id = body["action_id"]!!.intValue!!
                val continues = pending.remove(id) ?: false
                if (loseNextAnswer) { loseNextAnswer = false; throw IOException("timeout") }
                val status = if (body["resolution"]?.stringValue == "approve") nextStatus else "declined"
                """{"card":${card(id, continues, status)},"pending_count":${pending.size}}"""
            }
            "chat_send" ->
                if (vaultLocked) """{"locked":true,"conversation_id":29,"message":"Unlock your vault to continue this protected chat."}"""
                else """{"conversation_id":29,"message_id":90,"is_new":false,"title":"Jigs","user_message":null,"status":"running"}"""
            "chat_poll" ->
                """{"status":"complete","message":{"id":90,"role":"assistant","content":"The page says 12 mm.","status":"complete"}}"""
            "chat_thread" ->
                """{"conversation":{"id":29,"title":"Jigs"},"messages":[{"id":80,"role":"assistant","content":"I asked.","status":"complete"}]}"""
            else -> error("unexpected action $action")
        }

        val api = ChatApi(ApiClient(JoineryConfig("https://site.example", "test", "0", "test"),
            OkHttpClient.Builder().addInterceptor { chain ->
                val action = chain.request().url.pathSegments.last()
                val body = JsonValue.parse(Buffer().also { chain.request().body!!.writeTo(it) }.readUtf8())
                calls.add(action to body)
                Response.Builder().request(chain.request()).protocol(Protocol.HTTP_1_1).code(200).message("OK")
                    .body("""{"data":${answer(action, body)}}""".toResponseBody("application/json".toMediaType()))
                    .build()
            }.build()))
    }

    private suspend fun until(what: String, condition: () -> Boolean) = try {
        withTimeout(10_000) { while (!condition()) delay(10) }
    } catch (e: Exception) {
        throw AssertionError("never: $what", e)
    }

    private fun chat(server: Server, test: suspend CoroutineScope.(ChatThreadStore) -> Unit) = runBlocking {
        val store = ChatThreadStore(server.api, 29, "Jigs", this)
        store.load()
        test(store)
        store.stopPolling()
    }

    @Test
    fun anOpenedChatShowsItsCardsAndADeclineRunsNothing() {
        val server = Server().apply { pending[5] = true }
        chat(server) { store ->
            assertEquals(listOf(5), store.queued.map { it.id })
            assertEquals("Do 5", store.queued.first().headline)

            store.resolveQueued(store.queued.first(), approve = false)
            assertTrue(store.queued.isEmpty())
            assertEquals("Declined — nothing was run.", store.queuedNotice)
            assertEquals("decline", server.calls.last { it.first == "ai_action_resolve" }.second["resolution"]?.stringValue)
            assertEquals(0, server.goOns())
        }
    }

    @Test
    fun theChatGoesOnOnceTheLastWebCardIsAnswered() {
        val server = Server().apply { pending[5] = true; pending[6] = true; pending[7] = false }
        chat(server) { store ->
            store.resolveQueued(store.queued.first { it.id == 5 }, approve = true)
            assertEquals("a second page still waits", 0, server.goOns())
            assertEquals("Approved — done. Result 5", store.queuedNotice)

            store.resolveQueued(store.queued.first { it.id == 6 }, approve = true)
            assertEquals("a card that brings nothing back holds nothing up", 1, server.goOns())
            until("the answer arrives") { store.messages.last().content == "The page says 12 mm." }
            val sent = server.calls.last { it.first == "chat_send" }.second
            assertEquals(29, sent["conversation_id"]?.intValue)
            assertEquals("no message of the person's is sent", null, sent["message"])
            until("the cards are read again after the turn") { server.count("ai_actions_list") >= 4 }
            assertEquals(listOf(7), store.queued.map { it.id })
            assertEquals(1, server.goOns())
        }
    }

    @Test
    fun aFailedCallGoesOnTooAndAWriteDoesNot() {
        val server = Server().apply { pending[5] = true; nextStatus = "failed" }
        chat(server) { store ->
            store.resolveQueued(store.queued.first(), approve = true)
            assertEquals("the model reads why it failed", 1, server.goOns())
        }
        val write = Server().apply { pending[5] = false }
        chat(write) { store ->
            store.resolveQueued(store.queued.first(), approve = true)
            assertEquals("Approved — done. Result 5", store.queuedNotice)
            assertEquals(0, write.goOns())
        }
    }

    @Test
    fun anAnswerLostOnTheWayBackIsReadFromTheList() {
        val server = Server().apply { pending[5] = true; loseNextAnswer = true }
        chat(server) { store ->
            store.resolveQueued(store.queued.first(), approve = true)
            assertEquals("the card is gone, so it ran and the chat goes on", 1, server.goOns())
            assertEquals(null, store.resolvingId)
        }
    }

    @Test
    fun aLockedVaultIsSaidInWordsAndTheChatStaysUsable() {
        val server = Server().apply { pending[5] = true; vaultLocked = true }
        chat(server) { store ->
            store.resolveQueued(store.queued.first(), approve = true)
            assertEquals(ChatStatus.FAILED, store.messages.last().status)
            assertEquals("Unlock your vault to continue this protected chat.", store.messages.last().error)
            assertFalse(store.isSending)
            store.refreshQueued()
            assertEquals("it does not try again by itself", 1, server.goOns())
        }
    }
}
