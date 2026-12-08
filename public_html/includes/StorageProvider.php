<?php
/**
 * StorageProvider — what the platform knows about each bucket provider.
 *
 * A form asks a person to pick a provider, and only the fields that provider
 * needs are shown: Amazon, Wasabi, DigitalOcean and Linode name their S3
 * endpoint from the region, Cloudflare R2 has one endpoint per account and
 * no region to speak of, and Backblaze tells us both once it has seen the
 * key. A generic S3 compatible service (MinIO, anything self-hosted) asks
 * for everything. Every provider is spoken to over S3; this class only
 * decides what to ask and fills in the rest.
 *
 * complete() is what a save runs: given the provider and what the form
 * posted, it returns the endpoint and region the store will use, or a
 * sentence saying what is missing.
 *
 * This is the platform's only provider list. The backup target model's allowed
 * providers, both bucket forms, the setup wizard, utils/install_backup_target.php
 * and every label and console link read it; adding an S3 compatible provider is
 * one entry here. Endpoints are stored in one form (normalise_endpoint():
 * scheme and host, https unless a URL says otherwise), and how a bucket is
 * addressed (path style, or the bucket as a host label) is a property of the
 * provider (virtual_host()).
 *
 * @version 2.4 - versions (keeps_versions()) and public_elsewhere (public_elsewhere()): R2 keeps no versions,
 *                and its r2.dev or custom-domain publishing is invisible to an anonymous probe
 * @version 2.3 - Linode's region help names where its cluster is read: the bucket's own address
 * @version 2.2 - SERVICE ('managed'): getjoinery's backup storage, a provider a target is enrolled in and never
 *                picked; it is in slugs() and has a label, and no form offers it (specs/easy_signup_completion.md WP4)
 * @version 2.1 - object_lock: whether a provider takes COMPLIANCE object lock (b2, s3, linode; F8)
 * @version 2.0 - the one provider list (specs/storage_targets.md WP1): Hetzner; each provider's console
 *                sign-in, addressing style and region rule; the one Backblaze region rule (b2_location());
 *                normalise_endpoint() and virtual_host()
 * @version 1.0 - specs/implemented/cloud_storage_provider_picker.md
 */

class StorageProvider {

	const GENERIC = 'generic';

	/**
	 * getjoinery's backup storage: a target enrolled in it holds no credential
	 * and getjoinery signs every request (ServicesShelfBroker). Never offered by
	 * a form — options(), catalogue() and visibility_rules() leave it out.
	 */
	const SERVICE = 'managed';

