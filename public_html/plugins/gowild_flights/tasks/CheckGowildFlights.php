<?php
/**
 * CheckGowildFlights - scheduled task: one read of Frontier's site
 * (GowildSweep) on each cron pass, which is one a minute.
 *
 * @version 1.0.0
 */
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

class CheckGowildFlights implements ScheduledTaskInterface {

	public function run(array $config) {
		return (new GowildSweep())->step();
	}

	/** This task's row, whether it is running or has stopped; null when it was never switched on. */
	public static function row(): ?ScheduledTask {
		return (new MultiScheduledTask(array('task_class' => self::class, 'deleted' => false)))->first();
	}
}
