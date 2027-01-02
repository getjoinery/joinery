package com.getjoinery.mail.drafts

import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.yield
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** What a compose still has to save, whatever happens while a save runs. */
class DraftSaverTest {
    /** The file on the message, and what each save took with it. */
    private val files = ArrayList<String>()
    private val kept = ArrayList<List<String>>()

    @Test
    fun aFilePickedDuringASaveGoesWithTheNextOne() = runBlocking {
        val saver = DraftSaver()
        val answer = CompletableDeferred<Unit>()
        saver.edited()
        val first = launch { saver.saveOnce { kept.add(files.toList()); answer.await() } }
        yield()
        assertTrue(saver.running)
        files.add("report.pdf")
        saver.edited()
        answer.complete(Unit)
        first.join()
        assertFalse(saver.running)
        assertTrue("the file is on no draft yet", saver.unsaved)

        saver.saveAll { kept.add(files.toList()) }
        assertEquals(listOf(emptyList(), listOf("report.pdf")), kept)
        assertFalse(saver.unsaved)
    }

    @Test
    fun closingWaitsForTheSaveThatRunsAndKeepsTheRest() = runBlocking {
        val saver = DraftSaver()
        val answer = CompletableDeferred<Unit>()
        saver.edited()
        val first = launch { saver.saveOnce { kept.add(files.toList()); answer.await() } }
        yield()
        files.add("report.pdf")
        saver.edited()
        val closing = launch { saver.saveAll { kept.add(files.toList()) } }
        yield()
        assertEquals("one save at a time", 1, kept.size)
        answer.complete(Unit)
        first.join()
        closing.join()
        assertEquals(listOf("report.pdf"), kept.last())
        assertFalse(saver.unsaved)
    }

    @Test
    fun aSaveThatFailsLeavesItUnsaved() = runBlocking {
        val saver = DraftSaver()
        saver.edited()
        val why = try { saver.saveAll { throw DraftException("no connection") }; "" } catch (e: DraftException) { e.message }
        assertEquals("no connection", why)
        assertTrue(saver.unsaved)
        assertFalse(saver.running)
        saver.saveAll { kept.add(files.toList()) }
        assertEquals(1, kept.size)
    }

    @Test
    fun nothingChangedIsNotSavedAgain() = runBlocking {
        val saver = DraftSaver()
        saver.saveAll { kept.add(files.toList()) }
        saver.edited()
        saver.saveOnce { kept.add(files.toList()) }
        saver.saveOnce { kept.add(files.toList()) }
        saver.settled()
        assertEquals(1, kept.size)
    }
}