	/**
	 * The catalogue. Per provider:
	 *   label          what the picker shows
	 *   asks           which of endpoint, region the form asks for
	 *   endpoint       the endpoint pattern ({region} filled in), '' when asked or found from the key
	 *   region         a fixed region, '' when asked or found from the key
	 *   host           a pattern that recognises this provider's endpoint
	 *   endpoint_help  help for the endpoint field, when asked
	 *   region_help    help for the region field, when asked
	 *   example        an example for the field that is asked
	 *   region_rule    a pattern whose first group is the region, read from the endpoint's host
	 *   addressing     'path' (https://host/bucket/key) or 'virtual' (https://bucket.host/key)
	 *   console        where the provider's console sign-in lives
	 */
	private static $catalogue = array(
		'generic' => array(
			'label'         => 'Generic S3 compatible bucket',
			'asks'          => array('endpoint', 'region'),
			'endpoint'      => '',
			'region'        => '',
			'host'          => '',
			'endpoint_help' => 'The service\'s S3 hostname, with or without https://.',
			'region_help'   => 'What the service calls the bucket\'s region. Leave empty if it has none.',
			'example'       => array('endpoint' => 's3.example.com', 'region' => 'us-east-1'),
			'region_rule'   => '',
			'addressing'    => 'path',
			'console'       => '',
			// Object lock in COMPLIANCE mode, checked against this provider (F8).
			'object_lock'   => false,
			'versions'      => true,
			'public_elsewhere' => '',
		),
		'b2' => array(
			'label'         => 'Backblaze B2',
			'asks'          => array(),
			'endpoint'      => '',
			'region'        => '',
			'host'          => '/\.backblazeb2\.com$/i',
			'endpoint_help' => '',
			'region_help'   => '',
			'example'       => array(),
			'region_rule'   => '/^s3\.([a-z0-9-]+)\.backblazeb2\.com$/i',
			'addressing'    => 'path',
			'console'       => 'https://secure.backblaze.com/user_signin.htm',
			// Object lock in COMPLIANCE mode, checked against this provider (F8).
			'object_lock'   => true,
			'versions'      => true,
			'public_elsewhere' => '',
		),
		's3' => array(
			'label'         => 'Amazon S3',
			'asks'          => array('region'),
			'endpoint'      => 's3.{region}.amazonaws.com',
			'region'        => '',
			'host'          => '/\.amazonaws\.com$/i',
			'endpoint_help' => '',
			'region_help'   => 'The bucket\'s region, shown beside it in the S3 console.',
			'example'       => array('region' => 'us-east-1'),
			'region_rule'   => '/^s3[.-]([a-z0-9-]+)\.amazonaws\.com$/i',
			'addressing'    => 'virtual',
			'console'       => 'https://console.aws.amazon.com/',
			// Object lock in COMPLIANCE mode, checked against this provider (F8).
			'object_lock'   => true,
			'versions'      => true,
			'public_elsewhere' => '',
		),
		'r2' => array(
			'label'         => 'Cloudflare R2',
			'asks'          => array('endpoint'),
			'endpoint'      => '',
			'region'        => 'auto',
			'host'          => '/\.r2\.cloudflarestorage\.com$/i',
			'endpoint_help' => 'Your account\'s R2 endpoint, shown on the R2 overview page.',
			'region_help'   => '',
			'example'       => array('endpoint' => 'your-account-id.r2.cloudflarestorage.com'),
			'region_rule'   => '',
			'addressing'    => 'path',
			'console'       => 'https://dash.cloudflare.com/',
			// Object lock in COMPLIANCE mode, checked against this provider (F8).
			'object_lock'   => false,
			// R2 keeps no object versions (GetBucketVersioning is unimplemented): a plain DELETE is final.
			'versions'      => false,
			'public_elsewhere' => 'R2 can publish a bucket through its r2.dev address or a custom domain, which a request to the '
				. 'storage address cannot see. In the Cloudflare dashboard, open the bucket\'s Settings and check that the '
				. 'Public Development URL is disabled and no custom domain is connected.',
		),
		'wasabi' => array(
			'label'         => 'Wasabi',
			'asks'          => array('region'),
			'endpoint'      => 's3.{region}.wasabisys.com',
			'region'        => '',
			'host'          => '/\.wasabisys\.com$/i',
			'endpoint_help' => '',
			'region_help'   => 'The bucket\'s region, shown beside it in the Wasabi console.',
			'example'       => array('region' => 'us-east-1'),
			'region_rule'   => '/^s3\.([a-z0-9-]+)\.wasabisys\.com$/i',
			'addressing'    => 'path',
			'console'       => 'https://console.wasabisys.com/',
			// Object lock in COMPLIANCE mode, checked against this provider (F8).
			'object_lock'   => false,
			'versions'      => true,
			'public_elsewhere' => '',
		),
		'digitalocean' => array(
			'label'         => 'DigitalOcean Spaces',
			'asks'          => array('region'),
			'endpoint'      => '{region}.digitaloceanspaces.com',
			'region'        => '',
			'host'          => '/\.digitaloceanspaces\.com$/i',
			'endpoint_help' => '',
			'region_help'   => 'The Space\'s datacenter.',
			'example'       => array('region' => 'nyc3'),
			'region_rule'   => '/^([a-z0-9-]+)\.digitaloceanspaces\.com$/i',
			'addressing'    => 'path',
			'console'       => 'https://cloud.digitalocean.com/login',
			// Object lock in COMPLIANCE mode, checked against this provider (F8).
			'object_lock'   => false,
			'versions'      => true,
			'public_elsewhere' => '',
		),
		'linode' => array(
			'label'         => 'Linode Object Storage',
			'asks'          => array('region'),
			'endpoint'      => '{region}.linodeobjects.com',
			'region'        => '',
			'host'          => '/\.linodeobjects\.com$/i',
			'endpoint_help' => '',
			'region_help'   => 'The cluster in the bucket\'s address: for mybucket.us-ord-10.linodeobjects.com it is us-ord-10.',
			'example'       => array('region' => 'us-east-1'),
			'region_rule'   => '/^([a-z0-9-]+)\.linodeobjects\.com$/i',
			'addressing'    => 'path',
			'console'       => 'https://login.linode.com/login',
			// Object lock in COMPLIANCE mode, checked against this provider (F8).
			'object_lock'   => true,
			'versions'      => true,
			'public_elsewhere' => '',
		),
		'hetzner' => array(
			'label'         => 'Hetzner Object Storage',
			'asks'          => array('region'),
			'endpoint'      => '{region}.your-objectstorage.com',
			'region'        => '',
			'host'          => '/\.your-objectstorage\.com$/i',
			'endpoint_help' => '',
			'region_help'   => 'The location the bucket is in.',
			'example'       => array('region' => 'fsn1'),
			'region_rule'   => '/^([a-z0-9-]+)\.your-objectstorage\.com$/i',
			'addressing'    => 'path',
			'console'       => 'https://console.hetzner.cloud/',
			// Object lock in COMPLIANCE mode, checked against this provider (F8).
			'object_lock'   => false,
			'versions'      => true,
			'public_elsewhere' => '',
		),
		self::SERVICE => array(
			'label'         => 'getjoinery backup storage',
			'asks'          => array(),
			'endpoint'      => '',
			'region'        => '',
			'host'          => '',
			'endpoint_help' => '',
			'region_help'   => '',
			'example'       => array(),
			'region_rule'   => '',
			'addressing'    => 'path',
			'console'       => '',
			// getjoinery locks what it stores; nothing here asks the bucket.
			'object_lock'   => false,
			'versions'      => true,
			'public_elsewhere' => '',
		),
	);

