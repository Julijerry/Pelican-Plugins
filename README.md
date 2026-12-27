# Log Analyzer Plugin

Analyze any server log using AI (Google Gemini, OpenAI, Anthropic, or any OpenAI-compatible endpoint) and get instant, concise solutions for crashes and errors.

## Features
- Analyzes server logs directly from the Pelican `server` panel with Gemini, OpenAI, Anthropic Claude, or custom OpenAI-compatible endpoints
- Returns short, actionable solutions for detected crashes and errors
- Automatically filters logs to relevant `ERROR`/`WARN`/`Exception`/crash lines with configurable surrounding context
- Automatically redacts sensitive data (IP addresses, passwords, RCON credentials, tokens, API keys, Discord webhooks, database URLs, and emails) before sending logs to the AI provider
- Shows a privacy/filter badge summary below each analysis result (lines sent & redacted secret count)
- Automatically trims oversized logs to the latest 12,000 characters to stay within token limits
- Sends the Gemini API key via the `x-goog-api-key` header instead of the URL query string
- Customizable sidebar navigation position via Plugin Settings (Top, After Console, After Files, Bottom, or Custom sort number)
- Includes `plugin.json` (`api_version: 1`, `panels: ["server"]`) and PSR-4 `composer.json`

## Installation
1. Copy the plugin to your `plugins/log-analyzer` directory (the folder name must match the `id` in `plugin.json`).
2. Run `php artisan p:plugin:install` or enable it via the panel's plugin manager.

## Configuration
Configure the plugin directly via the Pelican Panel plugin settings:
1. Choose your AI provider and enter your API key.
2. Select your desired AI model (or provide a custom model id / base URL).
3. **Privacy & Filtering:** Toggle **Redact Secrets & IPs** and **Filter Relevant Log Context** (with configurable **Context Lines**, default `5`).
4. **Sidebar Position:** Choose where the Log Analyzer tab should appear in the server sidebar navigation (Top, After Console, After Files, Bottom, or Custom number).

## Usage
- Open the **Log Analyzer** tab in your server.
- Click **Analyze Log**.
- The response will be short, direct, and include a solution or a hint if no crash is found.

## Notes
- Do not share your API key publicly.
- The plugin sends the latest portion of your server log to the chosen AI provider API.
- For support or feedback, use GitHub Issues.

---

**Made with ❤️ for server administrators**
