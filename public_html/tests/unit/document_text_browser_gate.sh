#!/bin/bash
# @joinery-test
# name: document_text_browser
# tier: safe
# parallel: true
# env: any
# needs: [node]
# timeout: 60
# covers: [public_html/tests/unit/document_text_browser.mjs, public_html/assets/js/document-text.js, public_html/tests/lib/whatwg_text_decoder.js, public_html/tests/unit/fixtures/doc_text/**]
#
# The browser's document reader (assets/js/document-text.js), which reads
# an end-to-end encrypted file's text on the owner's device, held to the server's
# (DocumentText): the same text for every fixture in fixtures/doc_text/, the
# server's zip and XML refusals, and the preview button offered where the
# server's canPreview() offers it. See document_text_browser.mjs; rebuild the fixtures and
# the server's answers on purpose with `node document_text_browser.mjs --write`.
# Shell-gate contract: exit 0 = pass, non-zero = fail.

set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if ! command -v node >/dev/null 2>&1; then
	echo "FAIL: node unavailable — cannot run the document reader harness (declare/enforce needs:[node])"
	exit 1
fi

node "$HERE/document_text_browser.mjs"