	/**
	 * Whether a provider holds objects under object lock in COMPLIANCE mode, as
	 * checked against it (specs/storage_targets.md F8): b2, s3 and linode. The
	 * others stay false until each is checked.
	 */
	public static function object_lock($slug): bool {
		return !empty(self::$catalogue[self::normalise($slug)]['object_lock']);
	}

	/**
	 * Whether the provider at this endpoint can keep object versions. False for
	 * a provider that has none (R2), whose plain DELETE is final; an endpoint
	 * no catalogue entry recognises may keep them.
	 */
	public static function keeps_versions($endpoint): bool {
		return !empty(self::$catalogue[self::detect($endpoint)]['versions']);
	}

	/**
	 * What the person must check by hand, for the provider at this endpoint or
	 * object URL, because the provider can make a bucket public somewhere an
	 * anonymous request to its storage address never sees ('' when nothing).
	 */
	public static function public_elsewhere($endpoint_or_url): string {
		return (string)(self::$catalogue[self::detect($endpoint_or_url)]['public_elsewhere'] ?? '');
	}

	/** slug => label, the generic choice first. For the provider select's options_from. */
	public static function options(): array {
		$out = array();
		foreach (self::$catalogue as $slug => $p) {
			if ($slug === self::SERVICE) { continue; }
			$out[$slug] = $p['label'];
		}
		return $out;
	}

	/** Every provider slug, the generic choice first. What the backup target model allows. */
	public static function slugs(): array {
		return array_keys(self::$catalogue);
	}

	/** True for a slug the catalogue knows. */
	public static function known($slug): bool {
		return isset(self::$catalogue[(string)$slug]);
	}

	/** The slug to use for a stored or posted value: what was given if known, else generic. */
	public static function normalise($slug): string {
		return self::known($slug) ? (string)$slug : self::GENERIC;
	}

	public static function label($slug): string {
		return self::$catalogue[self::normalise($slug)]['label'];
	}

	/** Where the provider's console sign-in lives, '' when there is no one place (generic). */
	public static function console_url($slug): string {
		return self::$catalogue[self::normalise($slug)]['console'];
	}

