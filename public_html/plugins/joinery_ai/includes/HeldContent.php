<?php
/**
 * What a chat, or one run of a recipe, holds so far, for the question asked
 * before a web tool sends anything out: does it hold both content of this site
 * and text somebody outside wrote?
 *
 * An address, a search or a ticker symbol reaches a stranger's server as the
 * model wrote it. Text a stranger wrote can tell the model to put what else it
 * has read into one. That takes both halves, so neither alone asks anything:
 * plain web research has nothing of the site's to lose, and a chat that has
 * read only the site's own records has nobody steering it.
 *
 * AgentLoop reports every finished call (noteCall()). Text an outsider wrote is
 * known by the markers UntrustedEnvelope puts round it, so what counts is
 * declared in one place, a model's $ai_untrusted_fields. A tool this class does
 * not name counts as both halves, so one added later is held to the rule.
 *
 * A half once held stays held. A chat keeps both on its row, since its later
 * turns read what the earlier ones wrote; $changed is told when one is added.
 *
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RiskHeuristic.php'));

class HeldContent {

    /** Tools that hand back only what the platform itself wrote. */
    const PLATFORM_TEXT = ['describe_models', 'describe_actions', 'search_joinery_docs', 'set_workspace'];

    /** The joinery_site reads of the same kind: a look lists only the words the site's code writes. */
    const PLATFORM_TEXT_SITE_ACTIONS = ['read_doc', 'pages', 'look'];

    /** Tools of the site's content that put what an outsider wrote inside the markers. */
    const MARKS_OUTSIDE_TEXT = ['query_model', 'get_my_notes'];

    /** What a recipe kept from its own earlier runs. */
    const EARLIER_RUNS = ['get_workspace', 'get_recent_outputs'];

    /** @var bool */
    private $site;

    /** @var bool */
    private $outside;

    /** @var bool  could an earlier run have read the site? */
    private $runs_read_site;

    /** @var callable|null  function (bool $site, bool $outside): void */
    private $changed;

    /** @var int */
    private $refused = 0;

    public function __construct(bool $site = false, bool $outside = false,
            ?callable $changed = null, bool $runs_read_site = true) {
        $this->site = $site;
        $this->outside = $outside;
        $this->changed = $changed;
        $this->runs_read_site = $runs_read_site;
    }

    /** Both halves are here: a web call waits for a person, or is refused. */
    public function mixed(): bool {
        return $this->site && $this->outside;
    }

    public function note(bool $site, bool $outside): void {
        if ((!$site || $this->site) && (!$outside || $this->outside)) return;
        $this->site = $this->site || $site;
        $this->outside = $this->outside || $outside;
        if ($this->changed !== null) ($this->changed)($this->site, $this->outside);
    }

    /** One finished tool call and what it handed the model: a string, or content blocks. */
    public function noteCall(string $name, array $input, $content): void {
        if (in_array($name, RiskHeuristic::WEB_EGRESS_TOOLS, true)) {
            $this->note(false, true);
            return;
        }
        $marked = is_string($content) && strpos($content, UntrustedEnvelope::MARKER_OPENING) !== false;
        if (in_array($name, self::PLATFORM_TEXT, true) || ($name === 'joinery_site'
                && in_array((string)($input['action'] ?? ''), self::PLATFORM_TEXT_SITE_ACTIONS, true))) {
            $this->note($marked, $marked);
        } elseif ($name === 'recall') {
            // A memory is the person's own: they read it whole on a card before it was kept.
            $this->note(true, false);
        } elseif (in_array($name, self::EARLIER_RUNS, true) && trim((string)($input['recipe_name'] ?? '')) === '') {
            $this->note($this->runs_read_site, true);
        } else {
            $this->note(true, $marked || !in_array($name, self::MARKS_OUTSIDE_TEXT, true));
        }
    }

    /** A web call was refused because nobody is there to approve it. */
    public function noteRefused(): void {
        $this->refused++;
    }

    public function refusedCount(): int {
        return $this->refused;
    }
}
