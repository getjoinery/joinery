package com.getjoinery.calendar

import com.getjoinery.android.ApiClient
import com.getjoinery.android.JoineryConfig
import com.getjoinery.android.JsonValue
import java.util.Collections
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import okio.Buffer
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The member's list of calendars: reading it, which calendar an entry's form
 *  shows and a save names, and the checkboxes. The site is a stand-in that
 *  keeps its own list. Mirrors the iOS CalendarListTests. */
class CalendarListTest {

    private class Site {
        val hidden: MutableSet<String> = Collections.synchronizedSet(LinkedHashSet())
        var refuse = emptySet<String>()
        var hasList = true
        var items = ""
        var slowList = 0L
        val calls: MutableList<Pair<String, JsonValue>> = Collections.synchronizedList(ArrayList())
        private var changesAtOnce = 0
        var mostAtOnce = 0

        fun count(action: String) = synchronized(calls) { calls.count { it.first == action } }

        fun list(): String {
            val calendars = listOf(Triple(1, "Mine", true), Triple(2, "Work", false)).joinToString(",") { (id, name, std) ->
                """{"id":$id,"name":"$name","hex":"#2563eb","hidden":${id.toString() in hidden},"is_default":$std}"""
            }
            return """{"calendars":[$calendars],"sources":[{"key":"boards","name":"Boards","hex":"#0f766e","hidden":${"boards" in hidden}}]}"""
        }

        private fun answer(action: String, body: JsonValue): Pair<Int, String> = when (action) {
            "calendar_list" -> {
                val now = list()
                Thread.sleep(slowList)
                if (hasList) 200 to """{"data":$now}""" else 404 to """{"errortype":"ActionError","error":"Unknown action."}"""
            }
            "calendar_save", "calendar_source_save" -> {
                synchronized(this) { changesAtOnce += 1; mostAtOnce = maxOf(mostAtOnce, changesAtOnce) }
                Thread.sleep(100)
                synchronized(this) { changesAtOnce -= 1 }
                val id = body["calendar_id"]?.stringValue ?: body["source"]!!.stringValue!!
                if (id in refuse) {
                    422 to """{"errortype":"ActionError","error":"Calendar not found."}"""
                } else {
                    if (body["hidden"]?.boolValue == true) hidden.add(id) else hidden.remove(id)
                    200 to """{"data":${list()}}"""
                }
            }
            "calendar_entry_save" -> 200 to """{"data":{"entry_id":9}}"""
            "calendar_feed" -> 200 to """{"data":{"items":[$items],"timezone":"UTC"}}"""
            else -> error("unexpected action $action")
        }

        val store = CalendarStore(CalendarApi(ApiClient(JoineryConfig("https://site.example", "test", "0", "test"),
            OkHttpClient.Builder().addInterceptor { chain ->
                val action = chain.request().url.pathSegments.last()
                val body = JsonValue.parse(Buffer().also { chain.request().body!!.writeTo(it) }.readUtf8())
                calls.add(action to body)
                val (status, text) = answer(action, body)
                Response.Builder().request(chain.request()).protocol(Protocol.HTTP_1_1).code(status).message("-")
                    .body(text.toResponseBody("application/json".toMediaType())).build()
            }.build())))

        fun shownAsHidden() = (store.list?.rows ?: emptyList()).filter { it.hidden }.map { it.id }
    }

    private fun with(site: Site = Site(), test: suspend CoroutineScope.(Site) -> Unit) = runBlocking {
        site.store.initialLoad()
        test(site)
    }

    private fun calendar(id: Int) = CalListRow.Which.Calendar(id)
    private val boards = CalListRow.Which.Source("boards")

    private fun entry(more: String) = CalEntryDetail.from(JsonValue.parse("""{"entry":{"entry_id":9$more}}"""))!!

    // MARK: Reading

    @Test
    fun listFixtureParses() {
        val text = javaClass.classLoader!!.getResourceAsStream("fixtures/calendar_list.json")!!.readBytes().toString(Charsets.UTF_8)
        val list = CalList.from(JsonValue.parse(text)["data"])!!
        assertEquals(listOf("My Calendar", "Work", "Boards", "Bookings", "Events"), list.rows.map { it.name })
        assertEquals(listOf(false, true, false, false, false), list.rows.map { it.hidden })
        assertEquals(CalListRow(calendar(317), "Work", "#0369a1", isDefault = false, hidden = true), list.rows[1])
        assertEquals(boards, list.rows[2].which)
        assertEquals(listOf(true, false), list.calendars.map { it.isDefault })
        assertNull(CalList.from(JsonValue.obj()))
    }

