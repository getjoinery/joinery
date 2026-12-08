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
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.launch

/**
 * The person owes a password change or terms (403 `AccountHold`): the rest of
 * the API refuses them until it is settled, so the app shows only the website
 * page that settles it, signed in through the web-session bridge.
 *
 * When a page other than [SessionController.State.Held.settle] finishes
 * loading, the person has moved on: ask `auth/session` whether the hold is
 * over. Settled terms enter the app; a settled password change revoked the
 * key, so the app returns to sign-in (docs/api.md § auth/session).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun AccountHoldScreen(session: SessionController, held: SessionController.State.Held) {
    val scope = rememberCoroutineScope()
    val web = remember { WebSessionCoordinator(session.client) }
    val state = remember(held.settle) { WebPageState() }
    val settlePath = held.settle.substringBefore('?')

    Scaffold(
        modifier = Modifier.testTag("account_hold"),
        topBar = {
            TopAppBar(
                title = { Text(if (held.owed == "terms") "Terms" else "New password", maxLines = 1) },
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
            WebScreen(held.settle, session.client, web, state, onPageLoaded = { path ->
                if (path != settlePath) scope.launch { session.checkHold() }
            })
        }
    }
}
