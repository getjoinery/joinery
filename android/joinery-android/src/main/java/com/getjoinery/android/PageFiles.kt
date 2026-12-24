package com.getjoinery.android

import android.app.DownloadManager
import android.content.ContentValues
import android.content.Context
import android.os.Build
import android.os.Environment
import android.provider.MediaStore
import android.util.Base64
import android.webkit.MimeTypeMap
import android.webkit.WebView
import android.widget.Toast
import java.io.File
import java.io.IOException
import java.io.OutputStream
import kotlin.coroutines.resume
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withContext

/**
 * Files a page makes itself: a recovery key, contacts, a sealed attachment the
 * page opened. The page saves one with a link to a `blob:` address, which is
 * known only inside that page, so DownloadManager cannot fetch it.
 *
 * [SCRIPT] runs in every page and keeps the file behind each such link when it
 * is clicked; pages take the address back right after the click. The download
 * then reaches the app with nothing but the address, and [save] reads the file
 * out of the page, part by part, into the phone's Downloads. The app asks the
 * page; nothing here lets a page call the app.
 */
internal class PageFiles(
    private val context: Context,
    private val scope: CoroutineScope,
    /** Tells the person how it went. */
    private val say: (String) -> Unit = { Toast.makeText(context.applicationContext, it, Toast.LENGTH_LONG).show() },
) {
    /** Run [SCRIPT] in the page [view] shows. Harmless in a page that has it. */
    fun watch(view: WebView) = view.evaluateJavascript(SCRIPT, null)

    /** Save the file the page made at [url], and say so. */
    fun save(view: WebView, url: String) {
        scope.launch {
            var saved: String? = null
            try {
                saved = store(view, url)
            } catch (e: IOException) {
                // Said below.
            } finally {
                // Also when the screen is left before the file is whole.
                say(saved?.let { "Saved to Downloads: $it" } ?: NOT_SAVED)
            }
        }
    }

    private suspend fun store(view: WebView, url: String): String {
        val at = JsonValue.Str(url).encoded()
        val about = view.answer("begin($at)")
        if (about["size"] == null) throw IOException("the page has no file at this address")
        val type = about["type"]?.stringValue.orEmpty()
        val target = Target.create(context, fileName(about["name"]?.stringValue.orEmpty()), type)
        var whole = false
        try {
            withContext(Dispatchers.IO) { target.open() }.use { out ->
                while (true) {
                    val part = view.answer("part($at)")
                    // Gone: the page was left while its file was read.
                    val data = part["data"]?.stringValue ?: throw IOException("the page is gone")
                    withContext(Dispatchers.IO) { out.write(Base64.decode(data, Base64.DEFAULT)) }
                    if (part["end"]?.boolValue == true) break
                }
            }
            val name = target.finish()
            whole = true
            return name
        } finally {
            if (!whole) target.discard()
        }
    }

    /** What the page's script answers to [call], once it no longer says to wait. */
    private suspend fun WebView.answer(call: String): JsonValue {
        var waited = 0L
        while (true) {
            val answer = ask("window.__joineryFiles && __joineryFiles.$call")
            if (answer["wait"]?.boolValue != true) return answer
            if (waited >= GIVE_UP_AFTER_MS) throw IOException("the page stopped answering")
            delay(POLL_MS)
            waited += POLL_MS
        }
    }

    private suspend fun WebView.ask(js: String): JsonValue = suspendCancellableCoroutine { c ->
        evaluateJavascript(js) { answer ->
            c.resume(runCatching { JsonValue.parse(answer ?: "null") }.getOrDefault(JsonValue.Null))
        }
    }

    /** Where one file goes: the phone's Downloads. */
    private sealed class Target {
        abstract fun open(): OutputStream
        /** The file is whole; returns the name it got. */
        abstract fun finish(): String
        abstract fun discard()

        companion object {
            fun create(context: Context, name: String, type: String): Target {
                val mime = mimeType(name, type) { MimeTypeMap.getSingleton().getMimeTypeFromExtension(it) }
                return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) Shared(context, name, mime) else Own(context, name, mime)
            }
        }

        /** Android 10 and later: no permission is needed to add a file to Downloads. */
        @androidx.annotation.RequiresApi(Build.VERSION_CODES.Q)
        class Shared(context: Context, name: String, mime: String) : Target() {
            private val files = context.contentResolver
            private val uri = files.insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, ContentValues().apply {
                put(MediaStore.Downloads.DISPLAY_NAME, name)
                put(MediaStore.Downloads.MIME_TYPE, mime)
                put(MediaStore.Downloads.IS_PENDING, 1)
            }) ?: throw IOException("Downloads took no file")

            override fun open() = files.openOutputStream(uri) ?: throw IOException("Downloads would not open the file")

            override fun finish(): String {
                files.update(uri, ContentValues().apply { put(MediaStore.Downloads.IS_PENDING, 0) }, null, null)
                return files.query(uri, arrayOf(MediaStore.Downloads.DISPLAY_NAME), null, null, null)
                    ?.use { if (it.moveToFirst()) it.getString(0) else null } ?: "your file"
            }

            override fun discard() {
                files.delete(uri, null, null)
            }
        }

        /** Before that, adding to the shared folder takes a permission: the file
         *  goes to the app's own Downloads, and the Downloads app lists it. */
        class Own(private val context: Context, name: String, private val mime: String) : Target() {
            private val file: File = run {
                val dir = context.getExternalFilesDir(Environment.DIRECTORY_DOWNLOADS) ?: throw IOException("no storage")
                generateSequence(0) { it + 1 }.map { File(dir, numbered(name, it)) }.first { it.createNewFile() }
            }

            override fun open() = file.outputStream()

            override fun finish(): String {
                val downloads = context.getSystemService(Context.DOWNLOAD_SERVICE) as DownloadManager
                @Suppress("DEPRECATION")
                downloads.addCompletedDownload(file.name, file.name, true, mime, file.path, file.length(), true)
                return file.name
            }

            override fun discard() {
                file.delete()
            }
        }
    }

    companion object {
        const val NOT_SAVED = "This file could not be saved."
        private const val POLL_MS = 20L
        private const val GIVE_UP_AFTER_MS = 30_000L

        fun handles(url: String): Boolean = url.startsWith("blob:")

        /** The page's name for the file, as a name a folder can hold. */
        fun fileName(name: String): String {
            val plain = name.map { if (it.isISOControl() || it in "/\\:*?\"<>|") '_' else it }.joinToString("").trim().trimStart('.')
            if (plain.length <= 120) return plain.ifEmpty { "download" }
            val ext = plain.substringAfterLast('.', "").takeIf { it.length in 1..10 }?.let { ".$it" }.orEmpty()
            return plain.take(120 - ext.length) + ext
        }

        /** The type the phone knows the file's ending by, else the page's own. */
        fun mimeType(name: String, type: String, byEnding: (String) -> String?): String =
            name.substringAfterLast('.', "").lowercase().takeIf { it.isNotEmpty() }?.let(byEnding)
                ?: type.substringBefore(';').trim().ifEmpty { "application/octet-stream" }

        /** `a.txt`, `a (1).txt`, `a (2).txt`... */
        fun numbered(name: String, n: Int): String {
            if (n == 0) return name
            val dot = name.lastIndexOf('.').takeIf { it > 0 } ?: name.length
            return name.substring(0, dot) + " ($n)" + name.substring(dot)
        }

        /** `begin` names the file and starts reading it; `part` answers the next
         *  part (768 KB, base64). Either answers {wait} until it can. A file
         *  made before this ran is fetched by its address at the click. */
        val SCRIPT = """
            (function () {
              if (window.__joineryFiles) return;
              var PART = 786432, made = new Map(), kept = new Map();
              var make = URL.createObjectURL, drop = URL.revokeObjectURL, click = HTMLAnchorElement.prototype.click;
              URL.createObjectURL = function (o) {
                var u = make.call(URL, o);
                if (o instanceof Blob) made.set(u, o);
                return u;
              };
              URL.revokeObjectURL = function (u) { made.delete(String(u)); return drop.call(URL, u); };
              function keep(a) {
                if (!a || !a.hasAttribute('download') || a.href.indexOf('blob:') !== 0) return;
                var u = a.href, k = { name: a.download, file: made.get(u) || null, at: 0, ready: null, begun: false };
                if (!k.file) fetch(u).then(function (r) { return r.blob(); }).then(function (b) { k.file = b; }, function () { k.failed = true; });
                kept.set(u, k);
                setTimeout(function () { if (!k.begun && kept.get(u) === k) kept.delete(u); }, 60000);
              }
              function read(k) {
                var r = new FileReader();
                k.ready = null;
                r.onload = function () { var c = r.result.indexOf(','); k.ready = c < 0 ? '' : r.result.slice(c + 1); };
                r.onerror = function () { k.failed = true; };
                r.readAsDataURL(k.file.slice(k.at, k.at += PART));
              }
              HTMLAnchorElement.prototype.click = function () { keep(this); return click.call(this); };
              document.addEventListener('click', function (e) { keep(e.target && e.target.closest && e.target.closest('a')); }, true);
              window.__joineryFiles = {
                begin: function (u) {
                  var k = kept.get(u);
                  if (!k || k.failed) { kept.delete(u); return null; }
                  k.begun = true;
                  if (!k.file) return { wait: true };
                  read(k);
                  return { name: k.name || k.file.name || '', type: k.file.type, size: k.file.size };
                },
                part: function (u) {
                  var k = kept.get(u);
                  if (!k || k.failed) { kept.delete(u); return null; }
                  if (k.ready === null) return { wait: true };
                  var p = { data: k.ready, end: k.at >= k.file.size };
                  if (p.end) kept.delete(u); else read(k);
                  return p;
                }
              };
            })();
        """.trimIndent()
    }
}