    @Test
    fun aLockedEntryOpensItsWebForm() {
        fun item(more: String) =
            CalItem.from(JsonValue.parse("""{"start":"2027-01-12 15:00:00","title":"T","entry_id":60,"url":"/x"$more}"""))!!
        assertTrue(item("").isEditableEntry)
        assertEquals("/x", item("").webTarget)
        val locked = item(""","locked":true""")
        assertFalse(locked.isEditableEntry)
        assertEquals("/profile/calendar/entry/60", locked.webTarget)
        assertEquals("/profile/calendar/entry/60/occurrence/2027-01-12",
            item(""","locked":true,"occurrence_date":"2027-01-12"""").webTarget)
        assertTrue(entry(""","locked":true""").locked)
    }

    // MARK: The calendar of an entry

    @Test
    fun theFormShowsAndSendsTheRightCalendar() {
        val list = CalList.from(JsonValue.parse(Site().list()))!!
        assertEquals("a new entry starts on the default", 1, list.shown(null, null))
        assertEquals(1, list.sent(null, null))
        assertEquals(2, list.sent(2, null))
        assertEquals("one deleted meanwhile is no choice", 1, list.sent(7, null))

        val onWork = entry(""","calendar_id":2""")
        assertEquals(2, list.shown(null, onWork))
        assertNull("an entry nobody moved is not moved", list.sent(null, onWork))
        assertNull(list.sent(2, onWork))
        assertEquals(1, list.sent(1, onWork))

        val onNewer = entry(""","calendar_id":3""")
        assertNull("a list older than the entry's calendar shows no field", list.shown(null, onNewer))
        assertNull(list.sent(null, onNewer))

        val one = CalList(list.rows - list.rows[1])
        assertNull("nothing to choose, no field", one.shown(null, null))
        assertNull(one.sent(null, null))
    }

    @Test
    fun aSaveNamesTheCalendarOnlyWhenAsked() = with { site ->
        for (calendar in listOf(2, null)) {
            site.store.api.save(null, null, null, "2027-01-12", "2027-01-14", "T", true, null, null, true, "UTC", null, calendar)
        }
        val saves = site.calls.filter { it.first == "calendar_entry_save" }.map { it.second }
        assertEquals(listOf(2, null), saves.map { it["calendar_id"]?.intValue })
        assertEquals(listOf("2027-01-14", "2027-01-14"), saves.map { it["end_date"]?.stringValue })
    }

    // MARK: The month

    @Test
    fun anItemIsOnEveryDayOfTheMonthItLastsThrough() {
        val site = Site()
        site.items = """{"start":"2001-01-01 00:00:00","end":"2099-01-01 00:00:00","title":"Long","all_day":true}"""
        with(site) {
            val month = CalMonthMath.gridDays(site.store.displayedMonth, site.store.calendar).filterNotNull()
            assertTrue(month.size > 27)
            assertEquals(month.size, month.count { day -> site.store.items(day).map { it.title } == listOf("Long") })
        }
    }

    // MARK: The checkboxes

    @Test
    fun aCheckboxHidesAndReadsTheCalendarAgain() = with { site ->
        val feeds = site.count("calendar_feed")
        site.store.setHidden(true, boards)
        assertEquals(listOf("boards"), site.shownAsHidden())
        assertEquals(setOf("boards"), site.hidden)
        assertEquals(feeds + 1, site.count("calendar_feed"))
        site.store.setHidden(false, boards)
        assertEquals(emptyList<String>(), site.shownAsHidden())
    }

    @Test
    fun changesGoOutOneAtATime() = with { site ->
        val feeds = site.count("calendar_feed")
        listOf(calendar(1), calendar(2), boards).map { launch { site.store.setHidden(true, it) } }.forEach { it.join() }
        assertEquals(1, site.mostAtOnce)
        assertEquals(listOf("1", "2", "boards"), site.shownAsHidden())
        assertEquals("the calendar is read once, after the last", feeds + 1, site.count("calendar_feed"))
    }

    @Test
    fun aRefusedChangePutsTheTickBackAndSaysWhy() = with { site ->
        site.refuse = setOf("2")
        listOf(calendar(1), calendar(2)).map { launch { site.store.setHidden(true, it) } }.forEach { it.join() }
        assertEquals(listOf("1"), site.shownAsHidden())
        assertEquals("Calendar not found.", site.store.listError)
        site.store.loadList()
        assertNull(site.store.listError)
    }

    @Test
    fun aListReadOvertakenByAChangeIsNotDrawn() = with { site ->
        site.slowList = 500
        val read = launch { site.store.loadList() }
        while (site.count("calendar_list") < 2) delay(10)
        site.store.setHidden(true, calendar(2))
        read.join()
        assertEquals(listOf("2"), site.shownAsHidden())
    }

    @Test
    fun aListReadDuringAChangeDoesNotPutTheTickBack() = with { site ->
        site.slowList = 300
        val change = launch { site.store.setHidden(true, calendar(2)) }
        while (site.count("calendar_save") < 1) delay(5)
        site.store.loadList()
        change.join()
        assertEquals(listOf("2"), site.shownAsHidden())
    }

    @Test
    fun aChangeGoesOutWhenTheScreenIsLeft() = with { site ->
        val changes = listOf(calendar(1), calendar(2)).map { launch { site.store.setHidden(true, it) } }
        delay(20)
        changes.forEach { it.cancel() }
        changes.forEach { it.join() }
        assertEquals(setOf("1", "2"), site.hidden)
    }

    @Test
    fun aSiteWithoutTheListStillShowsTheCalendar() = with(Site().apply { hasList = false }) { site ->
        assertNull(site.store.list)
        assertTrue(site.store.phase is CalendarStore.Phase.Loaded)
    }
}
