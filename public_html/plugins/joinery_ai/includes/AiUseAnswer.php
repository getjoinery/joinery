<?php
/**
 * AiUseAnswer — how AiUse writes to a program: the head once, the pieces of the
 * answer with what makes Apache hand them on at once, a refusal in the form
 * programs read, and whether the program is still there.
 *
 * @version 1.1.0 - busy is a 503 with Retry-After; programs hold a third of the PHP workers at most
 */
class AiUseAnswer {

	/** @var bool the password stood in the address: a refusal for good is a 400, and a program made of web pages may read the answer */
	private $in_address;
	private $begun = false;
	/** @var bool the answer was begun before the computer said how it begins */
	private $early = false;
	private $streams = false;
	/** @var bool some of the answer itself was written, not only what keeps the connection open */
	private $said = false;
	/** @var string the part of a stream after its last whole event */
	private $held = '';
	private $last_written = 0.0;
	/** @var int what the computer said the answer's status is */
	private $code = 200;

	public function __construct(bool $in_address) {
		$this->in_address = $in_address;
	}

	public function begun(): bool {
		return $this->begun;
	}

	/** Begin the answer; again only to say what the computer said after it was begun early. */
	public function begin(int $code, string $type, bool $early = false): void {
		if (!$early) {
			$this->code = $code;
		}
		if ($this->begun) {
			return;
		}
		$this->begun = true;
		$this->early = $early;
		$this->streams = stripos($type, 'text/event-stream') === 0;
		$this->head($code, $type !== '' ? $type : 'application/json');
	}

	/** Hand on a part of the answer. */
	public function piece(string $text): void {
		if ($this->early && $this->code !== 200) {
			// Begun as a good answer, and it is a refusal: told at the end.
			$this->held .= $text;
			return;
		}
		$this->said = $this->said || $text !== '';
		if (!$this->streams) {
			$this->write($text);
			return;
		}
		// The filler goes between two events, never into one.
		$this->held .= $text;
		$at = strrpos($this->held, "\n\n");
		if ($at === false) {
			return;
		}
		$whole = substr($this->held, 0, $at + 2);
		$this->held = substr($this->held, $at + 2);
		$this->write($whole . $this->filler());
	}

	/** The answer is whole. $form is what was asked, for a refusal that comes after the start. */
	public function end(string $form): void {
		$rest = $this->held;
		$this->held = '';
		if ($this->early && $this->code !== 200) {
			$told = json_decode($rest, true);
			$why = is_array($told) ? ($told['error']['message'] ?? $told['error'] ?? null) : null;
			$this->fail($form, is_string($why) ? $why : 'The computer refused the request.');
			return;
		}
		if (!$this->said) {
			$this->fail($form, 'The computer gave no answer.');
			return;
		}
		if ($rest !== '') {
			$this->write($rest);
		}
	}

	/** The answer failed: a refusal when nothing was written yet, else an error in the form of the stream. */
	public function fail(string $form, string $why): void {
		if (!$this->begun) {
			$this->refuse(502, $why);
			return;
		}
		if (!$this->streams) {
			$this->write(self::json(self::refusal($why)));
			return;
		}
		$event = array('/v1/responses' => array('type' => 'error', 'code' => 'server_error', 'message' => $why, 'param' => null),
			'/v1/messages' => array('type' => 'error', 'error' => array('type' => 'api_error', 'message' => $why)))[$form] ?? null;
		$this->write("\n\n" . ($event !== null ? "event: error\n" : '') . 'data: ' . self::json($event ?? self::refusal($why)) . "\n\n");
	}

	/**
	 * Refuse the request; nothing was written yet. With $again_after seconds it
	 * is only for now: programs ask again by themselves when they are told so
	 * with the real code, and give up at a 400.
	 */
	public function refuse(int $code, string $why, int $again_after = 0): void {
		$this->begun = true;
		if ($again_after > 0 && !headers_sent()) {
			header('Retry-After: ' . $again_after);
		}
		$this->head($code, 'application/json', $again_after > 0);
		$this->write(self::json(self::refusal($why)));
	}

	/** An answer of ours in one piece. */
	public function whole(array $body): void {
		$this->begun = true;
		$this->head(200, 'application/json');
		$this->write(self::json($body));
	}

	/** A program made of web pages asks before the request itself whether it may. */
	public function pagesMay(): void {
		$this->begun = true;
		http_response_code(204);
		header('Access-Control-Allow-Origin: *');
		header('Access-Control-Allow-Methods: GET, POST');
		header('Access-Control-Allow-Headers: *, Authorization');
		header('Access-Control-Max-Age: 600');
	}

	/** Is the program still there? Says so to it when nothing was written for a moment, which is how a hang-up is noticed. */
	public function alive(): bool {
		if ($this->begun && microtime(true) - $this->last_written >= AiUse::SIGN_OF_LIFE_SECONDS) {
			// Space before a JSON text is allowed; in the middle of one it could be in a word.
			if ($this->streams || $this->early && $this->code === 200 && !$this->said) {
				$this->write($this->streams ? $this->filler() : str_repeat(' ', AiUse::FILLER_BYTES));
			}
		}
		return !connection_aborted();
	}

	private function filler(): string {
		return ':' . str_repeat(' ', AiUse::FILLER_BYTES) . "\n\n";
	}

	private function head(int $code, string $type, bool $as_it_is = false): void {
		if (headers_sent()) {
			return;
		}
		http_response_code($this->in_address && $code !== 200 && !$as_it_is ? 400 : $code);
		header('Content-Type: ' . $type);
		header('Cache-Control: no-store');
		if ($this->in_address) {
			header('Access-Control-Allow-Origin: *');
		}
	}

	private function write(string $text): void {
		$this->last_written = microtime(true);
		echo $text;
		flush();
	}

	private static function refusal(string $why): array {
		return array('error' => array('message' => $why, 'type' => 'joinery_local_ai', 'param' => null, 'code' => null));
	}

	private static function json(array $body): string {
		return (string)json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	}
}
