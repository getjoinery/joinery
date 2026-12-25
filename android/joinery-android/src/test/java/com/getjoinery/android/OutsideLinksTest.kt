package com.getjoinery.android

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** Which addresses leave the app, and that a mail opens one only when tapped. */
class OutsideLinksTest {
    @Test
    fun onlyWebMailAndPhoneAddressesLeave() {
        for (scheme in listOf("http", "https", "HTTPS", "mailto", "tel")) assertTrue(scheme, OutsideLinks.allowed(scheme))
        for (scheme in listOf("intent", "market", "otherapp", "file", "content", "javascript", "sms", "", null)) assertFalse("$scheme", OutsideLinks.allowed(scheme))
    }

    @Test
    fun aMailOpensAnAddressOnlyOnATapInItsOwnFrame() {
        assertTrue(OutsideLinks.fromMail("https", mainFrame = true, tapped = true))
        assertFalse("a page that sends itself on", OutsideLinks.fromMail("https", mainFrame = true, tapped = false))
        assertFalse("a frame", OutsideLinks.fromMail("https", mainFrame = false, tapped = true))
        assertFalse("another app's scheme", OutsideLinks.fromMail("otherapp", mainFrame = true, tapped = true))
    }
}
