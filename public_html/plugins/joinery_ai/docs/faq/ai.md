# AI assistant

## Where do I change the AI settings?

Open **Joinery AI > Settings** in the admin menu, which is the same page as **Admin Settings > Plugin Settings > Joinery AI** (`/admin/admin_settings_plugins?plugin=joinery_ai`). Every AI setting is there, not only the ones the setup wizard asks about:

- **Choosing a model**: how a model is chosen and the default model for new chats
- **Your own machine**: your model server's address, model names and key
- **Cloud AI services**: Anthropic, Fireworks and Venice keys
- **Optional tools**: web search (Brave) and stock data (Finnhub) keys
- **Chat**: whether chat is on, and the default privacy, thinking level, web search, memory, tools and instructions for new chats
- **Limits**: the monthly token limit, recipes at once, failure email spacing, reply length and attachment sizes
- **Advanced**: fine tuning most sites leave alone

The **Test it** button at the bottom proves the site can reach a model. Save first, then test.

The AI step of the setup wizard sets the same settings and can be opened again at any time.

See: plugins/joinery_ai/docs/overview.md > Settings

## How do I run the AI on my own machine instead of a paid service?

Run an OpenAI-compatible model server, such as Ollama, on a machine with enough memory for the model. On the Joinery AI settings page (`/admin/admin_settings_plugins?plugin=joinery_ai`), under **Your own machine**, set **Server address** to that server's address and **Model names** to the model's name exactly as the server names it, then save and press **Test it**.

Models much smaller than about 7B load and answer, but cannot use tools reliably, so recipes and chat that need tools refuse them.

See: plugins/joinery_ai/docs/overview.md > Settings

## How do I stop the AI from using a paid service?

Clear that service's API key on the Joinery AI settings page (`/admin/admin_settings_plugins?plugin=joinery_ai`). A service with no key is never used; there is no separate on/off switch.

See: plugins/joinery_ai/docs/overview.md > Settings

## Can I use Venice?

Yes. Put your Venice API key in **Venice API key** under **Cloud AI services** on the Joinery AI settings page (`/admin/admin_settings_plugins?plugin=joinery_ai`), or choose Venice in the AI step of the setup wizard, then save and press **Test it**.

The model list in a chat offers a chosen set of Venice's models, not all of them.

- **Venice's private models** (gpt-oss 120B, DeepSeek V4.1 Flash and V4 Pro, GLM 5.2 and 5.3, Kimi K3.1 Pro, Qwen 4 Max, Venice Uncensored 1.2) run on Venice's own servers, which keep no copy of your text. Private chats can use them.
- **Models from other companies through Venice** (Claude, GPT and Gemini, labelled "via Venice") are passed on to the company that made them, so they are treated like any big cloud AI service: Private chats will not use them, and an automatic choice picks them only when nothing safer can do the job.

Joinery chooses which models are offered; Venice's own model list does not change it. To ask for a model that is not offered, contact support.

See: plugins/joinery_ai/docs/overview.md > Trust classes
