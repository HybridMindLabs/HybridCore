# Security Policy

<p>
  <a href="https://github.com/HybridMindLabs/HybridCore/actions/workflows/security-audit.yml"><img src="https://github.com/HybridMindLabs/HybridCore/actions/workflows/security-audit.yml/badge.svg" alt="Security Audit" /></a>
  <img src="https://img.shields.io/badge/supported-0.16.x-0ea5e9" alt="Supported 0.16.x" />
  <img src="https://img.shields.io/badge/disclosure-private%20advisory-334155" alt="Private Disclosure" />
</p>

## Supported versions

| Version | Supported |
|---|---|
| `0.16.x` (latest minor) | Security patches provided |
| `< 0.16.0` | Not supported |

Security patches target the latest released minor version. Keep your installation up to date via `php artisan hybridcore:update` or **Admin → System → Updates** (see [DEPLOYMENT.md](DEPLOYMENT.md#9-upgrading)).

## Built-in security controls

| Area | How HybridCore protects your installation |
|---|---|
| Authentication & 2FA | TOTP 2FA, WebAuthn/Passkeys, brute-force account lockout, new-device sign-in alerts, and configurable mandatory-2FA policy for staff with a grace period. |
| Destructive admin actions | Sudo mode requires password re-confirmation every 15 minutes before deleting users, issuing refunds, managing API tokens, restoring backups, or running updates. |
| Tokens & credentials | API tokens and Game-Server Bridge tokens are stored only as SHA-256 hashes (plaintext shown once). OAuth provider secrets are stored encrypted in the database. |
| Audit trail | Sensitive settings changes and admin actions are recorded with actor, timestamp, and old/new diffs while secrets are redacted automatically. |
| Safe updates | Self-updates run pre-flight checks, take a `mysqldump` backup before migrating, roll back on failure, and support GPG commit verification (`HYBRIDCORE_REQUIRE_SIGNED_UPDATES=true`). |
| Automated audits | CI runs `composer audit` and `npm audit --audit-level=moderate` on every pull request, and a scheduled GitHub Action audits locked dependencies daily. |

## Reporting a vulnerability

**Do not report security vulnerabilities through public GitHub issues, pull requests, or discussions.**

If you discover a security vulnerability in HybridCore, report it privately to the core team:

- Open a [GitHub Security Advisory](https://github.com/HybridMindLabs/HybridCore/security/advisories/new) using private vulnerability reporting on this repository.
- Alternatively, contact the maintainers directly via the email listed in the repository profile.

Include as much detail as possible:

- Description of the vulnerability
- Steps to reproduce
- Potential impact assessment
- Suggested fix (optional)

We acknowledge reports within 72 hours and coordinate a responsible disclosure timeline with you.

## What should not be disclosed publicly

Never disclose the following before a fix is released:

- Authentication bypass vulnerabilities
- Privilege escalation vulnerabilities (such as gaining admin access from a regular user account)
- Remote code execution (RCE) vulnerabilities
- SQL injection vulnerabilities
- Cross-site scripting (XSS) vulnerabilities that bypass admin-only trust boundaries
- Installer security flaws that could allow re-installation by an attacker
- Extension or theme loading vulnerabilities that allow arbitrary code execution
- Marketplace or licensing bypass vulnerabilities

## Security expectations for extensions

HybridCore extensions are installed by administrators and execute with full application privileges alongside core code. Extension developers are expected to:

- Validate and sanitise all user input before processing.
- Never store plaintext passwords or secrets in extension settings.
- Never expose internal data on unauthenticated routes without explicit authorisation.
- Use Eloquent or parameterized queries rather than interpolated raw SQL.
- Avoid obfuscated code that hides behaviour from reviewers.
- Declare all routes, permissions, and database tables cleanly so administrators can audit them.

HybridCore validates ZIP manifests and prevents zip-slip path traversal on import, but does not perform automated security reviews of third-party PHP code. Only install extensions from authors you trust.

## Security expectations for themes

Themes control the public-facing UI only. Theme developers are expected to:

- Never include PHP logic that executes arbitrary code.
- Never include JavaScript that exfiltrates user data.
- Never embed third-party scripts undeclared in `theme.json`.
- Render all user-generated content with proper escaping.

## Security expectations for marketplace packages

Once the marketplace launches, submitted extensions and themes will be subject to:

- Manual review before public listing
- Automated static analysis scans
- Cryptographic signing verified on install
- Removal and automated revocation if a security issue is confirmed
