package com.getjoinery.mail.drafts

import com.getjoinery.android.ApiClient
import com.getjoinery.android.ApiCredentials
import com.getjoinery.android.JoineryApiError
import com.getjoinery.android.JoineryConfig
import com.getjoinery.android.vault.VaultCrypto
import com.getjoinery.mail.ComposeMode
import com.getjoinery.mail.MailApi
import com.getjoinery.mail.MailOutgoingAttachment
import kotlinx.coroutines.runBlocking
import okhttp3.Interceptor
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import okio.Buffer
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * A send whose draft was sent or deleted from another window or device: the
 * refusal is told apart by its reason, and the compose goes on without that
 * draft.
 */
class DraftGoneTest {
    private val vault = VaultCrypto.generateKeypair()
    private var reason = ""
    private var nextDraft = 7
    private val posted = ArrayList<String>()

    private val http = OkHttpClient.Builder().addInterceptor(Interceptor { chain ->
        val req = chain.request()
        val path = req.url.encodedPath
        val text = Buffer().also { req.body?.writeTo(it) }.readUtf8()
        val refused = (path.endsWith("/mailbox/send") || path.endsWith("/mailbox/draft_get")) && reason.isNotEmpty()
        val lost = path.startsWith("/file/")
        val body = when {
            path.endsWith("/vault_client_probe") ->
                """{"success":true,"data":{"set_up":true,"public_key":"${vault.publicKeyB64}","key_generation":1}}"""
            refused -> """{"api_version":"1.0","errortype":"ActionError","error":"The server's words.","data":{"reason":"$reason"}}"""
            path.endsWith("/mailbox/send") -> """{"success":true,"data":{"sent":true,"outbound_id":5}}"""
            else -> """{"success":true,"data":{"draft_id":$nextDraft,"sealed_ad_prefix":"mail:","attachments":[],"parts":[]}}"""
        }
        if (!path.endsWith("/vault_client_probe")) posted.add(text)
        Response.Builder().request(req).protocol(Protocol.HTTP_1_1).code(if (refused) 422 else if (lost) 404 else 200).message("")
            .body(body.toByteArray().toResponseBody(null)).build()
    }).build()

    private val client = ApiClient(JoineryConfig(baseUrl = "https://dev.example.test", clientApp = "t", clientVersion = "1", appName = "t"), http)
        .apply { credentials = ApiCredentials("pub", "secret", site) }

    private val content = ComposeContent(aliasId = 3, mode = ComposeMode.NEW, sourceId = null,
        sender = "me@example.test", to = "you@example.test", subject = "S", body = "What was typed")

    private suspend fun send(draftId: Int?, files: List<MailOutgoingAttachment> = emptyList()) =
        MailApi(client).send(mode = ComposeMode.NEW, aliasId = 3, to = content.to, cc = "", subject = content.subject,
            body = content.body, attachments = files, draftId = draftId)

    private fun refusal(code: String, files: List<MailOutgoingAttachment> = emptyList()): Exception = runBlocking {
        reason = code
        try {
            send(7, files)
            throw AssertionError("the send was not refused")
        } catch (e: JoineryApiError) {
            e
        }
    }

    @Test
    fun onlyASentOrDeletedDraftIsGone() {
        val file = MailOutgoingAttachment(filename = "r.pdf", mimeType = "application/pdf", data = byteArrayOf(1))
        for (code in listOf("draft_sent", "draft_gone")) {
            for (files in listOf(emptyList(), listOf(file))) {
                assertEquals(code, "The server's words.", DraftGone.from(refusal(code, files))?.text)
            }
        }
        val sending = refusal("draft_sending")
        assertNull("a draft being sent keeps its id", DraftGone.from(sending))
        assertEquals("The server's words.", (sending as JoineryApiError).displayMessage)
        assertNull(DraftGone.from(JoineryApiError.Validation("Add a recipient.", emptyMap())))
        assertNull(DraftGone.from(JoineryApiError.Malformed))
    }

    @Test
    fun theNoticeNamesTheFilesOnlyThatDraftHeld() {
        val gone = DraftGone.from(refusal("draft_gone"))!!
        assertEquals("The server's words. What you typed is still here: press Send again to send it as a new message.",
            gone.notice(emptyList()))
        assertEquals("The server's words. What you typed is still here: press Send again to send it as a new message. " +
            "First attach again: a.pdf, b.png.", gone.notice(listOf("a.pdf", "b.png")))
    }

    @Test
    fun aFortressDraftWhoseFilesWentWithItIsGoneToo() = runBlocking {
        val s = MailDrafts.Session(fortress = true).apply {
            draftId = 7
            adPrefix = "mail:"
            dek = ByteArray(32)
            parts.add(SavedPart(1, "draft:1", "a.pdf", "application/pdf", "", false, 3, "https://dev.example.test/file/1"))
        }
        suspend fun failure(): Exception = try {
            MailDrafts(client, null).openedParts(s, setOf("draft:1"))
            throw AssertionError("the file was fetched")
        } catch (e: JoineryApiError) {
            e
        }
        for (code in listOf("draft_sent", "draft_gone")) {
            reason = code
            assertEquals(code, "The server's words.", DraftGone.from(failure())?.text)
        }
        reason = ""
        val still = failure()
        assertNull("a draft that is still there is not gone", DraftGone.from(still))
        assertEquals("This file could not be fetched.", (still as JoineryApiError).displayMessage)
    }

    @Test
    fun theNextSaveMakesANewDraftAndTheNextSendNamesNone() = runBlocking {
        val drafts = MailDrafts(client, null)
        val s = MailDrafts.Session(fortress = false)
        drafts.save(s, content, emptyList(), null)
        drafts.save(s, content, emptyList(), null)
        assertFalse(posted[0].contains("draft_id"))
        assertTrue(posted[1].contains("draft_id"))

        s.leaveDraft()
        nextDraft = 8
        send(s.draftId)
        assertFalse(posted[2].contains("draft_id"))
        drafts.save(s, content, emptyList(), null)
        assertFalse(posted[3].contains("draft_id"))
        assertTrue(posted[3].contains("What was typed"))
        assertEquals(8, s.draftId)
    }

    @Test
    fun aFortressComposeSealsItsNextDraftUnderANewKey() = runBlocking {
        val drafts = MailDrafts(client, null)
        val s = MailDrafts.Session(fortress = true)
        drafts.save(s, content, emptyList(), null)
        val oldKey = s.dek!!.copyOf()

        s.leaveDraft()
        assertNull(s.dek)
        assertNull(s.adPrefix)
        assertTrue(s.parts.isEmpty())
        posted.clear()
        nextDraft = 8
        drafts.save(s, content, emptyList(), null)
        assertEquals("the clear first save, then the text", 2, posted.size)
        assertFalse(posted[0].contains("draft_id"))
        assertTrue(posted[1].contains("draft_id"))
        assertEquals(8, s.draftId)
        assertNotNull(s.dek)
        assertFalse(oldKey.contentEquals(s.dek!!))
    }
}
