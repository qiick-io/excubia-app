# Excubia repository workflow

Read before choosing an issue, opening or maintaining a PR, changing repository settings, or preparing a release.

One issue → one branch → one PR. Never commit directly to `develop` or `main`.

1. Pick the next open issue of the milestone. Read its acceptance criteria.
2. `git checkout develop && git pull --ff-only`
3. `git checkout -b <type>/<issue>-<kebab-slug>` — types: feat, fix, refactor, chore, docs, test, perf, ci, build, security.
4. Conventional Commits in English (`feat(projects): add project registration`).
5. Run the quality gates, then `git push -u origin HEAD`.
6. `gh pr create --base develop --title "<conventional title>" --body "Closes #<issue> …"`
7. Fix CI failures on the same branch and wait for green required checks. Agents never merge PRs. The maintainer or Team Leader merges green PRs into `develop` with a squash merge.
8. After the maintainer or Team Leader has merged, `git checkout develop && git pull --ff-only && git branch -d <branch>`.

`develop` is the integration branch (PR required, no review). `main` is releases only (1 review).

## Identity and security

- Use the maintainer’s Git identity and the `LucaGiardi20` GitHub account. Verify `gh api user -q .login` returns `LucaGiardi20` before any `gh` write.
- Never use a second GitHub account, add a `Co-authored-by` trailer for it, or run `gh auth switch`.
- Never use `--admin`, `--no-verify`, force-push to shared branches, or bypass branch protection.
- Never commit `.env`, secrets, tokens, personal phone numbers or email addresses. Only `.env.example`.

## Ask the maintainer first

- Version bumps, tags, GitHub Releases, Docker/GHCR publishing and `develop` → `main` merges require the maintainer to say “rilascia”.
- Any Composer or npm dependency not named in the issue.
- Changes needed in `qiick/excubia-core`.
- Anything ambiguous, outside the issue's scope, or needing secrets, accounts, paid services or repo settings (branch protection, required checks, Actions secrets).

When blocked on one issue, comment on it with what is needed and move to the next.
