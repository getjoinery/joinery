package com.getjoinery.mail

/**
 * Who a message is from: one address or none. The phone's copy of
 * MailAddressList::oneSender() on the server and MailAddresses.oneSender() in
 * the browser; `one_sender_cases.json` is the list all of them must read alike.
 */
object MailSender {
    data class One(val name: String, val email: String)

    const val UNREADABLE = "(unreadable sender)"

    /**
     * The longest text [senderText] writes; the name is what gives way, never the
     * address. iem_sender holds 500, so a longer stored text was cut to fit.
     */
    private const val SENDER_BYTES = 496

    /** Characters with no shape of their own, or that turn the text around them. */
    private val MARKS = Regex(
        "[\\u202A-\\u202E\\u2066-\\u2069\\u200E\\u200F\\u061C\\u180E\\u200B\\u2060-\\u2064\\u206A-\\u206F\\uFEFF\\u00AD\\x{E0000}-\\x{E007F}]")

    /** One side of an address: no space, no mark, nothing that belongs to a list, no sign that draws nothing. */
    private const val ATOM = "[^\\p{Z}\\p{Cc}\\p{Cf}<>\"@,;:()\\\\\\u034F\\u115F\\u1160\\u17B4\\u17B5\\u180B-\\u180F\\u2800\\u3164\\uFE00-\\uFE0F\\uFFA0\\x{1D159}\\x{E0100}-\\x{E01EF}]+"
    private val ADDRESS = Regex("(?:$ATOM|\"$ATOM\")@$ATOM")
    private val FRONT = Regex("\"$ATOM\"")

    /** A sender without a domain, as some machines write one: MAILER-DAEMON. */
    private val MACHINE = Regex("[A-Za-z0-9._+-]+")
    private val BRACKETS = Regex("<([^<>]*)>")

    /** An @ that stands alone or begins a word belongs to a name: "Smith, J @ Acme". */
    private val SECOND = Regex("[^ \\t\\r\\n\\f\\x0B,;]@[^ \\t\\r\\n\\f\\x0B,;]")
    private val TRIM = charArrayOf(' ', '\t', '\r', '\n', '\u0000', '\u000B')

    private fun bytes(s: String) = s.toByteArray(Charsets.UTF_8).size

    /** [s] cut to at most [max] UTF-8 bytes, no character split. */
    private fun clip(s: String, max: Int): String {
        var used = 0
        var at = 0
        while (at < s.length) {
            val next = s.offsetByCodePoints(at, 1)
            used += bytes(s.substring(at, next))
            if (used > max) break
            at = next
        }
        return s.substring(0, at)
    }

    /**
     * [s] with quoted strings and comments turned into spaces, same length; null when one never ends.
     * What stands directly before an @ is part of an address: a quoted front ("ab..c"@x.example) stays,
     * and one that holds more than an address may becomes quote marks, which no address holds.
     */
    private fun blank(s: String): String? {
        val out = StringBuilder(s.length)
        var inQuote = false
        var depth = 0
        var start = 0
        var i = 0
        while (i < s.length) {
            val c = s[i]
            if (!inQuote && depth == 0 && c != '"' && c != '(') {
                out.append(c)
            } else {
                if (!inQuote && depth == 0) start = i
                out.append(' ')
                if (inQuote || depth > 0) {
                    if (c == '\\' && i + 1 < s.length) {
                        out.append(' ')
                        i++
                    } else if (inQuote) {
                        inQuote = c != '"'
                    } else if (c == '(') {
                        depth++
                    } else if (c == ')') {
                        depth--
                    }
                    if (!inQuote && depth == 0 && i + 1 < s.length && s[i + 1] == '@') {
                        val front = s.substring(start, i + 1)
                        out.setLength(start)
                        out.append(if (FRONT.matches(front)) front else "\"".repeat(front.length))
                    }
                } else if (c == '"') {
                    inQuote = true
                } else {
                    depth = 1
                }
            }
            i++
        }
        return if (inQuote || depth > 0) null else out.toString()
    }

