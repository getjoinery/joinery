<?php
/** @joinery-test
 * name: redirect_target
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * A stored redirect keeps what the visitor's address had after the ?
 * (RouteHelper::redirectTarget()).
 *
 * Run:  php tests/unit/redirect_target_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('A redirect carries the visitor\'s query');
$to = function (string $target, array $query): string { return RouteHelper::redirectTarget($target, $query); };
check($to('https://docs.example/d', array('doc' => 'api')) === 'https://docs.example/d?doc=api', 'a word is carried');
check($to('/d', array()) === '/d', 'none leaves the target as it is');
check($to('/d', array('__route' => 'old')) === '/d', 'the router\'s own word is not carried');
check($to('/d?x=1', array('doc' => 'a b')) === '/d?x=1&doc=a+b', 'added after the target\'s own');
check($to('/d?x=1', array('x' => '2')) === '/d?x=1', 'the target\'s own word wins');
check($to('/d#part', array('doc' => 'api')) === '/d?doc=api#part', 'a fragment stays last');
check($to('/d', array('u' => "a\r\nSet-Cookie: x")) === '/d?u=a%0D%0ASet-Cookie%3A+x', 'a line break cannot leave the address');
harness_finish();
