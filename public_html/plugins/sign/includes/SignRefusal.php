<?php
/**
 * SignRefusal - a "no" with words the person can read.
 *
 * Thrown by the plugin's services and turned into an error result by
 * SignAction. Anything else that is thrown is a fault, and reaches the API's
 * own error handling.
 *
 * @version 1.0.0
 */
class SignRefusal extends Exception {}
