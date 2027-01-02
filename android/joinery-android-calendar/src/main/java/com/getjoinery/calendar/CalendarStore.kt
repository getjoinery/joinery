package com.getjoinery.calendar

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import com.getjoinery.android.JoineryApiError
import java.text.SimpleDateFormat
import java.util.Calendar
import java.util.Date
import java.util.Locale
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext

/**
 * State for the calendar screen: one month window of aggregated items,
 * grouped by local day, plus the selected day and the member's list of
 * calendars. All writes go through [CalendarApi] and reload the window — the server (shared with the web
 * calendar) is the single source of truth.
 */
class CalendarStore(
    val api: CalendarApi,
    val calendar: Calendar = Calendar.getInstance(),
    today: Date = Date(),
) {
    sealed class Phase {
        object Loading : Phase()
        object Loaded : Phase()
        data class Failed(val message: String) : Phase()
    }

    var phase by mutableStateOf<Phase>(Phase.Loading)
        private set
    var itemsByDay by mutableStateOf<Map<String, List<CalItem>>>(emptyMap())
        private set
    var displayedMonth by mutableStateOf(CalMonthMath.monthStart(today, calendar))
        private set
    var selectedDate by mutableStateOf(CalDisplay.startOfDay(today, calendar))

    /** The member's calendars and what else can be on theirs; null until the
     *  site has answered, and always from a site without several calendars. */
    var list by mutableStateOf<CalList?>(null)
        private set

    /** Why the last change to the list was refused. */
    var listError by mutableStateOf<String?>(null)
        private set

    /** Ignores stale in-flight loads after the month changes. */
    private var loadGeneration = 0

    /** Ignores a list read that a change has overtaken. */
    private var listGeneration = 0

    /** The list as the site last answered it, without changes on their way. */
    private var siteList: CalList? = null
    private var changesUnderWay = 0
    private val oneChangeAtATime = Mutex()

    val monthTitle: String
        get() = SimpleDateFormat("MMMM yyyy", Locale.getDefault())
            .apply { timeZone = calendar.timeZone }
            .format(displayedMonth)

    fun items(day: Date): List<CalItem> =
        (itemsByDay[CalDisplay.dayKey(day, calendar)] ?: emptyList())
            .sortedWith(CalDisplay.agendaComparator)

    /** Up to [limit] dot colors for a day cell. */
    fun dotColors(day: Date, limit: Int = 3): List<String> =
        items(day).take(limit).map { it.colorHex }

    suspend fun initialLoad() {
        phase = Phase.Loading
        reload()
    }

    /** Re-fetch the current month window and the list (pull-to-refresh, after
     *  saves, back from a web page). */
    suspend fun reload() = coroutineScope {
        launch { loadList() }
        loadWindow()
    }

    /** Re-read the list. When it cannot be read, the one shown stays. */
    suspend fun loadList() {
        if (changesUnderWay > 0) return
        listError = null
        listGeneration += 1
        val generation = listGeneration
        val answer = try {
            api.list()
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            return
        }
        if (generation != listGeneration) return
        siteList = answer
        list = answer
    }

    /** Show or hide one row. The tick moves at once. Changes go to the site one
     *  at a time, also when the screen is left meanwhile; after the last, the
     *  list is what the site says it is and the calendar is read again. */
    suspend fun setHidden(hidden: Boolean, which: CalListRow.Which) {
        listGeneration += 1
        changesUnderWay += 1
        list = list?.with(which, hidden)
        listError = null
        withContext(NonCancellable) {
            oneChangeAtATime.withLock {
                try {
                    siteList = api.setHidden(hidden, which)
                } catch (e: Exception) {
                    listError = (e as? JoineryApiError)?.displayMessage ?: (e.message ?: "Something went wrong.")
                }
            }
            changesUnderWay -= 1
        }
        if (changesUnderWay > 0) return
        list = siteList
        loadWindow()
    }

    suspend fun show(month: Date) {
        val anchor = CalMonthMath.monthStart(month, calendar)
        if (anchor == displayedMonth) return
        displayedMonth = anchor
        // Keep a selection inside the visible month.
        if (CalDisplay.dayKey(selectedDate, calendar).substring(0, 7) !=
            CalDisplay.dayKey(anchor, calendar).substring(0, 7)
        ) {
            selectedDate = anchor
        }
        loadWindow()
    }

    suspend fun shiftMonth(delta: Int) {
        val c = calendar.clone() as Calendar
        c.time = displayedMonth
        c.add(Calendar.MONTH, delta)
        show(c.time)
    }

    suspend fun goToToday() {
        val today = CalDisplay.startOfDay(Date(), calendar)
        selectedDate = today
        show(today)
        if (phase is Phase.Loaded) return
        loadWindow()
    }

    private suspend fun loadWindow() {
        loadGeneration += 1
        val generation = loadGeneration
        val (start, end) = CalMonthMath.fetchWindow(displayedMonth, calendar)
        try {
            val feed = api.feed(start, end)
            if (generation != loadGeneration) return
            val days = CalMonthMath.windowDays(displayedMonth, calendar)
            val grouped = HashMap<String, MutableList<CalItem>>()
            for (item in feed.items) {
                for (key in CalDisplay.dayKeys(item, days, calendar)) {
                    grouped.getOrPut(key) { ArrayList() }.add(item)
                }
            }
            itemsByDay = grouped
            phase = Phase.Loaded
        } catch (e: Exception) {
            if (generation != loadGeneration) return
            if (phase is Phase.Loaded) return
            phase = Phase.Failed(
                (e as? JoineryApiError)?.displayMessage ?: (e.message ?: "Something went wrong."),
            )
        }
    }
}
