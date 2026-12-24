package com.getjoinery.android

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** What a file a page made is called and typed as. Saving one is on the phone: PageFilesOnPhoneTest. */
class PageFilesTest {
    @Test
    fun onlyAPagesOwnFileIsReadOutOfThePage() {
        assertTrue(PageFiles.handles("blob:https://dev.example.test/3c1f"))
        assertFalse(PageFiles.handles("https://dev.example.test/file?x=blob:"))
    }

    @Test
    fun theNameIsOneAFolderCanHold() {
        assertEquals("Recovery key.txt", PageFiles.fileName("Recovery key.txt"))
        assertEquals("_etc_passwd", PageFiles.fileName("/etc/passwd"))
        assertEquals("_.._x", PageFiles.fileName("../../x").trimStart('.'))
        assertEquals("a_b_.txt", PageFiles.fileName("a\nb?.txt"))
        assertEquals("download", PageFiles.fileName(" "))
        val long = PageFiles.fileName("n".repeat(300) + ".vcf")
        assertEquals(120, long.length)
        assertTrue(long.endsWith("n.vcf"))
    }

    @Test
    fun theTypeFollowsTheEndingAndThenThePage() {
        val known = mapOf("pdf" to "application/pdf")
        assertEquals("application/pdf", PageFiles.mimeType("a.PDF", "application/octet-stream") { known[it] })
        assertEquals("text/x-own", PageFiles.mimeType("a.own", "text/x-own; charset=utf-8") { known[it] })
        assertEquals("application/octet-stream", PageFiles.mimeType("a", "") { known[it] })
    }

    @Test
    fun aSecondFileOfOneNameIsNumbered() {
        assertEquals("a.txt", PageFiles.numbered("a.txt", 0))
        assertEquals("a (2).txt", PageFiles.numbered("a.txt", 2))
        assertEquals("a (1)", PageFiles.numbered("a", 1))
    }
}
