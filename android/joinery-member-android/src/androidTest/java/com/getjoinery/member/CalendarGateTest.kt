package com.getjoinery.member

import android.view.View
import android.widget.DatePicker
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.ComposeTimeoutException
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.test.espresso.Espresso
import androidx.test.espresso.UiController
import androidx.test.espresso.ViewAction
import androidx.test.espresso.action.ViewActions.click
import androidx.test.espresso.matcher.ViewMatchers.isAssignableFrom
import androidx.test.espresso.matcher.ViewMatchers.withId
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/**
 * The native calendar with more than one calendar: an entry made on the second
 * one leaves the screen when that calendar is unchecked in the list, comes back
 * with it, and is deleted. And an entry over three days, which is on each of them
 * and is moved a week. The gate script makes the calendar and that entry
 * (phone_calendar_fixtures.php) and reads the rows afterwards.
 */
@RunWith(AndroidJUnit4::class)
class CalendarGateTest {

    @get:Rule
    val compose = phoneComposeRule()

    private fun waitForText(text: String, shown: Boolean) = compose.waitUntil(20_000) {
        compose.onAllNodesWithText(text).fetchSemanticsNodes().isNotEmpty() == shown
    }

    /** Waits for the entry form to close after Save; a form that stays says why. */
    private fun awaitFormClosed() = try {
        compose.waitUntil(40_000) { !compose.hasTag("cal_entry_save") }
    } catch (e: ComposeTimeoutException) {
        val said = compose.onAllNodesWithTag("cal_entry_error").fetchSemanticsNodes().firstOrNull()
            ?.config?.getOrNull(SemanticsProperties.Text)?.joinToString()
        val off = compose.onNodeWithTag("cal_entry_save").fetchSemanticsNode().config.contains(SemanticsProperties.Disabled)
        throw AssertionError("The form stayed open after Save: " +
            (said ?: if (off) "Save is off, the form waits for an answer" else "the tap did nothing"))
    }

    /** Picks the day in the date dialog that is open, and closes it. */
    private fun pickDay(day: Int) {
        Espresso.onView(isAssignableFrom(DatePicker::class.java)).perform(object : ViewAction {
            override fun getConstraints() = isAssignableFrom(DatePicker::class.java)
            override fun getDescription() = "pick day $day of the month shown"
            override fun perform(ui: UiController, view: View) {
                val picker = view as DatePicker
                picker.updateDate(picker.year, picker.month, day)
            }
        })
        Espresso.onView(withId(android.R.id.button1)).perform(click())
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
        awaitFormClosed()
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

    /** From the 10th of this month, 9:00 AM, until the 12th, 5:00 PM. */
    @Test
    fun entryOverThreeDaysMovesWhole() {
        val title = MemberGate.arg("cal_trip_title")
        fun says(time: String) = hasTestTag("cal_agenda_row") and hasText(title) and hasText(time, substring = true)
        fun expect(day: String, time: String) {
            compose.onNodeWithText(day).performClick()
            compose.waitUntil(20_000) { compose.onAllNodes(says(time)).fetchSemanticsNodes().size == 1 }
        }

        MemberGate.launch()
        compose.signIn()
        compose.openNavEntry("core-calendar")
        compose.awaitTag("cal_grid")
        expect("10", "from 9:00")
        expect("11", "All day")
        expect("12", "until 5:00")
        compose.onNodeWithText("13").performClick()
        waitForText(title, shown = false)

        // A new start date, a week later, takes the end date along.
        expect("11", "All day")
        compose.onNode(says("All day")).performClick()
        compose.awaitTag("cal_entry_date")
        compose.onNodeWithTag("cal_entry_date").assertTextContains(" 10,", substring = true)
        compose.onNodeWithTag("cal_entry_end_date").assertTextContains(" 12,", substring = true)
        compose.onNodeWithTag("cal_entry_date").performClick()
        pickDay(17)
        compose.onNodeWithTag("cal_entry_date").assertTextContains(" 17,", substring = true)
        compose.onNodeWithTag("cal_entry_end_date").assertTextContains(" 19,", substring = true)
        compose.onNodeWithTag("cal_entry_save").performClick()
        awaitFormClosed()
        waitForText(title, shown = false)
        expect("19", "until 5:00")
    }
}
