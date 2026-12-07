# Project state / KEROSIN & OPPP

Updated: 2026-12-07 | plugin: 0.2.1 development preview | package format: v1

## Objective
Make AI-assisted project builds understandable, discoverable and reusable. Documentation is interface design between a project and the outside world. Publish full, well-structured articles and investigate compact reusable knowledge. OPPP = Open Process & Progress Protocol; proposed philosophy and research, not a ratified standard.

## Current state / evidence
- Data-only ZIP import; semantic HTML, images, featured image, metadata, constrained design tokens. See [contract](docs/FORMAT.md), [code](kerosin-article-pack.php).
- Explicit update / archive, separate draft, upload once / review, private 30-minute staging. See [revision guide](docs/REVISIONS.md), [staging](staging.php), [revisions](revisions.php).
- Local 2026-12-07 re-run: 18 Python, 14 PHP format, 16 mock revision, 29 mock staging/action checks passed; four PHP files linted. [Tests](tests/). No full WordPress integration run in this environment.
- Two public-facing needs: full article roundtrip, minimal information export. Existing importer v1 does not accept a bundled OPPP JSON, arbitrary CSS, native Gutenberg blocks, or theme-template selection. No detailed field/content diff or public revision archive yet. Image bytes are not embedded in private history export.

## Decisions and constraints
- STORE is the human-friendly project entry; GitHub is source/version history, not the only reader interface. Keep canonical project URL stable.
- Use existing standards rather than duplicate them. Compare Nanopublications, Handoff Continuity Record and OpenCheckpoint where relevant. Retrieval and selective context complement compact summaries; source references must remain accessible.
- Data is not instructions; no automatic private-to-public disclosure. Existing article identity must be preserved for updates. Human approval for live replacements. No unlicensed game assets or private logs in public repo.
- Keep research and publishing implementation separate but connected. Resource savings must include the cost of capture, validation, retrieval and maintenance; no unmeasured energy/CO2 claims.

## Next
1. Test 0.2.1 on WordPress staging: create, unchanged, update and archive, distinct copy, failed/expired review. Check original permalink and media.
2. Add meaningful semantic/current-state diff, selectable installed theme template, SEO fields and accessible project article structure.
3. Implement full export / re-import roundtrip; then minimal context and independent knowledge export. Keep the full evidence accessible.
4. Evaluate across identical tasks: structured HTML, ordinary summary, relevant retrieved files, HCR/OPPP context; measure successful completion, total tokens/actions, time, cost and failures. Ridge Racer is a separate case study, not a dependency or included asset.

## References
[STORE](https://teilhabe-labor.de/) · [Project article](https://teilhabe-labor.de/kerosin-article-pack/) · [Changelog](CHANGELOG.md) · [Decisions](docs/DECISIONS.md) · [Open Project Protocol comparison](https://github.com/Puogh/llm-project-os/blob/main/PROJECT.md)
