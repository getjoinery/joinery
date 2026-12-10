<?php
/**
 * The setup wizard's AI assistant step: what plugin.json names for it
 * (contract setup_step, key ai_provider).
 *
 * @version 1.0
 */
class AiProviderSetupStep {

	/**
	 * The step's state. A site whose hosting includes AI credit has AI from
	 * its first day, so the step's one question there is the privacy level:
	 * it is open until the owner has picked one, or said not now (zero
	 * retention applies either way until they choose). Elsewhere it is green
	 * once a model is configured, or the owner said not now.
	 */
	public static function status(?User $viewer): string {
		$settings = Globalvars::get_instance();
		if ((string)$settings->get_setting('joinery_ai_hosted_api_key') !== ''
				&& trim((string)$settings->get_setting('joinery_ai_hosted_privacy')) === '') {
			return SetupSteps::hasDecision('ai_provider', NULL) ? SetupSteps::STATUS_GREEN : SetupSteps::STATUS_NONE;
		}
		try {
			if (count(LlmProviderFactory::allModels()) > 0) {
				return SetupSteps::STATUS_GREEN;
			}
		} catch (Throwable $e) {
			// fall through: unconfigured is not an error state here
		}
		return SetupSteps::hasDecision('ai_provider', NULL)
			? SetupSteps::STATUS_GREEN : SetupSteps::STATUS_NONE;
	}

	/**
	 * The step's line in the Finish later list. A site with hosted AI credit
	 * has a working assistant from its first day; what is left there is only
	 * the privacy choice.
	 */
	public static function dismissLine(?User $viewer): string {
		return (string)Globalvars::get_instance()->get_setting('joinery_ai_hosted_api_key') !== ''
			? 'The AI assistant works, using the AI credit your hosting includes; its privacy level is not chosen yet, so zero retention applies.'
			: 'No AI assistant is configured (optional).';
	}
}
