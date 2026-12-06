<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Fleet-V2 Finance budget reads

Finance budget reads require both feature flags. Authorized users submit a four-digit fiscal year in **Cost Analysis → Budget Analysis → Finance Budget Overview**. Opening the page and changing local Cost Analysis filters send no Finance request. Access follows the existing Budget Management view policy.

| Environment variable | Default | Purpose |
| --- | --- | --- |
| `FINANCE_INTEGRATION_ENABLED` | `false` | Master Finance feature flag |
| `FINANCE_BUDGET_READ_ENABLED` | `false` | Read-only budget capability |
| `FINANCE_EXPENSE_WRITE_ENABLED` | `false` | Controls the separate expense workflow; has no effect on budget reads |
| `FINANCE_API_BASE_URL` | Blank | Approved Finance HTTPS origin only. Leave the path, query, and fragment out. |
| `FINANCE_OUTBOUND_API_KEY` | Blank | Dedicated server-side `X-API-Key` credential with `budgets:read` |
| `FINANCE_COST_CENTER_CODE` | Blank | Set explicitly to the authorized pilot code `FLEET-01` |
| `FINANCE_API_TIMEOUT_SECONDS` | `10` | Request timeout in whole seconds, from 1 to 30 |
| `FINANCE_API_CONNECT_TIMEOUT_SECONDS` | `5` | Connection timeout in whole seconds, up to the request timeout |

Fleet issues `GET /api/v1/integrations/fleet/budgets` on the configured origin with `cost_center_code=FLEET-01`, `fiscal_year=<selected year>`, and `Accept: application/json`. The client resolves IPv4 through the system resolver, rejects nonglobal, multicast, and deprecated relay addresses, and pins a validated address to the TLS-verified hostname. It requires direct public IPv4 HTTPS egress on port 443, blocks redirects and outbound proxies, and caps the body at 1 MiB during transfer. Its separate HTTP factory keeps credentials and payloads out of shared HTTP instrumentation. Exceptions and logs omit provider diagnostics. Reads make at most two attempts for connection errors and HTTP 502, 503, or 504. Fleet reserves each attempt against a rolling 60-per-minute budget and honors `Retry-After` on HTTP 429. The request budget uses a lock-capable Laravel cache that must be shared across any replicas. The cache stores only request timestamps and cooldown metadata.

### Local verification

Keep the localhost flags off for everyday use. The focused suite enables the flags within isolated tests and uses HTTP fakes, stubbed DNS, and synthetic Finance records. It requires no credentials or localhost environment edits.

```bash
php artisan test --compact tests/Feature/FinanceHttpClientTest.php tests/Feature/FinanceBudgetProviderTest.php tests/Feature/FinanceBudgetOverviewTest.php
```

### Approved Finance origin and verification status

Finance has no separate staging environment. Its approved HostForge production origin is `https://hospital-fms-hospital-fms.hostforgeplatforms.com`. Authorization covered a controlled read-only test from Fleet localhost using the dedicated `budgets:read` key. The online Fleet integration remains disabled.

On December 4, 2026, the authenticated Phase 5 localhost smoke test made one GET for `FLEET-01`, fiscal year `2026`, and received HTTP 200 with `{"data":[]}`. Finance Budget Overview displayed “No approved Finance budgets were found for the selected year.” Both local read flags were restored to `false` afterward. Phase 5B uses offline fixtures and local database reads only.

On December 4, 2026, the Phase 6B localhost smoke test made one authenticated GET for the same cost center and year. Finance returned HTTP 200 with one approved PHP Fuel allocation. Fleet verified all 13 fields against the provider response, retained the four-decimal amount strings internally, and displayed the provider update time with its numeric UTC offset. Exact-decimal checks confirmed that allocated minus spent equaled the reported remaining balance, and remaining minus committed equaled the reported available balance. The check ran against the configured local MySQL database in read-only mode. Local budget and history snapshots matched before and after.

The adapter accepts Finance's exact four-digit fiscal-year string or the equivalent JSON integer, then stores the validated year as an integer in memory. The response must have an unpaginated `data` array, and each allocation must include all 13 confirmed fields. Other expectations include a stable identifier, nullable department and category, and a non-null RFC 3339 update timestamp. The live row confirmed an integer identifier, a string fiscal year, and a timestamp with a numeric offset. Null department and category values remain covered by HTTP fakes.

Fleet renders each approved PHP allocation separately. It uses the balances from Finance's native allocations and preserves signed four-decimal strings, including negative remaining or available balances. An invalid row rejects the entire response. Fleet uses `last_updated_at` as the provider record time. Budget reads keep local budget and HIMS data separate and have no financial write side effects.

## Finance fuel expenses

Open **Fuel & Energy Management → Fuel Transactions → View Transaction → Finance Expense**. The review-only pilot accepts verified unpaid vendor-credit fuel invoices for FLEET-01 when no Procurement PO is linked. Fleet supports receipt preparation, separate validation and authorized confirmation. Users with the required permissions can refresh Finance status, correct a returned revision, or cancel a submitted or returned expense.

All expense capabilities ship disabled. The pilot requires a dedicated expense key, immutable private receipt storage, a current ClamAV scanner, and signed evidence delivery on the approved origin. The existing Finance Budget credential stays separate. See the [Fleet fuel expense release runbook](FINANCE-EXPENSE-RELEASE-RUNBOOK.md) for the exact settings, receipt rules, operational requirements, and activation procedure.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

blabla
blabla
