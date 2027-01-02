package com.getjoinery.mail

import android.net.Uri
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Lock
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.unit.dp
import com.getjoinery.android.OutsideLinks

/**
 * Private mail is opened by the site, in the unlock its owner gives it in a
 * browser. The app's own sign-in never gets that unlock, so here such mail
 * stays locked: nothing is under way, and waiting does not open it. What the
 * app says about it, and the way to read it.
 */
internal object PrivateLocked {
    const val ROW = "Private message"
    const val ROW_NOTE = "Locked"
    const val MESSAGE = "This message is private and locked. Unlock your mail in the browser to read it."
    const val BANNER = "Private mail is locked, and this app can\u2019t unlock it yet. To read it, open your mail in the browser and unlock it there."
    const val BUTTON = "Open in Browser"

    /** The site's own mail page. */
    fun page(baseUrl: String): String = baseUrl.trimEnd('/') + "/profile/mailbox/mailbox"
}

/** Says that the Private mail in view is locked, with the one way to read it. */
@Composable
internal fun PrivateLockedBanner(baseUrl: String) {
    val context = LocalContext.current
    Surface(
        color = MaterialTheme.colorScheme.secondaryContainer,
        modifier = Modifier.fillMaxWidth().padding(horizontal = 12.dp, vertical = 6.dp).testTag("mail_private_locked"),
        shape = MaterialTheme.shapes.medium,
    ) {
        Column(Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.Top) {
                Icon(Icons.Outlined.Lock, contentDescription = null, modifier = Modifier.size(20.dp))
                Text(PrivateLocked.BANNER, style = MaterialTheme.typography.bodyMedium, modifier = Modifier.weight(1f))
            }
            Button(
                onClick = { OutsideLinks.open(context, Uri.parse(PrivateLocked.page(baseUrl))) },
                modifier = Modifier.testTag("mail_private_open"),
            ) { Text(PrivateLocked.BUTTON) }
        }
    }
}
