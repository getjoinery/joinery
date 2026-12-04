<?php
/**
 * OAuth2Exception - Typed failure for OAuth2 grant/refresh errors.
 *
 * Thrown by OAuth2Client when a token-endpoint request fails (non-2xx
 * response, network error, or unparseable body) and by the callback when a
 * flow cannot be completed. Consumers catch it to record a status rather than
 * crashing a batch job. The message is safe to log — it never contains a
 * client secret, access token, or refresh token.
 *
 * A failed token request carries the provider's HTTP status as getCode(), and
 * 0 when nothing answered: 400 or 401 on a refresh means the provider refused
 * the refresh token (the person must sign in again), anything else is a bad
 * moment worth retrying.
 *
 * @version 1.1 - a failed token request's code is the HTTP status
 * @version 1.0
 */
class OAuth2Exception extends Exception {
}