	/**
	 * A form's visibility rules for the region and endpoint fields, keyed by
	 * slug: each provider shows the ones it asks for and hides the rest.
	 * $names maps 'region' and 'endpoint' to the form's own field names.
	 */
	public static function visibility_rules(array $names = array('region' => 'region', 'endpoint' => 'endpoint')): array {
		$rules = array();
		foreach (self::$catalogue as $slug => $p) {
			if ($slug === self::SERVICE) { continue; }
			$show = array();
			$hide = array();
			foreach (array('region', 'endpoint') as $field) {
				if (!isset($names[$field])) {
					continue;
				}
				if (in_array($field, $p['asks'], true)) {
					$show[] = $names[$field];
				} else {
					$hide[] = $names[$field];
				}
			}
			$rules[$slug] = array('show' => $show, 'hide' => $hide);
		}
		return $rules;
	}

	/** Which of endpoint and region the form asks for. */
	public static function asks($slug): array {
		return self::$catalogue[self::normalise($slug)]['asks'];
	}

	/**
	 * The whole catalogue, for a page's script: what each provider asks, its
	 * endpoint pattern, its fixed region and its help.
	 */
	public static function catalogue(): array {
		$out = array();
		foreach (self::$catalogue as $slug => $p) {
			if ($slug === self::SERVICE) { continue; }
			$out[$slug] = array(
				'label'         => $p['label'],
				'asks'          => $p['asks'],
				'endpoint'      => $p['endpoint'],
				'region'        => $p['region'],
				'endpoint_help' => $p['endpoint_help'],
				'region_help'   => $p['region_help'],
				'example'       => (object)$p['example'],
			);
		}
		return $out;
	}

	/**
	 * The endpoint a provider names from a region, or '' when the provider
	 * asks for the endpoint or finds it from the key.
	 */
	public static function endpoint_for($slug, $region): string {
		$pattern = self::$catalogue[self::normalise($slug)]['endpoint'];
		$region = trim((string)$region);
		if ($pattern === '' || $region === '') {
			return '';
		}
		return str_replace('{region}', $region, $pattern);
	}

	/** The provider an endpoint belongs to, by its host; generic when none is recognised. */
	public static function detect($endpoint): string {
		$host = self::host($endpoint);
		if ($host === '') {
			return self::GENERIC;
		}
		foreach (self::$catalogue as $slug => $p) {
			if ($p['host'] !== '' && preg_match($p['host'], $host)) {
				return $slug;
			}
		}
		return self::GENERIC;
	}

	/**
	 * The provider a stored binding shows as: what was stored, unless that is
	 * generic and the endpoint is a provider the catalogue recognises.
	 */
	public static function effective($stored, $endpoint): string {
		$slug = self::normalise($stored);
		return $slug === self::GENERIC ? self::detect($endpoint) : $slug;
	}

	/**
	 * Fill in the endpoint and region a provider decides, from what the form
	 * posted. Returns ['ok' => bool, 'opts' => the same array with endpoint,
	 * region and provider settled, 'message' => what is missing when not ok].
	 *
	 * $opts: provider, endpoint, region, access_key, secret_key.
	 */
	public static function complete(array $opts): array {
		$slug = self::normalise($opts['provider'] ?? '');
		$p = self::$catalogue[$slug];
		$opts['provider'] = $slug;
		$endpoint = trim((string)($opts['endpoint'] ?? ''));
		$region = trim((string)($opts['region'] ?? ''));
		$fail = function ($message) use ($opts) {
			return array('ok' => false, 'opts' => $opts, 'message' => $message);
		};

		if ($slug === 'b2') {
			// Backblaze names the S3 endpoint, region included, once it has
			// seen the key; the key is the same one the S3 calls sign with.
			if (trim((string)($opts['access_key'] ?? '')) === '' || trim((string)($opts['secret_key'] ?? '')) === '') {
				return $fail('Backblaze needs the key id and application key; the endpoint and region come from them.');
			}
			try {
				$allowed = BucketCheck::b2_allowed($opts['access_key'], $opts['secret_key']);
			} catch (Exception $e) {
				return $fail('Backblaze refused the key (' . $e->getMessage() . '). Check the key id and application key.');
			}
			$loc = self::b2_location($allowed['s3_endpoint'] ?? '');
			if ($loc['endpoint'] === '') {
				return $fail('Backblaze did not name an S3 endpoint for this key.');
			}
			$opts['endpoint'] = self::host($loc['endpoint']);
			$opts['region'] = $loc['region'];
			return array('ok' => true, 'opts' => $opts, 'message' => '');
		}

		if (in_array('region', $p['asks'], true)) {
			if ($region === '' && $slug !== self::GENERIC) {
				return $fail('Region is required for ' . $p['label'] . '.');
			}
			$opts['region'] = $region;
		} else {
			$opts['region'] = $p['region'];
		}

		if (in_array('endpoint', $p['asks'], true)) {
			if ($endpoint === '') {
				return $fail('Endpoint is required for ' . $p['label'] . '.');
			}
			$opts['endpoint'] = $endpoint;
		} else {
			$opts['endpoint'] = self::endpoint_for($slug, $opts['region']);
		}
		return array('ok' => true, 'opts' => $opts, 'message' => '');
	}

