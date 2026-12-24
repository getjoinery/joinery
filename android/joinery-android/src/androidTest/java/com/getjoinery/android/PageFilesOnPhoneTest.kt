package com.getjoinery.android

import android.net.Uri
import android.provider.MediaStore
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.util.concurrent.CountDownLatch
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.cancel
import org.junit.After
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

/**
 * A real webview, a page that makes files as the site's pages do, and the
 * phone's Downloads. Needs Android 10 or later.
 */
@RunWith(AndroidJUnit4::class)
class PageFilesOnPhoneTest {
    private val instrumentation = InstrumentationRegistry.getInstrumentation()
    private val context = instrumentation.targetContext
    private val scope = CoroutineScope(Dispatchers.Main + Job())
    private val said = LinkedBlockingQueue<String>()
    private val stamp = "pagefiles-" + System.nanoTime()
    private lateinit var view: WebView

    private val page = """
        <a id="link" download="$stamp link.vcf">Save</a>
        <script>
        function save(parts, name, type, revoke) {
          var a = document.createElement('a');
          a.href = URL.createObjectURL(new Blob(parts, { type: type }));
          a.download = name;
          a.click();
          if (revoke) URL.revokeObjectURL(a.href);
        }
        function big(n) { var b = new Uint8Array(n); for (var i = 0; i < n; i++) b[i] = (i * 31 + (i >> 8)) & 255; return b; }
        document.getElementById('link').href = URL.createObjectURL(new Blob(['BEGIN:VCARD'], { type: 'text/vcard;charset=utf-8' }));
        </script>
    """

    private fun open(watched: Boolean = true) {
        val loaded = CountDownLatch(1)
        instrumentation.runOnMainSync {
            val files = PageFiles(context, scope) { said.add(it) }
            view = WebView(context)
            view.settings.javaScriptEnabled = true
            view.webViewClient = object : WebViewClient() {
                override fun onPageFinished(v: WebView, url: String?) {
                    if (watched) files.watch(v)
                    loaded.countDown()
                }
            }
            view.setDownloadListener { url, _, _, _, _ -> if (PageFiles.handles(url)) files.save(view, url) else said.add("not a page file: $url") }
            view.loadDataWithBaseURL("https://dev.example.test/", page, "text/html", "utf-8", null)
        }
        assertTrue("the page loads", loaded.await(20, TimeUnit.SECONDS))
    }

    private fun run(js: String) = instrumentation.runOnMainSync { view.evaluateJavascript(js, null) }

    private fun outcome(): String = said.poll(30, TimeUnit.SECONDS) ?: "nothing was said"

    /** Every file of this run in Downloads: name to content. */
    private fun saved(): Map<String, ByteArray> {
        val out = LinkedHashMap<String, ByteArray>()
        each { uri, name -> out[name] = context.contentResolver.openInputStream(uri)!!.use { it.readBytes() } }
        return out
    }

    private fun each(what: (Uri, String) -> Unit) {
        val all = MediaStore.Downloads.EXTERNAL_CONTENT_URI
        context.contentResolver.query(all, arrayOf(MediaStore.Downloads._ID, MediaStore.Downloads.DISPLAY_NAME),
            MediaStore.Downloads.DISPLAY_NAME + " LIKE ?", arrayOf("$stamp%"), null)!!.use {
            while (it.moveToNext()) what(Uri.withAppendedPath(all, it.getString(0)), it.getString(1))
        }
    }

    @After
    fun tidy() {
        scope.cancel()
        each { uri, _ -> context.contentResolver.delete(uri, null, null) }
        instrumentation.runOnMainSync { view.destroy() }
    }

    @Test
    fun aRecoveryKeyWhoseAddressIsTakenBackAtOnceIsSaved() {
        open()
        run("save(['clé 1234\\n'], '$stamp key.txt', 'text/plain', true)")
        assertEquals("Saved to Downloads: $stamp key.txt", outcome())
        assertEquals("clé 1234\n", String(saved()["$stamp key.txt"]!!))
    }

    @Test
    fun aFileOfManyPartsIsSavedWhole() {
        open()
        val size = 2_500_001
        run("save([big($size)], '$stamp big.pdf', 'application/octet-stream', false)")
        assertEquals("Saved to Downloads: $stamp big.pdf", outcome())
        assertArrayEquals(ByteArray(size) { i -> (i * 31 + (i shr 8)).toByte() }, saved()["$stamp big.pdf"])
    }

    @Test
    fun aLinkThePersonTapsAnEmptyFileAndASecondOfOneName() {
        open()
        run("document.getElementById('link').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }))")
        assertEquals("Saved to Downloads: $stamp link.vcf", outcome())
        run("save([], '$stamp none.txt', '', true)")
        assertEquals("Saved to Downloads: $stamp none.txt", outcome())
        run("save(['two'], '$stamp none.txt', '', true)")
        assertEquals("Saved to Downloads: $stamp none (1).txt", outcome())
        val files = saved()
        assertEquals("BEGIN:VCARD", String(files["$stamp link.vcf"]!!))
        assertEquals(0, files["$stamp none.txt"]!!.size)
        assertEquals("two", String(files["$stamp none (1).txt"]!!))
    }

    @Test
    fun aFileThatCannotBeReadIsSaidAndLeavesNothing() {
        open(watched = false)
        run("save(['x'], '$stamp lost.txt', 'text/plain', false)")
        assertEquals(PageFiles.NOT_SAVED, outcome())
        assertTrue(saved().isEmpty())
    }
}
