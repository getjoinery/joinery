package com.getjoinery.android

import android.content.Context
import androidx.credentials.CredentialManager
import androidx.credentials.GetCredentialRequest
import androidx.credentials.GetPublicKeyCredentialOption
import androidx.credentials.PublicKeyCredential
import androidx.credentials.exceptions.GetCredentialCancellationException
import androidx.credentials.exceptions.GetCredentialException
import androidx.credentials.exceptions.NoCredentialException

/**
 * The phone's half of passkey sign-in (specs/app_passkey_sign_in.md): hand the
 * server's WebAuthn request options to Android's Credential Manager, which
 * shows the system passkey prompt for the site and returns the signed
 * assertion as WebAuthn JSON. Android offers only passkeys of a site whose
 * /.well-known/assetlinks.json names this app and its signing key.
 */
object PasskeySignIn {
    /** The person closed the prompt: not an error, nothing to show. */
    class Cancelled : Exception("Cancelled")

    /**
     * Run the ceremony. [activityContext] must be an Activity (the prompt is
     * shown over it). Returns the assertion JSON; throws [Cancelled], or a
     * [JoineryApiError.Server] whose text says what to do.
     */
    suspend fun assert(activityContext: Context, requestJson: String): String {
        val request = GetCredentialRequest(listOf(GetPublicKeyCredentialOption(requestJson)))
        val result = try {
            CredentialManager.create(activityContext).getCredential(activityContext, request)
        } catch (e: GetCredentialCancellationException) {
            throw Cancelled()
        } catch (e: NoCredentialException) {
            throw JoineryApiError.Server("NoPasskey", NO_PASSKEY, 0)
        } catch (e: GetCredentialException) {
            throw JoineryApiError.Server("PasskeyFailed", e.errorMessage?.toString() ?: "The passkey prompt did not finish. Please try again.", 0)
        }
        val credential = result.credential as? PublicKeyCredential
            ?: throw JoineryApiError.Server("PasskeyFailed", "The phone did not return a passkey.", 0)
        return credential.authenticationResponseJson
    }

    const val NO_PASSKEY = "This phone has no passkey for this site. Add one from the website on this phone, or sign in with your password."
}
