<?php
/**
 * ToolContext::heldContent() for a context that starts out holding nothing and
 * keeps what it holds for its own lifetime, with nobody there to ask
 * (approverPresent()).
 *
 * @version 1.0
 */
trait HoldsContent {

    /** @var HeldContent|null */
    private $held_content = null;

    public function heldContent(): HeldContent {
        return $this->held_content ?? ($this->held_content = new HeldContent());
    }

    public function approverPresent(): bool {
        return false;
    }
}
