package com.getjoinery.android

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.launch

/**
 * The person owes a password change or terms (403 `AccountHold`): the rest of
 * the API refuses them until it is settled, so the app shows only the website
 * page that settles it, signed in through the web-session bridge.
 *
 * Every page load after the first asks `auth/session` whether the hold is
 * over: settling may leave the person on the same page (a second factor set
 * up on /profile/security reloads it). No hold enters the app; a settled
 * password change revoked the key, so the app returns to sign-in
 * (docs/api.md § auth/session).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun AccountHoldScreen(session: SessionController, held: SessionController.State.Held) {
    val scope = rememberCoroutineScope()
    val web = remember { WebSessionCoordinator(session.client) }
    val state = remember(held.settle) { WebPageState() }
    // The settling page's own first load is not news; every load after it may be.
    var loads by remember(held.settle) { mutableStateOf(0) }

    Scaffold(
        modifier = Modifier.testTag("account_hold"),
        topBar = {
            TopAppBar(
                title = { Text(holdTitle(held.owed), maxLines = 1) },
                actions = {
                    TextButton(onClick = { scope.launch { session.logout() } }, modifier = Modifier.testTag("account_hold_sign_out")) {
                        Text("Sign out")
                    }
                },
            )
        },
    ) { padding ->
        Column(Modifier.fillMaxSize().padding(padding)) {
            Text(held.message, modifier = Modifier.padding(16.dp).testTag("account_hold_message"))
            WebScreen(held.settle, session.client, web, state, onPageLoaded = {
                loads += 1
                if (loads > 1) scope.launch { session.checkHold() }
            })
        }
    }
}

/** The hold screen's title for what is owed (`data.owed`). */
internal fun holdTitle(owed: String): String = when (owed) {
    "terms" -> "Terms"
    "password_change" -> "New password"
    "second_factor" -> "Security"
    else -> "Your account"
}
