<?php
/** @joinery-test
 * name: test_cloud_size_limit
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * A server made on the test cloud account is no bigger than the size limit
 * (TestCloudCleanup::refuse_oversized_server, asked by every driver's
 * createInstance()): 1 GB unless the owner raises the setting.
 *
 * The Linode API is a routed mock; nothing reaches Linode.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

if (!class_exists('TestCloudCleanup')) {
	harness_skip('server_manager is not active here', 'TestCloudCleanup does not resolve');
}

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;

// A Linode account with the given company name; records every request path.
$linode = function (string $company, array &$paths) {
	$handler = function ($request) use ($company, &$paths) {
		$path = $request->getMethod() . ' ' . $request->getUri()->getPath();
		$paths[] = $path;
		if (strpos($path, 'GET /v4/account') === 0) {
			$body = array('company' => $company);
		} elseif (strpos($path, 'GET /v4/linode/types') === 0) {
			$body = array('data' => array(
				array('id' => 'g6-nanode-1', 'class' => 'nanode', 'memory' => 1024, 'disk' => 25600),
				array('id' => 'g6-standard-2', 'class' => 'standard', 'memory' => 4096, 'disk' => 81920),
			));
		} else {
			$body = array('id' => 7, 'status' => 'provisioning', 'ipv4' => array('203.0.113.7'), 'label' => 'x', 'type' => 'g6-nanode-1');
		}
		return Create::promiseFor(new Response(200, array(), json_encode($body)));
	};
	return new LinodeComputeDriver('test-token', new Client(array('handler' => HandlerStack::create($handler),
		'base_uri' => 'https://api.linode.test/v4/')));
};
$create = function ($driver, string $type) {
	try {
		$driver->createInstance(array('label' => 'x', 'region' => 'us-east', 'type' => $type, 'image' => 'linode/ubuntu26.04'));
		return '';
	} catch (CloudComputeException $e) {
		return $e->getMessage();
	}
};
$made = function (array $paths) {
	return in_array('POST /v4/linode/instances', $paths, true);
};

section('The test account');
$paths = array();
$error = $create($linode(TestCloudCleanup::COMPANY, $paths), 'g6-standard-2');
check(strpos($error, '4096 MB') !== false && strpos($error, '1024 MB') !== false, 'a 4 GB plan is refused, naming both sizes', $error);
check(!$made($paths), 'nothing is created when it is refused');

$paths = array();
$error = $create($linode(TestCloudCleanup::COMPANY, $paths), 'g6-nanode-1');
check($error === '' && $made($paths), 'the 1 GB plan is created', $error);

$paths = array();
$error = $create($linode(TestCloudCleanup::COMPANY, $paths), 'g6-made-up-9');
check($error !== '' && !$made($paths), 'a plan whose size cannot be found is refused', $error);

section('Any other account');
$paths = array();
$error = $create($linode('Some Customer LLC', $paths), 'g6-standard-2');
check($error === '' && $made($paths), 'a live or customer account makes any size', $error);
check(TestCloudCleanup::DEFAULT_MAX_MEMORY_MB === 1024, 'the limit with no setting is 1 GB');

harness_finish();
