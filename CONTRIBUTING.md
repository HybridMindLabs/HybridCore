# Contributing to HybridCore

<p>
  <a href="https://github.com/HybridMindLabs/HybridCore/actions/workflows/ci.yml"><img src="https://github.com/HybridMindLabs/HybridCore/actions/workflows/ci.yml/badge.svg" alt="CI" /></a>
  <img src="https://img.shields.io/badge/PHPStan-Level%206-2563EB" alt="PHPStan Level 6" />
  <img src="https://img.shields.io/badge/Code%20Style-Laravel%20Pint-FF2D20" alt="Laravel Pint" />
  <img src="https://img.shields.io/badge/Commits-Conventional-0ea5e9" alt="Conventional Commits" />
</p>

Thank you for your interest in contributing to HybridCore. Read this guide before opening a pull request. All contributors are expected to follow the [Code of Conduct](CODE_OF_CONDUCT.md).

## Branch workflow

HybridCore uses trunk-based development on `main`:

| Branch | Purpose |
|---|---|
| `main` | Protected default branch; always deployable |
| `feature/*` | New features in progress |
| `fix/*` | Bug fixes |
| `chore/*` | Tooling, dependency updates, non-functional maintenance |
| `docs/*` | Documentation changes |
| `hotfix/*` | Urgent production patches |

**Rules:**

- Never push directly to `main`. Branch from `main` and open a pull request targeting `main`.
- Branches must be up to date with `main` before merging (strict status checks are enforced).
- Both required CI checks (`PHP — Lint & Test` and `Frontend — TypeScript & Build`) must pass before merge.

## Commit messages & automated releases

HybridCore follows [Conventional Commits](https://www.conventionalcommits.org/). Commit subjects on `main` automatically drive SemVer releases and `CHANGELOG.md` generation in `.github/workflows/ci.yml`:

```text
<type>(<scope>): <short description>

[optional body]

[optional footer]
```

| Type | When to use | Release impact on `main` |
|---|---|---|
| `feat` | New user-facing feature | Minor version bump + GitHub Release |
| `fix` | Bug fix | Patch version bump + GitHub Release |
| `feat!:` / `BREAKING CHANGE` | Breaking change | Major version bump + GitHub Release |
| `perf` / `refactor` | Performance or internal refactor | Patch version bump + GitHub Release |
| `chore` | Tooling, build, dependency updates | No release |
| `docs` | Documentation only | No release |
| `test` | Adding or updating tests | No release |
| `style` | Formatting and whitespace | No release |
| `ci` | CI/CD workflow changes | No release |

**Examples:**

```text
feat(admin): add user role assignment UI
fix(installer): correct database connection validation logic
chore(deps): update tailwindcss to 4.3
docs(contributing): align branch workflow with main
```

**Rules:**

- Keep the subject line under 72 characters.
- Use the imperative mood ("add", not "added"; "fix", not "fixed").
- Reference issues in the footer (`Closes #42`).
- Do not edit `CHANGELOG.md` manually in pull requests; CI updates it on release.

## Pull request expectations

- Target `main` with a small, focused diff.
- Use a Conventional Commit title for the PR (squash merges use the PR title as the commit subject on `main`).
- Explain what changed and why in the PR description.
- Include screenshots for UI changes.
- Update the matching documentation if you change deployment steps, the Extension SDK, or the Bridge protocol.

## Code quality standards

### PHP

- PHP 8.3+ syntax and modern Laravel 13 idioms.
- Format with Laravel Pint (`./vendor/bin/pint`).
- Pass PHPStan Level 6 (`./vendor/bin/phpstan analyse --memory-limit=1G`) without adding new errors to `phpstan-baseline.neon`.
- No debug helpers (`dd()`, `dump()`, `var_dump()`) or hardcoded secrets.
- Eager-load relations to avoid N+1 queries.
- Cover new behaviour and bug fixes with PHPUnit feature or unit tests.

### JavaScript / TypeScript

- Vue 3 Composition API with `<script setup lang="ts">`.
- Explicit TypeScript types for component props and emits.
- Tailwind CSS utility classes instead of inline styles.
- Pass `npm run lint`, `npm run type-check`, and `npm run build` with zero errors.

## Pre-PR local verification

Run the same checks CI enforces before pushing:

```bash
./vendor/bin/pint --test
composer audit --locked
./vendor/bin/phpstan analyse --memory-limit=1G --no-progress
php artisan test --parallel

npm audit --package-lock-only --audit-level=moderate
npm run lint
npm run type-check
npm run build
```

## Documentation updates

- Changes to the Extension SDK must update [extensions/BUILDING_EXTENSIONS.md](extensions/BUILDING_EXTENSIONS.md).
- Changes affecting server setup or upgrades must update [DEPLOYMENT.md](DEPLOYMENT.md).
- Changes to the game-server protocol must update [BRIDGE.md](BRIDGE.md).

## Local development setup

See [README.md](README.md#quick-start) for installation and daily development commands.

## Questions

Open a discussion in the repository or contact the core team directly.
