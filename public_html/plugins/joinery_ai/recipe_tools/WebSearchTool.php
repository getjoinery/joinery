<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeToolInterface.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeRunContext.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/QueueableToolInterface.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ProposedActionFacts.php'));
require_once(PathHelper::getComposerAutoloadPath());

use GuzzleHttp\Exception\RequestException;

/**
 * Web search for the assistant, in chat and in recipes. The search service is
 * asked by WebSearch.
 *
 * Queueable (hot-turn egress approval): the query text goes to the search
 * provider verbatim, so on a hot turn the call queues and the card shows the
 * complete literal query.
 */
class WebSearchTool implements RecipeToolInterface, QueueableToolInterface {

    public function renderProposedAction(array $input): array {
        return array_merge(
            ['Search the web'],
            ProposedActionFacts::verbatim('Query', (string)($input['query'] ?? ''))
        );
    }

    const MAX_RESULTS = 10;

    public static function name(): string {
        return 'web_search';
    }

    public static function description(): string {
        return 'Search the web for current information. Returns a list of '
             . 'results with title, URL, and a short snippet. Use for news, '
             . 'recent events, fact-checking, and finding pages worth fetching '
             . 'for full content with fetch_url.';
    }

    public static function inputSchema(): array {
        return [
            'type' => 'object',
            'properties' => [
                'query' => [
                    'type' => 'string',
                    'description' => 'The search query.',
                ],
                'count' => [
                    'type' => 'integer',
                    'description' => 'Number of results to return (1-10, default 5).',
                    'minimum' => 1,
                    'maximum' => 10,
                ],
            ],
            'required' => ['query'],
        ];
    }

    public function execute(array $input, ToolContext $ctx) {
        $query = trim($input['query'] ?? '');
        if ($query === '') {
            return ['content' => 'web_search error: empty query.', 'is_error' => true];
        }
        $count = (int)($input['count'] ?? 5);
        if ($count < 1) $count = 1;
        if ($count > self::MAX_RESULTS) $count = self::MAX_RESULTS;

        if (WebSearch::key() === '') {
            return [
                'content' => 'web_search not configured: joinery_ai_brave_search_api_key is empty.',
                'is_error' => true,
            ];
        }

        try {
            $body = WebSearch::results($query, $count);
        } catch (RequestException $e) {
            $body = $e->hasResponse() ? (string)$e->getResponse()->getBody() : '';
            return [
                'content' => 'web_search HTTP error: ' . $e->getMessage()
                           . ($body ? ' — ' . substr($body, 0, 200) : ''),
                'is_error' => true,
            ];
        } catch (Exception $e) {
            return ['content' => 'web_search error: ' . $e->getMessage(), 'is_error' => true];
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return ['content' => 'web_search returned non-JSON response.', 'is_error' => true];
        }

        $results = $decoded['web']['results'] ?? [];
        if (!$results) {
            return 'web_search: no results for "' . $query . '".';
        }

        $lines = ['Search results for "' . $query . '":', ''];
        foreach (array_slice($results, 0, $count) as $i => $r) {
            $n = $i + 1;
            $title = trim($r['title'] ?? '');
            $url   = trim($r['url'] ?? '');
            $desc  = trim(strip_tags($r['description'] ?? ''));
            $lines[] = "$n. $title";
            $lines[] = "   URL: $url";
            if ($desc !== '') {
                if (mb_strlen($desc) > 300) $desc = mb_substr($desc, 0, 300) . '…';
                $lines[] = "   $desc";
            }
            $lines[] = '';
        }

        return trim(implode("\n", $lines));
    }

}
