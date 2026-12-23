package com.getjoinery.memberkit

import com.getjoinery.android.ApiClient
import com.getjoinery.android.JoineryConfig
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * A conversation opens on its newest messages, and older ones go in front of
 * them, each once, until there are none.
 */
class ConversationThreadStoreTest {

    /** A conversation of 120 messages, answered as `conversation_thread` does. */
    private class LongConversationApi : ConversationApi(ApiClient(JoineryConfig("http://127.0.0.1", "test", "0", "test"))) {
        var calls = 0

        override suspend fun thread(
            conversationId: Int?,
            to: Int?,
            before: String?,
            after: String?,
            newest: Boolean,
            beforeMessageId: Int?,
        ): ThreadPayload {
            calls++
            val last = when {
                beforeMessageId != null -> beforeMessageId - 1
                newest -> 120
                else -> 50
            }
            val first = maxOf(1, last - 49)
            return ThreadPayload(
                isComposeMode = false,
                conversationId = conversationId,
                otherDisplayName = "Ann",
                otherUserId = 2,
                isMuted = false,
                messages = (first..last).map {
                    ThreadMessage(messageId = it, senderId = 2, body = "line $it", time = "2026-07-01 10:00:00", isMine = false)
                },
                hasMore = first > 1,
            )
        }
    }

    private fun ids(store: ConversationThreadStore) = store.messages.map { it.messageId }

    @Test
    fun opensOnTheNewestAndLoadsOlderOnesInFront() = runTest {
        val api = LongConversationApi()
        val store = ConversationThreadStore(api, ThreadOrigin.Conversation(5, "Ann"))

        store.load()
        assertEquals((71..120).toList(), ids(store))
        assertTrue(store.hasMore)

        store.loadOlder()
        assertEquals((21..120).toList(), ids(store))
        assertTrue(store.hasMore)

        store.loadOlder()
        assertEquals((1..120).toList(), ids(store))
        assertFalse(store.hasMore)

        store.loadOlder()
        assertEquals("nothing older is asked for", 3, api.calls)
    }
}
