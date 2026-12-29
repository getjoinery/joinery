<?php
/**
 * CheckGowildFlights - scheduled task: reads Frontier's site (GowildSweep), a
 * read every 15 seconds. Cron passes once a minute, so one run makes the reads
 * of that minute.
 *
 * A run ends early when nothing is due, and at any read that did not work: the
 * next try is then the next minute's.
 *
 * @version 1.1.0 - a read every 15 seconds
 * @version 1.0.0
 */
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

class CheckGowildFlights implements ScheduledTaskInterface {

	const SECONDS_APART = 15;
	// No read starts later than this into a run, so that it is over before the
	// next pass; one still going then costs that pass its reads, no more.
	const LAST_START = 50;

	/** @var callable one read: GowildSweep::step()'s answer */
	private $step;
	/** @var callable fn(): float, the time in seconds */
	private $clock;
	/** @var callable fn(float $seconds): void */
	private $wait;

	public function __construct(?callable $step = null, ?callable $clock = null, ?callable $wait = null) {
		$this->step = $step ?? function (): array { return (new GowildSweep())->step(); };
		$this->clock = $clock ?? function (): float { return microtime(true); };
		$this->wait = $wait ?? function (float $seconds): void { usleep((int)($seconds * 1000000)); };
	}

	public function run(array $config) {
		$began = ($this->clock)();
		while (true) {
			$started = ($this->clock)();
			$result = ($this->step)();
			if ($result['status'] !== 'success' || $result['message'] === GowildSweep::UP_TO_DATE) {
				return $result;
			}
			$now = ($this->clock)();
			$next = max($now, $started + self::SECONDS_APART);
			if ($next - $began > self::LAST_START) {
				return $result;
			}
			($this->wait)($next - $now);
		}
	}

	/** This task's row, whether it is running or has stopped; null when it was never switched on. */
	public static function row(): ?ScheduledTask {
		return (new MultiScheduledTask(array('task_class' => self::class, 'deleted' => false)))->first();
	}
}
