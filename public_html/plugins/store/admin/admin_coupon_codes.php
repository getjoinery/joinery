<?php
/** @joinery-admin class=money */

require_once(PathHelper::getIncludePath('plugins/store/admin/logic/admin_coupon_codes_logic.php'));
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

$page_vars = process_logic(admin_coupon_codes_logic(array_merge($_GET, $_POST)));

$session = $page_vars['session'];
$coupon_codes = $page_vars['coupon_codes'];
$numrecords = $page_vars['numrecords'];
$numperpage = $page_vars['numperpage'];

$page = new AdminPage();
$page->admin_header(
array(
	'menu-id'=> 'coupon-codes',
	'breadcrumbs' => array(
		'Products'=>'/plugins/store/admin/admin_products',
		'Coupon Codes'=>'',
	),
	'session' => $session,
)
);

$headers = array("CouponCode",  "Created",  "Active");
$altlinks = array('New Coupon Code'=>'/plugins/store/admin/admin_coupon_code_edit');
$pager = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage));
$table_options = array(
	'altlinks' => $altlinks,
	'title' => 'Coupon Codes',
);
$page->tableheader($headers, $table_options, $pager);

foreach ($coupon_codes as $coupon_code){
	$rowvalues = array();
	array_push($rowvalues, Markup::format("<a href='/plugins/store/admin/admin_coupon_code?ccd_coupon_code_id=%d'>%s</a>", $coupon_code->key, $coupon_code->get('ccd_code')));
	array_push($rowvalues, $coupon_code->get_local('ccd_create_time'));

	if($coupon_code->get('ccd_delete_time')) {
		$status = 'Deleted';
	} else {
		$status = 'Active';
	}
	array_push($rowvalues, $status);

	$page->disprow($rowvalues);
}

$page->endtable($pager);
$page->admin_footer();
?>
