# wp-multilang-ai

A multilingual publishing system for WordPress: two plugins and a translation worker that runs on your own computer, using open models through [Ollama](https://ollama.com) or, optionally, the Claude API.

It was built for [DeftBlock](https://deftblock.net), a crypto and tokenized-asset news and data site published in 12 languages. This repository contains the parts that are not specific to that site's data.

> **Status: early.** The code was extracted from a production site and has not yet been tested on a clean WordPress install. Please read [Limitations](#limitations) before using it.

## What it does

- **Languages in the URL.** Each language lives under its own prefix (`/en/`, `/ja/`, …), with an optional default language at the root, plus `hreflang`, sitemap and per-language SEO fields. A language stays hidden and `noindex` until you open it.
- **Linked translations.** Articles, categories and tags are grouped with their translations. Interface text and menus go through a string dictionary.
- **A translation queue.** New or edited content is queued. Workers pull jobs over HTTPS, so the computer running the model needs no open port or static IP.
- **Quality checks.** Results are checked for broken HTML tags, missing or changed numbers, leftover source text, wrong names and more. Failed segments are retried, and unresolved ones go to a review screen.
- **Several workers at once.** Each computer has its own token (only a SHA-256 hash is stored) and can be assigned job types, prioritised, paused or revoked.

Languages: English, Vietnamese, Simplified Chinese, Traditional Chinese, Korean, Japanese, Spanish, Portuguese, Russian, Turkish, German and French.

## Layout

| Path | Contents |
|---|---|
| `plugins/multilang` | Languages, routing, translation links, queue, quality checks, REST API |
| `plugins/translate-workers` | Admin screen for worker computers: tokens, status, job assignment, errors |
| `worker/` | Python worker that translates jobs and sends back results |
| `tests/` | Tests that need no WordPress, database or model |

## Requirements

- WordPress on PHP 8.0 or later, with MySQL or MariaDB
- Python 3.9 or later on the worker computer. The Ollama worker uses only the standard library.
- Ollama with a model that fits your memory (default: `qwen3:30b-a3b-instruct-2507-q4_K_M`), or an Anthropic API key and `pip install anthropic`

## Setup

1. Copy both folders in `plugins/` to `wp-content/plugins/` and activate `multilang` first, then `translate-workers`.
2. In the WordPress admin, open **Máy dịch AI** (AI translation workers) and add a computer. Its token is shown once.
3. On the worker computer, save the configuration as `~/.config/deftblock/worker.json`:

   ```json
   {"url": "https://example.com", "token": "YOUR_TOKEN", "model": "qwen3:30b-a3b-instruct-2507-q4_K_M"}
   ```

4. Pull the model and process one job:

   ```bash
   ollama pull qwen3:30b-a3b-instruct-2507-q4_K_M
   cd worker && python3 worker.py --once --max=1
   ```

5. To run it in the background on macOS, use the launchd template `worker/com.deftblock.translate-worker.plist`. Installation steps are in the file.

To use Claude instead, see the notes at the top of `worker/claude_engine.py`. API usage is billed by Anthropic.

With an Ollama worker, text is translated on your own computer. If an Anthropic API key is configured, segments the local model cannot translate are sent to the Claude API; set `"claude_fix": false` to turn this off.

## Tests

```bash
sh tests/run.sh
```

## Limitations

- Code comments and the admin interface are in Vietnamese.
- Vietnamese is the source language for interface text, menus and pages (`DB_ML::SOURCE`). Articles can start in Vietnamese or English. Other source languages are not supported yet.
- The translation prompts, glossary and name list are written for finance and crypto news.
- Names still carry the original project's prefixes (`DB_`, `deftblock-tr/v1`, `~/.config/deftblock`).
- Some features only work alongside DeftBlock plugins or a tagDiv theme that are not included here. They are skipped when those are missing.
- Background-service templates are provided for macOS only.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
