package com.getjoinery.member

import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createEmptyComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.test.espresso.Espresso
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/**
 * The native calendar with more than one calendar: an entry made on the second
 * one leaves the screen when that calendar is unchecked in the list, comes back
 * with it, and is deleted. The gate script makes the calendar
 * (phone_calendar_fixtures.php) and reads the entry's row afterwards.
 */
@RunWith(AndroidJUnit4::class)
class CalendarGateTest {

    @get:Rule
    val compose = createEmptyComposeRule()

    private fun waitForText(text: String, shown: Boolean) = compose.waitUntil(20_000) {
        compose.onAllNodesWithText(text).fetchSemanticsNodes().isNotEmpty() == shown
    }

    /** Opens the list, taps the calendar's checkbox and closes the list. */
    private fun tapCheckbox(row: String, wasShown: Boolean) {
        compose.onNodeWithTag("cal_list").performClick()
        compose.awaitTag(row)
        compose.onNodeWithTag(row).run { if (wasShown) assertIsOn() else assertIsOff() }.performClick()
        compose.onNodeWithTag(row).run { if (wasShown) assertIsOff() else assertIsOn() }
        Espresso.pressBack()
        compose.waitUntil(10_000) { !compose.hasTag("cal_list_sheet") }
    }

    @Test
    fun entryOnAnotherCalendarAndItsCheckbox() {
        val title = MemberGate.arg("cal_title")
        val calendar = MemberGate.arg("cal_calendar_name")
        val row = "cal_list_row_${MemberGate.arg("cal_calendar_id")}"

        MemberGate.launch()
        compose.signIn()
        compose.openNavEntry("core-calendar")
        compose.awaitTag("cal_grid")
        compose.awaitTag("cal_list")

        // A new entry starts on the default calendar; pick the other one.
        compose.onNodeWithTag("cal_add").performClick()
        compose.awaitTag("cal_entry_title")
        compose.onNodeWithTag("cal_entry_title").performTextInput(title)
        compose.awaitTag("cal_entry_calendar")
        compose.onNodeWithTag("cal_entry_calendar").assertTextContains("My Calendar").performClick()
        compose.waitUntil(5_000) { compose.onAllNodesWithText(calendar).fetchSemanticsNodes().isNotEmpty() }
        compose.onNodeWithText(calendar).performClick()
        compose.onNodeWithTag("cal_entry_calendar").assertTextContains(calendar)
        compose.onNodeWithTag("cal_entry_save").performClick()
        waitForText(title, shown = true)

        tapCheckbox(row, wasShown = true)
        waitForText(title, shown = false)
        tapCheckbox(row, wasShown = false)
        waitForText(title, shown = true)

        // The editor shows the calendar it is on. Delete it.
        compose.onNode(hasText(title)).performClick()
        compose.awaitTag("cal_entry_calendar")
        compose.onNodeWithTag("cal_entry_calendar").assertTextContains(calendar)
        compose.onNodeWithTag("cal_entry_delete").performScrollTo().performClick()
        compose.onNodeWithText("Delete").performClick()
        waitForText(title, shown = false)
    }
}
