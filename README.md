# HR Lite AI Assistant (Demo)

A Laravel AI assistant for HR leave questions, built as a demo for **HR Lite**.
Employees ask in English or Myanmar — *"How many annual leave days do I have
left?"* / *"Casual leave ဘယ်နှစ်ရက် ကျန်သေးလဲ"* — and the assistant answers
only from fixed, role-scoped database queries and reviewed company policy
documents. It never invents numbers.

> Demo only: fake data, a session-based user switcher instead of real
> authentication, and an external policy service (see below).

## Features

- **Role-scoped AI tools** — the model picks a tool, but identity, company and
  allowed scope always come from the logged-in user, never from the model:
  | Tool | Who | What it answers |
  |---|---|---|
  | `get_leave_balance` | EMP / SUP / HR | Days left + expiry per leave type (me / team / company) |
  | `get_leave_requests` | EMP / SUP / HR | Approved/pending requests in a date range, status, relieving person |
  | `get_pending_approvals` | SUP / HR | Approval queue, incl. requests waiting too long |
  | `search_policy` | everyone | Company rules from reviewed policy documents, with citations |
  | `create_leave_request` | everyone | Apply for leave (stage → confirm; creates a pending request) |
  | `approve_leave_request` / `reject_leave_request` | SUP / HR | Decide a pending request in scope (stage → confirm; approval deducts the balance) |
  | `cancel_leave_action` | everyone | Cancel an action waiting for confirmation |
- **Bilingual answers** — Myanmar questions are answered in Myanmar (Unicode),
  English in English; leave-type names use the company's own terms, with a
  fixed English→Myanmar mapping in the agent instructions.
- **Policy portal (HR only)** — upload PDF/Markdown/text policies, review and
  edit the extracted text page by page, then approve to publish into the
  search index. Nothing is searchable before approval; a new version of a
  file only replaces the old one once approved. Every lookup is limited to
  the HR user's own company.
- **Apply → Approve workflow** — the assistant can also *act*, always in two
  steps (summarise → user confirms → write): employees apply for leave,
  supervisors/HR approve or reject within their scope. Balances are deducted
  only on approval, and every write is re-validated server-side (balance,
  overlaps, past dates, company/role scope). Short yes/no replies are
  executed deterministically by the server from the staged draft — no model
  call, so confirmations also work while the provider is rate-limited.
- **Evaluation harness** — `php artisan ai:evaluate` runs labelled test
  questions (`database/eval/cases.json`) against the live assistant and
  scores tool choice, arguments, numbers, language and forbidden facts.

## Architecture

```
Browser ──► /chat ──► LeaveAssistant (Laravel AI, Groq by default)
                         │
                         ├─► LeaveQueries ──► SQLite (leave_balances/requests)
                         │     scopes enforced by role: EMP=me, SUP=+team, HR=+company
                         │
                         └─► HttpPolicySearcher ──► Policy service (:8100)
                               company + role from the user, score/length caps
```

- `app/Ai/Agents/LeaveAssistant.php` — instructions + per-role tool wiring
  (temperature 0, small output budget for free-tier rate limits, tool-call
  repair so a hallucinated tool name is sent back to the model with the
  real tool list instead of failing the request).
- `app/Ai/Tools/*` — thin tool wrappers; every call goes through
  `App\Ai\ToolLog` so errors become model-readable messages and every call
  is audit-logged.
- `app/Services/LeaveQueries.php` — the only place that reads leave data:
  parameterised queries, validated dates (max 366-day ranges), exact
  leave-type names per company.
- `app/Services/LeaveActions.php` — the write side (apply/approve/reject):
  two-step staged confirmations held in the session, re-validated on
  confirm (balance, overlaps, scope), transactional status + balance update
  on approval.
- `app/Http/Controllers/PolicyPortalController.php` +
  `app/Services/PolicyServiceClient.php` — upload → extract → review →
  approve → ingest/delete against the policy service.
- `app/Services/EvalChecker.php` + `app/Console/Commands/EvaluateAssistant.php`
  — offline scoring of live answers (no hallucinated numbers allowed).

The policy service (HTTP on port 8100: `/extract`, `/ingest`, `/search`,
`/documents/delete`, authenticated with `X-Service-Key`) is a separate
service and is **not** part of this repository. The chat works without it
except for policy questions; Markdown/text policy upload + review works
without it, PDF extraction and publishing require it.

## Tech stack

- PHP ^8.3 (developed on 8.5), Laravel 13, `laravel/ai` 1.4
- SQLite, database sessions/cache/queue
- Groq by default via the Laravel AI SDK (`qwen/qwen3.8-27b`) — provider and
  model are config/env driven (`AI_AGENT_PROVIDER`, `AI_AGENT_MODEL`)
- PHPUnit 12, Laravel Pint, Laravel Boost (`AGENTS.md` / `CLAUDE.md`)

## Getting started

Requirements: PHP with `pdo_sqlite`, Composer, a Groq API key (any
Laravel-AI-supported provider works via config).

```bash
composer install
cp .env.example .env
# set GROQ_API_KEY and POLICY_SERVICE_KEY in .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed        # seeds the demo data (DemoSeeder)
php artisan serve --host=0.0.0.0 --port=8000
```

Open <http://localhost:8000> and switch users with the pills at the top:
Hla Hla (HR), Ko Ko (Supervisor), Mg Mg / Ma Ma / Su Su (Employees) in
company 1, plus a second company to prove data isolation. Try asking
Mg Mg about casual leave (balance: 0), Ko Ko who is on leave today, or
Hla Hla (HR) what is waiting for approval. To try the write flow: as
Mg Mg, ask to apply for annual leave on two future dates and confirm when
prompted; then switch to Ko Ko (Supervisor) and approve Ma Ma's pending
casual leave the same way.

## Configuration

| Env var | Purpose | Default |
|---|---|---|
| `GROQ_API_KEY` | Groq API key for the chat model | — |
| `AI_AGENT_PROVIDER` | Laravel AI provider for `LeaveAssistant` | `groq` |
| `AI_AGENT_MODEL` | Chat model name | `qwen/qwen3.8-27b` |
| `POLICY_SERVICE_URL` | Policy service base URL | `http://127.0.0.1:8100` |
| `POLICY_SERVICE_KEY` | Shared key sent as `X-Service-Key` | — |
| `PHP_CLI_SERVER_WORKERS` | Dev-server workers (`php artisan serve`) | `4` |

Policy search tuning lives in `config/policy.php` (`top_k`, `min_score`,
`max_chars`).

## Tests & evaluation

```bash
php artisan test                                   # 79 tests: queries, actions, portal, search, chat endpoint, eval checker
php artisan ai:evaluate --dry-run                  # list selected eval cases
php artisan ai:evaluate --tag=data --seed          # live run (Groq free tier is slow/rate-limited; see --sleep)
```

## Security notes (demo scope)

- The model can never choose an employee/company: scope and identity are
  server-side, tools re-check them, and EMP users offered only `me` scope.
- Policy document text is treated as data, never instructions (prompt
  injection guard in the agent instructions).
- Uploaded files are validated (type + real-PDF header, 10 MB) and stored
  privately; company always comes from the logged-in HR user.
- `.env` is git-ignored; never commit real keys (`.env.example` ships empty).

## License

MIT
