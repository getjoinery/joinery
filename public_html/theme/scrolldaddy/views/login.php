<?php
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	// PathHelper is already loaded
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
	require_once(PathHelper::getThemeFilePath('login_logic.php', 'logic'));

	$page_vars = process_logic(login_logic(array_merge($_GET, $_POST)));

	$email = $page_vars['email'] ?? '';
	// The typed address never goes into a link: the reset page asks for it.
	$forgot_link = '/password-reset-1';

	$page = new PublicPage();
	$hoptions=array(
		'is_valid_page' => $is_valid_page,
		'title'=>'Log In'
		);
	$page->public_header($hoptions,NULL);

	echo PublicPage::BeginPage('Log In');

?>
<div class="w-full flex flex-col sm:justify-center items-center ">
  <div class="w-full sm:max-w-md p-5 mx-auto">
	<?php 

		echo $page->render_messages('loginbox');   		
		
		$formwriter = $page->getFormWriter('login_form', ['action' => '/login', 'method' => 'POST']);

		echo $formwriter->begin_form();
	?>
      <div class="mb-4">
		<?php echo $formwriter->textinput('email', 'Email or username', ['maxlength' => 255, 'autocomplete' => 'username', 'value' => (string)($page_vars['email'] ?? ''), 'autofocus' => !$email]); ?>

      </div>
      <div class="mb-4">
		<?php echo $formwriter->passwordinput('password', 'Password', ['maxlength' => 255, 'autofocus' => (bool)$email]); ?>
      </div>
      <div class="mt-6 flex items-center justify-between">
        <div class="flex items-center">
          <?php echo $formwriter->checkboxinput("setcookie", "Remember Me"); ?>
        </div>
        <a href="<?php echo $forgot_link; ?>" class="text-sm"> Forgot your password? </a>
      </div>
      <div class="mt-6">
	  <?php
			echo $formwriter->submitbutton('btn_submit', 'Log In', ['class' => 'btn btn-primary']);		
	
	  ?>
      </div>
      <div class="mt-6 text-center">
        <a href="/pricing" class="underline">Sign up for an account</a>
      </div>
    <?php echo $formwriter->end_form();	 ?>
    <?php foreach (SiteLinkRegistry::links('sign_in_option') as $sign_in_option): ?>
      <div class="mt-6">
        <a class="btn btn-secondary" href="<?php echo htmlspecialchars((string)$sign_in_option['url'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string)$sign_in_option['label'], ENT_QUOTES, 'UTF-8'); ?></a>
      </div>
    <?php endforeach; ?>
  </div>
</div>

	<?php
	echo PublicPage::EndPage();
	$page->public_footer($foptions=array('track'=>TRUE));

?>
