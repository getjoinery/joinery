<?php
/**
 * FakeTimestampService - an RFC 3161 timestamp service of a test's own, so no
 * suite asks a real one. Not a test.
 *
 * It has its own throwaway certificate authority, made at run time with the
 * `openssl` program, and answers a request with a genuine token from its
 * clock. Hand it to PdfSeal with trust(): the authority then stands for the
 * ones this server trusts. distrust() keeps the service and not the authority.
 *
 *     $tsa = new FakeTimestampService(harness_scratch_dir('tsa'));
 *     $tsa->trust();
 *     ... PdfSeal::apply($prepared, $range, $identity, FakeTimestampService::URL)
 *
 * PdfSeal is put back when the run ends.
 *
 * @version 1.0
 */
class FakeTimestampService {

	const URL = 'https://timestamp.example.test/tsa';
	/** The organization its certificate names. */
	const NAME = 'Test Clock Ltd';

	/** @var string[] every request it was sent, raw */
	public $asked = array();
	private $dir;

	public static function available(): bool {
		return trim((string)@shell_exec('command -v openssl 2>/dev/null')) !== '';
	}

	public function __construct(string $dir) {
		$this->dir = $dir;
		file_put_contents($dir . '/tsa.cnf', implode("\n", array(
			'[req]', 'distinguished_name=dn', 'prompt=no', '[dn]', 'O=Test Authority', 'CN=Test Authority Root',
			'[ca]', 'basicConstraints=critical,CA:TRUE', 'keyUsage=critical,keyCertSign', 'subjectKeyIdentifier=hash',
			'[leaf]', 'basicConstraints=critical,CA:FALSE', 'keyUsage=critical,digitalSignature', 'extendedKeyUsage=critical,timeStamping',
			'subjectKeyIdentifier=hash', 'authorityKeyIdentifier=keyid',
			'[tsa]', 'default_tsa=one', '[one]', 'serial=' . $dir . '/serial', 'crypto_device=builtin', 'signer_cert=' . $dir . '/leaf.pem',
			'certs=' . $dir . '/ca.pem', 'signer_key=' . $dir . '/leaf.key', 'signer_digest=sha256', 'default_policy=1.2.3.4.1', 'digests=sha256',
			'accuracy=secs:1', 'ordering=no', 'tsa_name=no', 'ess_cert_id_chain=no', 'ess_cert_id_alg=sha256', '')));
		file_put_contents($dir . '/serial', "01\n");
		$this->run('req -x509 -newkey rsa:2048 -nodes -days 30 -config tsa.cnf -extensions ca -keyout ca.key -out ca.pem');
		$this->run('req -newkey rsa:2048 -nodes -config tsa.cnf -subj ' . escapeshellarg('/O=' . self::NAME . '/CN=Test Clock 1') . ' -keyout leaf.key -out leaf.csr');
		$this->run('x509 -req -in leaf.csr -CA ca.pem -CAkey ca.key -CAcreateserial -days 30 -extfile tsa.cnf -extensions leaf -out leaf.pem');
	}

	/** What the service sends back for one request. */
	public function reply(string $request): string {
		$this->asked[] = $request;
		file_put_contents($this->dir . '/request.tsq', $request);
		@unlink($this->dir . '/reply.tsr');
		$this->run('ts -reply -config tsa.cnf -section one -queryfile request.tsq -out reply.tsr');
		return (string)file_get_contents($this->dir . '/reply.tsr');
	}

	/** PdfSeal asks this service, and trusts its authority. */
	public function trust(): void {
		$this->install(array($this->dir . '/ca.pem'));
	}

	/** PdfSeal asks this service, and trusts only the authorities the server really does. */
	public function distrust(): void {
		$this->install(array());
	}

	private function install(array $roots): void {
		PdfSeal::useTimestampService(function (string $url, string $request): string { return $this->reply($request); }, $roots);
		self::putBack();
	}

	/** Something other than this service answers, or throws. Its authority stays trusted. */
	public function answerWith(callable $transport): void {
		PdfSeal::useTimestampService($transport, array($this->dir . '/ca.pem'));
		self::putBack();
	}

	private static function putBack(): void {
		static $deferred = false;
		if ($deferred) return;
		$deferred = true;
		harness_defer(function () { PdfSeal::useTimestampService(null); });
	}

	private function run(string $command): void {
		exec('cd ' . escapeshellarg($this->dir) . ' && openssl ' . $command . ' 2>&1', $out, $exit);
		if ($exit !== 0) throw new RuntimeException('the stand-in timestamp service: openssl ' . strtok($command, ' ') . ' failed: ' . implode(' ', $out));
	}
}