    private fun cleanName(name: String): String =
        name.replace(MARKS, "").replace(Regex("[\\p{Cc}\"<>\\\\]+"), " ").replace(Regex("\\p{Z}+"), " ").trim(*TRIM)

    private fun unquote(raw: String): String {
        val name = raw.trim(*TRIM)
        return if (name.length >= 2 && name.startsWith('"') && name.endsWith('"'))
            name.substring(1, name.length - 1).replace(Regex("(?s)\\\\(.)"), "$1") else name
    }

    private fun isSender(email: String): Boolean =
        bytes(email) <= 320 && ((ADDRESS.matches(email) && !email.contains("=?")) || MACHINE.matches(email))

    /** The one address a From line names; null when it does not name exactly one. [decode] reads its encoded words. */
    fun oneSender(rawLine: String, decode: (String) -> String = { it }): One? {
        val line = rawLine.replace("\u0000", "")
        val visible = blank(line) ?: return null
        val found = BRACKETS.findAll(visible).toList()
        if (found.size > 1) return null
        var name = ""
        val email: String
        if (found.size == 1) {
            val at = found[0].range
            email = found[0].groupValues[1].trim(*TRIM)
            val rest = visible.substring(0, at.first) + " " + visible.substring(at.last + 1)
            if (rest.contains('<') || rest.contains('>') || (rest.contains(Regex("[,;]")) && SECOND.containsMatchIn(rest))) return null
            name = line.substring(0, at.first)
        } else {
            email = visible.trim(*TRIM)
            val tail = line.trimEnd()
            val open = tail.indexOf('(')
            if (open >= 0 && tail.endsWith(')') && !tail.substring(0, open).contains(')')) name = tail.substring(open + 1, tail.length - 1)
        }
        if (!isSender(email)) return null
        return One(cleanName(decode(unquote(name)).replace("\u0000", "")), email)
    }

    /** What iem_sender holds for it. */
    fun senderText(one: One?): String {
        if (one == null) return UNREADABLE
        val name = clip(cleanName(one.name), SENDER_BYTES - bytes(one.email) - 5).trim(*TRIM)
        return if (name.isEmpty() || name.lowercase() == one.email.lowercase()) one.email else "\"$name\" <${one.email}>"
    }

    private val STORED_NAMED = Regex("([^<>]*)<([^<>]*)>")
    private val STORED_BARE = Regex("([^()<>]*)\\(([^\"()<>@]*)\\)")
    private val QUOTED = Regex("\"[^\"\\\\]*\"")

    /**
     * A stored sender read back, or null when it holds no address to show as one.
     * Stricter than [oneSender], for a stored text may also be a decoded line,
     * where a quote or a bracket out of somebody's name looks like one of the
     * line's own. It is what [senderText] writes, or a plain name before one
     * bracket with no other address in front of it, or a bare address, with a
     * comment behind it that holds no address either.
     */
    fun storedSender(stored: String): One? {
        if (bytes(stored) > SENDER_BYTES) return null
        var name = ""
        var email = stored.trim(*TRIM)
        val named = STORED_NAMED.matchEntire(email)
        val bare = STORED_BARE.matchEntire(email)
        if (named != null) {
            name = named.groupValues[1].trim(*TRIM)
            email = named.groupValues[2].trim(*TRIM)
            if (name.contains('@') && !QUOTED.matches(name) && name.trim(' ', '"', '\'').lowercase() != email.lowercase()) return null
        } else if (bare != null) {
            name = bare.groupValues[2]
            email = bare.groupValues[1].trim(*TRIM)
        }
        return if (isSender(email)) One(cleanName(unquote(name)), email) else null
    }

    /** Stored text that holds no address: words without an @ claim none and stand as they are. */
    fun unreadable(stored: String): String = stored.trim().let { if (it.contains('@')) "(unreadable address)" else it }
}