	/**
	 * The region a provider's endpoint names, by the provider's region rule:
	 * us-east-005 from s3.us-east-005.backblazeb2.com. '' when the provider has
	 * no rule or the host does not follow it.
	 */
	public static function region_from_endpoint($slug, $endpoint): string {
		$rule = self::$catalogue[self::normalise($slug)]['region_rule'];
		if ($rule === '' || !preg_match($rule, self::host($endpoint), $m)) {
			return '';
		}
		return strtolower($m[1]);
	}

	/**
	 * Backblaze names an S3 address per account cluster
	 * (https://s3.us-east-005.backblazeb2.com); the region SigV4 wants is the
	 * middle label. The forms ask for neither, so a save takes both from the
	 * address Backblaze reports for the key. Pure: hand it that address.
	 *
	 * @return array{region:string, endpoint:string} both '' when the address is not a Backblaze S3 host
	 */
	public static function b2_location($s3_api_url): array {
		$region = self::region_from_endpoint('b2', $s3_api_url);
		if ($region === '') {
			return array('region' => '', 'endpoint' => '');
		}
		return array('region' => $region, 'endpoint' => self::normalise_endpoint($s3_api_url));
	}

	/**
	 * The one stored form of an endpoint: scheme and host (and a port, when one
	 * is given), lower case, nothing after. A bare host is https, the scheme
	 * every provider serves; a URL keeps its scheme, so a self-hosted http
	 * endpoint stays http. '' stays ''. A value with no host is returned as
	 * given, for the signer to refuse with its own message.
	 */
	public static function normalise_endpoint($endpoint): string {
		$endpoint = trim((string)$endpoint);
		if ($endpoint === '') {
			return '';
		}
		$parts = parse_url(strpos($endpoint, '://') === false ? 'https://' . $endpoint : $endpoint);
		if (!is_array($parts) || empty($parts['host'])) {
			return $endpoint;
		}
		return strtolower($parts['scheme'] ?? 'https') . '://' . strtolower($parts['host'])
			. (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
	}

	/**
	 * Whether a request to this bucket names it in the host (bucket.host/key)
	 * rather than the path (host/bucket/key). Amazon is moving every bucket to
	 * the first; the rest serve the second. A bucket name that cannot be a
	 * host label under TLS (dots, capitals, odd length) stays path style,
	 * which is what Amazon itself does with one.
	 */
	public static function virtual_host($endpoint, $bucket): bool {
		$slug = self::detect($endpoint);
		if (self::$catalogue[$slug]['addressing'] !== 'virtual') {
			return false;
		}
		return (bool)preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', (string)$bucket);
	}

	/** The host of an endpoint given as a hostname or a URL. */
	public static function host($endpoint): string {
		$endpoint = trim((string)$endpoint);
		if ($endpoint === '') {
			return '';
		}
		$url = strpos($endpoint, '://') === false ? 'https://' . $endpoint : $endpoint;
		return strtolower((string)(parse_url($url, PHP_URL_HOST) ?: ''));
	}
}
