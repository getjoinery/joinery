# AI assistant

## Where do I change the AI settings?

Open **Joinery AI > Settings** in the admin menu, which is the same page as **Admin Settings > Plugin Settings > Joinery AI** (`/admin/admin_settings_plugins?plugin=joinery_ai`). Every AI setting is there, not only the ones the setup wizard asks about:

- **LLM provider**: how a model is chosen, and your own machine's address and model names
- **API keys**: Anthropic, Fireworks, Venice, Brave Search (web search), and Finnhub (stock prices); the last two are optional
- **Limits**: the monthly token limit, how many recipes run at once, and failure email spacing
- **Chat**: whether chat is on, the default model, privacy, memory, attachments and tools for new chats

The **Test it** button at the bottom proves the site can reach a model. Save first, then test.

The AI step of the setup wizard sets the same settings and can be opened again at any time.

See: plugins/joinery_ai/docs/overview.md > Settings

## How do I run the AI on my own machine instead of a paid service?

Run an OpenAI-compatible model server, such as Ollama, on a machine with enough memory for the model. On the Joinery AI settings page (`/admin/admin_settings_plugins?plugin=joinery_ai`), set **Local Base URL** to that server's address and **Local Model** to the model's name exactly as the server names it, then save and press **Test it**.

Models much smaller than about 7B load and answer, but cannot use tools reliably, so recipes and chat that need tools refuse them.

See: plugins/joinery_ai/docs/overview.md > Settings

## How do I stop the AI from using a paid service?

Clear that service's API key on the Joinery AI settings page (`/admin/admin_settings_plugins?plugin=joinery_ai`). A service with no key is never used; there is no separate on/off switch.

See: plugins/joinery_ai/docs/overview.md > Settings

## Can I use Venice?

Yes. Put your Venice API key in **Venice API Key** on the Joinery AI settings page (`/admin/admin_settings_plugins?plugin=joinery_ai`), or choose Venice in the AI step of the setup wizard, then save and press **Test it**.

Only Venice's private models are used: gpt-oss 120B, DeepSeek V4.1 Flash and GLM 5.2. They run on Venice's own servers, which keep no copy of your text. Venice's anonymized models (Claude, GPT, Gemini and others) pass your text on to the company that made the model, so they are not offered; use that company's own key instead.

See: plugins/joinery_ai/docs/overview.md > Trust classes
