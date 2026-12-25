package com.getjoinery.android

import android.content.Context
import android.content.Intent
import android.net.Uri

/**
 * Addresses that leave the app: a web page, a mail or a phone number. Any other
 * scheme would hand another app what the page or the mail's sender wrote.
 */
object OutsideLinks {
    private val SCHEMES = setOf("http", "https", "mailto", "tel")

    fun allowed(scheme: String?): Boolean = scheme?.lowercase() in SCHEMES

    /** Whether a mail body's load leaves the app: a tap on a link does, a page
     *  that sends itself on (a meta refresh) or a frame in it never. */
    fun fromMail(scheme: String?, mainFrame: Boolean, tapped: Boolean): Boolean =
        mainFrame && tapped && allowed(scheme)

    /** Open [uri] outside the app; one with another scheme, or that no app
     *  handles, does nothing. */
    fun open(context: Context, uri: Uri) {
        if (!allowed(uri.scheme)) return
        runCatching {
            context.startActivity(Intent(Intent.ACTION_VIEW, uri).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
        }
    }
}
