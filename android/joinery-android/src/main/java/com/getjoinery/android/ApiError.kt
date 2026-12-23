package com.getjoinery.android

/**
 * Client-side classification of API failures.
 *
 * The server's `errortype` vocabulary is closed (docs/api.md § Contract):
 * AuthenticationError, TransactionError, ActionError, ValidationError,
 * SecurityError, UpgradeRequired, RateLimitError, NotFound, SecondFactorRequired,
 * AccountHold. Clients branch on
 * `errortype` + HTTP status; the `error` string is display-only.
 */
sealed class JoineryApiError(message: String) : Exception(message) {
    /** 426 UpgradeRequired — the app must update. Renders the blocking upgrade
     *  screen; nothing else is actionable. */
    data class UpgradeRequired(val text: String) : JoineryApiError(text)

    /** 429 RateLimitError — too many requests or failed auth attempts. */
    data class RateLimited(val text: String) : JoineryApiError(text)

    /** 401/403 AuthenticationError. A 401 mid-session means the key was revoked
     *  and the app should return to the login screen. */
    data class Authentication(val text: String, val status: Int) : JoineryApiError(text)

    /** `auth/login` wants (or refused) a second factor: 401 `SecondFactorRequired`
     *  (429 when too many codes were tried). [reason] is the server's
     *  `data.reason`: second_factor_required, second_factor_invalid,
     *  second_factor_used, second_factor_limited, second_factor_unavailable. */
    data class SecondFactor(val reason: String, val text: String, val status: Int) : JoineryApiError(text) {
        /** The account takes an authenticator or backup code. Unavailable
         *  (a passkey account) and limited do not ask for one. */
        val asksForCode: Boolean
            get() = reason == "second_factor_required" || reason == "second_factor_invalid" || reason == "second_factor_used"
    }

    /** 403 `AccountHold`: the person owes a password change or terms
     *  acceptance; only the auth endpoints and the settling pages answer until then.
     *  [settle] is the website path that settles it. */
    data class AccountHold(val owed: String, val settle: String, val text: String) : JoineryApiError(text)

    /** 422 with a field-keyed `validation_errors` map (may be empty when the
     *  server produced only a top-level message). [reason] is the code the
     *  server gives beside its words (`data.reason`), empty when it gives none. */
    data class Validation(val text: String, val fields: Map<String, String>, val reason: String = "") : JoineryApiError(text)

    /** Any other 4xx/5xx API error envelope. */
    data class Server(val errortype: String, val text: String, val status: Int) : JoineryApiError(text)

    /** Transport failure — offline, DNS, TLS, timeout. */
    data class Network(val underlying: Throwable) : JoineryApiError("Could not reach the server. Check your connection and try again.")

    /** A request that would leave over plain http, or to an address it may not
     *  go to. Refused before anything is sent. */
    data class InsecureUrl(val url: String) : JoineryApiError("This address is not allowed: it is not a secure (https) address this app may use.")

    /** The answer was larger than the caller will hold; nothing of it was kept. */
    data class TooLarge(val limit: Long) : JoineryApiError("The answer was too large to handle on this phone.")

    /** Response was not a valid API envelope. */
    object Malformed : JoineryApiError("The server returned an unexpected response.")

    /** Human-readable message for display. */
    val displayMessage: String
        get() = when (this) {
            is UpgradeRequired -> text
            is RateLimited -> text
            is Authentication -> text
            is SecondFactor -> text
            is AccountHold -> text
            is Validation -> text
            is Server -> text
            is Network -> "Could not reach the server. Check your connection and try again."
            is TooLarge -> "The answer was too large to handle on this phone."
            is InsecureUrl -> "This address is not allowed: it is not a secure (https) address this app may use."
            is Malformed -> "The server returned an unexpected response."
        }

    val fieldErrors: Map<String, String>
        get() = (this as? Validation)?.fields ?: emptyMap()
}
