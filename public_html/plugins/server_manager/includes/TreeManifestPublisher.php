<?php
/**
 * TreeManifestPublisher — the signed per-file manifest each shipped artifact
 * carries (specs/agent_on_node_architecture.md component G, §3.2).
 *
 * WHAT THIS IS FOR, in one sentence: the site tree is writable by the web user
 * while the agent runs as root, so before the agent executes a script from that
 * tree it has to know the script is the one the publisher shipped.
 *
 * That is the same discipline the agent's own self-update already applies to its
 * binary — verify against a key compiled into the agent, never a key or a
 * checksum fetched at the moment of use — generalised to every script a
 * primitive may invoke. Without it, a web-layer compromise becomes root the
 * first time a primitive runs a script.
 *
 * WHAT IT IS NOT: a tree attestation. This answers "may this file be exec'd as
 * root", not "is this tree untampered". A real node's tree legitimately holds
 * things no release manifest lists — marketplace-installed plugins, extensions
 * marked receives_upgrades:false and preserved on purpose, generated caches,
 * site-local config. §3.6's attestation needs a notion of legitimately-present-
 * but-unsigned content that this deliberately does not provide.
 *
 * ONE MANIFEST PER SHIPPED ARTIFACT, not one per release. Plugin archives ship
 * and upgrade independently of the core release, so a single manifest signed at
 * core-publish time would describe a tree a node can legitimately diverge from
 * — and a routine plugin update would silently stop that plugin's scripts
 * verifying, with nothing to say why. Each artifact carries its own.
 *
 * WHO MAY SIGN: only a site whose shipped agent bundle was built with its own
 * key. The agent verifies against the key compiled into its binary, and a site
 * that received its agent from upstream carries upstream's key in that binary
 * while holding its own key in config/. A manifest such a site signs is one its
 * own agent refuses, and one every node it serves refuses too. So a site that
 * cannot sign carries forward the manifest it received — for the archive it
 * republishes and for its own live tree, which it leaves alone. See authority().
 *
 * PATHS ARE RELATIVE TO THE SITE ROOT in every manifest, including a plugin's.
 * The scripts the agent most needs to verify span both trees
 * (maintenance_scripts/install_tools/*.sh and public_html/utils/*.php), so a
 * public_html-relative root could not name half of them, and one root across all
 * manifests means the agent resolves a path the same way whichever artifact owns
 * it.
 *
 * WHAT IS LEFT OUT is not decided here. The node-side verifier
 * (includes/PackageSignature.php) walks an unpacked archive and has to skip
 * exactly the paths this writer skipped, or every archive that carries a
 * config/ template fails its own check — so the rule lives in core, where the
 * verifier can read it on a node with this plugin inactive, and excluded()
 * here is that rule. vendor/ is excluded at the site root only: a plugin's
 * Composer tree ships with the plugin and is listed (specs/package_signing.md WP0).
 *
 * @version 1.10 - republish_packages(): every plugin and theme a republishing site passes on is staged in one
 *                 pass, each checked against the release's own statement, before the publish deletes or records
 *                 anything (specs/republish_checks_packages_first.md D3). The stage is a folder the caller
 *                 made for the pass; one that is not, or that already holds a kind folder, is refused
 * @version 1.9 - signsItsOwnTree(): inside the PHP fence, where no home folder can be seen, the box every
 *                release comes from answers as the one that builds the agent (buildsAgentHere())
 * @version 1.8 - maySign(): on the box that builds the agent, a bundle built with another key that trusts
 *                this site's key may be signed over (a key rotation's step 4); authority() and signsItsOwnTree()
 *                pass the bundle's baked release keys (release_key_rotation rehearsal B3)
 * @version 1.7 - write() takes $to_dir: the live tree's manifest is built from the release's build
 *                directory (the commit) and written into the live tree, so this site's own agent
 *                trusts what was released and not an uncommitted edit sitting beside it
 * @version 1.6 - archiveMembers(): an archive carries exactly what its manifest lists; build(), write()
 *                and publish_artifact() take $ships: on the publishing box only a file the
 *                repository knows, or one publish builds, is listed (ReleaseCommit::joineryFileShips())
 * @version 1.5 - restamp(): put new files (the release statement) into a signed manifest and sign it
 *                again, without walking the tree; render() is the one body format
 * @version 1.4 - signsItsOwnTree(): authority()'s answer without minting a key, for a reader
 * @version 1.3 - republish_artifact(): a site that republishes what it received stages each artifact from
 *                exactly the files its received manifest lists, each hash-checked as it is copied
 * @version 1.2 - the exclusion rule is PackageSignature's; vendor/ inside an
 *                artifact is listed, so a signed plugin cannot carry an unsigned
 *                Composer tree (specs/package_signing.md WP0, B3)
 * @version 1.1 - authority() decides whether this site may sign at all, and publish_artifact()
 *                carries the received manifest forward when it may not
 * @version 1.0
 */

