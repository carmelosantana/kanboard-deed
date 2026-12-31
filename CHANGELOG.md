# Changelog

## 1.4.0 — 2026-12-31

- Pages no longer wait for domain refreshes. With Foreman installed, a background job refreshes due domains, a few
  at a time. Without it, a page visit still starts the work, but only after the page has been sent.
- `./cli deed:refresh` steps aside while Foreman is refreshing domains.
- A background refresh spends at most 30 seconds on one domain. A slower one is tried again later.
- Renewal tasks created in the background belong to Kanboard, not to the person whose visit started the refresh. Every
  project's automatic actions apply to them.
- Only one refresh of the due domains runs at a time.
- Deed follows only the renewal task it linked itself. If a refresh is cut off while creating one, the next refresh
  creates a new task.
- Adding or assigning a domain without a project needs write access to the default project, because its renewal tasks go
  there. Managers without that access choose a project on the Add domain and Bulk add pages.

## 1.3.1 — 2026-12-19

- Test stacks can send every registry request to one local server with `DEED_FIXTURE_URL`, read from php-fpm's
  environment only. Unset, nothing changes. The directory screenshots use it so they need no internet.

## 1.3.0 — 2026-12-19

- Added MCP tools for agents, with McpServer 0.7.0 or later: list and read watched domains, add, refresh and assign them, and look up a
  domain, IP address or ASN. They follow the pages' access rules. Removing a domain stays on the Domains page.
- A second request that repeats installation now skips existing tables.

## 1.2.1 — 2026-12-11

- Row headers read as part of their row, fact labels are muted, and lookup results use the same facts grid.

## 1.2.0 — 2026-12-01

- Moved Deed's settings page to Harbor's settings kit.
- Applied Harbor's `data-table`, `pill`, and `status` slots to the watchlist, expiry badges, and refresh status.
- Styled domain detail facts as a definition list and aligned Deed's styles with Harbor's D20 tokens.
- Scoped Harbor's settings and ops assets to the Deed routes that use them.
- Harbor 2.3.0 recommended, not required. All pages work with core Kanboard markup when Harbor is absent.
- This release contains no security-relevant changes.

## 1.1.1 — 2026-12-01

The first 1.1 release. It carries 1.0.2's security fixes, and the API follows the same project rules.

- Added seven JSON-RPC procedures for the domain watchlist and RDAP lookups, available to app managers and administrators.
  They apply the Domains page's project rules: linking and refreshing need a project manager or member role there.
- Remove now opens Kanboard's confirmation modal from the watchlist and the domain detail page.
- Bulk add, on the page and through the API, takes at most 100 domains and 16 KB of text at a time, and adds them in one transaction.
- Fixed clipped Change history numbers on phones.
- Changed the second heading on the Deed settings page to a subheading.

## 1.0.2 — 2026-11-25
- Security: a domain's project list now offers only projects where the user is a project manager or member (viewers and custom project roles are
  refused, since a custom role may forbid creating or closing tasks), and the assignee
  must be able to hold a task in that project. A renewal task whose assignee is not a project member is left
  unassigned instead of appearing on that user's dashboard.
- Security: each evaluation also unassigns an open renewal task whose owner cannot hold a task in its project,
  covering tasks created before this check and owners later removed from the project.
- Security: saving a domain with "Keep current project" and refreshing a domain now require write access to the
  linked project (or the default one a refresh falls back to) and to every project still holding an open renewal task
  for the domain, so relinking cannot reach tasks in a project the user cannot write to. A viewer, a custom-role user, a removed member or a pre-upgrade
  mapping can no longer keep the link or trigger renewal task changes there. The scheduled sweep is unchanged.

## 1.0.1 — 2026-11-25

- The settings controller is now `DeedSettingsController`. Kanboard keys access rules by short controller name,
  so the admin-only rule for Deed's `SettingsController` also locked other plugins' settings pages to admins.
  URLs are unchanged (`deed/settings`).

## 1.0.0 — unreleased

- Domain watchlist with add, bulk add (paste a list) and refresh now; registrar, registry and registrar expiry,
  statuses and nameservers from public RDAP, following one registrar referral.
- Daily refresh from the first page view after the refresh hour (10-second slices, resumable) and a
  `./cli deed:refresh [--domain …]` command for cron.
- One renewal task per domain per expiry cycle, due on the expiry date, with threshold comments (30/14/7 days by
  default), a "Renewed" comment and close when the expiry moves out, and no duplicates or reopened tasks.
- "Not registered" (registry 404) shown in red, with a one-time comment on an open renewal task; failures back off
  and keep the last known data, and a domain with no success for 3 days is marked stale.
- Domain detail with live DNS records and a change history.
- Lookup page for domains, IP addresses and ASNs.
- Project "Domains" page for project members; settings for default project, thresholds, refresh hour and batch size.
- SSRF guard on every RDAP request (HTTPS, public addresses only, pinned IP, redirect, size and time caps) and polite
  pacing (≥ 2 s per RDAP server, Retry-After honoured, 24 h lookup cache).
- SQLite, MariaDB/MySQL and PostgreSQL schemas.
