<?php

	// Migrations file - only defines the $migrations array
	// No dependencies needed since this is just data


		//DATABASE MIGRATIONS
		//NOTE!!  ALL MIGRATIONS HAVE TO BE WRITTEN SUCH THAT THEY CAN BE RUN REPEATEDLY
		//IT BAILS ON ERROR AND STOPS MIGRATIONS, IN CASE SOME LATER ONES ARE DEPENDENT ON EARLIER ONES
		//IF THERE IS A TEST SQL AND IF IT RETURNS == 0, THEN WE RUN THE MIGRATION
		//IF THERE IS NO TEST SQL, IT IS ASSUMED THAT WE ALWAYS RUN THE MIGRATION
		//IF $migration['migration_file'] = 'SOME_FILE', THEN WE LOOK IN THE MIGRATIONS FOLDER AND RUN THAT MIGRATION
		//ALSO UPDATES LAST SYSTEM VERSION
		// Initialize migrations array only if it doesn't exist
		if (!isset($migrations)) {
			$migrations = array();
		}

	// =============================================================================
	// ARCHIVED MIGRATIONS (v12-v76)
	// =============================================================================
	// All legacy sites have been upgraded. These migrations are preserved for 
	// reference but are no longer executed. New installations use joinery-install.sql
	// which already includes all settings and data up to the current version.
	//
	// To add new migrations for FUTURE changes, add them after this archived block.
	// =============================================================================