class TreeManifestPublisher {

	/** The manifest and its detached signature, at the root of each artifact — the names the verifier reads. */
	const MANIFEST_NAME  = PackageSignature::MANIFEST_NAME;
	const SIGNATURE_NAME = PackageSignature::SIGNATURE_NAME;

	/**
	 * Whether this site may sign a tree manifest, and with what.
	 *
	 * The answer is the agent bundle's: the key that built the agent this site
	 * ships is the only key that agent, and every node that installs it, will
	 * verify against. A bundle built here records that key in its manifest; a
	 * bundle that predates the record was built here only if the agent source is
	 * on this box (a box without the source can only ever have received one).
	 *
	 * @return array{may_sign:bool, keys:?array, own_public_b64:string, bundle_key_b64:?string, reason:string}
	 */
	public static function authority($full_site_dir) {
		$keys = AgentDistPublisher::ensureKeys($full_site_dir . '/config');
		$bundle_key = AgentDistPublisher::bundleSigningKey($full_site_dir);
		$src = AgentDistPublisher::sourcePath();
		$builds_here = is_dir($src) && file_exists($src . '/main.go');
		$verdict = self::maySign($bundle_key, $keys['public_b64'], $builds_here, self::bundleTrusts($full_site_dir));
		return array(
			'may_sign'       => $verdict['may_sign'],
			'keys'           => $verdict['may_sign'] ? $keys : null,
			'own_public_b64' => $keys['public_b64'],
			'bundle_key_b64' => $bundle_key,
			'reason'         => $verdict['reason'],
		);
	}

	/**
	 * Does a publish from this site re-sign its own live tree? authority()'s
	 * answer for a reader that must not mint a signing key by asking: a site
	 * with no key yet reads its own public half as '', which only a site that
	 * builds the agent here can sign with (its first publish mints the key).
	 */
	public static function signsItsOwnTree($full_site_dir): bool {
		$public = @file_get_contents(rtrim($full_site_dir, '/') . '/config/agent_signing_key.pub');
		$src = AgentDistPublisher::sourcePath();
		$verdict = self::maySign(AgentDistPublisher::bundleSigningKey($full_site_dir),
			$public === false ? '' : trim($public),
			self::buildsAgentHere(is_dir($src) && file_exists($src . '/main.go'), PhpSandbox::fenced(), DeploymentHelper::isOriginNode()),
			self::bundleTrusts($full_site_dir));
		return $verdict['may_sign'];
	}

	/**
	 * Is the agent built on this box, as far as this process can tell? Where it
	 * sees the source, yes. A page inside the PHP fence sees no home folder,
	 * and the source is in one, so not seeing it there says nothing: the box
	 * every release comes from ($origin) builds the agent. Only a reader asks
	 * this way. authority(), which hands out the key, looks at the disk.
	 */
	public static function buildsAgentHere(bool $source_seen, bool $fenced, bool $origin): bool {
		return $source_seen || ($fenced && $origin);
	}

	/** The release keys the shipped agent bundle's binaries trust (baked in at their build), base64. */
	private static function bundleTrusts($full_site_dir): array {
		$manifest = AgentDistPublisher::readManifest(rtrim($full_site_dir, '/') . '/public_html/agent_dist');
		return is_array($manifest) ? AgentDistPublisher::bakedReleaseKeys($manifest) : array();
	}

