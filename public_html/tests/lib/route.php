<?php
/**
 * Asking the router about an address, for the tests that need its answer.
 *
 * serve.php reads the address a request asked for from REQUEST_URI alone
 * (RouteHelper::pathAsked()), so that is all a test sets.
 *
 * @version 1.0
 */

/**
 * What routing would do with an address, without doing it.
 *
 * @param string $address the address as a browser sends it: encoded, with its query where it has one
 * @param array|null $get the query as page code reads it; null leaves $_GET alone
 * @param array|null $core_routes filled with core's route table, as serve.php built it
 * @return array|null RouteHelper::$match_only_result, a closure in 'config' named 'closure'
 */
function harness_match_route(string $address, ?array $get = null, ?array &$core_routes = null): ?array {
	$saved = array($_SERVER['REQUEST_URI'] ?? null, $_SERVER['REQUEST_METHOD'] ?? null, $_GET);
	$_SERVER['REQUEST_URI'] = $address;
	$_SERVER['REQUEST_METHOD'] = $saved[1] ?? 'GET';
	if ($get !== null) {
		$_GET = $get;
	}
	RouteHelper::$match_only_mode = true;
	RouteHelper::$match_only_result = null;
	// serve.php sends a version header, after the test has already printed.
	set_error_handler(function ($no, $msg) {
		return strpos($msg, 'Cannot modify header information') === 0;
	}, E_WARNING);
	try {
		include(PathHelper::getIncludePath('serve.php'));
	} finally {
		restore_error_handler();
		RouteHelper::$match_only_mode = false;
		list($uri, $method, $_GET) = $saved;
		foreach (array('REQUEST_URI' => $uri, 'REQUEST_METHOD' => $method) as $name => $value) {
			if ($value === null) {
				unset($_SERVER[$name]);
			} else {
				$_SERVER[$name] = $value;
			}
		}
	}
	$core_routes = $routes;
	$match = RouteHelper::$match_only_result;
	if (is_array($match) && ($match['config'] ?? null) instanceof Closure) {
		$match['config'] = 'closure';
	}
	return $match;
}
