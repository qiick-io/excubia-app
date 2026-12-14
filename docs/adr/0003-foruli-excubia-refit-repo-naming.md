# 0003 Foruli Capsa in Beech and Excubia Refit (Repo Naming, Excubia Parts)

## Status
Accepted

## Context
The Excubia mark (2026-10-30) sat off the shared box of Externa v3 and Foruli, so it was refitted in the same pass. A repo naming standard was also established.

## Decision
- **Excubia refit**: the Watch-fire mark is scaled onto the shared box of Externa v3 and Foruli. Shape, tones and flame are unchanged. `FIT = matrix(1.01075 0 0 0.99473 -2.753 -12.448)` in `brand/src/excubia/mark.py` maps it onto the box.
- **Repo naming standard**: a qiick product's main repo is `qiick-io/<product>-core` (like `qiick-io/externa-core`), with `-app`, `-website` or `-docs` repos added only when needed. So `qiick-io/excubia` becomes `qiick-io/excubia-core`.
- **Package names** follow the same standard: the main package matches the `-core` repo, so `qiick/excubia` becomes `qiick/excubia-core` (the CLI binary stays `excubia`). Satellite packages keep their names.

## Consequences
- All qiick product marks share the same bounding box, reading as a family
- Consistent repo naming: `qiick-io/excubia-core` for the main repo
- Package names aligned: `qiick/excubia-core` (CLI binary stays `excubia`)

## Links
- Refines: 0002 qiick Excubia Name and Brand (package and repo names only)
- Documented in: Excubia Brand
- Related: qiick Product Colour System
- Part of: qiick Brand