	/**
	 * The rule behind authority(), pure so it can be asserted directly.
	 *
	 * $bundle_trusts is the release keys the shipped bundle's binaries were
	 * built to trust. On the box that builds the agent, a bundle built with
	 * another key that already trusts this site's is a key rotation's: the
	 * release before switched keys introduced this one (specs/
	 * release_key_rotation.md R5 step 4), and this publish rebuilds the agent
	 * under it. A bundle that does not trust it was received from elsewhere.
	 */
	public static function maySign($bundle_key_b64, $own_public_b64, $builds_here, array $bundle_trusts = array()) {
		if ($bundle_key_b64 !== null && $bundle_key_b64 !== '') {
			if ($bundle_key_b64 === $own_public_b64) {
				return array('may_sign' => true,
					'reason' => 'Tree manifests: signing with this site\'s key, which built the agent bundle it ships');
			}
			if ($builds_here && $own_public_b64 !== '' && in_array($own_public_b64, $bundle_trusts, true)) {
				return array('may_sign' => true,
					'reason' => 'Tree manifests: signing with this site\'s key, which the agent bundle it ships trusts '
						. '(it was built with the key before it; this publish builds the agent again under this one)');
			}
			return array('may_sign' => false,
				'reason' => 'Tree manifests: this site cannot sign - the agent bundle it ships was built with '
					. 'another site\'s key, so it carries forward the manifests it received');
		}
		if ($builds_here) {
			return array('may_sign' => true,
				'reason' => 'Tree manifests: signing with this site\'s key - the agent source is on this box, so the bundle was built here');
		}
		return array('may_sign' => false,
			'reason' => 'Tree manifests: this site cannot sign - it did not build the agent bundle it ships, '
				. 'so it carries forward the manifests it received');
	}

	/**
	 * Put the right manifest into an artifact: signed here when this site may
	 * sign, otherwise the one received from upstream, carried forward.
	 *
	 * @param string $artifact_dir  The tree that ships (staged core, or a live plugin/theme dir)
	 * @param string $site_root     Root the recorded paths are relative to
	 * @param array  $authority     From authority()
	 * @param string|null $received_dir Where the received manifest lives when it is not
	 *                              $artifact_dir itself (the site root, for the staged core)
	 * @param callable|null $ships  fn(string $rel): bool, which files may be listed (see build())
	 * @return array ['files' => int, 'manifest' => path, 'carried' => bool]
	 */
	public static function publish_artifact($artifact_dir, $site_root, array $authority, $received_dir = null, $ships = null) {
		if ($authority['may_sign']) {
			$r = self::write($artifact_dir, $site_root, $authority['keys'], $ships);
			$r['carried'] = false;
			return $r;
		}
		return self::carry($received_dir ?: $artifact_dir, $artifact_dir, $authority);
	}

