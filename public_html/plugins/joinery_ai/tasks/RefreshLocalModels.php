<?php
/**
 * Refresh the own-machine model list — runs every cron tick.
 *
 * Asks the server at joinery_ai_local_base_url what it serves and keeps the
 * answer (AiLocalModels::refresh()). One /api/tags call a tick on a steady
 * server; a sleeping one costs a refused or timed-out connection and changes
 * nothing. An empty address means local models are off, and nothing is asked.
 *
 * See specs/joinery_ai_local_model_autodetect.md.
 *
 * @version 1.1 - a refresh the server did not answer reports skipped, naming the kept list
 * @version 1.0
 */
class RefreshLocalModels implements ScheduledTaskInterface {

    public function run(array $config) {
        if (AiLocalModels::baseUrl() === '') {
            return ['status' => 'skipped', 'message' => 'No own-machine server address.'];
        }
        $snap = AiLocalModels::refresh();
        $n = count((array)($snap['models'] ?? []));
        if (!AiLocalModels::lastRefreshAnswered()) {
            return ['status' => 'skipped', 'message' => $snap === null
                ? 'No answer from the server yet.'
                : "No answer from the server; kept the last list of $n model(s)."];
        }
        return ['status' => 'success', 'message' => "$n model(s), from " . (string)$snap['source'] . '.'];
    }
}
