# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

郭廷以圖書館（中研院近史所）「數位化資料編目工作臺」: a PHP + vanilla-JS cataloguing workbench for scanned journals / gazettes / thread-bound books. Staff review page images, an AI/OCR step drafts titles, authors, printed page numbers, and a human confirms. UI text, docs and code comments are Traditional Chinese; keep that style. The git repo root is this `journal/` folder (its parent only holds stray test files).

## Run, check, test

- Windows only workflow. `start.bat` starts the PHP built-in server on `http://localhost:8080` (portable `php/php.exe`, or system PHP/XAMPP) and the Tesseract OCR service on `127.0.0.1:8765`. `stop.bat` kills both (and the Chandra tunnel on 8766). No composer/npm build; there is no bundler.
- Run all checks with `check.bat` (read-only, exit code 0 = pass): `php -l` on every PHP file, `node --check` on every JS file, `eval/tools/check-numerals.js` (runs the shared cases in `eval/sample/numeral_cases.json` through every copy of the Chinese-numeral / page-number conversion: `pages.js`, `tocqs.js`, `lib.php`, `tocLocal.php`, `ocr/analyze_local.py`, `eval/lib/normalize.js`; add cases there first when changing any of them), then `node eval/test.js` (which also runs `eval/tools/check-conventions.js`: `clean_text()`, single outbound-call entries, `.bat`/`.sh` encoding and line endings). Run it before committing. There is no PHP test suite.
- JS tests: `node eval/test.js` (runs everything; no per-test selector, it is fast and does not call any API).
- Accuracy evaluation of the AI/OCR output against hand-made gold CSVs: `node eval/evaluate.js --gold <csv> [--limit N | --dry-run | --rescore | --engine local]` (needs the app running; see `eval/README.md`). Gold/cache/out dirs hold institutional data and are git-ignored.
- `php -S` is single-threaded: a long OCR/AI request freezes the whole UI until it finishes.

## Architecture (needs several files to see)

**Backend** = one PHP script per endpoint, no framework, no database. `lib.php` has the shared helpers (`out`/`out_json`, `get_book`, `book_dir`, `list_images`, `read_json_file`/`write_json_file` with atomic write, `with_lock`). Responses are always `text/plain` because the client does `JSON.parse` itself. Data lives in `data/<urlencoded book>/` (`index.json` articles, `meta.json`, `pageno.json`, `pagerec.json` per-page AI/human records, `fulltext/`, `history/`, `initial/`); images in `img/<book path>/<label>.jpg`; book names may contain `/` (folder hierarchy). `config.php` defines constants with `if (!defined(...))`, so `config.local.php` (git-ignored, holds the Gemini key and library-backend credentials) overrides any of them.

**Frontend** = plain scripts sharing globals, loaded in this order by `index.php`: `app.js` (state, API helper `api()`, catalog view) → `pages.js` (per-page review `PV`, `setMode()`) → `tocqs.js` → `toc.js` (期刊目次) → `fulltext.js` (全文分析). Views are switched by `mode-*` classes on `#app` (`mode-pages|catalog|toc|fulltext`); a new view needs its CSS rules to hide the others and a branch in `setMode`. When you change a `.js`/`.css` file, bump its `?v=` in `index.php` or browsers keep the old copy. `classic.php`/`base.js` and `page_work/` are older side interfaces.

**Two recognition engines behind the same screens:**
- Gemini (`analyze.php`, `analyzeToc.php`): the prompts are the "rules" (`$rules`, `$pageRules`, the `if ($thread)` block for 線裝書). Models fall back through `GEMINI_MODELS` on 429; each user's key lives in their browser's localStorage and is sent per request.
- "本機 OCR" (`engine=local`): the PHP side posts the image bytes to `OCR_LOCAL_URL` and expects the contract of `ocr/server.py` (`/ocr`, `/analyze`, `/toc`, `/chars`; `/blocks` is Chandra-only). `ocr/analyze_local.py` turns text boxes into articles by rules and uses only the stdlib on purpose, so it can also be shipped to the GPU host.
  - Default: Tesseract service on `127.0.0.1:8765` (`ocr/server.py`, runs from the bundled `ocr/python`).
  - Optional: `ocr/chandra_server.py` on a remote GPU host (Chandra VLM), reached through an SSH tunnel at `127.0.0.1:8766`; enabled by setting `OCR_LOCAL_URL` (and `OCR_LOCAL_LABEL`) in `config.local.php`. Setup/automation: `ocr/setup-chandra-auto.bat` and `ocr/deploy/README.txt`. Images are sent per request and not kept on the host.

**全文分析** (`fulltext.js` + `ocrBlocks.php` + `ocrCut.php` + `ocrRefine.php`): asks the OCR service for blocks (label, bbox in original pixels, text), caches per page in `data/<book>/fulltext/`, draws boxes as percentages of the image. Post-processing known to be necessary with Chandra: optional top/bottom split recognition (`tiles=2`, seam from an ink profile), enlarging boxes that are too small for their text, and trimming runaway repeated text. Cache entries carry flags (`refined`, `tiles`, `bbox_est`, `loop_trimmed`); old caches are upgraded when opened.

**期刊目次** (`toc/` folder of cover/TOC files): `analyzeToc.php` + `tocLocal.php` extract ISSN/title/volume/issue/year/month, `tocmatch.php` corrects the journal title against the library backend's full journal list (similarity, `=` parallel titles, case/typo tolerant), `lookupJournal.php` and `uploadToc.php` talk to the library admin site (`tocsite.php`, which simulates its browser forms; there is no API). Uploading writes to a production system: use the dry-run action first.

## Conventions that are easy to break

- Rule documents are part of the change. Editing the Gemini prompt rules in `analyze.php` → update `AI辨識規則.txt`; editing 期刊目次 recognition (order of checks, keywords, filename rules, duplicate checks) → update `期刊目次AI辨識規則.txt` **and** add a dated line to its section 十 (修改紀錄). The project skill `skills/catalog-rules-builder` describes how to change/validate rules against gold data.
- `.bat` files must be ASCII-only (cmd.exe mis-parses UTF-8 and loops/breaks). Line endings (`.bat` CRLF; `.sh`/`.service` LF, since they are uploaded to the Linux host) are enforced by `.gitattributes`; `.gitignore` keeps `ocr/models/`, `ocr/tesseract/` and `ocr/*.log` out of git.
- Never commit or upload: `config.local.php`, `img/`, `data/`, `toc/`, `eval/gold|cache|out`, `z/`, the bundled `php/` and `ocr/python/` (all in `.gitignore`; they are institutional data or credentials). Do not copy host addresses, accounts or passwords into committed docs.
- User text goes through `clean_text()` in `lib.php` (`<`/`>` become full-width; the client inserts some text as HTML) before it is stored; `eval/tools/check-conventions.js` (run by `node eval/test.js`) fails if a `save*.php` skips it or if any other PHP file does its own `<`/`>` replacement.
- Outbound calls have one entry each, all in `lib.php`: local OCR → `ocr_post()`/`ocr_call()`, Gemini → `gemini_call()`/`gemini_http()` (key: `gemini_key()`), curl check → `require_curl()`; the library admin site goes only through `site_call()` in `tocsite.php`. `check-conventions.js` fails on `curl_init(`, the Gemini URL or `OCR_LOCAL_URL` anywhere else. The model-fallback loops (429/404/503 handling) stay in each endpoint because they differ.
- Git Bash mangles `/F`-style Windows arguments and sends non-UTF-8 bytes from `curl.exe` for Chinese text; use PowerShell, or call endpoints from the browser, when testing those.
