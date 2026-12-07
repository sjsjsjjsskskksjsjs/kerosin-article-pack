# Creating a KEROSIN Article Pack (v1)

You can create this package with any AI or normal authoring tool. No previous chat or WordPress login is required. Read this file, `docs/FORMAT.md`, and the three files in `examples/hello/` if you need more detail.

## Contract

Return one **data-only ZIP** with `manifest.json`, `article.html`, optionally `style.json`, and only the declared image files inside `assets/`. There is no wrapping directory. Do not output an installable plugin or ask for credentials.

- `manifest.json`: `format: "kerosin.article-pack"`, integer `version: 1`, stable lowercase hyphenated `id`, `title`, lowercase `slug`, `assets` array. Optional `excerpt`, `categories`, `tags`, `cover`, `sources` (`title`/`url`), `rights`.
- Each asset: `path` (`assets/foo.png`, `.jpg`, `.jpeg`, `.webp`), `sha256` (64 lowercase hex characters of actual image bytes), `alt`; optional `caption`, `credit`. Use lowercase filenames with letters/digits/hyphens/underscores. Declare only images used in HTML or as cover.
- `article.html`: UTF-8 balanced HTML fragment. Use headings `h2`–`h6` (title is separate), paragraphs, lists, tables, figures, captions, quotes and `<pre><code>…</code></pre>`. Escape source code as text. Use exact local `img src="assets/foo.png"` references. Use external HTTP(S) links only as ordinary links, not media. No HTML comments, scripts, shortcode/dynamic blocks, SVG, iframes, embedded CSS or fonts. See allowed tags/attributes in `docs/FORMAT.md`.
- `style.json`: optional object; `font`, `heading_font`, `code_font`: `inherit`, `system`, `serif`, `mono`; `max_width_px`: 480–1200, `font_size_px`: 14–24, `line_height`: 1.3–2.0; optional `accent`, `heading_color`, `text_color`, `code_background`, `code_color` as `#RRGGBB`. Use theme inheritance if unsure. No arbitrary CSS.
- Limit: 20 MiB ZIP, 40 MiB uncompressed, 40 images, 8 MiB each, ≤12 megapixels and each dimension ≤8192. HTML ≤1 MiB. Hosting limits can be smaller.
- Keep meaningful source citations in the text, identify actual screenshots vs concepts, report what is tested vs proposed, preserve the human author's decisions, and do not invent facts or rights. Do not include private logs, credentials, personal paths, or unlicensed files.

## Finish

Use `python3 tools/pack.py build <folder> <output.zip>` to compute hashes and build; then `python3 tools/pack.py validate <output.zip>`. Or implement this exact contract using your own ZIP tool. Report whether validation actually ran. Give the user the ZIP, not just instructions or JSON. Keep the original article ID for a revision. Plugin 0.2.1 supports a single-upload review-and-update workflow with private history (0.2.0 requires re-selecting the files); older 0.1.0 installations still refuse changed content. The article ZIP format remains v1; optional OPP JSON must be separate.

Example prompt to give another AI:

> Write a complete article from these sources. Follow KEROSIN Article Pack v1 (attached AGENTS.md and specification). Include permitted local images, accessible alt text, accurate captions, source links, code samples and a restrained style profile. Build and validate the ZIP. Return it ready for the WordPress draft importer. Mark untested claims and distinguish real evidence from illustrations.