	/**
	 * Stage an artifact a republishing site serves: exactly the files its
	 * received manifest lists, copied from this site's tree and each checked
	 * against the listed hash, with the manifest carried alongside.
	 *
	 * A site that republishes what it received serves that release, not its own
	 * tree. Its tree holds more (files an old release left behind, a stray
	 * local file) and some of what it holds may differ (an install SQL built
	 * from its own database). Walking the tree shipped both, under a manifest
	 * that describes neither. The listing is the release; a file it names that
	 * is missing here, or whose bytes differ, refuses the publish and names it.
	 *
	 * @param string $manifest_dir Where the received manifest lives (the site root, or the live plugin/theme dir)
	 * @param string $site_root    What the listed paths are relative to
	 * @param string $to_dir       The staged artifact: the manifest goes at its top, the files beneath it
	 * @param string $prefix       The listed-path prefix $to_dir stands for: '' for the core,
	 *                             'public_html/plugins/{name}' for a plugin
	 * @param array  $authority    From authority()
	 * @return array ['files' => int, 'manifest' => path, 'carried' => true]
	 * @throws Exception naming the file, when the listing cannot be served byte for byte
	 */
	public static function republish_artifact($manifest_dir, $site_root, $to_dir, $prefix, array $authority) {
		$site_root = rtrim($site_root, '/');
		$to_dir    = rtrim($to_dir, '/');
		$prefix    = trim((string)$prefix, '/');
		if (!is_dir($to_dir) && !mkdir($to_dir, 0755, true)) {
			throw new Exception('could not create ' . $to_dir);
		}

		// The same checks a carried manifest always gets, and the listing is
		// then read from the copy that ships.
		$carried = self::carry($manifest_dir, $to_dir, $authority);
		// parse() refuses an absolute path and a ".." segment.
		$listed = PackageSignature::parse((string)file_get_contents($carried['manifest']));
		if ($listed === null) {
			throw new Exception('the received manifest in ' . rtrim($manifest_dir, '/') . ' has a line that is not a listing the publisher writes');
		}
		if ($listed === array()) {
			throw new Exception('the received manifest in ' . rtrim($manifest_dir, '/') . ' lists nothing');
		}

		$lead = $prefix === '' ? '' : $prefix . '/';
		foreach ($listed as $rel => $hash) {
			if (in_array('', explode('/', $rel), true) || in_array('.', explode('/', $rel), true)) {
				throw new Exception('the received manifest lists ' . $rel . ', which is not a plain path');
			}
			if ($lead !== '' && strpos($rel, $lead) !== 0) {
				throw new Exception('the received manifest lists ' . $rel . ', which is outside ' . $prefix);
			}
			$source = $site_root . '/' . $rel;
			if (is_link($source) || !is_file($source)) {
				throw new Exception($rel . ' is listed in the received manifest but is not a file on this site');
			}
			$dest = $to_dir . '/' . substr($rel, strlen($lead));
			$dest_dir = dirname($dest);
			if (!is_dir($dest_dir) && !mkdir($dest_dir, 0755, true)) {
				throw new Exception('could not create ' . $dest_dir);
			}
			if (!copy($source, $dest)) {
				throw new Exception('could not copy ' . $rel);
			}
			// Checked on the copy, which is what ships.
			$got = hash_file('sha256', $dest);
			if ($got === false || !hash_equals($hash, $got)) {
				throw new Exception('the bytes of ' . $rel . ' on this site are not the bytes the received manifest lists');
			}
			// Modes as the tree has them, so an executable script stays one.
			@chmod($dest, fileperms($source) & 0777);
		}
		return array('files' => count($listed), 'manifest' => $carried['manifest'], 'carried' => true);
	}

