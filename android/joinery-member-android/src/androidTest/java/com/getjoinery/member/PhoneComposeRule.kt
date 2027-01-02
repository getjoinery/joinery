package com.getjoinery.member

import androidx.compose.runtime.Recomposer
import androidx.compose.runtime.snapshots.Snapshot
import androidx.compose.ui.ExperimentalComposeUiApi
import androidx.compose.ui.InternalComposeUiApi
import androidx.compose.ui.platform.InfiniteAnimationPolicy
import androidx.compose.ui.platform.WindowRecomposerFactory
import androidx.compose.ui.platform.WindowRecomposerPolicy
import androidx.compose.ui.platform.createLifecycleAwareWindowRecomposer
import androidx.compose.ui.test.IdlingResource
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.junit4.createEmptyComposeRule
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.CancellationException
import org.junit.runner.Description
import org.junit.runners.model.Statement

/**
 * A Compose rule that finds and taps things, while the app draws itself the way
 * it does on a phone.
 *
 * Left alone, the test library puts its own engine under the app's screens, and
 * that engine carries on with a request's answer on the network thread. An
 * answer that lands while a screen is being drawn can then be lost: a form
 * keeps its Save button off for good. On a phone every answer arrives on the
 * main thread, between two drawings.
 */
fun phoneComposeRule(): ComposeTestRule = PhoneComposeRule(createEmptyComposeRule())

private class PhoneComposeRule(private val rule: ComposeTestRule) : ComposeTestRule by rule {

    private val drawing = CopyOnWriteArrayList<Recomposer>()

    /** The library waits for its own engine before every tap; this makes it
     *  wait for the app's. */
    private val drawn = object : IdlingResource {
        override val isIdleNow: Boolean
            get() {
                Snapshot.sendApplyNotifications()
                return drawing.none { it.currentState.value > Recomposer.State.ShuttingDown && it.hasPendingWork }
            }
    }

    /** A spinner never comes to rest, so it stands still, as the library has it. */
    private val stillSpinners = object : InfiniteAnimationPolicy {
        override suspend fun <R> onInfiniteOperation(block: suspend () -> R): R =
            throw CancellationException("Endless animations stand still in tests")
    }

    @OptIn(InternalComposeUiApi::class, ExperimentalComposeUiApi::class)
    private val phoneEngine = WindowRecomposerFactory { root ->
        root.createLifecycleAwareWindowRecomposer(stillSpinners).also { drawing += it }
    }

    @OptIn(InternalComposeUiApi::class)
    override fun apply(base: Statement, description: Description): Statement =
        rule.apply(
            object : Statement() {
                override fun evaluate() {
                    rule.registerIdlingResource(drawn)
                    try {
                        WindowRecomposerPolicy.withFactory(phoneEngine) { base.evaluate() }
                    } finally {
                        rule.unregisterIdlingResource(drawn)
                    }
                }
            },
            description,
        )
}
