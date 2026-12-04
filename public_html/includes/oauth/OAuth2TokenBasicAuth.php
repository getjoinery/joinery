<?php
/**
 * OAuth2TokenBasicAuth - "send my app credentials as an HTTP Basic header".
 *
 * OAuth2Client posts a provider's client id and secret to the token endpoint
 * as form fields, which is what most providers take. A provider whose token
 * endpoint wants them in an `Authorization: Basic` header instead says so by
 * also implementing this empty interface; the client then leaves the two
 * fields out of the form and sends the header. Nothing else about the grant
 * changes.
 *
 * A marker, with no methods: the provider's getClientId() and
 * getClientSecret() already say what the credentials are.
 *
 * @version 1.0
 */
interface OAuth2TokenBasicAuth {
}