	/**
	 * Stage every plugin and theme a republishing site passes on, in one pass,
	 * before the publish deletes or records anything
	 * (specs/republish_checks_packages_first.md D3).
	 *
	 * The publish used to stage each package inside the loop that archives it,
	 * after it had saved the release row and deleted the archives of the
	 * release before. One package that could not be staged (a local fork, the
	 * site's own upload) then left the site serving no package at all. Staged
	 * here, all of them, a refusal costs nothing, and it names every package
	 * and not only the first. The loops tar these same stages, so what was
	 * checked is what ships.
	 *
	 * WHICH PACKAGES is the release's own word where it has one. $named is the
	 * statement's list (ReleaseProvenance::read()'s `packages`):
	 *   - a named package is staged from its received manifest, and its
	 *     manifest must be the one the statement records: republish_artifact()
	 *     checks a package against its own manifest only, so the copy an
	 *     earlier release left here would pass it;
	 *   - a named package that is not on this site is refused where the site
	 *     has published before ($holds_every_package: its upgrade then takes
	 *     every package its source publishes), and listed as missing where it
	 *     has not: a new site was never offered the packages limited to other
	 *     sites, and refusing would keep it from ever publishing;
	 *   - a package on disk the statement does not name is the site's own, and
	 *     is left out.
	 * With no statement ($named null) every package on disk that does not say
	 * included_in_publish: false or deprecated is staged, and one that cannot
	 * be is refused. Nothing is left out then: with no list, a folder holding
	 * no signed manifest may be a damaged package of the release, and leaving
	 * it out would make every site below keep its old copy without a word.
	 *
	 * Writes only under $stage_root. Each package gets a directory of its own,
	 * $stage_root/{kind}/{name}, holding {name}/...: the archive step removes a
	 * package's stage as soon as it is tarred.
	 *
	 * $stage_root is a folder the caller has just made for this pass, which no
	 * other account can write to. The pass makes {kind} under it itself and
	 * throws where the root is not such a folder or already holds one: it
	 * runs as root, and a folder or link left under a name it is about to
	 * write would take the release's files somewhere else.
	 *
	 * @param string     $site_root
	 * @param array|null $named               kind => [name => manifest hash], or null
	 * @param string     $stage_root          an existing, empty directory of this call's own
	 * @param array      $authority           from authority()
	 * @param bool       $holds_every_package DeploymentHelper::servesReleases()
	 * @param string     $release             the version being passed on, for a refusal's words
	 * @return array{staged:array{theme:array<string,string>,plugin:array<string,string>},
	 *               left_out:array{theme:string[],plugin:string[]},
	 *               missing:array{theme:string[],plugin:string[]}, refusals:string[]}
	 * @throws Exception when $stage_root is not a folder made for this pass
	 */
	public static function republish_packages($site_root, ?array $named, $stage_root, array $authority, $holds_every_package = true, $release = '') {
		$site_root  = rtrim($site_root, '/');
		$stage_root = rtrim($stage_root, '/');
		$out = array(
			'staged'   => array('theme' => array(), 'plugin' => array()),
			'left_out' => array('theme' => array(), 'plugin' => array()),
			'missing'  => array('theme' => array(), 'plugin' => array()),
			'refusals' => array(),
		);
		if (is_link($stage_root) || !is_dir($stage_root)) {
			throw new Exception('the folder to stage the packages in is not a folder made for this pass (' . $stage_root . ')');
		}
		foreach (array('theme', 'plugin') as $kind) {
			$kind_dir = $stage_root . '/' . $kind;
			if (is_link($kind_dir) || file_exists($kind_dir) || !mkdir($kind_dir, 0700)) {
				throw new Exception('the folder to stage the packages in already holds "' . $kind . '", or it could not be made there (' . $stage_root . ')');
			}
		}
		foreach (array('theme', 'plugin') as $kind) {
			$rel_dir  = PackageSignature::TREE_PACKAGE_DIRS[$kind];
			$manifest = $kind . '.json';
			$on_disk = array();
			foreach (glob($site_root . '/' . $rel_dir . '/*/' . $manifest) ?: array() as $manifest_path) {
				$on_disk[] = basename(dirname($manifest_path));
			}
			$recorded = null;
			if ($named !== null) {
				$recorded = is_array($named[$kind] ?? null) ? $named[$kind] : array();
				$to_stage = array_map('strval', array_keys($recorded));
				$out['left_out'][$kind] = array_values(array_diff($on_disk, $to_stage));
			} else {
				$to_stage = array();
				foreach ($on_disk as $name) {
					$data = json_decode((string)@file_get_contents($site_root . '/' . $rel_dir . '/' . $name . '/' . $manifest), true);
					if (is_array($data) && (($data['included_in_publish'] ?? true) === false || !empty($data['deprecated']))) {
						continue;
					}
					$to_stage[] = $name;
				}
			}
			sort($to_stage);

			foreach ($to_stage as $name) {
				// A name from the statement becomes a path below: only a plain
				// package name does (AbstractExtensionManager::validateName()).
				if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', $name)) {
					$out['refusals'][] = "{$kind} " . json_encode($name) . ': the release names it, and that is not a package name.';
					continue;
				}
				$dir = $site_root . '/' . $rel_dir . '/' . $name;
				if (is_link($dir)) {
					$out['refusals'][] = "{$kind} {$name}: its folder on this site is a link, not a folder.";
					continue;
				}
				if (!is_dir($dir)) {
					if ($holds_every_package) {
						$out['refusals'][] = "{$kind} {$name}: the release holds it and it is not on this site.";
					} else {
						$out['missing'][$kind][] = $name;
					}
					continue;
				}
				$stage = $stage_root . '/' . $kind . '/' . $name;
				$why = '';
				try {
					$staged = self::republish_artifact($dir, $site_root, $stage . '/' . $name, $rel_dir . '/' . $name, $authority);
					if (!is_file($stage . '/' . $name . '/' . $manifest)) {
						$why = "its received manifest does not list its {$manifest}";
					} elseif ($recorded !== null && !hash_equals((string)$recorded[$name],
							PackageSignature::statementSubject((string)file_get_contents($staged['manifest'])))) {
						$why = 'this is not the copy release ' . ($release !== '' ? $release . ' ' : '') . 'holds';
					}
				} catch (Exception $e) {
					$why = $e->getMessage();
				}
				if ($why === '') {
					$out['staged'][$kind][$name] = $stage;
					continue;
				}
				if (is_dir($stage)) {
					PathHelper::deleteTree($stage);
				}
				$line = "{$kind} {$name}: {$why}.";
				$live = json_decode((string)@file_get_contents($dir . '/' . $manifest), true);
				if ($recorded === null && !is_file($dir . '/' . self::MANIFEST_NAME)) {
					// No statement says whose it is. The site's own package has
					// a way out that an upgrade is not.
					$line .= " If it is this site's own {$kind}, say \"included_in_publish\": false in its {$manifest} and it is left out.";
				} elseif (is_array($live) && ($live['receives_upgrades'] ?? null) === false) {
					$line .= ' It is a local fork on this site: turn Updates from Joinery on for it on the '
						. ($kind === 'theme' ? 'Themes' : 'Plugins') . ' page, then upgrade this site again.';
				}
				$out['refusals'][] = $line;
			}
		}
		return $out;
	}

	/**
	 * Carry a received manifest forward into $to_dir, checking first that it is
	 * one the shipped agent will accept. Two refusals, both loud: no received
	 * manifest to carry (nothing arrived here), and a manifest this site signed
	 * itself in the past — the exact state that stops every script primitive on
	 * this site, which must not be republished onto anyone else.
	 */
	public static function carry($from_dir, $to_dir, array $authority) {
		$from_dir = rtrim($from_dir, '/');
		$to_dir   = rtrim($to_dir, '/');
		$manifest_path  = $from_dir . '/' . self::MANIFEST_NAME;
		$signature_path = $from_dir . '/' . self::SIGNATURE_NAME;
		if (!is_file($manifest_path) || !is_file($signature_path)) {
			throw new Exception('this site cannot sign a tree manifest (' . $authority['reason'] . ') and '
				. $from_dir . ' holds no received manifest to carry forward');
		}
		$body = file_get_contents($manifest_path);
		$signature = base64_decode(trim((string)file_get_contents($signature_path)), true);
		if ($body === false || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
			throw new Exception('the received manifest in ' . $from_dir . ' is unreadable');
		}

		$own = base64_decode((string)$authority['own_public_b64'], true);
		if ($own !== false && strlen($own) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
			&& sodium_crypto_sign_verify_detached($signature, $body, $own)) {
			throw new Exception('the manifest in ' . $from_dir . ' was signed with this site\'s own key, which the '
				. 'agent this site ships does not trust. Upgrade from upstream to restore the received manifest, '
				. 'then publish again');
		}
		$bundle = !empty($authority['bundle_key_b64']) ? base64_decode($authority['bundle_key_b64'], true) : false;
		if ($bundle !== false && strlen($bundle) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
			&& !sodium_crypto_sign_verify_detached($signature, $body, $bundle)) {
			throw new Exception('the manifest in ' . $from_dir . ' does not verify against the key in the agent '
				. 'this site ships');
		}

		if ($from_dir !== $to_dir) {
			if (!copy($manifest_path, $to_dir . '/' . self::MANIFEST_NAME)
				|| !copy($signature_path, $to_dir . '/' . self::SIGNATURE_NAME)) {
				throw new Exception('could not carry the received manifest into ' . $to_dir);
			}
		}
		return array('files' => substr_count($body, "\n") - 2, 'manifest' => $to_dir . '/' . self::MANIFEST_NAME, 'carried' => true);
	}

	/**
	 * Write a signed manifest covering $dir into $dir, or into $to_dir.
	 *
	 * @param string $dir        Directory to walk (the artifact's own tree)
	 * @param string $site_root  Root the recorded paths are relative to
	 * @param array  $keys       ['secret' => ..., 'public' => ...] from AgentDistPublisher::ensureKeys()
	 * @param callable|null $ships fn(string $rel): bool, which files may be listed (see build())
	 * @param string|null $to_dir Where the manifest goes when not into $dir: the live tree, whose
	 *                           manifest describes the release built beside it
	 * @return array ['files' => int, 'manifest' => path]
	 * @throws Exception when the manifest cannot be written or does not verify
	 */
	public static function write($dir, $site_root, array $keys, $ships = null, $to_dir = null) {
		$body = self::build($dir, $site_root, $ships);

		$manifest_path  = rtrim($to_dir ?: $dir, '/') . '/' . self::MANIFEST_NAME;
		$signature_path = rtrim($to_dir ?: $dir, '/') . '/' . self::SIGNATURE_NAME;

		$signature = sodium_crypto_sign_detached($body, $keys['secret']);

		// Verify what we just signed, with the public half, before it ships.
		// A signature nobody checked at build time is a signature discovered to
		// be wrong by a fleet of agents refusing to run anything.
		if (!sodium_crypto_sign_verify_detached($signature, $body, $keys['public'])) {
			throw new Exception('the tree manifest signature does not verify against its own public key');
		}

		if (file_put_contents($manifest_path, $body) === false) {
			throw new Exception('could not write ' . $manifest_path);
		}
		if (file_put_contents($signature_path, base64_encode($signature) . "\n") === false) {
			throw new Exception('could not write ' . $signature_path);
		}

		return array('files' => substr_count($body, "\n"), 'manifest' => $manifest_path);
	}

	/**
	 * The manifest body: "<sha256>  <site-root-relative path>" lines, sorted.
	 *
	 * The format is fixed by the agent's parser (primitives/manifest.go) — two
	 * fields, a 64-character lowercase hex hash first. Sorted so the same tree
	 * always produces byte-identical output, which is what lets a publish that
	 * changed nothing leave the artifact alone.
	 *
	 * $ships, when given, is asked about every file left after the exclusion
	 * rule, by site-root-relative path, and a file it refuses is not listed.
	 * The publisher passes ReleaseCommit::joineryFileShips(): a file git
	 * ignores is not in the release, and the archive carries exactly what its
	 * manifest lists, so it does not ship either. Null lists every file, which
	 * is right for a live tree the agent checks in place.
	 *
	 * @param callable|null $ships fn(string $rel): bool
	 */
	public static function build($dir, $site_root, $ships = null) {
		$site_root = rtrim($site_root, '/');
		$entries = array();

		// Excluded directories are pruned BEFORE descent, not filtered after:
		// the live site root contains directories the publishing user cannot
		// read (root-owned backup chains), and an iterator that descends first
		// throws on them — filtering the entries afterwards never runs. Pruning
		// also keeps the walk from hashing its way through gigabytes of
		// excluded backup and upload content.
		$inner = new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
			function ($file) use ($site_root) {
				$rel = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($site_root))), '/');
				if (self::excluded($rel)) {
					return false;
				}
				// Unreadable entries are pruned rather than fatal: on the live
				// tree a root-owned stray must not abort a publish, and a file
				// absent from the manifest is honestly UNAVAILABLE to the
				// agent, never silently trusted.
				return $file->isReadable();
			}
		);
		$rii = new RecursiveIteratorIterator($inner, RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD);
		foreach ($rii as $file) {
			if ($file->isDir()) continue;

			$abs = $file->getPathname();
			$rel = ltrim(str_replace('\\', '/', substr($abs, strlen($site_root))), '/');
			if (self::excluded($rel)) continue;
			if ($ships !== null && !$ships($rel)) continue;

			$hash = hash_file('sha256', $abs);
			if ($hash === false) {
				throw new Exception('could not hash ' . $rel);
			}
			$entries[$rel] = $hash;
		}

		return self::render($entries);
	}

	/**
	 * The member list for one archive, from the manifest at its top: every
	 * listed file, the manifest and its signature, each parent directory, and
	 * for the core the config template (outside every manifest) and the empty
	 * theme/ and plugins/ directories a core install expects. Paths relative
	 * to $base, sorted. Null when the manifest cannot be read.
	 *
	 * @param string $base   the directory tar runs in
	 * @param string $member '.' for the core, else the plugin or theme name
	 * @param string $root   the site-root-relative path $member stands for: '' for the core
	 */
	public static function archiveMembers($base, $member, $root) {
		$top = rtrim($base, '/') . '/' . $member;
		$listed = PackageSignature::parse((string)@file_get_contents($top . '/' . PackageSignature::MANIFEST_NAME));
		if ($listed === null || $listed === array()) {
			return null;
		}
		$prefix = $root === '' ? '' : $root . '/';
		$files = array(PackageSignature::MANIFEST_NAME, PackageSignature::SIGNATURE_NAME);
		foreach (array_keys($listed) as $path) {
			if ($prefix !== '' && strpos($path, $prefix) !== 0) {
				return null;
			}
			$files[] = substr($path, strlen($prefix));
		}
		$dirs = array();
		if ($member === '.') {
			if (is_file($top . '/config/default_Globalvars_site.php')) {
				$files[] = 'config/default_Globalvars_site.php';
			}
			$dirs['public_html/theme'] = true;
			$dirs['public_html/plugins'] = true;
		}
		foreach ($files as $file) {
			for ($d = dirname($file); $d !== '.' && $d !== '' && $d !== '/'; $d = dirname($d)) {
				$dirs[$d] = true;
			}
		}
		$members = array($member);
		foreach (array_merge(array_keys($dirs), $files) as $rel) {
			$members[] = $member . '/' . $rel;
		}
		$members = array_values(array_unique($members));
		sort($members, SORT_STRING);
		return $members;
	}

	/** The manifest body for path => sha256 entries: the header, then one line per file, sorted by path. */
	public static function render(array $entries) {
		ksort($entries);
		$body = "# Joinery release manifest — sha256 of every shipped file, paths relative to the site root.\n"
		      . "# Signed with the release key; the agent verifies against the key compiled into its binary.\n";
		foreach ($entries as $rel => $hash) {
			$body .= $hash . '  ' . $rel . "\n";
		}
		return $body;
	}

	/**
	 * List files in the signed manifest already in $dir, and sign it again:
	 * each named file's line is added, or replaced when the manifest already
	 * lists that path. Every other line is kept as it is, so the result is
	 * what write() would produce with those files present. The tree is not
	 * walked again; that is the point, since what was already listed is what
	 * the release statement records.
	 *
	 * @param string $dir    Directory holding RELEASE_MANIFEST(.sig)
	 * @param array  $keys   From AgentDistPublisher::ensureKeys()
	 * @param array  $files  site-root-relative path => absolute path of the file on disk
	 * @return string the new manifest body
	 * @throws Exception when the manifest is unreadable or the signature does not verify
	 */
	public static function restamp($dir, array $keys, array $files) {
		$manifest_path = rtrim($dir, '/') . '/' . self::MANIFEST_NAME;
		$entries = PackageSignature::parse((string)@file_get_contents($manifest_path));
		if (!is_array($entries) || $entries === array()) {
			throw new Exception('there is no manifest at ' . $manifest_path . ' to add files to');
		}
		foreach ($files as $rel => $abs) {
			$rel = ltrim(str_replace('\\', '/', (string)$rel), '/');
			if (self::excluded($rel)) {
				throw new Exception($rel . ' is on a path no manifest lists, so it cannot be added to one');
			}
			$hash = is_file($abs) ? hash_file('sha256', $abs) : false;
			if ($hash === false) {
				throw new Exception('could not hash ' . $rel);
			}
			$entries[$rel] = $hash;
		}
		$body = self::render($entries);
		$signature = sodium_crypto_sign_detached($body, $keys['secret']);
		if (!sodium_crypto_sign_verify_detached($signature, $body, $keys['public'])) {
			throw new Exception('the tree manifest signature does not verify against its own public key');
		}
		if (file_put_contents($manifest_path, $body) === false
			|| file_put_contents(rtrim($dir, '/') . '/' . self::SIGNATURE_NAME, base64_encode($signature) . "\n") === false) {
			throw new Exception('could not write ' . $manifest_path);
		}
		return $body;
	}

	/**
	 * Whether a site-root-relative path is left out of the manifest. The
	 * verifier's rule, verbatim: what this writer skips and what the node-side
	 * walk skips are one list (PackageSignature::EXCLUDED_SEGMENTS,
	 * EXCLUDED_TOP_LEVEL, EXCLUDED_BASENAMES).
	 */
	public static function excluded($rel) {
		return PackageSignature::excluded((string)$rel);
	}
}
