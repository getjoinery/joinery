<?php
/**
 * Joinery AI plugin migrations.
 *
 * Tables and columns come from the data classes; settings come from
 * plugin.json. These are data changes only.
 *
 * @version 0.9.47 - aic_004 notes what the chats already there hold
 * @version 0.9.6 - aic_002 seeds the local model snapshot from the retired typed list
 * @version 0.24.10
 */
return [
	[
		/**
		 * Clear the model pins that were never decisions.
		 *
		 * rcp_model used to carry a column DEFAULT of 'claude-haiku-4-5', so
		 * every recipe created without an opinion was minted holding that name.
		 * Under the new design a non-empty rcp_model means one thing — an
		 * operator deliberately pinned this recipe to that model — and leaving
		 * column-default residue in place would make two dozen accidents read
		 * as deliberate pins to a paid vendor the moment an Anthropic key is
		 * set, permanently defeating "prefer local".
		 *
		 * Only the exact old default is cleared, and only where the recipe
		 * carries no other override. A recipe someone genuinely pinned to Haiku
		 * AND gave a floor to is left alone; and the seeder always wrote '' for
		 * shipped recipes, so nothing seeded is touched either way.
		 *
		 * aic_model needs no equivalent sweep: it never had a column default,
		 * so every value there is a real pick by a real person.
		 *
		 * Plugin tables sync AFTER the core migration list, so the requirement
		 * columns may not exist on the first pass. The guard DEFERS (stays
		 * pending, nothing recorded) rather than returning — a plain return
		 * would be recorded as applied and the migration would never complete.
		 * The next update_database pass runs it for real.
		 */
		'id' => 'rcp_001_clear_default_model_residue',
		'version' => '0.20.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();

			$has_tier = (int)$dblink->query(
				"SELECT COUNT(*) FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'rcp_recipes'
				   AND column_name = 'rcp_min_tier'")->fetchColumn();
			if (!$has_tier) {
				echo "rcp_min_tier not present yet - deferred to the next update_database pass.\n";
				return 'defer';
			}

			// The old column default would keep minting residue on every new
			// recipe, so it goes before anything is cleared.
			$dblink->exec("ALTER TABLE rcp_recipes ALTER COLUMN rcp_model DROP DEFAULT");

			$q = $dblink->query(
				"UPDATE rcp_recipes SET rcp_model = NULL
				 WHERE rcp_model = 'claude-haiku-4-5'
				   AND rcp_min_tier IS NULL
				   AND rcp_trust_floor IS NULL
				   AND rcp_min_context IS NULL
				   AND rcp_thinking_required IS NULL");
			echo "rcp_recipes: " . $q->rowCount() . " column-default model pin(s) cleared.\n";
		},
	],

	[
		/**
		 * Retire joinery_ai_llm_provider.
		 *
		 * It answered "which backend drives recipes?", and nothing asks that
		 * any more: every configured endpoint is available at once, and what a
		 * piece of work runs on is a consequence of what that work needs. Left
		 * in the table it would be an undeclared row nothing reads — the exact
		 * shape a misspelled setting takes, which is what makes a stale one
		 * hard to tell from a live one later.
		 */
		'id' => 'rcp_002_retire_llm_provider_setting',
		'version' => '0.20.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$q = $dblink->prepare("DELETE FROM stg_settings WHERE stg_name = ?");
			$q->execute(['joinery_ai_llm_provider']);
			echo "joinery_ai_llm_provider: " . $q->rowCount() . " row(s) removed.\n";
		},
	],

	[
		/**
		 * Retire joinery_ai_local_vision.
		 *
		 * It asked the operator to declare whether their local model accepts
		 * images. The host already knows: an endpoint declaring `probe: "ollama"`
		 * is asked via /api/show, which reports a capabilities array — so the
		 * answer is right the moment a vision model is swapped in, with nothing
		 * to remember and no publish. An operator-maintained fact table was the
		 * wrong shape for something the machine can be asked.
		 */
		'id' => 'rcp_003_retire_local_vision_setting',
		'version' => '0.20.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$q = $dblink->prepare("DELETE FROM stg_settings WHERE stg_name = ?");
			$q->execute(['joinery_ai_local_vision']);
			echo "joinery_ai_local_vision: " . $q->rowCount() . " row(s) removed.\n";
		},
	],

	[
		/**
		 * Retire joinery_ai_market_data_provider.
		 *
		 * A free-text box whose one working value was "finnhub": anything else
		 * broke the stock lookup. The tool builds its Finnhub client directly.
		 */
		'id' => 'rcp_004_retire_market_data_provider_setting',
		'version' => '0.26.42',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$q = $dblink->prepare("DELETE FROM stg_settings WHERE stg_name = ?");
			$q->execute(['joinery_ai_market_data_provider']);
			echo "joinery_ai_market_data_provider: " . $q->rowCount() . " row(s) removed.\n";
		},
	],

	[
		/**
		 * Chat protection is two levels, Standard and Private, plus the Local
		 * models only add-on under Private. A conversation stored at the
		 * retired third level ('fortress': sealed + pinned to a local model)
		 * becomes Private with aic_local_models_only on — the same seal and the
		 * same pin, under the new shape. The default-level setting follows:
		 * 'fortress' becomes 'private' with joinery_ai_default_chat_local_only on.
		 *
		 * Guards the table AND both columns: an installed-but-inactive plugin
		 * can keep a stale aic_conversations that never received the new
		 * column. Missing pieces DEFER (nothing recorded) so the migration runs
		 * for real on the pass that has them. Idempotent — a second run finds
		 * no 'fortress' rows and no 'fortress' setting.
		 */
		'id' => 'aic_001_fold_fortress_into_local_models_only',
		'version' => '0.24.10',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();

			$table = $dblink->query("SELECT to_regclass('public.aic_conversations')")->fetchColumn();
			if (!$table) {
				echo "aic_conversations not present - deferred to the next update_database pass.\n";
				return 'defer';
			}
			$cols = $dblink->query(
				"SELECT column_name FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'aic_conversations'
				   AND column_name IN ('aic_security_level', 'aic_local_models_only')")
				->fetchAll(PDO::FETCH_COLUMN);
			if (count($cols) < 2) {
				echo "aic_local_models_only not present yet - deferred to the next update_database pass.\n";
				return 'defer';
			}

			$q = $dblink->query(
				"UPDATE aic_conversations
				    SET aic_security_level = 'private', aic_local_models_only = true
				  WHERE aic_security_level = 'fortress'");
			echo "aic_conversations: " . $q->rowCount() . " conversation(s) moved to Private + Local models only.\n";

			$q = $dblink->prepare("SELECT stg_value FROM stg_settings WHERE stg_name = ?");
			$q->execute(['joinery_ai_default_chat_level']);
			if ((string)$q->fetchColumn() === 'fortress') {
				Setting::put('joinery_ai_default_chat_level', 'private');
				Setting::put('joinery_ai_default_chat_local_only', '1');
				echo "joinery_ai_default_chat_level: fortress -> private, joinery_ai_default_chat_local_only on.\n";
			} else {
				echo "joinery_ai_default_chat_level: no change.\n";
			}
		},
	],

	[
		/**
		 * Retire joinery_ai_local_model: the site now asks the server what it
		 * serves (AiLocalModels). Its last value seeds the first snapshot, so
		 * the local endpoint does not drop to zero models when the server is
		 * asleep at upgrade; the server's first answer replaces it. Then the
		 * row goes, as every retired setting does: an undeclared row is the
		 * shape a misspelling takes.
		 *
		 * Written against the rows rather than AiLocalModels so it runs on an
		 * installed-but-inactive plugin too. The offer model is the chat
		 * default when typed, else the first typed id; the first refresh
		 * recomputes it. Idempotent: a second run finds no typed row.
		 */
		'id' => 'aic_002_seed_local_models_from_typed_list',
		'version' => '0.9.6',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$get = function ($name) use ($dblink) {
				$q = $dblink->prepare("SELECT stg_value FROM stg_settings WHERE stg_name = ?");
				$q->execute([$name]);
				$v = $q->fetchColumn();
				return $v === false ? null : (string)$v;
			};
			$typed = $get('joinery_ai_local_model');
			if ($typed === null) {
				echo "joinery_ai_local_model: no row, nothing to seed.\n";
				return;
			}
			$base = rtrim(trim((string)$get('joinery_ai_local_base_url')), '/');
			$ids = array_values(array_unique(array_filter(array_map('trim', explode(',', $typed)))));
			if ($ids && $base !== '' && (string)$get('joinery_ai_local_models_seen') === '') {
				$models = array_map(function ($id) { return ['id' => $id]; }, $ids);
				Setting::put('joinery_ai_local_models_seen', json_encode(
					['base_url' => $base, 'source' => 'typed', 'models' => $models], JSON_UNESCAPED_SLASHES));
				$default = trim((string)$get('joinery_ai_default_model'));
				Setting::put('joinery_ai_local_offer_model', in_array($default, $ids, true) ? $default : $ids[0]);
				echo "joinery_ai_local_models_seen: seeded with " . count($ids) . " typed model(s).\n";
			}
			$q = $dblink->prepare("DELETE FROM stg_settings WHERE stg_name = ?");
			$q->execute(['joinery_ai_local_model']);
			echo "joinery_ai_local_model: " . $q->rowCount() . " row(s) removed.\n";
		},
	],
	[
		// What a chat may use is its own two switches, site data and web
		// search. The list of default tools is no longer declared, so nothing
		// reads its row.
		'id' => 'aic_003_drop_chat_default_tools',
		'version' => '0.9.27',
		'up' => function($dbconnector) {
			$stmt = $dbconnector->get_db_link()->prepare("DELETE FROM stg_settings WHERE stg_name = ?");
			foreach (array('joinery_ai_chat_default_tools') as $name) {
				$stmt->execute(array($name));
			}
		},
	],
	[
		// A chat asks before a web tool sends anything out once it holds both
		// content of this site and text somebody outside wrote (HeldContent). It
		// notes both as its turns read. This gives them to the chats that were
		// there before: a file or any tool but a web one counts as both, a web
		// tool as outside text. A sealed trace cannot be read here, so it counts
		// as both. No trace says which memories a turn was given, so a chat with
		// memory on counts as holding the site's.
		'id' => 'aic_004_what_existing_chats_hold',
		'version' => '0.9.47',
		'up' => function($dbconnector) {
			$web = "'\"name\": *\"(fetch_url|web_search|get_stock_data|search_joinery_docs|describe_models|describe_actions)\"'";
			$both = $dbconnector->get_db_link()->exec(
				"UPDATE aic_conversations SET aic_holds_site_content = true, aic_holds_outside_text = true
				 WHERE aic_data_access OR EXISTS (SELECT 1 FROM aim_conversation_messages m
					WHERE m.aim_aic_conversation_id = aic_conversation_id
					  AND (m.aim_tool_calls LIKE 'v1.%'
						OR regexp_replace(m.aim_tool_calls, $web, '', 'g') ~ '\"name\": *\"'
						OR EXISTS (SELECT 1 FROM aia_message_attachments a
							WHERE a.aia_aim_conversation_message_id = m.aim_conversation_message_id)))");
			$web_only = $dbconnector->get_db_link()->exec(
				"UPDATE aic_conversations SET aic_holds_outside_text = true
				 WHERE NOT aic_holds_outside_text AND EXISTS (SELECT 1 FROM aim_conversation_messages m
					WHERE m.aim_aic_conversation_id = aic_conversation_id
					  AND m.aim_tool_calls ~ '\"name\": *\"')");
			$memory = $dbconnector->get_db_link()->exec(
				"UPDATE aic_conversations SET aic_holds_site_content = true
				 WHERE aic_memory_access AND NOT aic_holds_site_content AND EXISTS (SELECT 1 FROM aim_conversation_messages m
					WHERE m.aim_aic_conversation_id = aic_conversation_id)");
			echo "aic_004: $both chat(s) hold both, $web_only read the web, $memory had memories.\n";
		},
	],
];
