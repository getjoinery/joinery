package com.getjoinery.mail.drafts

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock

/**
 * Which changes of one compose are not on its draft yet. Saves run one at a
 * time, each of what the compose holds when it begins. A file picked or a word
 * typed while one runs is not on that one, so it stays unsaved for the next.
 * After a save that fails, everything it was to keep is still unsaved.
 */
class DraftSaver {
    private val oneAtATime = Mutex()
    private var edits = 0
    private var saved = 0

    val unsaved: Boolean get() = edits != saved

    /** A save is running: what it carries may not be taken off the message now. */
    var running by mutableStateOf(false)
        private set

    fun edited() {
        edits++
    }

    /** Save once, when something is unsaved. What [save] throws, this throws. */
    suspend fun saveOnce(save: suspend () -> Unit) {
        oneAtATime.withLock {
            if (!unsaved) return
            val at = edits
            running = true
            try {
                save()
                saved = at
            } finally {
                running = false
            }
        }
    }

    /** For closing: also what changed while the last save ran. */
    suspend fun saveAll(save: suspend () -> Unit) {
        while (unsaved) saveOnce(save)
    }

    /** Wait for the saves asked for so far. */
    suspend fun settled() {
        oneAtATime.withLock { }
    }
}