/*
// ===== BEGIN ARCHIVED MIGRATIONS =====
		// REMOVED: blog_subdirectory migration - setting was deprecated and deleted in migration 32
		$migration['database_version'] = '13';
		$migration['test'] = "SELECT count(1) as count FROM pag_pages WHERE pag_link = 'register-thanks'";
		$migration['migration_sql'] = 'INSERT INTO "public"."pag_pages"("pag_title", "pag_link", "pag_body", "pag_usr_user_id", "pag_published_time", "pag_create_time", "pag_script_filename", "pag_delete_time") VALUES (\'Registration Welcome Page\', \'register-thanks\', \'			<h2>Thanks for signing up!</h2>

			<p>You will receive an email within 5 minutes to activate your account.</p>

			<ul>
			<li>Click on the link in the email to activate.</li>
			<li><strong>If you do not receive this email, please check your email spam folder.</strong></li></ul>
\', 1, \'2020-12-23 19:46:30.894481\', \'2022-12-27 18:21:48.775604\', NULL, NULL);';
		$migrations[] = $migration;
		
		$migration['database_version'] = '13';
		$migration['test'] = "SELECT count(1) as count FROM pag_pages WHERE pag_link = 'verify-email-confirm'";
		$migration['migration_sql'] = 'INSERT INTO "public"."pag_pages"("pag_title", "pag_link", "pag_body", "pag_usr_user_id", "pag_published_time", "pag_create_time", "pag_script_filename", "pag_delete_time") VALUES (\'Verify Email Confirm\', \'verify-email-confirm\', \'<h2>Congratulations! Your email address is now verified.</h2> 
				<p>Your email has been verified. </p> 
				<p></p><hr><p></p> 
				<h2>What Next?</h2> 
<p>
						<a href="/events">Check out upcoming retreats and events</a>.&nbsp; 
						We have retreats happening all around the world and online courses if you can not travel.</p>				
					
			 \', 1, \'2020-12-23 19:44:22.427349\', \'2022-12-27 18:21:48.785528\', NULL, NULL);';
		$migrations[] = $migration;

		$migration['database_version'] = '13';
		$migration['test'] = NULL;
		$migration['migration_sql'] = 'UPDATE amu_admin_menus SET amu_slug= \'signups-by-date\' WHERE amu_icon= \'signups-by date\'';
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;


		// Migrations 0.14 and 0.15 removed - were empty placeholders

		$migration['database_version'] = '16';
		$migration['test'] = NULL;
		$migration['migration_sql'] = 'UPDATE amu_admin_menus SET amu_menudisplay= \'Events List\', amu_slug=\'events-list\' WHERE amu_menudisplay= \'Future Events\'';
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		$migration['database_version'] = '16';
		$migration['test'] = NULL;
		$migration['migration_sql'] = 'DELETE FROM amu_admin_menus WHERE amu_menudisplay= \'All Events\'';
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		$migration['database_version'] = '17';
		$migration['test'] = NULL;
		$migration['migration_sql'] = 'ALTER TABLE usa_users_addrs ALTER COLUMN usa_usr_user_id drop not null;';
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;		
 		$migration['database_version'] = '30';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_defaultpage = 'admin_locations'";
		$migration['migration_sql'] = 'INSERT INTO "public"."amu_admin_menus"("amu_menudisplay", "amu_parent_menu_id", "amu_defaultpage", "amu_order", "amu_min_permission", "amu_disable", "amu_icon", "amu_slug", "amu_setting_activate") VALUES (\'Locations\', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = \'events\'), \'admin_locations\', 5, 5, 0, \'\', \'locations\', \'events_active\');';
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;	
		// REMOVED: blog_subdirectory DELETE migration - INSERT was also removed from migration 12
 		$migration['database_version'] = '39';
		$migration['test'] = NULL;
		$migration['migration_sql'] = 'ALTER TABLE usr_users ALTER COLUMN usr_password TYPE varchar(255);';
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;	
 		$migration['database_version'] = '39';
		$migration['test'] = NULL;
		$migration['migration_sql'] = 'UPDATE stg_settings set stg_value=(select stg_value from stg_settings where stg_name = \'system_version\') where stg_name = \'database_version\'';
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;	
		
 		$migration['database_version'] = '39';
		$migration['test'] = NULL;
		$migration['migration_sql'] = 'UPDATE stg_settings set stg_value=\'\' where stg_name= \'system_version\'';
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;	

 		$migration['database_version'] = '40';
		$migration['test'] = NULL;
		$migration['migration_sql'] = 'SELECT 1 FROM stg_settings';
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;	
 		$migration['database_version'] = '46';
		$migration['test'] = "SELECT count(1) as count FROM stg_settings WHERE stg_name = 'random_test_value'";
		$migration['migration_sql'] = "SELECT count(1) as count FROM stg_settings WHERE stg_name = 'random_test_value'";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;		
 		$migration['database_version'] = '50';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_defaultpage = 'admin_analytics_funnels.php'";
		$migration['migration_sql'] = 'INSERT INTO "public"."amu_admin_menus"("amu_menudisplay", "amu_parent_menu_id", "amu_defaultpage", "amu_order", "amu_min_permission", "amu_disable", "amu_icon", "amu_slug", "amu_setting_activate") VALUES (\'Funnels\', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = \'statistics\'), \'admin_locations\', 5, 5, 0, \'\', \'funnels\', \'\');';
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;	

		// Migrate force_https to protocol_mode
		$migration = array(); // Clear previous migration data
		$migration['database_version'] = '51';
		$migration['test'] = "SELECT count(1) as count FROM stg_settings WHERE stg_name = 'protocol_mode'";
		$migration['migration_file'] = 'protocol_mode_migration.php';
		$migration['migration_sql'] = NULL;
		$migrations[] = $migration;

		// Add SMTP configuration settings - individual migrations to match existing pattern
		$migration = array();
		$migration = array();
		$migration = array();
		$migration = array();
		$migration = array();
		$migration = array();
		$migration = array();
		$migration = array();
		// Add test mode settings
		$migration = array();
		$migration = array();
		$migration = array();
		// Add debug setting
		$migration = array();
		// Add email service selection settings
		$migration = array();
		$migration = array();
		// Add default email template setting for EmailSender::quickSend
		$migration = array();
		// Extract subject lines from existing email template bodies
		$migration = array();
		$migration['database_version'] = '55';
		$migration['test'] = "SELECT count(1) as count FROM emt_email_templates WHERE emt_subject IS NOT NULL AND emt_subject != ''";
		$migration['migration_sql'] = NULL;
		$migration['migration_file'] = 'extract_email_subjects.php';
		$migrations[] = $migration;
		
		// Sync themes and plugins with database registry
		$migration = array();
		$migration['database_version'] = '56';
		$migration['test'] = NULL; // Rely on hash-based protection only
		$migration['migration_sql'] = NULL;
		$migration['migration_file'] = 'theme_plugin_registry_sync.php';
		$migrations[] = $migration;
		
		// Migration 1: Rename blank theme to plugin theme
		$migration = array();
		$migration['database_version'] = '57';
		$migration['test'] = "SELECT count(1) as count FROM stg_settings WHERE stg_name = 'theme_template' AND stg_value = 'blank'";
		$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = 'plugin' WHERE stg_name = 'theme_template' AND stg_value = 'blank';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Migration 2: Add active_theme_plugin setting
		$migration = array();
		// Add System parent menu item
		$migration = array();
		$migration['database_version'] = '58';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'system'";
		$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug) VALUES ('System', NULL, '', 80, 9, 0, 'settings', 'system');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Add Plugins menu item under System
		$migration = array();
		$migration['database_version'] = '59';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'system-plugins'";
		$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug) VALUES ('Plugins', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'system'), 'admin_plugins', 1, 9, 0, '', 'system-plugins');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Add Themes menu item under System
		$migration = array();
		$migration['database_version'] = '60';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'system-themes'";
		$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug) VALUES ('Themes', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'system'), 'admin_themes', 2, 9, 0, '', 'system-themes');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Add Static Cache menu item under System
		$migration = array();
		$migration['database_version'] = '61';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'system-cache'";
		$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug) VALUES ('Static Cache', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'system'), 'admin_static_cache', 3, 9, 0, '', 'system-cache');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

 
		// Phase 2 Subscription Tier Settings
		// Setting 1: subscription_downgrades_enabled
		$migration = array();
		// Setting 2: subscription_downgrade_timing
		$migration = array();
		// Setting 3: subscription_cancellation_enabled
		$migration = array();
		// Setting 4: subscription_cancellation_timing
		$migration = array();
		// Setting 5: subscription_reactivation_enabled
		$migration = array();
		// Setting 6: subscription_cancellation_prorate
		$migration = array();
		// Add Subscription Tiers menu item under Products
		$migration = array();
		$migration['database_version'] = '63';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'subscription-tiers'";
		$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug, amu_setting_activate) VALUES ('Subscription Tiers', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'products'), 'admin_subscription_tiers', 10, 5, 0, '', 'subscription-tiers', 'subscriptions_active');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Setting: subscription_downgrade_prorate
		$migration = array();
		// Setting: subscription_upgrade_prorate
		$migration = array();
		// Remove .php extensions from amu_defaultpage
		$migration = array();
		$migration['database_version'] = '65';
		$migration['test'] = NULL;
		$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_defaultpage = REPLACE(amu_defaultpage, '.php', '') WHERE amu_defaultpage LIKE '%.php%';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Add Contact Types menu item under Emails
		$migration = array();
		$migration['database_version'] = '66';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'contact-types'";
		$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug) VALUES ('Contact Types', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'emails'), 'admin_contact_types', 3, 8, 0, '', 'contact-types');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Add API Keys menu item under System
		$migration = array();
		$migration['database_version'] = '66';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'api_keys'";
		$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug) VALUES ('API Keys', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'system'), 'admin_api_keys', 4, 8, 0, '', 'api_keys');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Drop timezone table - dead table with no code references
		// Test: returns 0 while the table still exists (→ run), 1 after it has been dropped (→ skip)
		$migration = array();
		$migration['database_version'] = '67';
		$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM pg_tables WHERE tablename = 'timezone' AND schemaname = 'public') THEN 0 ELSE 1 END as count";
		$migration['migration_sql'] = 'DROP TABLE IF EXISTS public.timezone CASCADE;';
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Drop country table - consolidated into cco_country_codes
		// Test: returns 0 while the table still exists (→ run), 1 after it has been dropped (→ skip)
		$migration = array();
		$migration['database_version'] = '67';
		$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM pg_tables WHERE tablename = 'country' AND schemaname = 'public') THEN 0 ELSE 1 END as count";
		$migration['migration_sql'] = 'DROP TABLE IF EXISTS public.country CASCADE;';
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Update composerAutoLoad setting from /home/user1/vendor/ to ../vendor/ for per-site isolation
		// DISABLED: This migration should be done manually before deployment
		$migration = array();
		$migration['database_version'] = '68';
		$migration['test'] = "SELECT 1 as count"; // Always returns 1, causing migration to skip
		$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = '../vendor/' WHERE stg_name = 'composerAutoLoad';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Add Test Database menu item under System
		$migration = array();
		$migration['database_version'] = '69';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'test-database'";
		$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug) VALUES ('Test Database', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'system'), 'admin_test_database', 5, 10, 0, '', 'test-database');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// =============================================================================
		// VERSION CONSOLIDATION - Remove redundant settings
		// Note: All migration versions converted from decimals (0.XX) to integers (XX)
		// =============================================================================

		// Remove deprecated database_version setting
		$migration = array();
		$migration['database_version'] = '70';
		$migration['test'] = "SELECT count(1) as count FROM stg_settings WHERE stg_name = 'database_version'";
		$migration['migration_sql'] = "DELETE FROM stg_settings WHERE stg_name = 'database_version';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Remove deprecated db_migration_version setting
		$migration = array();
		$migration['database_version'] = '71';
		$migration['test'] = "SELECT count(1) as count FROM stg_settings WHERE stg_name = 'db_migration_version'";
		$migration['migration_sql'] = "DELETE FROM stg_settings WHERE stg_name = 'db_migration_version';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// =============================================================================
		// Fix admin menu icons to use valid Font Awesome 5 names
		// =============================================================================

		// Fix Emails icon: mail -> envelope
		$migration = array();
		$migration['database_version'] = '72';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_menudisplay = 'Emails' AND amu_icon = 'envelope'";
		$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_icon = 'envelope' WHERE amu_menudisplay = 'Emails' AND amu_icon = 'mail';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Fix Products icon: nut -> box
		$migration = array();
		$migration['database_version'] = '72';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_menudisplay = 'Products' AND amu_icon = 'box'";
		$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_icon = 'box' WHERE amu_menudisplay = 'Products' AND amu_icon = 'nut';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Fix Orders icon: cart -> shopping-cart
		$migration = array();
		$migration['database_version'] = '72';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_menudisplay = 'Orders' AND amu_icon = 'shopping-cart'";
		$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_icon = 'shopping-cart' WHERE amu_menudisplay = 'Orders' AND amu_icon = 'cart';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Fix Videos icon: video-camera -> video
		$migration = array();
		$migration['database_version'] = '72';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_menudisplay = 'Videos' AND amu_icon = 'video'";
		$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_icon = 'video' WHERE amu_menudisplay = 'Videos' AND amu_icon = 'video-camera';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Fix Pages icon: file-text -> file-alt
		$migration = array();
		$migration['database_version'] = '72';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_menudisplay = 'Pages' AND amu_icon = 'file-alt'";
		$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_icon = 'file-alt' WHERE amu_menudisplay = 'Pages' AND amu_icon = 'file-text';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Fix System icon: settings -> cog
		$migration = array();
		$migration['database_version'] = '72';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_menudisplay = 'System' AND amu_icon = 'cog'";
		$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_icon = 'cog' WHERE amu_menudisplay = 'System' AND amu_icon = 'settings';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Convert Pages menu to dropdown parent (clear defaultpage)
		$migration = array();
		$migration['database_version'] = '73';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'pages' AND (amu_defaultpage = '' OR amu_defaultpage IS NULL)";
		$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_defaultpage = '' WHERE amu_slug = 'pages';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Add Pages list menu item under Pages
		$migration = array();
		$migration['database_version'] = '73';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'pages-list'";
		$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug, amu_setting_activate) VALUES ('Pages list', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'pages'), 'admin_pages', 1, 5, 0, '', 'pages-list', 'page_contents_active');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Add Page Components menu item under Pages
		$migration = array();
		$migration['database_version'] = '73';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'page-components'";
		$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug, amu_setting_activate) VALUES ('Page Components', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'pages'), 'admin_components', 2, 5, 0, '', 'page-components', 'page_contents_active');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Add Components menu item under System
		$migration = array();
		$migration['database_version'] = '73';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'system-components'";
		$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug) VALUES ('Components', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'system'), 'admin_component_types', 6, 9, 0, 'puzzle-piece', 'system-components');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// ========== Statistics Menu Cleanup (v74) ==========
		// Fix: Remove duplicate Funnels menu entry (keep first, delete second duplicate)
		$migration = array();
		$migration['database_version'] = '74';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'funnels' HAVING count(1) <= 1";
		$migration['migration_sql'] = "DELETE FROM amu_admin_menus WHERE amu_admin_menu_id = (SELECT MAX(amu_admin_menu_id) FROM amu_admin_menus WHERE amu_slug = 'funnels');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Fix: Funnels menu entry points to wrong page (admin_locations instead of admin_analytics_funnels)
		$migration = array();
		$migration['database_version'] = '74';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'funnels' AND amu_defaultpage = 'admin_analytics_funnels'";
		$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_defaultpage = 'admin_analytics_funnels' WHERE amu_slug = 'funnels';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Fix: Slug typo 'signups-by date' should be 'signups-by-date' (space vs hyphen)
		$migration = array();
		$migration['database_version'] = '74';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'signups-by-date'";
		$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_slug = 'signups-by-date' WHERE amu_slug = 'signups-by date';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// Fix: Slug typo 'email-debug logs' should be 'email-debug-logs' (space vs hyphen)
		$migration = array();
		$migration['database_version'] = '74';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'email-debug-logs'";
		$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_slug = 'email-debug-logs' WHERE amu_slug = 'email-debug logs';";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

		// ========== Cookie Consent Compliance (v75) ==========
		// Add cookie_consent_mode setting
		$migration = array();
		// Add cookie_privacy_policy_link setting
		$migration = array();
		// ========== Component Types Menu Item (v76) ==========
		// Add Component Types menu item under Pages
		$migration = array();
		$migration['database_version'] = '76';
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'component-types'";
		$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug, amu_setting_activate) VALUES ('Component Types', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'pages'), 'admin_component_types', 3, 5, 0, '', 'component-types', 'page_contents_active');";
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;

// ===== END ARCHIVED MIGRATIONS =====
*/

	// =============================================================================
	// ACTIVE MIGRATIONS
	// =============================================================================
	// Add new migrations below this line. These will run on existing installations
	// when they upgrade. New installations already have everything via the SQL dump.
	// =============================================================================

	// ========== Event Types Menu Item (v78) ==========
	// Add Event Types menu item under Events
	$migration = array();
	$migration['database_version'] = '78';
	$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'event-types'";
	$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug, amu_setting_activate) VALUES ('Event Types', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'events'), 'admin_event_types', 5, 8, 0, '', 'event-types', 'events_active');";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Entity Photos System (v80) ==========
	// Migrate existing FK data into eph_entity_photos
	$migration = array();
	$migration['database_version'] = '80';
	$migration['test'] = "SELECT count(1) as count FROM eph_entity_photos";
	$migration['migration_file'] = 'migrate_entity_photos.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ========== Scheduled Tasks System (v81) ==========
	// Add admin menu item and cron heartbeat setting
	$migration = array();
	$migration['database_version'] = '81';
	$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_menudisplay = 'Scheduled Tasks'";
	$migration['migration_file'] = 'migration_scheduled_tasks_init.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ========== Component Layout Controls (v82) ==========
	// Set pac_max_width='none' on custom_html instances that had container=false,
	// preserving their edge-to-edge layout now that the template always outputs a container.
	$migration = array();
	$migration['database_version'] = '82';
	$migration['test'] = "SELECT count(1) as count FROM pac_page_contents pac INNER JOIN com_components com ON pac.pac_com_component_id = com.com_component_id WHERE com.com_type_key = 'custom_html' AND pac.pac_config::text LIKE '%\"container\":false%' AND pac.pac_max_width IS NULL";
	$migration['migration_sql'] = "UPDATE pac_page_contents SET pac_max_width = 'none' FROM com_components WHERE pac_com_component_id = com_component_id AND com_type_key = 'custom_html' AND pac_config::text LIKE '%\"container\":false%'";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Add AVIF and WebP upload support (v83) ==========
	$migration = array();
	$migration['database_version'] = '83';
	$migration['test'] = "SELECT count(1) as count FROM stg_settings WHERE stg_name = 'allowed_upload_extensions' AND stg_value LIKE '%avif%'";
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = stg_value || ',avif,webp' WHERE stg_name = 'allowed_upload_extensions' AND stg_value NOT LIKE '%avif%'";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Fix unsubscribe URL in email footer template (v84) ==========
	$migration = array();
	$migration['database_version'] = '84';
	$migration['test'] = "SELECT count(1) as count FROM emt_email_templates WHERE emt_body LIKE '%/profile/mailing_lists_preferences%'";
	$migration['migration_sql'] = "UPDATE emt_email_templates SET emt_body = replace(emt_body, '/profile/mailing_lists_preferences', '/profile/contact_preferences') WHERE emt_body LIKE '%/profile/mailing_lists_preferences%'";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Product Requirements Refactor (v86) ==========
	// Migrate bitmask requirements and old prq/pri rows to new class_name-based system
	$migration = array();
	$migration['database_version'] = '86';
	$migration['test'] = "SELECT count(1) as count FROM pri_product_requirement_instances WHERE pri_class_name IS NOT NULL";
	$migration['migration_file'] = 'migrate_product_requirements.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ========== Theme System Flags (v87) ==========
	// joinery-system is the system admin theme (not deletable); falcon is not a system theme

	// Insert joinery-system theme record if it doesn't exist
	$migration = array();
	$migration['database_version'] = '87';
	$migration['test'] = "SELECT count(1) as count FROM thm_themes WHERE thm_name = 'joinery-system'";
	$migration['migration_sql'] = "INSERT INTO thm_themes (thm_name, thm_display_name, thm_description, thm_version, thm_author, thm_is_active, thm_receives_upgrades, thm_is_system, thm_create_time, thm_update_time) VALUES ('joinery-system', 'Joinery System', 'Vanilla HTML5+CSS admin theme for the Joinery system', '1.0.0', 'Joinery Team', false, true, true, now(), now())";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// Update falcon to not be a system theme
	$migration = array();
	$migration['database_version'] = '87';
	$migration['test'] = "SELECT count(1) as count FROM thm_themes WHERE thm_name = 'falcon' AND thm_is_system = false";
	$migration['migration_sql'] = "UPDATE thm_themes SET thm_is_system = false WHERE thm_name = 'falcon'";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Subscription Email Templates (v92) ==========
	$migration = array();
	$migration['database_version'] = '92';
	$migration['test'] = "SELECT count(1) as count FROM emt_email_templates WHERE emt_name = 'subscription_created'";
	$migration['migration_sql'] = NULL;
	$migration['migration_file'] = 'migration_subscription_email_templates.php';
	$migrations[] = $migration;

	// ========== Drop legacy paypal_webhook_events table (v93) ==========
	$migration = array();
	$migration['database_version'] = '93';
	$migration['test'] = "SELECT CASE WHEN EXISTS (SELECT 1 FROM information_schema.tables WHERE table_name = 'paypal_webhook_events' AND table_schema = 'public') THEN 0 ELSE 1 END as count";
	$migration['migration_sql'] = "DROP TABLE IF EXISTS paypal_webhook_events";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Backfill sct_plugin_name for existing scheduled tasks (v95) ==========
	$migration = array();
	$migration['database_version'] = '95';
	$migration['migration_file'] = 'backfill_sct_plugin_name.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ========== Marketplace admin menu entry (v96) ==========
	$migration = array();
	$migration['database_version'] = '96';
	$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'system-marketplace'";
	$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_slug, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon) SELECT 'Marketplace', 'system-marketplace', amu_admin_menu_id, 'admin_marketplace', 4, 8, 0, 'store' FROM amu_admin_menus WHERE amu_slug = 'system'";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// =============================================================================
	// VERSION CONSOLIDATION - Remove redundant settings
	// =============================================================================

	// ========== Remove deprecated database_version setting (v97) ==========
	$migration = array();
	$migration['database_version'] = '97';
	$migration['test'] = "SELECT count(1) as count FROM stg_settings WHERE stg_name = 'database_version'";
	$migration['migration_sql'] = "DELETE FROM stg_settings WHERE stg_name = 'database_version';";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Remove deprecated db_migration_version setting (v98) ==========
	$migration = array();
	$migration['database_version'] = '98';
	$migration['test'] = "SELECT count(1) as count FROM stg_settings WHERE stg_name = 'db_migration_version'";
	$migration['migration_sql'] = "DELETE FROM stg_settings WHERE stg_name = 'db_migration_version';";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// =============================================================================
	// TIER GATING SETTINGS
	// =============================================================================

	// =============================================================================
	// ADMIN MENU CLEANUP
	// =============================================================================

	// ========== Disable Marketplace sidebar menu item (v101) ==========
	$migration = array();
	$migration['database_version'] = '101';
	$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'system-marketplace' AND amu_disable = 1";
	$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_disable = 1 WHERE amu_slug = 'system-marketplace'";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Attribution menu entry under Statistics (v102) ==========
	$migration = array();
	$migration['database_version'] = '102';
	$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'attribution'";
	$migration['migration_sql'] = "INSERT INTO amu_admin_menus (amu_menudisplay, amu_parent_menu_id, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_slug, amu_setting_activate) VALUES ('Attribution', (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'statistics'), 'admin_analytics_attribution', 6, 5, 0, '', 'attribution', '')";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Backfill pro_fil_file_id from EntityPhotos (v103) ==========
	// Populate primary photo FK on products that already have EntityPhoto rows
	// but no denormalized pro_fil_file_id pointer. No-op on deployments where
	// product photos have never been written. Idempotent — relies on hash-based
	// one-shot protection (no test condition needed).
	$migration = array();
	$migration['database_version'] = '103';
	$migration['test'] = NULL;
	$migration['migration_sql'] = "UPDATE pro_products p SET pro_fil_file_id = (SELECT eph_fil_file_id FROM eph_entity_photos WHERE eph_entity_type = 'product' AND eph_entity_id = p.pro_product_id AND eph_delete_time IS NULL ORDER BY eph_sort_order ASC LIMIT 1) WHERE pro_fil_file_id IS NULL AND EXISTS (SELECT 1 FROM eph_entity_photos WHERE eph_entity_type = 'product' AND eph_entity_id = p.pro_product_id AND eph_delete_time IS NULL)";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Drop pag_body column (v104) ==========
	// Page content is now stored entirely via pag_component_layout (JSON array of
	// pac_page_content_id values). All existing pag_body data was migrated to
	// custom_html components before this migration was added.
	$migration = array();
	$migration['database_version'] = '104';
	$migration['test'] = NULL;
	$migration['migration_sql'] = "ALTER TABLE pag_pages DROP COLUMN IF EXISTS pag_body";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// REMOVED: v105 (cleanup_uninstalled_plugins.php) deleted every
	// plg_status='uninstalled' row for a model that had no such state. The
	// state is back (specs/post_release_fleet_defects.md B1: a record with
	// its data and files removed), every node has the v105 hash row, and a
	// fresh install has no rows for it to find. A file migration is tracked
	// by content hash, so leaving it in place would have re-run it - and
	// deleted the records it now exists to keep - on any later edit.

	// =============================================================================
	// DECLARATIVE PROFILE MENU — shared menu infrastructure
	// =============================================================================

	// ========== Backfill amu_location/amu_visibility on existing rows (v106) ==========
	// update_database adds the columns but does not backfill pre-existing rows.
	// Set every NULL row to the admin sidebar with visibility='in'. No test
	// condition — relies on hash-based one-shot protection.
	$migration = array();
	$migration['database_version'] = '106';
	$migration['test'] = NULL;
	$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_location = COALESCE(amu_location, 'admin_sidebar'), amu_visibility = COALESCE(amu_visibility, 'in') WHERE amu_location IS NULL OR amu_visibility IS NULL";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Seed core user_dropdown rows (v107) ==========
	// Migrates the hardcoded user-menu items from PublicPageBase::get_menu_data()
	// into amu_admin_menus rows tagged amu_location='user_dropdown'. Idempotent —
	// the per-row test guards each insert.
	$core_user_dropdown_rows = array(
		array('slug'=>'core-home',                'display'=>'Home',              'page'=>'/',                          'visibility'=>'both', 'permission'=>0, 'setting'=>'',                'icon'=>'home',           'order'=>10),
		array('slug'=>'core-signin',              'display'=>'Sign in',           'page'=>'/login',                     'visibility'=>'out',  'permission'=>0, 'setting'=>'',                'icon'=>'sign-in',        'order'=>20),
		array('slug'=>'core-forgot-password',     'display'=>'Forgot Password',   'page'=>'/password-reset-1',          'visibility'=>'out',  'permission'=>0, 'setting'=>'',                'icon'=>'key',            'order'=>30),
		array('slug'=>'core-signup',              'display'=>'Sign up',           'page'=>'/register',                  'visibility'=>'out',  'permission'=>0, 'setting'=>'register_active', 'icon'=>'user-plus',      'order'=>40),
		array('slug'=>'core-profile',             'display'=>'My Profile',        'page'=>'/profile',                   'visibility'=>'in',   'permission'=>1, 'setting'=>'',                'icon'=>'user',           'order'=>50),
		array('slug'=>'core-orders',              'display'=>'Orders',            'page'=>'/profile#orders',            'visibility'=>'in',   'permission'=>1, 'setting'=>'',                'icon'=>'shopping-bag',   'order'=>60),
		array('slug'=>'core-subscriptions',       'display'=>'Subscriptions',     'page'=>'/profile/subscriptions',     'visibility'=>'in',   'permission'=>1, 'setting'=>'',                'icon'=>'refresh',        'order'=>70),
		array('slug'=>'core-admin-dashboard',     'display'=>'Admin Dashboard',   'page'=>'/admin/admin_users',         'visibility'=>'in',   'permission'=>5, 'setting'=>'',                'icon'=>'dashboard',      'order'=>100),
		array('slug'=>'core-admin-help',          'display'=>'Admin Help',        'page'=>'/admin/admin_help',          'visibility'=>'in',   'permission'=>5, 'setting'=>'',                'icon'=>'question-circle','order'=>110),
		array('slug'=>'core-admin-settings',      'display'=>'Admin Settings',    'page'=>'/admin/admin_settings',      'visibility'=>'in',   'permission'=>6, 'setting'=>'',                'icon'=>'wrench',         'order'=>120),
		array('slug'=>'core-admin-utilities',     'display'=>'Admin Utilities',   'page'=>'/admin/admin_utilities',     'visibility'=>'in',   'permission'=>6, 'setting'=>'',                'icon'=>'tools',          'order'=>130),
		array('slug'=>'core-signout',             'display'=>'Sign out',          'page'=>'/logout',                    'visibility'=>'in',   'permission'=>1, 'setting'=>'',                'icon'=>'sign-out',       'order'=>200),
	);
	$version_counter = 107;
	foreach ($core_user_dropdown_rows as $row) {
		$migration = array();
		$migration['database_version'] = (string)$version_counter;
		$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = '" . $row['slug'] . "'";
		$setting_sql = $row['setting'] === '' ? 'NULL' : ("'" . $row['setting'] . "'");
		$migration['migration_sql'] = sprintf(
			"INSERT INTO amu_admin_menus (amu_menudisplay, amu_slug, amu_defaultpage, amu_order, amu_min_permission, amu_disable, amu_icon, amu_setting_activate, amu_location, amu_visibility) VALUES ('%s', '%s', '%s', %d, %d, 0, '%s', %s, 'user_dropdown', '%s')",
			str_replace("'", "''", $row['display']),
			$row['slug'],
			$row['page'],
			$row['order'],
			$row['permission'],
			$row['icon'],
			$setting_sql,
			$row['visibility']
		);
		$migration['migration_file'] = NULL;
		$migrations[] = $migration;
		$version_counter++;
	}

	// ========== Remove orphan Calendly settings (v121) ==========
	// Calendly integration was removed (dead utility files and disabled callers).
	// These four settings have no remaining UI or consumer; drop the orphan rows.
	// No test condition — relies on hash-based one-shot protection.
	$migration = array();
	$migration['database_version'] = '121';
	$migration['test'] = NULL;
	$migration['migration_sql'] = "DELETE FROM stg_settings WHERE stg_name IN ('calendly_organization_uri','calendly_organization_name','calendly_api_key','calendly_api_token')";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// =============================================================================
	// MAILING LIST PROVIDER ABSTRACTION — rename provider-specific columns to
	// provider-neutral names. Coordinated with $field_specifications changes in
	// the same release.
	// =============================================================================

	// ========== Rename mlt_mailchimp_list_id → mlt_provider_list_id (v122) ==========
	$migration = array();
	$migration['database_version'] = '122';
	// Done, or nothing to rename: mlt_mailing_lists is the email_lists plugin's
	// table and is not there on a site that never turned the plugin on. The
	// schema step runs before migrations and adds mlt_provider_list_id from
	// the model, so a site can hold both columns: then the list ids are copied
	// across instead of renamed.
	$migration['test'] = "SELECT CASE WHEN EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = 'mlt_mailing_lists' AND column_name = 'mlt_mailchimp_list_id') THEN 0 ELSE 1 END AS count";
	$migration['migration_sql'] = "DO \$\$ BEGIN
		IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = 'mlt_mailing_lists' AND column_name = 'mlt_provider_list_id') THEN
			UPDATE mlt_mailing_lists SET mlt_provider_list_id = mlt_mailchimp_list_id
			WHERE COALESCE(mlt_provider_list_id::text, '') = '' AND COALESCE(mlt_mailchimp_list_id::text, '') <> '';
		ELSE
			ALTER TABLE mlt_mailing_lists RENAME COLUMN mlt_mailchimp_list_id TO mlt_provider_list_id;
		END IF;
	END \$\$";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Rename ctt_mailchimp_list_id → ctt_provider_list_id (v123) ==========
	$migration = array();
	$migration['database_version'] = '123';
	// As 122: the schema step may already have made ctt_provider_list_id, and
	// then the list ids are copied across instead of renamed.
	$migration['test'] = "SELECT CASE WHEN EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = 'ctt_contact_types' AND column_name = 'ctt_mailchimp_list_id') THEN 0 ELSE 1 END AS count";
	$migration['migration_sql'] = "DO \$\$ BEGIN
		IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = 'ctt_contact_types' AND column_name = 'ctt_provider_list_id') THEN
			UPDATE ctt_contact_types SET ctt_provider_list_id = ctt_mailchimp_list_id
			WHERE COALESCE(ctt_provider_list_id::text, '') = '' AND COALESCE(ctt_mailchimp_list_id::text, '') <> '';
		ELSE
			ALTER TABLE ctt_contact_types RENAME COLUMN ctt_mailchimp_list_id TO ctt_provider_list_id;
		END IF;
	END \$\$";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Rename usr_mailchimp_user_id → usr_mailing_list_provider_id (v124) ==========
	$migration = array();
	$migration['database_version'] = '124';
	// Done, or nothing to rename: the column left User (spec email_lists_plugin
	// §4), so a database with neither name has nothing to do.
	$migration['test'] = "SELECT CASE WHEN EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = 'usr_users' AND column_name = 'usr_mailchimp_user_id') THEN 0 ELSE 1 END AS count";
	// Where the schema step already made usr_mailing_list_provider_id there is
	// nothing to rename into; the column is no longer read.
	$migration['migration_sql'] = "DO \$\$ BEGIN
		IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = 'usr_users' AND column_name = 'usr_mailing_list_provider_id') THEN
			ALTER TABLE usr_users RENAME COLUMN usr_mailchimp_user_id TO usr_mailing_list_provider_id;
		END IF;
	END \$\$";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Rename scrolldaddy plugin → dns_filtering (v125) ==========
	$migration = array();
	$migration['database_version'] = '125';
	$migration['migration_file'] = 'rename_scrolldaddy_to_dns_filtering.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ========== Rename plugin settings: scrolldaddy_* → dns_filtering_* (v126) ==========
	$migration = array();
	$migration['database_version'] = '126';
	$migration['migration_file'] = 'rename_scrolldaddy_settings.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ========== Extension flag split: is_stock → receives_upgrades (v127) ==========
	// Copy data from the old plg_is_stock / thm_is_stock columns into the new
	// plg_receives_upgrades / thm_receives_upgrades columns (auto-created from
	// $field_specifications by Step 1 of update_database, which runs before this
	// migration), then drop the legacy columns. Spec:
	// specs/extension_flag_split_receives_upgrades_included_in_publish.md
	$migration = array();
	$migration['database_version'] = '127';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM information_schema.columns WHERE table_name='thm_themes' AND column_name='thm_is_stock') THEN 0 ELSE 1 END as count";
	$migration['migration_sql'] = "DO \$\$ BEGIN UPDATE thm_themes SET thm_receives_upgrades = thm_is_stock; UPDATE plg_plugins SET plg_receives_upgrades = plg_is_stock; ALTER TABLE thm_themes DROP COLUMN thm_is_stock; ALTER TABLE plg_plugins DROP COLUMN plg_is_stock; END \$\$;";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// Clear com_css_framework for base components converted to HTML5.
	// cta_banner, feature_grid, hero_static, page_title were Bootstrap-only;
	// they are now framework-agnostic HTML5. custom_html was also Bootstrap-wrapped
	// and is now a raw HTML passthrough — its framework field was already NULL.
	$migration = array();
	$migration['database_version'] = '128';
	$migration['test'] = "SELECT count(1) as count FROM com_components WHERE com_type_key = 'cta_banner' AND com_css_framework IS NULL";
	$migration['migration_sql'] = "UPDATE com_components SET com_css_framework = NULL WHERE com_type_key IN ('cta_banner', 'feature_grid', 'hero_static', 'page_title')";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Unify receipt templates (v129) ==========
	// Phase 2 of specs/receipts_refactor.md. Inserts purchase_receipt_default
	// and purchase_receipt_product_default; soft-deletes six legacy/orphan
	// templates that no code calls anymore.
	$migration = array();
	$migration['database_version'] = '129';
	$migration['test'] = "SELECT count(1) as count FROM emt_email_templates WHERE emt_name = 'purchase_receipt_default'";
	$migration['migration_file'] = 'migration_receipt_templates_unify.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ========== Fix reversed site_currency dropdown values (v130) ==========
	// admin_settings.php had the dropdown options array keys/values reversed
	// (display name as key, code as value) so any save through that page wrote
	// the display name into stg_settings. Stripe and code that indexes
	// CurrencyHelper both expect the ISO code. Convert any rows
	// that hold a display name back to its code; leave correct values alone.
	$migration = array();
	$migration['database_version'] = '130';
	$migration['test'] = "SELECT count(1) as count FROM stg_settings WHERE stg_name = 'site_currency' AND stg_value IN ('usd','eur','')";
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = CASE stg_value WHEN 'US Dollar' THEN 'usd' WHEN 'Euro' THEN 'eur' ELSE stg_value END WHERE stg_name = 'site_currency' AND stg_value IN ('US Dollar','Euro')";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Fix purchase_receipt_default itemized list table width (v131) ==========
	// v129 seeded the receipt with width:100%, which inherits its rendered width
	// from whatever container the mail client puts it in — produces uneven /
	// stretched layouts. Lock the itemized table to a fixed 600px (industry-
	// standard email width). The seed in migration_receipt_templates_unify.php
	// is updated to match so fresh installs (which run v129 and find the template
	// already 600px) and upgrades (which had v129 install at 100% and now get
	// rewritten by v131) end in the same state.
	$migration = array();
	$migration['database_version'] = '131';
	$migration['test'] = "SELECT count(1) as count FROM emt_email_templates WHERE emt_name = 'purchase_receipt_default' AND emt_delete_time IS NULL AND emt_body LIKE '%width:600px;border-collapse:collapse;margin:1rem 0;%'";
	$migration['migration_sql'] = "UPDATE emt_email_templates SET emt_body = REPLACE(emt_body, '<table style=\"width:100%;border-collapse:collapse;margin:1rem 0;\">', '<table style=\"width:600px;border-collapse:collapse;margin:1rem 0;\">'), emt_update_time = now() WHERE emt_name = 'purchase_receipt_default' AND emt_delete_time IS NULL";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Backfill usr_terms_accepted_time + clean usr_lastlogin_time (v132) ==========
	// Spec: specs/implemented/terms_acceptance_capture.md.
	// Schema: usr_terms_accepted_time was added (and usr_lastlogin_time default
	// dropped) via $field_specifications, applied by update_database before this
	// migration. This step is the data backfill: stamp existing users who have
	// real log_logins entries, and null out fictional usr_lastlogin_time values
	// that the old default => now() left on every insert.
	$migration = array();
	$migration['database_version'] = '132';
	$migration['migration_file'] = 'migration_terms_accepted_backfill.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ========== Backfill apk_type = 'machine' on pre-existing API keys (v133) ==========
	// Spec: specs/implemented/user_session_api_keys.md.
	// Schema: apk_type was added via $field_specifications, applied by
	// update_database before this migration. Every key that existed before the
	// type column is an admin-provisioned machine key; session keys are only
	// minted with an explicit type by ApiKey::CreateSessionKey(). Keeps the
	// fail-closed machine-key gate in ManagementApiRouter working for existing
	// integrations immediately after deploy.
	$migration = array();
	$migration['database_version'] = '133';
	$migration['migration_file'] = 'api_key_type_backfill.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ========== Default chat thinking level off → medium (v134) ==========
	// The chat composer now defaults new conversations to medium reasoning.
	// Move the existing default only where it still holds the old 'off' value,
	// so a deployment that deliberately set something else is left alone. Fresh
	// installs get 'medium' from the plugin.json declared default (seed); the
	// new joinery_ai_default_web_search setting is also seeded, no migration.
	$migration = array();
	$migration['database_version'] = '134';
	$migration['test'] = "SELECT count(1) as count FROM stg_settings WHERE stg_name = 'joinery_ai_default_thinking_level' AND stg_value <> 'off'";
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = 'medium' WHERE stg_name = 'joinery_ai_default_thinking_level' AND stg_value = 'off'";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// Collapse the per-store offload task pairs into one CloudOffloadRun tick.
	// Hash-tracked (runs once) and idempotent, so no test gate is needed.
	$migration['database_version'] = '135';
	$migration['test'] = NULL;
	$migration['migration_sql'] = NULL;
	$migration['migration_file'] = 'migrate_offload_single_task.php';
	$migrations[] = $migration;

	// ========== Member menu entries: min_permission 1 → 0 (v136) ==========
	// Members are permission 0 (usr_permission zero_on_create), and the user
	// dropdown filters on amu_min_permission <= permission — so entries seeded
	// at permission 1 were invisible to every real member. Signed-in-ness is
	// the visibility='in' field's job; permission gates only staff tiers.
	// admin_menus.json now declares 0, but core seeding is insert-only, so
	// existing rows move here. Scoped to the known core slugs; idempotent.
	$migration = array();
	$migration['database_version'] = '136';
	$migration['test'] = NULL;
	$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_min_permission = 0
		WHERE amu_location = 'user_dropdown' AND amu_min_permission = 1
		AND amu_slug IN ('core-profile','core-calendar','core-orders','core-subscriptions',
			'core-events','core-event-sessions','core-signout')";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Repair SQL-quoted fil_storage_driver values (v137) ==========
	// Field-spec defaults are plain PHP values, but fil_storage_driver's spec
	// was written SQL-quoted ("'local'"), and SystemBase::save() applies the
	// spec default to new rows verbatim — so every row created without an
	// explicit driver (File::createFromBytes: inbound-email attachments, AI
	// uploads) stored the literal six-character string 'local' INCLUDING the
	// quote characters. Those rows never match the cloud-offload eligibility
	// predicate (driver IS NULL OR driver = 'local'), so they silently never
	// offload. The spec is fixed to plain form; this repairs rows already
	// written. Idempotent; hash-tracked.
	// Guarded on column existence: fil_storage_driver has since moved to the
	// blob layer (fbb_file_blobs) and is dropped from fil_files, so on any DB
	// created after that change the column is absent and this repair is a no-op.
	$migration = array();
	$migration['database_version'] = '137';
	$migration['test'] = NULL;
	$migration['migration_sql'] = "DO \$\$ BEGIN
		IF EXISTS (SELECT 1 FROM information_schema.columns
		           WHERE table_name = 'fil_files' AND column_name = 'fil_storage_driver') THEN
			UPDATE fil_files SET fil_storage_driver = 'local' WHERE fil_storage_driver = '''local''';
		END IF;
	END \$\$;";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// ========== Rename inbound_email plugin → mailbox (v138) ==========
	$migration = array();
	$migration['database_version'] = '138';
	$migration['migration_file'] = 'rename_inbound_email_to_mailbox.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ========== Native member screen route flips + app_navigation slug (v139) ==========
	// Core menu seeding is insert-only, so the nativeScreen/URL changes in
	// admin_menus.json for the member-screens conversion move existing rows
	// here (same pattern as v136). Also repairs the app_navigation tab pinning
	// that still named the mailbox entry by its pre-rename slug.
	$migration = array();
	$migration['database_version'] = '139';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'native_member_screen_menu_flips.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ========== Drop dead Event Sessions menu entry (v140) ==========
	// core-event-sessions is a deep link needing an event id, not a menu
	// destination — it errors when reached from the menu. admin_menus.json
	// dropped it, but core menu seeding never prunes, so the existing row is
	// deleted here (insert-only precedent, same as v136/v139).
	$migration = array();
	$migration['database_version'] = '140';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'drop_event_sessions_menu.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ========== Generalize event FKs into polymorphic provider columns (v141-145) ==========
	// Each of these backfills the new provider/reference columns from the old
	// event FK and drops the old column. Self-guarded on information_schema so
	// they no-op once the column is gone. See the store/event_manager plugin
	// extraction spec, § Schema-change mechanics.
	$migration = array();
	$migration['database_version'] = '141';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'generalize_msg_event_context.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	$migration = array();
	$migration['database_version'] = '142';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'generalize_erg_recipient_provider.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	$migration = array();
	$migration['database_version'] = '143';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'generalize_vid_access_gate.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	$migration = array();
	$migration['database_version'] = '144';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'generalize_fil_access_gate.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	$migration = array();
	$migration['database_version'] = '145';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'generalize_pro_fulfillment.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Rename ScrollDaddy tier-feature keys to the plugin-namespaced form so stored
	// values line up with what the admin form posts and every runtime read expects.
	$migration = array();
	$migration['database_version'] = '146';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'rename_scrolldaddy_tier_feature_keys.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Prune the admin/profile menu rows for the store + event_manager extractions.
	// Core menu seeding never prunes, so removing entries from admin_menus.json /
	// the imperative profile seeds would orphan the old rows; this removes them.
	// The plugins re-seed their own (renamed) menus on activation.
	$migration = array();
	$migration['database_version'] = '147';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'prune_extracted_menu_rows.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Remove the plugin-seeded 'event-manager-event-sessions' profile menu row.
	// event_manager no longer declares it; syncMenus can't prune an install whose
	// stored _menu_slugs already advanced past the slug, so drop it here.
	$migration = array();
	$migration['database_version'] = '148';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'drop_event_manager_event_sessions_menu.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Re-parent the core Subscription Tiers admin menu under Users (its former
	// 'products' parent now belongs to the store plugin and gets a new id each
	// sync). Core menu seeding is insert-only, so realign the existing row.
	$migration = array();
	$migration['database_version'] = '149';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'reparent_subscription_tiers_menu.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Delete rows violating declared foreign keys (orphaned vault wrappings,
	// stray test-fixture users and their descendants) so the FOREIGN KEYS step
	// can materialize the declared constraints in the same run.
	$migration = array();
	$migration['database_version'] = '150';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'cleanup_orphaned_fk_rows.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Required-ness of a question is the qst_is_required column; promote any
	// legacy 'required' key out of the qst_validate blob so every enforcement
	// surface (surveys, store requirements, browser JS) reads one source.
	$migration = array();
	$migration['database_version'] = '151';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'promote_question_required_to_column.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;


	// passkeys_enabled becomes an emergency kill switch defaulting to on
	// (specs/mailbox_protection_ceremony.md § 4): vault setup and protected
	// mailboxes depend on passkeys, so rows still at the old factory '0' flip.
	$migration = array();
	$migration['database_version'] = '152';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'passkeys_enabled_default_on.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Spam filtering collapses to one switch, on by default
	// (specs/mailbox_spam_filtering_simplification.md D5). Carries the stored
	// content-scanner preference over to its outcome-named replacement
	// (mailbox_spam_learning_enabled) and flips master rows still at the old
	// factory '0' — a deployment that never found the switch was filing spam
	// into the inbox while its relay scored every message.
	$migration = array();
	$migration['database_version'] = '153';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'spam_filtering_one_switch.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Management-job rows persist forever; rows built before credential
	// placeholders carried decrypted cloud-storage credentials inline in
	// mjb_commands. Replace stored secret values with __SM_SCRUBBED__ in
	// mjb_commands/mjb_output (idempotent, value-match).
	$migration = array();
	$migration['database_version'] = '154';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'scrub_job_row_inline_credentials.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The settings save walked the whole POST, so form and request plumbing —
	// _csrf_token, submit_button, __route, the captcha response fields, and the
	// General page's *_readonly path mirrors — became settings rows and were
	// re-written on every save. The save path now refuses those names; this
	// removes the rows that accumulated before it did. Nothing reads them.
	$migration = array();
	$migration['database_version'] = '155';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'purge_reserved_setting_rows.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The Acuity scheduling client and the Urbit endpoint settings are gone —
	// Acuity was a closed loop whose only reader was its own connection test,
	// and the Urbit rows never had a reader. Remove the rows they left behind.
	$migration = array();
	$migration['database_version'] = '156';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'purge_dead_integration_settings.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Menu redesign: core seeding is insert-only, so realign existing core
	// rows — the /profile entry is titled Dashboard, and the Admin Utilities
	// row's permission matches the page's permission-10 check.
	$migration = array();
	$migration['database_version'] = '157';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'menu_redesign_row_updates.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Menu rows on installs seeded under the old convention store -1 for
	// no parent; the current convention is NULL/0 (see the model's
	// has_no_parent_menu_id filter), and nav code treats any non-empty
	// parent as a child row — so -1 rows vanish from the member nav.
	// Normalize the sentinel. Row ids start at 1, so < 1 only matches
	// sentinels. Idempotent.
	$migration = array();
	$migration['database_version'] = '158';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = 'UPDATE amu_admin_menus SET amu_parent_menu_id = NULL WHERE amu_parent_menu_id < 1;';
	$migrations[] = $migration;

	// Retained as version history only. Sweeping finished device-link ceremonies
	// is a retention rule declared on DeviceLink ($retention_policy), run by the
	// daily Retention Sweep — so there is no task row for this migration to
	// insert. Its slot stays occupied so version numbering is unbroken.
	$migration = array();
	$migration['database_version'] = '159';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "SELECT 1;";
	$migrations[] = $migration;

	// Retained as version history only. Clearing plaintext from runs that read
	// protected mail reads and writes rcr_recipe_runs, a PLUGIN table — and
	// migrations run several hundred lines before PluginManager::sync() adds or
	// alters plugin columns, so a migration here cannot see rcr_content_sealed.
	// The purge lives in joinery_ai's sync.php hook, which runs after that step.
	// specs/implemented/sealed_content_egress.md § resolved decision 2.
	$migration = array();
	$migration['database_version'] = '160';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "SELECT 1;";
	$migrations[] = $migration;

	// The recovery keypair became core infrastructure: a standalone site with no
	// server_manager still needs one before it can encrypt its own backups. Carry
	// the configured public key and its possession proof onto the core setting
	// names, so an operator who already ran the ceremony is not asked again.
	$migration = array();
	$migration['database_version'] = '161';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'adopt_core_backup_recovery_key.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Per-node backup key escrow is retired — each backup seals its own key to
	// the recovery key as it is made. The recovery key moved to core setting
	// names in 161; this removes the two rows it left behind, so every stored
	// setting stays declared.
	$migration = array();
	$migration['database_version'] = '162';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'purge_escrow_setting_rows.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// backup_output_dir shipped defaulting to /backups, which nothing the site
	// runs as can create — every backup failed with "does not exist and could
	// not be created" until someone made it as root. Blank now means the site's
	// own backups/ directory, which exists on every deployment shape. Only the
	// old default is cleared: an operator who chose their own path keeps it.
	$migration = array();
	$migration['database_version'] = '163';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = ''
		WHERE stg_name = 'backup_output_dir' AND stg_value = '/backups';";
	$migrations[] = $migration;

	// Contacts became per-mailbox. Rows written before that carry no mailbox, and
	// every read is mailbox-scoped, so they can never be returned again. Nothing
	// re-creates them either: contacts are entered deliberately now, not harvested
	// from mail traffic. Left in place they would be permanently invisible dead
	// weight, so they go. Idempotent — a second run deletes nothing.
	$migration = array();
	$migration['database_version'] = '164';
	// Core migrations run on every site, including the ones that have never
	// installed the mailbox plugin and so have no contacts table at all. Without
	// this guard the statement is a hard error there, and a failed migration
	// rolls the whole upgrade back — a site is left on the old release over a
	// table it was never supposed to have. The guard is skip-when-absent: count
	// > 0 means "do not run".
	$migration['test'] = "SELECT CASE WHEN EXISTS (
			SELECT 1 FROM information_schema.tables
			WHERE table_name = 'imc_mailbox_contacts' AND table_schema = 'public'
		) THEN 0 ELSE 1 END as count";
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "DELETE FROM imc_mailbox_contacts
		WHERE imc_iea_inbound_email_alias_id IS NULL;";
	$migrations[] = $migration;



	// debug_css is gone. It did one thing: on the two Tailwind page classes it
	// loaded Tailwind's browser JIT from a CDN and SKIPPED the theme's compiled
	// output.css, so a single setting could unstyle a production site. No theme
	// in use extends those classes, every Tailwind theme ships a compiled
	// stylesheet, and pulling a third-party script into a rendered page is not
	// something a setting should be able to switch on.
	//
	// Dropping the declaration alone would leave the row behind, and an
	// undeclared row fails the every-row-is-declared check (docs/settings.md).
	// Idempotent: a second run deletes nothing.
	$migration = array();
	$migration['database_version'] = '165';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "DELETE FROM stg_settings WHERE stg_name = 'debug_css';";
	$migrations[] = $migration;

	// A U2F-only security key enrolls as a passkey and signs in fine, but can
	// never unlock a vault — and until it was classified, the security page kept
	// offering it an activation whose only possible outcome was the browser's
	// opaque "this security key can't be used". Credentials enrolled before the
	// platform recorded credProps/attachment are classified from what was stored
	// all along; see the migration file for the three guard conditions.
	$migration = array();
	$migration['database_version'] = '166';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'backfill_passkey_vault_capability.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Drive folders and files carry a protection level instead of an encrypted
	// yes/no, so the middle rung — server custody, opened in your unlock window —
	// has somewhere to live. Every row that was encrypted is a Fortress row. Must
	// run while the booleans still exist; the column-drop step is deferred until
	// after migrations for exactly this reason.
	$migration = array();
	$migration['database_version'] = '167';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'backfill_drive_protection_level.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Calendar reminder + summary email templates for the CalendarEmails
	// scheduled task. Idempotent: inserts only when the name is absent, so an
	// admin-edited template is never overwritten.
	$migration = array();
	$migration['database_version'] = '168';
	$migration['test'] = "SELECT count(1) as count FROM emt_email_templates WHERE emt_name = 'calendar_reminder'";
	$migration['migration_file'] = 'migration_calendar_email_templates.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Email recipe bindings become a list: any stored rcp_source_config still
	// carrying the legacy single mailbox_alias key is rewritten to a
	// one-element mailbox_aliases list — the code reads only the new shape.
	$migration = array();
	$migration['database_version'] = '169';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'recipe_mailbox_alias_to_list.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Files stored before fil_source existed carry NULL, so a site with history
	// shows one large Unclassified bucket that is really uploads, photos and mail
	// attachments mixed together. Classifies only what a foreign key proves and
	// leaves the rest NULL — Unclassified is a listed bucket, and a guess from
	// filename or MIME would be a confident wrong label. Never overwrites an
	// existing tag, so it is safe to re-run.
	$migration = array();
	$migration['database_version'] = '170';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'backfill_file_source_from_references.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The /setup wizard's first-login redirect is for accounts whose first
	// login comes after the wizard shipped. Anyone who has already logged in
	// is seeded as dismissed: pill yes, redirect never (specs/setup_wizard.md).
	$migration = array();
	$migration['database_version'] = '171';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'seed_setup_dismissed_for_existing_accounts.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// 172 is deliberately unused: the IMAP import-scope backfill lives in the
	// mailbox plugin's own migrations (plugins/mailbox/migrations/migrations.php,
	// iia_001) because it UPDATEs a plugin-table column that only exists once
	// plugin sync — a later update_database step than this list — has run.

	// The marketplace menu entry exists disabled on installs that predate the
	// page living in core (an earlier migration disabled it). The core menu
	// seed never touches existing rows, so re-enabling and repointing it is a
	// data change. Fresh installs get the row from admin_menus.json directly.
	// The test demands the full end state (enabled AND permission 10): v96 can
	// re-fire wherever the slug is momentarily absent (its recorded hash no
	// longer matches its edited SQL) and re-inserts the row at permission 8 —
	// this runs after it in the same pass and corrects whatever it left.
	$migration = array();
	$migration['database_version'] = '173';
	$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'system-marketplace' AND amu_disable = 0 AND amu_min_permission = 10";
	$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_disable = 0, amu_defaultpage = 'admin_marketplace', amu_min_permission = 10 WHERE amu_slug = 'system-marketplace'";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// The Test Database entry is gated on the debug setting, so it shows on a
	// development site and not on a production one. admin_menus.json carries
	// settingActivate for fresh installs; the core menu seed never touches
	// existing rows, so setting it on an install that already has the row is a
	// data change. The page refuses the action on its own regardless — this is
	// about not offering it.
	$migration = array();
	$migration['database_version'] = '174';
	$migration['test'] = "SELECT count(1) as count FROM amu_admin_menus WHERE amu_slug = 'test-database' AND amu_setting_activate = 'debug'";
	$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_setting_activate = 'debug' WHERE amu_slug = 'test-database'";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// The agent's on/off switch defaults to off, which is right for a fleet
	// that has never run one and wrong for the machines already running one —
	// the installer stops the agent wherever the setting is off. Seeded from
	// the evidence on the machine: an installed binary means on.
	$migration = array();
	$migration['database_version'] = '175';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'enable_agent_where_already_installed.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// 175 could not do what it says: settings seeding writes the declared factory
	// default before it runs, so its "only act on an empty value" guard read a
	// default as an operator's choice and left the switch off on machines whose
	// agents were already running — which the installer then stopped. 176 does
	// the correction, treating only a TRUTHY value as a decision.
	$migration = array();
	$migration['database_version'] = '176';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'enable_agent_where_it_was_already_installed.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// msg_messages once held a copy of every group send per recipient, beside
	// the conversation messages it holds now. No member surface ever rendered
	// those copies; group sends are email campaigns (the Email row is the
	// record). The copies are written to a file outside the web root, then
	// deleted. The three columns that carried them are dropped one release
	// after this has run everywhere. Nothing to select = nothing to do.
	$migration = array();
	$migration['database_version'] = '177';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM msg_messages WHERE msg_cnv_conversation_id IS NULL) THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = 'export_legacy_message_rows.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// One membership row per (conversation, member) is declared on the model
	// (cnp_cnv_conversation_id unique_with cnp_usr_user_id), which update_database
	// materializes as a partial unique index it names itself. A hand-made index
	// on the same pair predates the declaration; its name is not one the
	// updater recognises as its own, so it is retired here. Inverted test: 0
	// while the index exists (run), 1 once it is gone (skip).
	$migration = array();
	$migration['database_version'] = '178';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'idx_cnp_conversation_user') THEN 0 ELSE 1 END AS count";
	$migration['migration_sql'] = "DROP INDEX IF EXISTS idx_cnp_conversation_user";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// The shipped email recipes run as mail arrives, not on an hourly clock.
	// recipes.json is create-only, so a declaration change never reaches a
	// deployment that already seeded the row. Rows still at the old factory
	// 'hourly' move to 'arrival'; an operator's own choice is left alone.
	$migration = array();
	$migration['database_version'] = '179';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'shipped_email_recipes_run_on_arrival.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Learning from spam corrections ships on. It was gated off when it implied
	// installing a scanner; the scanner ships with the mail stack now, so the
	// setting is a pure toggle where it works and inert where it cannot.
	// Stored rows still at the old factory '0' turn on.
	$migration = array();
	$migration['database_version'] = '180';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'spam_learning_on_by_default.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The site root sends visitors to sign in and members to /profile. Rows
	// still at the old blank factory default move, unless the active theme
	// ships its own homepage, in which case blank is the right value.
	$migration = array();
	$migration['database_version'] = '181';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'homepage_defaults_login_and_profile.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// default_comment_status was seeded as 'Approved' while its options and
	// its reader say 'approved', so installs at the factory value never
	// auto-approved a comment. Rows at the miscased value take the real one.
	$migration = array();
	$migration['database_version'] = '182';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM stg_settings WHERE stg_name = 'default_comment_status' AND stg_value = 'Approved') THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = 'approved', stg_update_time = now() WHERE stg_name = 'default_comment_status' AND stg_value = 'Approved'";
	$migrations[] = $migration;

	// The system user (id 2) is an attribution id, never a login, and nothing
	// reads its permission. Installs seeded it at 10; it holds 0.
	$migration = array();
	$migration['database_version'] = '183';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'system_user_no_permission.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The Content-Security-Policy is on and enforced everywhere; rows seeded
	// under the earlier off / report-only default move to the same state.
	$migration = array();
	$migration['database_version'] = '184';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM stg_settings WHERE (stg_name = 'enable_csp' AND stg_value <> '1') OR (stg_name = 'csp_report_only' AND stg_value <> '0')) THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = CASE stg_name WHEN 'enable_csp' THEN '1' ELSE '0' END, stg_update_time = now() WHERE (stg_name = 'enable_csp' AND stg_value <> '1') OR (stg_name = 'csp_report_only' AND stg_value <> '0')";
	$migrations[] = $migration;

	// Activation codes take the platform's act_delete_time / act_create_time
	// in place of a bool act_deleted and act_created_time: values copied
	// across, old columns dropped.
	$migration = array();
	$migration['database_version'] = '185';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'act_activation_codes' AND column_name IN ('act_deleted', 'act_created_time')) THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = 'activation_codes_delete_time.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Foreign-key columns name their target's full entity
	// (ajr_mgn_node_id -> ajr_mgn_managed_node_id, 17 columns): values
	// copied across, old columns dropped, table by table.
	$migration = array();
	$migration['database_version'] = '186';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND column_name IN ('ajr_mgn_node_id','cvp_mgn_node_id','inc_mgn_node_id','mjb_mgn_node_id','rdm_mgn_node_id','mgh_mgn_host_node_id','mgn_mgh_host_id','cvp_cca_account_id','htr_cvp_provision_id','mfd_mft_slot_id','mft_mfs_shard_id','rcp_mfs_shard_id','aia_aim_message_id','aip_rcr_run_id','pro_emt_receipt_template_id','uew_pkc_credential_id','bkh_bkt_target_id')) THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = 'foreign_keys_name_their_entity.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// dnr_dns_records takes its model's name: dnr_managed_dns_records, primary
	// key dnr_managed_dns_record_id. Rows copied, sequence carried, old table
	// gone.
	$migration = array();
	$migration['database_version'] = '187';
	$migration['test'] = "SELECT CASE WHEN to_regclass('public.dnr_dns_records') IS NULL THEN 1 ELSE 0 END AS count";
	$migration['migration_file'] = 'managed_dns_records_table.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Eighteen timestamp columns take the platform spelling
	// ({prefix}_create_time / _update_time): values copied across, old
	// columns dropped.
	$migration = array();
	$migration['database_version'] = '188';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND column_name IN ('abt_modified_time','abv_modified_time','aqa_created_time','cmt_created_time','del_created_time','imi_created_time','imi_updated_time','pkc_created_time','pks_created_time','pri_created_time','spm_modify_time','uev_created_time','uev_updated_time','uew_created_time','vle_created_time','vle_updated_time','vlk_created_time','vlk_updated_time')) THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = 'timestamp_columns_platform_names.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Twenty-three primary keys take the platform form {prefix}_{singular}_id
	// (mgn_id -> mgn_managed_node_id): ids kept, sequence carried, old
	// column dropped, table by table.
	$migration = array();
	$migration['database_version'] = '189';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND column_name IN ('ahb_id','ajr_id','aim_message_id','aia_attachment_id','aip_log_id','bkh_id','bkt_id','cex_calendar_entry_exception_id','cal_calendar_entry_id','cca_id','cvp_id','del_id','htr_id','inc_id','mgh_id','mgn_id','mjb_id','pas_allowed_sender_id','pbs_blocked_sender_id','rcr_run_id','rdm_id','rcp_id','ssr_id')) THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = 'primary_keys_name_their_table.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// log_logins is a model: serial log_login_id in place of the (user, time)
	// pair, log_ip as text in place of the inet column.
	$migration = array();
	$migration['database_version'] = '190';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'log_logins' AND column_name = 'log_ip_address') THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = 'logins_become_a_model.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Tables of retired features are dropped (the ControlD-era ScrollDaddy
	// schema, cart logs, the recurring mailer, the Mailgun-era inbound store,
	// requirement types, and an empty lck_license_keys).
	$migration = array();
	$migration['database_version'] = '191';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM pg_tables WHERE schemaname = 'public' AND tablename IN ('cdb_ctlddevice_backups','cdd_ctlddevices','cdf_ctldfilters','cdp_ctldprofiles','cdr_ctldrules','cds_ctldservices','cls_cart_logs','ers_recurring_email_logs','iem_inbound_emails','rqt_requirement_types','lck_license_keys')) THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = 'retired_tables_dropped.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// AbTest and DebugEmailLog take prefixes of their own (abx, dbl): rows
	// copied into the renamed tables, the variant foreign key renamed, old
	// tables gone (specs/implemented/shared_prefixes_first_three.md).
	$migration = array();
	$migration['database_version'] = '192';
	$migration['test'] = "SELECT CASE WHEN to_regclass('public.abt_tests') IS NULL AND to_regclass('public.del_debug_email_logs') IS NULL THEN 1 ELSE 0 END AS count";
	$migration['migration_file'] = 'shared_prefixes_first_three.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// ContentVersion takes a prefix of its own (cvn): rows copied into the
	// renamed table, old table gone (specs/implemented/shared_prefix_content_version.md).
	$migration = array();
	$migration['database_version'] = '193';
	$migration['test'] = "SELECT CASE WHEN to_regclass('public.cnv_content_versions') IS NULL THEN 1 ELSE 0 END AS count";
	$migration['migration_file'] = 'content_version_prefix.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The calendar reminder email says where the entry is, links to it, and
	// carries its notes (specs/calendar_entry_details.md). Only a factory
	// body is rewritten; the test passes once no factory body remains.
	$migration = array();
	$migration['database_version'] = '194';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM emt_email_templates WHERE emt_name = 'calendar_reminder' AND emt_body NOT LIKE '%*location*%' AND emt_body LIKE '%Coming up: <strong>*title*</strong>%') THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = 'migration_calendar_reminder_details.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The email triage recipe writes a summary and nothing else, and is named
	// "Email summaries" to say so. recipes.json is create-only, so rows already
	// seeded (and members' own instances) still carrying the factory name take
	// the new one; a name an operator chose is left alone.
	$migration = array();
	$migration['database_version'] = '195';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'email_triage_recipes_named_email_summaries.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// What a backup run leaves on disk is removed once uploaded: archives and
	// dumps stream to the bucket, and the local leftovers are what fills a
	// small node (specs/implemented/backup_offloaded_files.md § Settings). Rows still at
	// the old factory '0' turn on; an operator can turn the setting off again.
	$migration = array();
	$migration['database_version'] = '196';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'backup_delete_local_after_upload_on_by_default.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The offload tick keeps running while any offloaded file exists, for the
	// daily file-store check (specs/implemented/backup_offloaded_files.md § The file store
	// is checked too). A site that paused its store before that rule has the
	// tick switched off; wake it once where offloaded files exist.
	$migration = array();
	$migration['database_version'] = '197';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'cloud_offload_tick_while_files_offloaded.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Backup retention is days of history, not a count of restore points: every
	// code-tree swap starts a chain, so a count shrank to days once releases came
	// daily. The new day settings seed themselves; the count rows go.
	$migration = array();
	$migration['database_version'] = '198';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'backup_retention_by_days.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Messenger's three rungs fold to two plus an add-on: a conversation at the
	// old middle rung becomes Private with Nothing leaves unsealed on, and so
	// does a site default set to it (specs/implemented/protection_levels_fold.md). The
	// table is core, so this runs whether or not the messenger plugin is active.
	$migration = array();
	$migration['database_version'] = '199';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'messenger_sealed_exits_only_fold.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// An IMAP feed has no unencrypted connection mode: it logs in with
	// full-mailbox credentials, and a plaintext connection sends them in the
	// clear (specs/implemented/imap_client_hardening.md Q1). A feed still set to 'none'
	// moves to SSL/TLS on 993.
	$migration = array();
	$migration['database_version'] = '200';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'imap_feeds_no_plaintext.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// How long a browser-held vault stays unlocked is core's
	// vault_client_autolock_minutes (specs/client_custody_declared_consumer.md
	// R5). The password vault plugin's own vault_autolock_minutes row is left
	// behind: a changed value carries over, then the row goes.
	$migration = array();
	$migration['database_version'] = '201';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'vault_client_autolock_setting.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The DNS servers download the blocklists themselves, so the site's copy of
	// them (bld_blocklist_domains, a dns_filtering table, with its sequence) and
	// the dns_filtering_blocklist_version row go
	// (specs/dns_resolvers_read_over_https.md WP7). Core, so a node where the
	// plugin is inactive drops its stale table too.
	$migration = array();
	$migration['database_version'] = '202';
	$migration['test'] = "SELECT CASE WHEN to_regclass('public.bld_blocklist_domains') IS NULL AND NOT EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'dns_filtering_blocklist_version') THEN 1 ELSE 0 END AS count";
	$migration['migration_file'] = 'blocklist_domains_dropped.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// An address belongs to its user (usa_usr_user_id is NOT NULL, and a user's
	// deletion cascades to it). Rows written with no user before either held
	// are attached to nothing: no table references an address, and nobody can
	// reach them. They go, so update_database can apply the declared NOT NULL;
	// column changes run before migrations, so it lands on the next run.
	$migration = array();
	$migration['database_version'] = '203';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM usa_users_addrs WHERE usa_usr_user_id IS NULL) THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "DELETE FROM usa_users_addrs WHERE usa_usr_user_id IS NULL";
	$migrations[] = $migration;

	// Today's agent cases become incidents (incident_triage.md WP1): a
	// plain title, a triage carried from the read stamp, and a timeline with
	// the human note. A server_manager table, so the migration checks for the
	// tables and columns itself; a case that already has a timeline is skipped.
	$migration = array();
	$migration['database_version'] = '204';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'incident_cases_carry_triage.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The Custom CSS setting is retired (specs/style_themes.md): a style theme
	// is what it was for. A site whose row held CSS has every superadmin
	// emailed the text, then the row goes; an empty row just goes.
	$migration = array();
	$migration['database_version'] = '205';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'custom_css_retired.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Clone is retired (specs/site_copy.md WP9): nothing reads the export key
	// any more, and a bearer token left in a site's settings is a secret with
	// no purpose. A source still armed is disarmed by its row going.
	$migration = array();
	$migration['database_version'] = '206';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM stg_settings WHERE stg_name = 'clone_export_key') THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "DELETE FROM stg_settings WHERE stg_name = 'clone_export_key'";
	$migrations[] = $migration;

	// Its sealed key's registry row goes too (site_copy.md WP9): the column it
	// names is dropped, so it is not an orphan of a missing plugin to count
	// but a locator that reads nothing, and an error, on every pass.
	$migration = array();
	$migration['database_version'] = '207';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM ssr_sealed_secret_registry WHERE ssr_locator = 'cvp_customer_cloud_provisions.cvp_clone_key_sealed') THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "DELETE FROM ssr_sealed_secret_registry WHERE ssr_locator = 'cvp_customer_cloud_provisions.cvp_clone_key_sealed'";
	$migrations[] = $migration;

	// A notification was saved with no create time, so the feed sorted the
	// oldest first and read retention never aged one out. The model now
	// stamps it; the ones already written take the time of this upgrade.
	$migration = array();
	$migration['database_version'] = '208';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM ntf_notifications WHERE ntf_create_time IS NULL) THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE ntf_notifications SET ntf_create_time = now() AT TIME ZONE 'UTC' WHERE ntf_create_time IS NULL";
	$migrations[] = $migration;

	// Every backup history row says where its run went (specs/storage_targets.md
	// WP3): a row naming one of the site's targets went there; a manager-profile
	// row naming a target went to its management node's storage; the rest were
	// kept locally. Readers use this, never the target configured now.
	$migration = array();
	$migration['database_version'] = '209';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM bkh_backup_history WHERE bkh_destination = 'local'
		AND (bkh_bkt_backup_target_id IS NOT NULL OR (bkh_profile = 'manager' AND coalesce(bkh_target_name, '') <> ''))) THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE bkh_backup_history SET bkh_destination = CASE
		WHEN bkh_bkt_backup_target_id IS NOT NULL THEN 'target' ELSE 'service' END
		WHERE bkh_destination = 'local'
		AND (bkh_bkt_backup_target_id IS NOT NULL OR (bkh_profile = 'manager' AND coalesce(bkh_target_name, '') <> ''))";
	$migrations[] = $migration;

	// The file store is a target row (specs/storage_targets.md WP6): its six
	// binding settings become one sealed bkt_backup_targets row of purpose
	// files, and every offloaded blob records that store and its full key.
	$migration = array();
	$migration['database_version'] = '210';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM stg_settings WHERE stg_name IN ('cloud_storage_provider',
		'cloud_storage_endpoint', 'cloud_storage_region', 'cloud_storage_bucket', 'cloud_storage_access_key',
		'cloud_storage_secret_key')) THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = 'file_store_target_row.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// A site verifies its newest backup weekly (specs/storage_targets.md F1):
	// retention keeps the newest verified backup and everything newer, and a
	// site with none verified in eight days says so. A row still at the old
	// shipped interval moves to the new one.
	$migration = array();
	// No test: a row an operator sets to 30 later must stay 30. The update is
	// idempotent and its hash record makes it run once.
	$migration['database_version'] = '211';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = '7' WHERE stg_name = 'backup_verify_every_days' AND stg_value = '30'";
	$migrations[] = $migration;

	// No node is handed a bucket key (specs/storage_targets.md WP5): a Managed
	// node writes through the management node's backup broker. The write-only
	// node key a target used to keep is no longer declared, and the column is
	// only dropped by a cleanup run, so the sealed key in it is emptied here.
	// A site whose table never had the column has nothing to empty.
	$migration = array();
	$migration['database_version'] = '212';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM information_schema.columns
		WHERE table_name = 'bkt_backup_targets' AND column_name = 'bkt_node_credentials') THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE bkt_backup_targets SET bkt_node_credentials = NULL WHERE bkt_node_credentials IS NOT NULL";
	$migrations[] = $migration;

	// Report a problem leaves the member menu and becomes an admin-menu item.
	// admin_menus.json dropped core-report-problem from profileMenu, but core
	// menu seeding never prunes, so the existing row is deleted here
	// (insert-only precedent, same as v140).
	$migration = array();
	$migration['database_version'] = '213';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'drop_report_problem_profile_menu.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The Marketplace leaves the System menu; it is reached from Add New on the
	// Plugins and Themes pages. admin_menus.json dropped system-marketplace, but
	// core menu seeding never prunes, so the existing row is deleted here
	// (insert-only precedent, same as v140 and v213).
	$migration = array();
	$migration['database_version'] = '214';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'drop_marketplace_system_menu.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The store's dormant session counter (prd_product_details) is retired with
	// its model and admin pages (core_improvements_for_plugins.md C10).
	// update_database never drops a table, so it goes here, and only when empty.
	$migration = array();
	$migration['database_version'] = '215';
	$migration['test'] = "SELECT CASE WHEN to_regclass('public.prd_product_details') IS NULL THEN 1 ELSE 0 END";
	$migration['migration_file'] = 'product_details_dropped.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Notification preferences written before ntp_hook_point became
	// ntp_signal_name take their signal name back; rows naming no signal go.
	$migration = array();
	$migration['database_version'] = '216';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'ntp_notification_preferences' AND column_name = 'ntp_hook_point') OR EXISTS(SELECT 1 FROM ntp_notification_preferences WHERE ntp_signal_name IS NULL OR ntp_signal_name = '') THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = 'notification_preferences_signal_name.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// An API key's permission is one of 1-4 (ApiKey::$field_specifications).
	// A stored value outside it came from an unchecked form post; move it to
	// the in-range value the capability gate already treated it as (past 4
	// passed every gate, as 4 does; below 1 read only, as 1 does), so saving,
	// revoking or deleting such a key is not refused.
	$migration = array();
	$migration['database_version'] = '217';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM apk_api_keys WHERE apk_permission < 1 OR apk_permission > 4) THEN 0 ELSE 1 END as count";
	$migration['migration_sql'] = "UPDATE apk_api_keys SET apk_permission = CASE WHEN apk_permission > 4 THEN 4 ELSE 1 END WHERE apk_permission < 1 OR apk_permission > 4";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// A file is announced (the file.uploaded signal) once, and
	// fil_announced_time records that it was. Files that were already here
	// when it arrived are counted as announced, so saving an old file's
	// details does not announce it as new.
	$migration = array();
	$migration['database_version'] = '218';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM fil_files WHERE fil_announced_time IS NULL) THEN 0 ELSE 1 END as count";
	$migration['migration_sql'] = "UPDATE fil_files SET fil_announced_time = COALESCE(fil_create_time, now()) WHERE fil_announced_time IS NULL";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// usr_timezone is required. User::CreateNew used to write an explicit NULL
	// when no timezone was given, which skips the column default, and such an
	// account could not sign in with 'remember me' (or save its profile). They
	// take the site's default timezone.
	$migration = array();
	$migration['database_version'] = '219';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM usr_users WHERE usr_timezone IS NULL OR usr_timezone = '') THEN 0 ELSE 1 END as count";
	$migration['migration_sql'] = "UPDATE usr_users SET usr_timezone = COALESCE(NULLIF((SELECT stg_value FROM stg_settings WHERE stg_name = 'default_timezone'), ''), 'America/New_York') WHERE usr_timezone IS NULL OR usr_timezone = ''";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// Two group memberships could share an id where grm_group_members lost its
	// primary key and its sequence started over. The first keeps the id, every
	// other row takes a fresh one, and the next update_database adds the key.
	$migration = array();
	$migration['database_version'] = '220';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM grm_group_members GROUP BY grm_group_member_id HAVING count(*) > 1) THEN 0 ELSE 1 END as count";
	$migration['migration_file'] = 'group_members_duplicate_ids.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// A subscription cancelled at the period end ends at the period end: the
	// Stripe sync recorded when the cancel was asked for instead, so the buyer
	// lost it from their page while still billed (B91). The store's table is
	// guarded in the file; no test SQL can name a plugin table.
	$migration = array();
	$migration['database_version'] = '221';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'subscription_end_for_period_end_cancels.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The contact-preferences link token was a digest of the user id and a salt in
	// the code, so any user's link could be worked out. Every user gets a random one.
	$migration = array();
	$migration['database_version'] = '222';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'user_authhash_random.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The seeded accounts are known by username, not a made-up address: the
	// system and deleted-user rows, and the seeded admin while it still has
	// admin@example.com (spec optional_username Q1).
	$migration = array();
	$migration['database_version'] = '223';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'seeded_accounts_usernames.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The Cayman Islands carried the calling code -344, so its phone numbers
	// showed as "+-344" and a domain registrant phone was read as Spain's +34.
	// It is +1 345, written 1345 like the other North American Numbering Plan
	// islands (Anguilla 1264, Montserrat 1664).
	$migration = array();
	$migration['database_version'] = '224';
	$migration['test'] = "SELECT CASE WHEN EXISTS(SELECT 1 FROM cco_country_codes WHERE cco_code < 1) THEN 0 ELSE 1 END as count";
	$migration['migration_sql'] = "UPDATE cco_country_codes SET cco_code = 1345 WHERE cco_iso_code_2 = 'KY' AND cco_code = -344";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// Every site was installed with Integral Zen's account emails (B167). Each
	// template still holding that exact text takes the neutral default from
	// email_templates/; an edited one, and Integral Zen's own site, are left
	// alone (spec email_template_defaults).
	$migration = array();
	$migration['database_version'] = '225';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'email_templates_neutral_defaults.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Every site named getjoinery's Terms of Use and Privacy Policy as its own,
	// so its members accepted getjoinery's terms at sign-in. Where the setting
	// still holds that default it is cleared; a site's own pages, and
	// getjoinery's own site, are left alone (spec easy_signup_completion Q9).
	$migration = array();
	$migration['database_version'] = '226';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'terms_urls_not_getjoinery.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// cme_calendar_emails.cme_usr_user_id becomes a database foreign key; a
	// calendar email recorded for a user deleted in the same moment would block
	// it, so those rows go first (the FOREIGN KEYS step runs after migrations).
	$migration = array();
	$migration['database_version'] = '227';
	$migration['test'] = NULL;
	$migration['migration_sql'] = "DELETE FROM cme_calendar_emails c WHERE NOT EXISTS (SELECT 1 FROM usr_users u WHERE u.usr_user_id = c.cme_usr_user_id)";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// Visitor statistics keep no IP address: nothing read it, and the access log
	// and sign-in records hold the addresses an investigation needs. The column
	// leaves the data class; the addresses already stored are cleared here, since
	// an ordinary update_database run keeps an undeclared column. Skipped where
	// the column is already gone.
	$migration = array();
	$migration['database_version'] = '228';
	$migration['test'] = "SELECT CASE WHEN EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'vse_visitor_events' AND column_name = 'vse_ip') THEN 0 ELSE 1 END AS count";
	$migration['migration_sql'] = "UPDATE vse_visitor_events SET vse_ip = NULL WHERE vse_ip IS NOT NULL";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// The agent runs on every machine, and agent_enabled is no longer declared:
	// nothing in this release reads it. An agent binary from before this
	// release still does, every few seconds, and stops itself when the row reads
	// off or is missing. So the row is left in place and set on, and kept until
	// no agent older than 1.106.0 remains. Skipped where it is already on or
	// was never seeded.
	$migration = array();
	$migration['database_version'] = '229';
	$migration['test'] = "SELECT CASE WHEN EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'agent_enabled' AND stg_value IS DISTINCT FROM '1') THEN 0 ELSE 1 END AS count";
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = '1', stg_update_time = NOW() WHERE stg_name = 'agent_enabled' AND stg_value IS DISTINCT FROM '1'";
	$migration['migration_file'] = NULL;
	$migrations[] = $migration;

	// The agent_enabled row goes, one release after 229 set it on: every agent
	// is 1.106.0 or newer by then, and a failed upgrade rolls back only as far
	// as a release that does not read it. The file keeps the row on a machine
	// whose installed agent is still older, since that agent stops without it.
	$migration = array();
	$migration['database_version'] = '230';
	$migration['test'] = "SELECT CASE WHEN EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'agent_enabled') THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = 'remove_agent_enabled_setting.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// A site that has published releases has upgrade_server_active on. An
	// active Server Manager no longer makes a site an upgrade server by itself:
	// one that has never published is a management node for its own sites, and
	// its Upgrades and Staged Rollout menus follow the setting.
	$migration = array();
	$migration['database_version'] = '231';
	$migration['test'] = "SELECT CASE WHEN EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'upgrade_server_active' AND stg_value = '1') OR NOT EXISTS (SELECT 1 FROM upg_upgrades) THEN 1 ELSE 0 END AS count";
	$migration['migration_file'] = 'upgrade_server_active_from_published.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Backups are always written to the site's own backups/ folder. The host
	// agent reads and deletes there as root, so the folder is not a setting
	// the web tier could point elsewhere, and the row has nothing left to read it.
	$migration = array();
	$migration['database_version'] = '232';
	$migration['test'] = "SELECT CASE WHEN EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'backup_output_dir') THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "DELETE FROM stg_settings WHERE stg_name = 'backup_output_dir';";
	$migrations[] = $migration;

	// Direct messages (a message to one member, a group or an event's people)
	// have their own history, which the group, event and user pages read. Past
	// ones were campaign Email rows; each is copied once (dmg_eml_email_id).
	$migration = array();
	$migration['database_version'] = '233';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'copy_direct_messages_to_history.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// The strict script policy (csp_strict_scripts) goes out in report mode on
	// every site: nothing more is blocked, and the browser reports what the
	// strict policy would refuse. A site still at the old factory default, off,
	// moves to report; one set to report or enforce is left as it is.
	$migration = array();
	$migration['database_version'] = '234';
	$migration['test'] = "SELECT CASE WHEN EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'csp_strict_scripts' AND stg_value = 'off') THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = 'report', stg_update_time = now() WHERE stg_name = 'csp_strict_scripts' AND stg_value = 'off';";
	$migrations[] = $migration;

	// node_dir is gone. Its one reader was galactictribune's point explorer,
	// which was switched off and has been removed with the views that ran its
	// Node scripts. Dropping the declaration alone would leave the row behind,
	// and an undeclared row fails the every-row-is-declared check
	// (docs/settings.md). Idempotent: a second run deletes nothing.
	$migration = array();
	$migration['database_version'] = '235';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "DELETE FROM stg_settings WHERE stg_name = 'node_dir';";
	$migrations[] = $migration;

	// The strict script policy (csp_strict_scripts) enforces on every site. A
	// site in report mode moves to enforce; one an operator set to off is left
	// as it is. Report mode ran fleet-wide from migration 234 with no refusal
	// from the platform's own pages.
	$migration = array();
	$migration['database_version'] = '236';
	$migration['test'] = "SELECT CASE WHEN EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'csp_strict_scripts' AND stg_value = 'report') THEN 0 ELSE 1 END AS count";
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = 'enforce', stg_update_time = now() WHERE stg_name = 'csp_strict_scripts' AND stg_value = 'report';";
	$migrations[] = $migration;

	// Drive Versions Kept (drive_versioning_depth) defaults to 50. The tier
	// form fills each feature with its declared default, which was 0, so a
	// stored 0 is the old default saved unchanged, not a choice: it moves to 50.
	// No test, so it runs once on every site and is recorded: a 0 an admin
	// types later is a choice, and this never runs again to overwrite it.
	$migration = array();
	$migration['database_version'] = '237';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE sbt_subscription_tiers SET sbt_features = jsonb_set(sbt_features, '{drive_versioning_depth}', '50') WHERE sbt_features->>'drive_versioning_depth' = '0';";
	$migrations[] = $migration;

	// Starter sites run at 448m, seven to a host (hosting_paid_launch B3): the
	// old default setting row and starter hosts still at eight places move.
	// Plugin table guarded in the file. Idempotent.
	$migration = array();
	$migration['database_version'] = '238';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'starter_seven_places.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Subscription emails link a page that exists (hosting_after_purchase B2):
	// the payment-failed email to Billing, where the card is updated, the rest
	// to Subscriptions. Only the exact old address is replaced, so an edited
	// template keeps its edits. Idempotent.
	$migration = array();
	$migration['database_version'] = '239';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE emt_email_templates SET emt_body = replace(emt_body, '*web_dir*/change-tier', CASE WHEN emt_name = 'subscription_payment_failed' THEN '*web_dir*/profile/billing' ELSE '*web_dir*/profile/subscriptions' END), emt_update_time = now() WHERE emt_name LIKE 'subscription\\_%' AND emt_body LIKE '%*web_dir*/change-tier%';";
	$migrations[] = $migration;

	// The page shown after an email address is confirmed was seeded with another
	// site's words ("Check out upcoming retreats and events. We have retreats
	// happening all around the world..."), on every install. It says what
	// happened and offers the way on. The words live in the page's content
	// block (pac_config html). Only a block still holding the seeded sentence
	// is replaced, so an edited page keeps its edits. Idempotent.
	$migration = array();
	$migration['database_version'] = '240';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE pac_page_contents SET pac_config = jsonb_set(pac_config::jsonb, '{html}', to_jsonb('<h2>Your email address is confirmed.</h2><p>Thank you. You can sign in now and carry on where you left off.</p><p><a href=\"/login\">Sign in</a></p>'::text)) WHERE pac_config::text LIKE '%retreats happening all around the world%';";
	$migrations[] = $migration;

	// A sandboxed plugin is a folder of manifest.json and src/. One installed
	// in any earlier shape is no longer recognised, so it is uninstalled here
	// while its row still says what it owned (specs/wasm_plugins_removal.md
	// WP3). A site with none does nothing. Idempotent.
	$migration = array();
	$migration['database_version'] = '241';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'sandboxed_plugins_old_shape_removed.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Every installed plugin gets an install id and a ledger of what it holds,
	// and what it kept before ids existed carries the id (spec
	// plugin_install_identity, design 4). Idempotent.
	$migration = array();
	$migration['database_version'] = '242';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'plugin_install_ids.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// A removed passphrase's wrapping of a browser-held vault keeps its row and
	// loses its blob: the vault's secret under a phrase can be guessed against
	// a copy of the database for as long as the blob exists
	// (VaultClientCustody::replaceRootPassphrase scrubs from here on; this
	// reaches the ones retired before it did). Idempotent.
	$migration = array();
	$migration['database_version'] = '243';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE uew_user_encryption_wrappings SET uew_wrapped_secret_key = 'scrubbed' WHERE uew_unlocker_type = 'passphrase' AND uew_delete_time IS NOT NULL AND uew_wrapped_secret_key <> 'scrubbed' AND uew_uev_user_encryption_vault_id IN (SELECT uev_user_encryption_vault_id FROM uev_user_encryption_vaults WHERE uev_custody = 'client')";
	$migrations[] = $migration;

	// The Admin Utilities entry leaves the menu; the page stays at
	// /admin/admin_utilities. The core menu seed never removes a row, so this
	// takes the entry out once. Idempotent.
	$migration = array();
	$migration['database_version'] = '244';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "DELETE FROM amu_admin_menus WHERE amu_slug = 'core-admin-utilities'";
	$migrations[] = $migration;

	// SEO Pages leaves the 9-dots menu for the Pages section of the sidebar
	// (slug seo-pages, which the core menu seed adds after migrations run). The
	// seed never removes a row, so this takes the old entry out once. Idempotent.
	$migration = array();
	$migration['database_version'] = '245';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "DELETE FROM amu_admin_menus WHERE amu_slug = 'core-admin-seo-pages'";
	$migrations[] = $migration;

	// Report a problem leaves the sidebar for the admin header's Help menu
	// (PublicPageBase::render_help_menu). The seed never removes a row, so this
	// takes the entry out once. Idempotent.
	$migration = array();
	$migration['database_version'] = '246';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "DELETE FROM amu_admin_menus WHERE amu_slug = 'report-problem' AND amu_location = 'admin_sidebar'";
	$migrations[] = $migration;

	// A removed passphrase wrapping of any vault keeps its row and loses its
	// blob (UserEncryptionWrapping::soft_delete() scrubs from here on; this
	// reaches the server-held vaults' rows retired before it did, which 243
	// left). Idempotent.
	$migration = array();
	$migration['database_version'] = '247';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE uew_user_encryption_wrappings SET uew_wrapped_secret_key = 'scrubbed' WHERE uew_unlocker_type = 'passphrase' AND uew_delete_time IS NOT NULL AND uew_wrapped_secret_key NOT IN ('', 'scrubbed')";
	$migrations[] = $migration;

	// The member file types list (allowed_upload_extensions) is what a member
	// may attach to a message, a forum post or a board card. A site still on
	// the factory list gains the everyday types those tools carried before
	// (text, zip, slides, phone photos and video); a list an operator edited
	// is left as they set it. Idempotent.
	$migration = array();
	$migration['database_version'] = '248';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = 'gif,jpeg,jpg,png,avif,webp,heic,pdf,txt,csv,xls,xlsx,doc,docx,ppt,pptx,odt,ods,zip,mp3,m4a,wav,mp4,mov' WHERE stg_name = 'allowed_upload_extensions' AND stg_value = 'gif,jpeg,jpg,png,avif,webp,pdf,xls,doc,xlsx,docx,mp3,mp4,m4a'";
	$migrations[] = $migration;

	// The outbox (specs/email_outbox.md): finished rows keep no body, rows
	// left Locked from before (no lock time) and the dead status 7 end at
	// Permanent failure, status 1 is withdrawn; the debug email log's table,
	// setting and menu row go. Idempotent.
	$migration = array();
	$migration['database_version'] = '249';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'email_outbox_existing_rows.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Every passkey records the domain it was made for (pkc_rp_id), so one
	// left behind by a domain move stops counting. Rows from before the column
	// are stamped with the site's current domain. Idempotent.
	$migration = array();
	$migration['database_version'] = '250';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'backfill_passkey_rp_id.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;

	// Log access grew to cover the mailbox's hourly counts and filed delivery
	// reports (agent 1.141.0). A site whose owner turned log access on agreed
	// to the list before it, so its one-time notice shows again and names the
	// addition. Idempotent: it clears only an acknowledgement on a site with
	// log access on.
	$migration = array();
	$migration['database_version'] = '251';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = '' WHERE stg_name = 'agent_log_access_notice_seen' AND stg_value <> '' AND EXISTS (SELECT 1 FROM stg_settings s WHERE s.stg_name = 'agent_log_access' AND lower(trim(s.stg_value)) IN ('1', 'true', 'yes', 'on'))";
	$migrations[] = $migration;

	// The upgrade prompt finds the plans page itself (TierOfferRegistry), and
	// links it only while the page is shown. The store's activation used to
	// write '/pricing' here, which would keep linking it with the page off;
	// '/profile/change-tier' is an address that no longer answers, and the
	// plans page offers the same switch. Idempotent: an admin's own address
	// is left alone.
	$migration = array();
	$migration['database_version'] = '252';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE stg_settings SET stg_value = '' WHERE stg_name = 'tier_upgrade_url' AND trim(stg_value) IN ('/pricing', '/profile/change-tier')";
	$migrations[] = $migration;


	// Two blog settings nothing reads: the homepage override is
	// alternate_homepage, and comment spam control is use_captcha_comments.
	// The blog's live settings moved to the Joinery Blog plugin, which keeps
	// their stored values. Idempotent.
	$migration = array();
	$migration['database_version'] = '253';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "DELETE FROM stg_settings WHERE stg_name IN ('use_blog_as_homepage', 'anti_spam_answer_comments')";
	$migrations[] = $migration;

	// SEO Pages sits under System: the Pages menu belongs to the Joinery Pages
	// plugin and is gone on a site without it. Core menu rows are seeded
	// without overwriting, so the existing row is moved here. Idempotent: only
	// a row still under Pages moves.
	$migration = array();
	$migration['database_version'] = '254';
	$migration['test'] = NULL;
	$migration['migration_file'] = NULL;
	$migration['migration_sql'] = "UPDATE amu_admin_menus SET amu_parent_menu_id = (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'system' LIMIT 1), amu_order = 15 WHERE amu_slug = 'seo-pages' AND amu_parent_menu_id IN (SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = 'pages') AND EXISTS (SELECT 1 FROM amu_admin_menus WHERE amu_slug = 'system')";
	$migrations[] = $migration;

	// A plugin the address-moves step switched on before it installed a row
	// the sync had registered (joinery_blog) has no install id. The backfill
	// gives every installed plugin without one its id and ledger. Idempotent.
	$migration = array();
	$migration['database_version'] = '255';
	$migration['test'] = NULL;
	$migration['migration_file'] = 'plugin_install_ids_after_adopt.php';
	$migration['migration_sql'] = NULL;
	$migrations[] = $migration;
