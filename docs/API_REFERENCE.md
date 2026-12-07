# Spectrum Global Analytics — API Reference (Frontend)

Complete, standalone reference for the backend REST API. You can build against this
document without the server running. It covers every endpoint: the URL, whether a
token is required, path/query params, the request body (with validation rules), and
example success and error responses.

- **Base URL (local):** `http://localhost:8000/api/v1`
- **Format:** JSON only. Send `Accept: application/json` and, for bodies, `Content-Type: application/json`.
- **Live interactive version** (when the server is up): `http://localhost:8000/docs`
  (OpenAPI at `/docs.openapi`, Postman at `/docs.postman`).

> **Calling through ngrok?** Send `ngrok-skip-browser-warning: true` on every request, or the free
> tier returns its HTML interstitial instead of your JSON (and without CORS headers, so the browser
> reports it as a CORS failure). E.g. `axios.defaults.headers.common['ngrok-skip-browser-warning'] = 'true'`.

> **Temporarily wide open (2026-08-04).** While we isolate a connectivity problem, the backend
> accepts requests from **any origin**, and the API-only lockdown that used to 404 everything
> outside `/api/v1/*` is switched off — so `/` and `/docs` respond again. Nothing about the API
> itself changed: same URLs, same payloads, same auth. Both restrictions will come back, so do
> not build anything that depends on a non-`/api/v1/*` path being reachable.
>
> **If you cannot reach the backend at all**, the cause is most likely *in front of* the
> application, not in it. The host runs Imunify360 bot protection, which answers flagged IPs
> with an HTML "One moment, please..." challenge — **carrying HTTP 200 and no CORS headers**.
> A browser preflight that hits it fails as a CORS error, which looks exactly like the API being
> down. Tell-tale sign: a response with `server: openresty` or a body containing
> `Access denied by Imunify360`. That is a server-level setting being sorted out separately —
> it is not something the frontend or the API can work around.

---

## Added — 2026-11-07 (frontend requirements: tiers, Freemium lapse, colours, article emails)

All additive for the portal. Full shapes below.

| What | Where |
|---|---|
| **`featured`**, **`description`**, **`benefits[]`**, **`isDefaultFree`** on every tier | `GET /tiers`, `GET /admin/tiers`, `PATCH /admin/tiers/{tier}` |
| **`tier_not_priced`** — unpriced tiers are omitted from public `GET /tiers` and refused on register / upgrade / downgrade / renew | `422` with `code: "tier_not_priced"` |
| **`default_free_tier_price_locked`** — the default free tier must stay at price `0` and cannot be deactivated | `PATCH /admin/tiers/{tier}` → `422` |
| **Lapse → Freemium** — a paid term that ends with no paid pending target moves onto the default free tier (`status: active`, `endsAt: null`) | `subscriptions:expire`; `GET /me/subscription` carries `downgradedFrom` |
| **`color`** on every component (design-token key `component-1` … `component-12`) | `GET /catalog/components`; `PATCH /admin/vault/components/{component}` |
| **New-article emails** + preference API | `GET`/`PATCH /me/notification-preferences`; publish triggers mail; signed unsubscribe URL |

**Defaults / contracts the frontend can rely on:**

- Exactly one tier has `isDefaultFree: true` (seeded Freemium). Identify the free landing tier by this flag, never by name.
- At most one tier has `featured: true`. Setting `featured: true` on another clears the previous.
- `billingPeriod` is only `"monthly"`.
- Upgrade / downgrade compare numeric list `price` in the **same** list currency; keep all active tiers on one currency.
- Metered `monthlyLimit` = products (articles) per component per **calendar month**.
- Freemium subscriptions have `endsAt: null` and never lapse into “no access”.
- `pendingTier` is a full `TierResource` (always includes `publicId` when not null).

---

## Nothing changed for you — 2026-12-07 (long-form generation)

Six products — Essay, Book, Research Paper, Close-Circuit Brief, White Paper
and Crisis Simulation — are now written in stages by a researching model and
corrected by an audit pass instead of a full rewrite.

**No API change at all.** No new statuses, no new endpoints, no new or
renamed fields, no change to any payload. The stages are internal: a book
shows as `generating`, its audit as `qa_running`, its corrections as
`revising`, and then `awaiting_proofreading`, exactly as a Daily Brief does.
The document still arrives as one Markdown string in `body`.

Two things worth knowing anyway:

| What | Why it matters to you |
|---|---|
| These documents are long — a book is about 165 pages, roughly 590 KB of Markdown | `body` is much larger than before. Building a PDF in the browser took ~234 seconds and ~1.5 GB in our test, so the download button may struggle on phones. Tell us if this starts to matter and we will build book PDFs server-side |
| `qaResult` now carries a plain-language list for the proofreader | Failed checks, corrections that could not be applied, unresolved `[UNVERIFIED]` markers. Same field, same type — just more useful to show |

Document formatting is normalised before storage so the existing parser and
PDF component keep working: no duplicate cover title, no numbered section
headings, no raw Markdown links, no `# Front Matter` headings.

Backend detail is in `docs/LONGFORM_GENERATION.md`.

---

## Added — 2026-10-22 (Abstract Papers, downgrades, welcome mail)

All additive — no endpoint changed shape, nothing was removed.

| What | Where |
|---|---|
| **New component: Abstract Papers (`AP`)** — every published abstract in one listing, each naming the product it belongs to. It generates nothing of its own. | `GET /catalog/abstracts`, and `GET /catalog/components/AP/products` |
| **New:** `isVirtual` on every component object — `true` only for Abstract Papers | `GET /catalog/components` |
| **New:** schedule a **downgrade**, effective at the end of the paid term | `POST /me/subscription/downgrade` |
| **New:** cancel a scheduled downgrade | `DELETE /me/subscription/downgrade` |
| **New:** `pendingTier` + `pendingTierEffectiveAt` on every subscription object | `GET /me/subscription`, `GET /auth/me`, `GET /dashboard` |
| **New:** every subscriber — freemium included — is emailed a welcome on sign-up | no API change |

**For the tier picker.** Between upgrade and downgrade you can now offer every tier: send a
higher-priced target to `POST /me/subscription/upgrade` (returns `202` + payment instructions) and a
lower-priced one to `POST /me/subscription/downgrade` (returns `200`, no payment). Sending the
subscriber's **current** tier to downgrade cancels a scheduled one, so a single picker needs no
separate "cancel" control.

---

## Added — 2026-10-20 (LLM health, QA gate, audit detail)

Three changes. The first two are additive; the third changes the shape of one endpoint's rows
while keeping every key it used to return.

| What | Where |
|---|---|
| **New:** measured LLM health — status, 24h traffic, latency and the recent failures per provider | `GET /admin/analytics/llm-health` — see [LLM health](#llm-health-131) |
| **New:** a QA verdict gate. A failed audit is sent back to the model to be rewritten, and a document that cannot pass never reaches the vault | task statuses `revising` / `qa_failed`, `qaVerdict`, `qaRound`, `qaReviews[]` — see [Quality control gate](#quality-control-gate--failed-audits-never-reach-the-vault) |
| **New:** override a QA verdict a proofreader disagrees with | `POST /admin/tasks/{task}/qa-override` |
| Audit log entries now carry a field-level diff, the actor, the subject's label and where the change came from | `GET /admin/audit-logs` — see [Audit log](#audit-log-fr-40) |

**What a frontend has to do about it:**

1. **LLM health panel** — the endpoint exists; drop `NEXT_PUBLIC_LLM_HEALTH_DEMO`.
2. **Task board** — handle two new statuses. `revising` needs no action from anyone (the document
   is being rewritten and will move on by itself); `qa_failed` needs the override action or
   nothing. Both appear in the `status` filter.
3. **Vault** — `qa_failed` products are not listed any more, and the component `productsCount`
   excludes them. Nothing to change unless you want a "rejected by QA" view, which is
   `?status=qa_failed`.
4. **Audit log** — `description` is now `event`, and the rows carry `summary`, `changes[]`,
   `subject` and `causer` as an object. `properties` and the `meta.currentPage` keys are unchanged,
   so an existing screen keeps working until you upgrade it.

## Added — 2026-10-01 (analytics-portal pass)

Additive only — nothing here changes or removes an existing field.

| What | Where |
|---|---|
| `averageRating` + `ratingsCount` on a **Component** | `GET /catalog/components`, `GET /admin/vault/components` |
| `wordCount` + `readMinutes` on every product shape | listings, preview, full product, task board, vault |
| `status`, `isHidden`, `readsCount` on each **vault row** | `GET /admin/vault/components/{component}/products` |
| **New:** one product in full for staff, any status | `GET /admin/vault/products/{product}` |
| `createdBy: { publicId, name }` on a **Topic** | `GET`/`POST /admin/topics` |
| `description` on a **Role**, settable on create/update | `/admin/roles` |
| **New:** a subscriber's own reading/rating totals | `GET /me/stats` |

Already present before this pass, in case a stale copy of this file said otherwise:
`byline`, `averageRating`/`ratingsCount` (note the **plural** `ratingsCount`) and `code` on every
product shape including listings; `product.code` on the task board list; `joinedAt` on subscriber
rows.

## ⚠️ Breaking changes — 2026-08-25 (client prompt pack)

**The nine components have new codes.** The placeholder `A1`–`A9` set is replaced by the nine
product types in the client's finalised prompt pack. This is the second scope change this month;
the pillar removal below still applies.

| Old | New code | Name |
|---|---|---|
| `A4` | **`DB`** | Daily Strategic Intelligence Analytics Brief |
| `A5` | **`WH`** | Weekly Strategic Intelligence Analytics Highlights |
| `A6` | **`MF`** | Monthly Strategic Intelligence Analytics Focus |
| — *(new)* | **`CC`** | Monthly Sovereign Close-Circuit Brief |
| `A2` | **`ES`** | Analytics Essay Series |
| `A3` | **`BS`** | Analytics Book Series |
| `A7` | **`RP`** | Strategic Analytics Research Papers |
| `A8` + `A9` | **`WP`** | Analytics White Papers *(Corporate and Governmental merged — the client supplies one WP prompt)* |
| — *(new)* | **`HM`** | High Magnitude Crisis Simulation Project |
| `A1` | **removed**, then back as **`AP`** on 2026-10-22 | Abstract Papers — still has no prompt, because it writes nothing: it now carries every *other* component's published abstracts. See the 2026-10-22 note above |

| What changed | Do this instead |
|---|---|
| Component codes `A1`–`A9` | Use the codes above. `{component}` still accepts a `publicId` **or** a code (`GET /catalog/components/DB/products`) |
| **Product code format** — was `SGA.A4.2026-08.017` | Now **`SGA.DB.001.08.26`** — `SGA.{ref}.{seq}.{MM}.{YY}`. This is the client's own `[DOCUMENT_REF]` format, and it is the reference printed *inside* the document. Treat it as an opaque display string |
| Products gained **`byline`** | A one-line subtitle under the title. May be `null` on older products |
| `POST /admin/tasks/{task}/proofread` takes **`body` only** | Title and byline are set when the product is created; the **abstract is derived from the body** by the server. Sending anything else is ignored — see [Task Board](#task-board--proofreading-workflow-fr-4445-184) |
| `POST /admin/topics` — `prompt_text` and `qa_prompt_text` are now **optional** | Omit them to use the component's client-supplied prompt. Send them only to override |

> **Three components' reference token differs from their catalogue code**: `BS`→`BK`, `CC`→`CB`,
> `HM`→`CS`. So a Book Series product's code reads `SGA.BK.001.08.26` while its component code is
> `BS`. That is the client's specification, not a bug — always route on the component `code` (or
> `publicId`), never by parsing a product code.

### Additions

| New | Where |
|---|---|
| **Star ratings** — `GET`/`PUT`/`DELETE /products/{product}/rating` | [Product ratings](#product-ratings) |
| `averageRating` + `ratingsCount` on product payloads | [Product ratings](#product-ratings) |
| **Four analytics charts** — subscribers by location, most-read products, product ratings, rejections | [§10 Analytics](#analytics-fr-42) |
| **Unattended generation** — the daily, weekly and monthly products now commission their own topics | [§12 The content lifecycle](#12-the-content-lifecycle-how-products-appear) |

---

## ⚠️ Breaking changes — 2026-08 scope change

**Pillars are gone.** The client removed the top level of the catalogue. Components are now
the entry point, there are **nine** of them (globally unique codes — see the 2026-08-25 table
above for the current set), and each has its own assigned LLM. Everything below is a contract change — re-read this section before your next
integration pass, then work through the [migration checklist](#frontend-migration-checklist).

| What changed | Do this instead |
|---|---|
| `GET /catalog/pillars` — **removed** | `GET /catalog/components` — a flat list of 9 |
| `GET /catalog/pillars/{pillar}/components` — **removed** | `GET /catalog/components` |
| `GET /admin/vault/pillars` — **removed** | `GET /admin/vault/components` |
| `GET /admin/vault/pillars/{pillar}/components` — **removed** | `GET /admin/vault/components` |
| `GET /admin/analytics/products-by-pillar` — **removed** | `GET /admin/analytics/products-by-component` (keys are now `component` + `code`) |
| No `pillar` object appears on any component, topic or product payload | Read `component` directly |
| `POST /admin/topics` no longer accepts `pillar` | Send `component` alone |
| `{component}` accepts a component **code** (`DB`) as well as a `publicId` | — |
| Products lost `firstParagraph` | Read **`abstract`** — derived server-side from the document's own Executive Summary at the `/proofread` step |
| Products gained **`code`** (now `SGA.DB.001.08.26`) | Show it wherever you show a title |
| A third content level: **`redactedBody`** | See [the content ladder](#the-content-ladder) |
| Task board gained the status **`awaiting_redaction`** and two actions | See [Task Board](#task-board--proofreading-workflow-fr-4445-184) |
| **Approving no longer publishes.** Approved products go live on a scheduled FIFO release | See [§12](#12-the-content-lifecycle-how-products-appear) |

### Additions

| New | Where |
|---|---|
| **Transaction history** — `GET /admin/transactions` and `/{transaction}`, gated by the new `view transaction history` permission | [§9 Transaction history](#transaction-history-fr-42) |

### Earlier changes

| Change | Where |
|---|---|
| Admins can **create roles and set what each grants**; admin-portal access is **permission-based per section**, not role-based | [§9 Permissions & access control](#permissions--access-control), [Roles & permissions](#roles--permissions-fr-39) |
| `/admin/users` is **staff-only** — subscriber ids return `404`, and `subscriber` is not assignable | [§9 Users & roles](#users--roles) |
| Components carry **`productsCount`** so you can badge them before opening | [§7 Public Catalogue](#7-public-catalogue-endpoints) |
| **`GET /auth/me`** — role-agnostic session rehydration; use it instead of `/me`, which is subscriber-only | [§6 Authentication](#6-authentication-endpoints) |
| `UserResource` carries `permissions` and `directPermissions` alongside `roles` | [§9 Permissions & access control](#permissions--access-control) |
| Subscription **renew** and **upgrade** endpoints | [§8](#8-subscriber-portal-endpoints) |

---

## Frontend migration checklist

The table above is *what the API does now*. This is *what you have to change*, ordered by blast
radius. Items marked **silent** are the dangerous ones: nothing errors, the UI just goes blank or
shows the wrong thing.

### 1. Delete the pillar level from routing and navigation — **large**

The catalogue is one level shallower. Any route like `/pillars`, `/pillars/:pillarCode`, or
`/pillars/:pillarCode/components/:componentId` collapses to `/components` and
`/components/:componentCode`.

- The pillar list page, the pillar tile/card component, and any pillar breadcrumb segment are all
  dead code — delete them.
- Breadcrumbs go from `Home › Pillar › Component › Product` to `Home › Component › Product`.
- **Old pillar URLs will 404.** If any are already shared or bookmarked, add a redirect from
  `/pillars/*` → `/components`.
- Any pillar filter in a dropdown, sidebar or query string comes out.

Landing page: what was a 12-tile pillar grid is now a **9-tile component grid** from a single
`GET /catalog/components` call. That call also replaces the old `?include=components` round trip —
there is no nesting left to request.

### 2. Swap `firstParagraph` → `abstract` — **small but silent**

Every place you rendered `firstParagraph` now reads `abstract`. Nothing 404s; the teaser just renders
empty.

```diff
- <p>{product.firstParagraph}</p>
+ <p>{product.abstract}</p>
```

Note `abstract` **can be `null`** on an unpublished product — it is filled at the `/proofread` step,
derived from the document's own Executive Summary. Public and subscriber endpoints only ever return
published products, so it is reliably present there, but the **admin task board will show `null`**
before proofreading, and that is correct, not a bug.

### 3. Handle the third content level on `GET /products/{product}` — **medium, new feature**

The product view previously had two states. It now has three, plus the quota error. **Branch on
`locked` and `redacted`, not on which fields are present:**

```js
if (!data.locked)      → render data.body          // full access
else if (data.redacted) → render data.redactedBody  // upgrade CTA above it
else                    → render data.abstract      // locked teaser + Subscribe CTA
// plus: 403 quota_exhausted → upgrade prompt (unchanged)
```

`redacted: true` is a **new UI state** and needs a design: it is readable content behind an upgrade
prompt, not a hard lock. `meta.reason` is `redacted_access` for this case.

### 4. Show the product `code` — **small, additive**

Every product payload now carries `code` (`SGA.DB.001.08.26`). Add it to product cards, the product
header, and the admin vault/task rows — it is what staff and subscribers will quote to each other.

> Display only. **Do not put it in a URL** — routing still uses `publicId`. It *is* searchable:
> `GET /catalog/components/{component}/products?search=` matches title **or** code.

### 5. Rebuild the proofreading screen for two stages — **large, admin only**

The task board gains a status (`awaiting_redaction`) and two endpoints. The single "Approve" button
becomes a two-step flow:

| Task status | What the screen shows | Action |
|---|---|---|
| `awaiting_proofreading` | Read-only review | **Open** → `/open` |
| `in_proofreading` | Editable **body** — that is the whole form | **Submit proofread** → `/proofread` (`{ body }`), which **approves the product directly** |
| `awaiting_redaction` | Read-only body + editable **redacted body** | **Submit redaction** → `/redact` — **currently unreachable**: the redaction pass is off (`PUBLISHING_REDACTION=false`), so proofreading approves outright and no task enters this state. `/redact` returns **409** |
| `approved` | Done — waiting for release | none |

- Add a **`awaiting_redaction` column/filter** to the board, or it will look like tasks vanish
  mid-workflow. **silent**
- There is **no abstract editor**: the server lifts the public summary out of the submitted body. Do
  not prefill it from the body — that would publish the opening of the article as the teaser.
- Both new endpoints validate: `abstract` (required, ≤5000) + `body` (required), and `redacted_body`
  (required). Out-of-order calls return `409 invalid_task_transition` — same handling you already have.
- `/approve` still exists, for products that need no redaction pass — but only after `/proofread`.

### 6. Stop telling users "Approved = live" — **small, but a support-ticket generator**

Approving now queues a product for a scheduled FIFO release (hourly, oldest approval first, a fixed
batch per run). A product can sit in `approved` for a while.

- Change any "Published!" confirmation after approve to something like *"Approved — queued for
  release."*
- Expect `approved` products to appear in the **vault** but **not** the public catalogue. That gap is
  correct; make sure it doesn't get filed as a bug.

### 7. Update the admin endpoints you already call — **small**

| Was | Now |
|---|---|
| `/admin/vault/pillars` + `/admin/vault/pillars/{pillar}/components` (two calls) | `/admin/vault/components` (one) |
| `/admin/analytics/products-by-pillar` | `/admin/analytics/products-by-component` |
| Analytics row keys `{ pillar, code, productsPublished }` | `{ component, code, productsPublished }` |
| LLM map: provider `.pillars[]` | provider `.components[]` |
| `POST /admin/topics` body with `pillar` + `component` | `component` only — the topic form loses a select |

### 8. Search-and-replace sweep

Grep the frontend for each of these; every hit is a change:

```
pillar        Pillar        PILLAR
firstParagraph
products-by-pillar
vault/pillars
catalog/pillars
SGA.P            ← pillar codes like SGA.P1 hardcoded anywhere
```

### Things that did NOT change

So you don't re-test them: auth and tokens, the whole payment flow, subscriber profile /
subscription / invoices, users / roles / permissions, the audit log, hide/unhide, pagination and
envelope shapes, error codes, and `productsCount` semantics (still visible-only in public, everything
in the vault).

The `A`-prefixed codes no longer exist at all. If you hardcoded component codes anywhere — a tier
comparison table, an icon map, sort order — retarget them to the nine codes in the
[2026-08-25 table](#-breaking-changes--2026-08-25-client-prompt-pack). Pay-to-own is gone with the
old `A14`, so any purchase/pay-to-own UI is currently unreachable; the backend keeps the endpoints
wired for when the client brings it back.

---

## Table of contents

0. [⚠️ Breaking changes — 2026-08 scope change](#️-breaking-changes--2026-08-scope-change)
0b. [Frontend migration checklist](#frontend-migration-checklist) ← **start here**
1. [Core concepts](#1-core-concepts)
2. [Authentication & tokens](#2-authentication--tokens)
3. [Response conventions](#3-response-conventions)
4. [Error handling](#4-error-handling)
5. [Enums (allowed values)](#5-enums-allowed-values)
6. [Authentication endpoints](#6-authentication-endpoints)
7. [Public Catalogue endpoints](#7-public-catalogue-endpoints)
8. [Subscriber Portal endpoints](#8-subscriber-portal-endpoints)
9. [Admin Portal endpoints](#9-admin-portal-endpoints)
10. [Webhooks](#10-webhooks)
11. [The payment flow (step by step)](#11-the-payment-flow-step-by-step)
12. [The content lifecycle (how products appear)](#12-the-content-lifecycle-how-products-appear)
13. [Appendix: subscription tier matrix](#13-appendix-subscription-tier-matrix)

---

## 1. Core concepts

The platform is a subscription intelligence service with three audiences, each backed by a set of endpoints:

- **Public** — anyone, no login. Browse the catalogue and see gated previews.
- **Subscriber** — a logged-in paying (or Freemium) user. Reads full content within their tier, manages their account.
- **Admin** — internal staff. Manage content generation, proofreading, users, subscribers, analytics.

**Content hierarchy** is two levels:

```
Component  (9 of them, e.g. "Daily Strategic Intelligence Analytics Brief", code DB)
  └── Product  (the actual articles subscribers read)
```

A **Topic** is the instruction that generates Products for a given Component on a schedule. Most are
admin-created; `DB`, `WH` and `MF` commission their own — see
[Unattended generation](#unattended-generation-the-pulse-products). Each Component has its own
assigned LLM, its own prompt template supplied by the client, and its own generation queue.

The nine components, in `sortOrder`:

| Code | Name | Ref | Cadence |
|---|---|---|---|
| `DB` | Daily Strategic Intelligence Analytics Brief | `DB` | daily, unattended |
| `WH` | Weekly Strategic Intelligence Analytics Highlights | `WH` | weekly, unattended |
| `MF` | Monthly Strategic Intelligence Analytics Focus | `MF` | monthly, unattended |
| `CC` | Monthly Sovereign Close-Circuit Brief | `CB` | admin-triggered |
| `ES` | Analytics Essay Series | `ES` | admin-triggered |
| `BS` | Analytics Book Series | `BK` | admin-triggered |
| `RP` | Strategic Analytics Research Papers | `RP` | admin-triggered |
| `WP` | Analytics White Papers | `WP` | admin-triggered |
| `HM` | High Magnitude Crisis Simulation Project | `CS` | admin-triggered |

**Ref** is the token that appears in a product's `code` and in the document's own reference line.
It differs from the catalogue code for `BS`, `CC` and `HM` — route on the code, never on the ref.

### The content ladder

Every product carries up to three levels of content. Which one you receive depends on the caller's
entitlement — the field that is absent is genuinely not in the response, so you cannot leak it by
accident:

| Caller | Field served | `locked` |
|---|---|---|
| Visitor, or a subscriber with no active subscription | `abstract` | `true` |
| Subscriber whose tier **denies** this component, or whose metered quota is spent, **and** an approved redaction exists | `redactedBody` (plus `abstract`, and `redacted: true`) | `true` |
| Subscriber within their tier allocation | `body` (plus `abstract`) | `false` |

If the tier withholds the document and there is **no** approved redaction, an exhausted metered
quota is still a `403 quota_exhausted`; a denied allocation still returns the abstract alone.

The **`abstract` is written by a proofreader, never by the LLM.** A freshly generated product has a
`body` but no `abstract`, and cannot be published until one exists.

**Everything is addressed by `publicId`** — an opaque UUID like `9b1f...`. Internal numeric IDs are never exposed. Wherever a URL shows `{component}`, `{product}`, `{invoice}`, etc., you pass the `publicId`. `{component}` additionally accepts the component **code** (`DB`).

Separately, every product has a human-readable **`code`**: `SGA.{ref}.{sequence}.{MM}.{YY}`,
e.g. `SGA.DB.001.08.26`. `{ref}` is the component's reference token, and the sequence restarts each
month within each component. This is the client's `[DOCUMENT_REF]` format — the same string the
document prints as its own reference. It is unique and safe to display, but it is **not** a URL
identifier — use `publicId` for that, and note that a product will **404** if you route on `code`.

---

## 2. Authentication & tokens

Auth uses **bearer tokens** (Laravel Sanctum). There are no cookies or CSRF to manage for the API.

**How to get a token:**
- `POST /auth/login` returns a `token`.
- `POST /auth/register` on a **Freemium** tier returns a `token` immediately (no payment). Paid tiers do **not** return a token until payment completes and the user logs in.

**How to use it:** send this header on every authenticated request:

```
Authorization: Bearer 12|Xy9AbC...the-token-string
```

**What a token can reach:**
- A **subscriber** token works on Subscriber endpoints only. Any `/admin/*` endpoint returns `403`.
- A **staff** token reaches the parts of `/admin/*` its permissions allow — see [Permissions & access control](#permissions--access-control). Of the Subscriber portal endpoints it can use only its own profile and password (`GET`/`PATCH /me`, `PUT /me/password`); the rest are subscriber-role-only and return `403`.
- Use the `portal` field from the login response (`"subscriber"` or `"admin"`) to decide where to route the user after login, and the `permissions` array to decide which admin navigation to render.

**Rehydrating a session:** on page refresh you hold a token but no user object. `GET /auth/me` returns the user and their `portal` for **any** authenticated role — prefer it over `GET /me` for this, since it also tells you which portal to route into.

**Logout:** `POST /auth/logout` revokes the current token.

---

## 3. Response conventions

- **Single resource:** wrapped in `data`.
  ```json
  { "data": { "publicId": "…", "title": "…" } }
  ```
- **Lists:** either a plain array under `data` (small fixed lists like components/tiers) or a **paginated** envelope:
  ```json
  {
    "data": [ { "publicId": "…" }, { "publicId": "…" } ],
    "links": { "first": "…", "last": "…", "prev": null, "next": "http://localhost:8000/api/v1/…?page=2" },
    "meta": { "current_page": 1, "from": 1, "last_page": 5, "per_page": 20, "to": 20, "total": 92, "path": "…" }
  }
  ```
- **Keys are camelCase** (`publishedAt`, `isTransactional`, `redactedBody`).
- **Dates** are strings: `"2026-07-15 12:11:57"` (datetimes) or `"2026-07-15"` (dates like invoice issue date). `null` when not set.
- **Money** (`price`, `amount`) is a decimal string, e.g. `"49.99"`. `currency` is a 3-letter code, e.g. `"USD"`.

---

## 4. Error handling

All errors are JSON. Check the HTTP status first, then `code` for domain errors.

| Status | Meaning | Body shape |
|---|---|---|
| `401` | No/invalid token on a protected route | `{ "message": "Unauthenticated." }` |
| `403` | Wrong role, or a business rule blocked you | `{ "message": "…", "code": "…", "meta"?: {…} }` |
| `404` | Not found — or content that is hidden/unpublished/not yours | `{ "message": "…" }` |
| `409` | Workflow conflict (invalid task transition) | `{ "message": "…", "code": "invalid_task_transition" }` |
| `422` | Validation failed | `{ "message": "…", "errors": { "field": ["reason"] } }` |

**Validation error example (422):**
```json
{
  "message": "The email field is required. (and 1 more error)",
  "errors": {
    "email": ["The email field is required."],
    "password": ["The password field confirmation does not match."]
  }
}
```

**Domain error `code` values you should handle:**

| `code` | Status | What it means | UI action |
|---|---|---|---|
| `quota_exhausted` | 403 | Metered monthly limit for this component reached. Body has `meta.used` / `meta.limit`. | Show "upgrade / limit reached". |
| `subscription_not_active` | 403 | No active subscription. | Prompt to subscribe/renew. |
| `payment_pending` | 403 | Login blocked: account registered but payment not completed. `meta.payment` is the latest payment. | Send back to the payment step: poll it, or retry it if `failed`. |
| `account_suspended` | 403 | Login blocked: admin suspended the account. | Show support message. |
| `invalid_task_transition` | 409 | (Admin) task board action not valid from current status. | Refresh the task, re-render available actions. |
| `product_not_proofread` | 409 | (Admin) approval refused: no proofreader has submitted the document. | Submit `/proofread` first; Approve alone cannot publish raw model output. |
| `invalid_tier_change` | 422 | Upgrade target is the same or a lower/equal-priced tier. | Only offer higher tiers; use renew for the same tier. |
| `payment_callback_mismatch` | 422 | (Webhook) callback didn't match a pending payment. | Server-to-server only. |
| `payment_callback_unauthorized` | 401 | (Webhook) callback credentials missing or wrong. | Server-to-server only. |
| `payment_not_retryable` | 409 | Retry refused: the payment is pending or paid, or a newer attempt exists. | Poll the latest payment instead. |
| `tier_not_purchasable` | 422 | Selected tier is inactive/unavailable. | Refresh tiers. |
| `tier_not_priced` | 422 | Selected tier has no published price/currency. | Pick another plan; it will not appear on `GET /tiers`. |
| `default_free_tier_price_locked` | 422 | Tried to price or deactivate the default free tier. | Keep `isDefaultFree` at price `0` and active. |
| `role_escalation` | 403 | (Admin) only a System Admin may grant/revoke the System Admin role. | Hide that option for non-System-Admins. |
| `self_access_change` | 422 | (Admin) you cannot change your own roles/permissions. | Disable the control on your own row. |
| `last_system_admin` | 422 | (Admin) would remove the only System Admin. | Explain that another must be promoted first. |
| `protected_role` | 422 | (Admin) built-in roles cannot be renamed, re-permissioned or deleted. | Hide those controls when `isSystem` is true. |
| `role_in_use` | 422 | (Admin) role still assigned to users; `meta.usersCount` has the number. | Offer to reassign those users first. |

---

## 5. Enums (allowed values)

| Enum | Values | Used in |
|---|---|---|
| **UserStatus** | `pending`, `active`, `suspended` | user `status` |
| **SubscriptionStatus** | `pending`, `active`, `expired`, `cancelled` | subscription `status` |
| **PaymentMethod** | `mpesa`, `card` | register `payment_method`, payment `method` |
| **PaymentStatus** | `pending`, `successful`, `failed` | payment `status` |
| **PaymentFailureReason** | `gateway_error`, `expired`, `declined`, `amount_mismatch` | payment `failureReason` (null unless `failed`) |
| **AccessType** | `unlimited`, `metered`, `denied` | tier allocation `accessType` |
| **ProductStatus** | `draft`, `qa_failed`, `awaiting_proofreading`, `in_proofreading`, `awaiting_redaction`, `rejected`, `approved`, `published` | product `status` (admin/vault) |
| **TaskStatus** | `queued`, `generating`, `qa_running`, `revising`, `qa_failed`, `awaiting_proofreading`, `in_proofreading`, `awaiting_redaction`, `approved`, `rejected`, `published`, `failed` | generation task `status` |
| **QaVerdict** | `green`, `red`, `unknown` | task `qaVerdict`, `qaReviews[].verdict` |
| **LlmHealthStatus** | `healthy`, `degraded`, `down`, `idle` | `GET /admin/analytics/llm-health` → `providers[].status` |
| **Frequency** | `daily`, `weekly`, `monthly`, `quarterly` | topic `frequency` |
| **TransactionTier** | `premium`, `mid_range`, `standard` | Pay-to-own purchases (dormant — no transactional component is seeded) |

Subscription tiers (by name): **Freemium**, **Premium**, **Superior**, **Platinum**. Freemium is free and activates instantly; the others require payment.

---

## 6. Authentication endpoints

Base: `/auth`. No token required (except logout).

### POST `/auth/register`
Create an account on a chosen tier.

**Body**

| Field | Rules |
|---|---|
| `first_name` | required, string, ≤255 |
| `last_name` | required, string, ≤255 |
| `phone` | required, string, ≤30. On a paid tier paying by M-Pesa (the default): a Kenyan mobile, `07…`, `01…` or `+254…` |
| `email` | required, email, ≤255, unique |
| `country` | required, string, ≤100 |
| `password` | required, must match `password_confirmation`, meets default strength |
| `password_confirmation` | required, must equal `password` |
| `tier` | required, a tier `publicId` (from `GET /tiers`) |
| `payment_method` | optional, `mpesa` or `card` (only relevant for paid tiers; defaults to `mpesa`) |

**Response — Freemium tier (`201`):** account is active, token returned.
```json
{
  "message": "Account activated.",
  "data": {
    "user": {
      "publicId": "…", "firstName": "Amina", "lastName": "Odhiambo",
      "email": "amina@example.com", "phone": "+254712345678", "country": "Kenya",
      "status": "active", "roles": ["subscriber"], "joinedAt": "2026-07-15 12:00:00"
    },
    "token": "12|Xy9AbC…"
  }
}
```

**Response — Paid tier (`201`):** account pending, complete payment next (no token yet).
```json
{
  "message": "Registration received. Complete payment to activate your account.",
  "data": {
    "payment": {
      "publicId": "…", "method": "mpesa",
      "amount": "6449.00", "currency": "KES",
      "listAmount": "49.99", "listCurrency": "USD",
      "status": "pending", "failureReason": null, "paidAt": null
    },
    "instructions": {
      "type": "mpesa",
      "checkoutUrl": "https://payments.techbizafrica.com/gateway/index.html?token=5dcbf577…",
      "message": "Open the payment page and enter your M-Pesa number to receive the prompt."
    }
  }
}
```
**Branch on `instructions.checkoutUrl`, not on `type`.** Both methods normally carry one:

- `checkoutUrl` present (`mpesa` **and** `card`) — send the browser there. It is PGW's hosted payment
  page, which asks for the M-Pesa number and sends the STK push itself, or takes card details.
  PGW then returns the payer to `{subscriber portal}/payment/return/{publicId}`.
- `checkoutUrl` absent (`mpesa` only, when the backend is configured to push server-side with
  `PGW_MPESA_MODE=stk`) — show `message`; the prompt is already on the payer's phone, no redirect.
  Off by default.

`type` still says which method was chosen, for your copy and iconography. The fake gateway used
locally returns `{ type, message }` with no `checkoutUrl`, which is the same no-redirect branch.

`amount`/`currency` are what the payer is charged (KES with PGW); `listAmount`/`listCurrency` are the
tier price it was converted from. If the gateway won't start the payment, the response is still
`201`, with `payment.status: "failed"` and `failureReason: "gateway_error"`: offer a retry. See
[The payment flow](#11-the-payment-flow-step-by-step).

**Errors:** `422` validation (e.g. email taken, weak password, unknown tier, or M-Pesa chosen
without a Kenyan mobile).

---

### POST `/auth/login`
**Body:** `email` (required, email), `password` (required, string).

**Response (`200`):**
```json
{
  "data": {
    "user": { "publicId": "…", "firstName": "…", "status": "active", "roles": ["subscriber"], "subscription": { "…": "…" } },
    "token": "12|Xy9AbC…",
    "portal": "subscriber"
  }
}
```
`portal` is `"subscriber"` or `"admin"` — route the user accordingly.

**Errors:**
- `422` — wrong email/password: `{ "message": "…", "errors": { "email": ["These credentials do not match our records."] } }`
- `403 payment_pending` — registered but not paid. `meta.payment` is their latest payment (the
  `PaymentResource` shape), so the login page can resume polling it or offer a retry.
- `403 account_suspended` — suspended by an admin.

---

### GET `/auth/me`  *(requires token — any role)*
Current session ("who am I"). Works for **any** authenticated account. Call this on app boot / page
refresh to rehydrate the user and decide which portal to route into (the `portal` field is the
redirect signal, same as in the login response). `GET /me` returns the same user without `portal`.

**Response (`200`):**
```json
{
  "data": {
    "user": {
      "publicId": "…", "firstName": "…", "lastName": "…", "email": "…", "phone": "…", "country": "…",
      "status": "active", "joinedAt": "2026-07-15 12:00:00",
      "roles": ["admin"],
      "permissions": ["access admin portal", "manage users", "…"],
      "directPermissions": [],
      "subscription": null
    },
    "portal": "admin"
  }
}
```
- `portal` is `"admin"` for any staff account (any role other than `subscriber`) or `"subscriber"` otherwise. It is the redirect signal.
- `permissions` is the effective list — render your admin navigation from it, together with the [permission table](#permissions--access-control).
- `subscription` is `null` for staff and for subscribers without an active subscription.

**Errors:** `401` without a token.

---

### POST `/auth/logout`  *(requires token)*
Revokes the current token. **Response (`200`):** `{ "message": "Logged out." }`

---

### POST `/auth/forgot-password`
**Body:** `email` (required, email).
**Response (`200`):** `{ "message": "If that email address is registered, a reset link has been sent." }`
(Always this message — it never reveals whether the email exists, and it stays the same even when
the mail server is down.)

If the address is registered, the user is emailed a link into **the frontend app they sign in to** —
the admin portal for staff, the subscriber portal for everyone else:

```
{FRONTEND_ADMIN_URL or FRONTEND_SUBSCRIBER_URL}/reset-password?token=…&email=…
```

That page should read `token` and `email` from the query string and post them, with the new
password, to `POST /auth/reset-password`. Links expire after **60 minutes**. The path is
configurable (`FRONTEND_RESET_PASSWORD_PATH`) if the page lives elsewhere.

---

### POST `/auth/reset-password`
**Body:** `token` (from the link), `email` (from the link), `password`, `password_confirmation`.
**Response (`200`):** `{ "message": "Password has been reset." }` Every existing token for the
account is revoked, so the user signs in again with the new password.
**Errors:** `422` (bad/expired token or weak password).

---

## 7. Public Catalogue endpoints

No token required. These power the marketing site and gated previews.

### GET `/catalog/components`
Lists all 9 Components plus Abstract Papers, in `sortOrder` (DB first). This is the catalogue's entry point.

**Response (`200`):**
```json
{
  "data": [
    { "publicId": "…", "name": "Daily Strategic Intelligence Analytics Brief", "code": "DB", "batch": 1, "isTransactional": false, "isVirtual": false, "sortOrder": 1, "color": "component-1", "productsCount": 3, "averageRating": 4.6, "ratingsCount": 28 },
    { "publicId": "…", "name": "Abstract Papers", "code": "AP", "batch": 3, "isTransactional": false, "isVirtual": true, "sortOrder": 10, "color": "component-10", "productsCount": 41, "averageRating": 4.4, "ratingsCount": 180 }
  ]
}
```

**`color`** — a design-token key from the portal palette (`component-1` … `component-12`), or `null`
if unset (frontend picks a fallback). Keys are unique across components and do not change when
another component is added or reordered. Admins set them with
`PATCH /admin/vault/components/{component}` (`{ "color": "component-11" }`, permission `manage vault`).

**`isVirtual`** — `true` for **Abstract Papers** only. That component writes nothing: it carries the
abstracts of every *other* component's published work. Its tile drills into an abstract listing
rather than a product listing (both `GET /catalog/abstracts` and
`GET /catalog/components/AP/products` return it), and its `productsCount` and rating span the whole
catalogue, because that is what it lists. Everything else is `isVirtual: false`.

**`productsCount`** — how many products the component holds, so you can show a badge without opening it. On every public and subscriber endpoint it counts **published, non-hidden** products, exactly the ones `/catalog/components/{component}/products` would list.

**`averageRating` / `ratingsCount`** — the component's own star rating: every rating left on its
products, averaged in one aggregate pass. Use it for the grid tile and the detail masthead; do not
average the products yourself. `averageRating` is **absent** when nobody has rated the component yet
(`ratingsCount: 0`) — absent means "no ratings", which a zero would misrender as half a star. The
public catalogue averages over published, non-hidden products only; the vault's equivalent spans
every product it lists, so the two legitimately differ.

> Both rating keys appear on the same listings `productsCount` does, and are likewise absent from a
> `component` object nested inside a product payload.

> `productsCount` appears **only** on the catalogue and vault listings. It is deliberately **absent** from the `component` object embedded inside a product payload — don't read it there, use the listing endpoint.

---

### GET `/catalog/components/{component}/products`
Published, non-hidden products under a component. **Paginated** (20/page). `{component}` = component `publicId` **or** component `code` (e.g. `DB`) — codes are globally unique now, so both work everywhere a `{component}` parameter appears.

**Query:** `search` (optional, matches product title **or** code), `page`.

**Response (`200`):**
```json
{
  "data": [
    {
      "publicId": "…", "code": "SGA.DB.001.08.26", "title": "Red Sea Chokepoint Risk Outlook",
      "byline": "M. Aldous", "excerpt": "The first 160 characters of the abstract…",
      "averageRating": 4.6, "ratingsCount": 12,
      "wordCount": 4820, "readMinutes": 22,
      "publishedAt": "2026-07-15 12:11:57",
      "component": {
        "publicId": "…", "code": "DB", "name": "Daily Strategic Intelligence Analytics Brief", "batch": 1, "isTransactional": false, "sortOrder": 1
      }
    }
  ],
  "links": { "first": "…", "last": "…", "prev": null, "next": null },
  "meta": { "current_page": 1, "last_page": 1, "per_page": 20, "total": 1 }
}
```
**`wordCount` / `readMinutes`** — the length of the full article and the reading-time estimate
(225 words a minute, rounded up, never below 1). Both are counted server-side when the body is
written, which is why a listing that carries no body can still show them. Both are **absent** on a
product whose body predates this field until it is next saved.

**`averageRating` / `ratingsCount`** — per product, on listings as well as the single-product
endpoints. Absent (not `0`) when ratings were not aggregated or none exist, same rule as the
component-level pair.

> Listings never include the body — only a short `excerpt` taken from the **abstract**. Every product embeds its `component`, so you can resolve a product's place in the catalogue from the product payload alone.

---

### GET `/catalog/abstracts`
**Abstract Papers.** Every published abstract in the catalogue, newest first, whichever component
wrote it. **Paginated** (20/page). No token.

This is the whole of the `AP` component: it generates nothing of its own, it owns no products, and
it shows abstracts only. `GET /catalog/components/AP/products` returns exactly the same payload, so
the catalogue grid can drill into every tile the same way.

**Query:** `component` (optional — a component `code` or `publicId`, e.g. `DB`), `search` (optional
— matches title **or** abstract text), `page`.

**Response (`200`):**
```json
{
  "data": [
    {
      "product": "9f1c…",
      "code": "SGA.DB.001.08.26",
      "title": "Red Sea Chokepoint Risk Outlook",
      "byline": "M. Aldous",
      "abstract": "The abstract in full — not the 160-character excerpt the product listings carry.",
      "averageRating": 4.6, "ratingsCount": 12,
      "wordCount": 4820, "readMinutes": 22,
      "publishedAt": "2026-07-15 12:11:57",
      "component": { "publicId": "…", "code": "DB", "name": "Daily Strategic Intelligence Analytics Brief", "isVirtual": false }
    }
  ],
  "links": { "…": "…" }, "meta": { "…": "…" }
}
```

**Wiring "read the full paper".** The `product` key is the `publicId` of the document the abstract
was lifted from — **not** an id of the abstract, which has no identity of its own. Open it with
`GET /products/{product}` exactly as from any other listing: that endpoint applies the caller's tier
and returns the full body, the redacted body, or the locked preview as their entitlement allows.
`component` tells you which product line it came from, which matters here because this listing mixes
all of them.

**No body is ever returned here.** `abstract` is the only prose in the payload. The listing is
public, so a visitor sees the same abstracts a subscriber does — abstracts have always been the
public preview (FR-09), which is also why no tier allocates against `AP`.

---

### GET `/products/{product}/preview`
The gated teaser for any published product (FR-09). `{product}` = product `publicId`.

**Response (`200`):**
```json
{
  "data": {
    "publicId": "…", "code": "SGA.DB.001.08.26", "title": "Red Sea Chokepoint Risk Outlook",
    "byline": "M. Aldous",
    "abstract": "The proofreader-written abstract, in full…",
    "locked": true,
    "averageRating": 4.6, "ratingsCount": 12,
    "wordCount": 4820, "readMinutes": 22,
    "publishedAt": "2026-07-15 12:11:57",
    "component": { "publicId": "…", "code": "DB", "name": "…", "batch": 1, "isTransactional": false, "sortOrder": 1 }
  }
}
```
Render the `abstract`, a lock icon, and a Subscribe button. Neither `body` nor `redactedBody` is ever present on this endpoint — `wordCount`/`readMinutes` describe the gated article without exposing a word of it. **Errors:** `404` if the product isn't published or is hidden.

---

### GET `/tiers`
Subscription tier cards for the pricing/subscription page, including per-component allocations.

Only **active and priced** tiers appear here (inactive or unpriced tiers are omitted). Every object
always carries the fields below.

`price`/`currency` is the list price (whatever currency the admin set — commonly `USD` or `KES`).
`charge` is what the payer will actually be asked for when that differs, e.g.
`{ "amount": "6449.00", "currency": "KES" }` with PGW. It is `null` for free tiers, when nothing is
converted, and when no exchange rate is configured yet.

**Response (`200`):**
```json
{
  "data": [
    {
      "publicId": "…",
      "name": "Freemium",
      "price": "0.00",
      "currency": "USD",
      "charge": null,
      "billingPeriod": "monthly",
      "isActive": true,
      "sortOrder": 1,
      "featured": false,
      "description": null,
      "benefits": [],
      "isDefaultFree": true,
      "allocations": [
        { "componentCode": "DB", "componentName": "Daily Strategic Intelligence Analytics Brief", "accessType": "metered", "monthlyLimit": 10 },
        { "componentCode": "HM", "componentName": "High Magnitude Crisis Simulation Project", "accessType": "denied", "monthlyLimit": null }
      ]
    }
  ]
}
```

- `featured` — at most one `true` (“Most popular” badge).
- `description` — short marketing copy, or `null`.
- `benefits` — string array (empty when unset). When non-empty, the portal may render it verbatim.
- `isDefaultFree` — exactly one tier; new free signups and lapsed paid accounts land here. Keep the
  price at `0`; the admin API refuses otherwise (`default_free_tier_price_locked`).
- `billingPeriod` — only `"monthly"` today.
- `accessType` — `unlimited` (no cap), `metered` (`monthlyLimit` = products per component per
  **calendar month**), or `denied`. See the [tier matrix appendix](#13-appendix-subscription-tier-matrix).

---

## 8. Subscriber Portal endpoints

**All require a subscriber token** (`Authorization: Bearer …`). Return `401` without a token, `403` with a non-subscriber token.

### GET `/dashboard`
Active subscription card + recent products.

**Response (`200`):**
```json
{
  "data": {
    "subscription": { "publicId": "…", "status": "active", "startsAt": "…", "endsAt": "…", "tier": { "name": "Premium", "…": "…" } },
    "recentProducts": [
      { "publicId": "…", "code": "SGA.DB.003.08.26", "title": "…", "excerpt": "…", "publishedAt": "…",
        "component": { "publicId": "…", "code": "DB", "name": "…", "batch": 1, "isTransactional": false, "sortOrder": 1 } }
    ]
  }
}
```
`subscription` is `null` if the user has no active subscription.

---

### GET `/me/stats`
The caller's **own** reading and rating totals, for the subscriber dashboard. Strictly about
themselves; the catalogue-wide equivalents live behind `/admin/analytics` and `view analytics`.

**Response (`200`):**
```json
{ "data": { "articlesRead": 48, "reads": 61, "ratingsGiven": 31, "averageRatingGiven": 4.3 } }
```
`articlesRead` counts **distinct** products (re-reading one article is not two), `reads` counts every
open including repeats. `averageRatingGiven` is `null` for a subscriber who has rated nothing.
**Errors:** `403` for a staff token — this is a subscriber endpoint.

---

### GET `/me`
Current user's profile.

**Response (`200`):**
```json
{
  "data": {
    "publicId": "…", "firstName": "Amina", "lastName": "Odhiambo", "email": "amina@example.com",
    "phone": "+254712345678", "country": "Kenya", "status": "active", "roles": ["subscriber"],
    "joinedAt": "2026-07-15 12:00:00",
    "subscription": { "publicId": "…", "status": "active", "startsAt": "…", "endsAt": "…", "tier": { "name": "Premium" } }
  }
}
```

### PATCH `/me`
Update profile. **Body (all optional):** `first_name`, `last_name`, `phone`, `country`, `email` (unique, ignoring self). Returns the updated user (same shape as `GET /me`).

### PUT `/me/password`  *(any authenticated user — staff included)*
Staff use this to replace the temporary password they were emailed when an admin created their account.
**Body:** `current_password` (must match existing), `password`, `password_confirmation`.
**Response (`200`):** `{ "message": "Password updated." }`. Other sessions' tokens are revoked; the current one stays valid. **Errors:** `422` if `current_password` is wrong or new password is weak.

---

### GET `/me/subscription`
Full subscription detail (tier + allocations) for the "active subscription" area.

**Response (`200`):**
```json
{
  "data": {
    "publicId": "…",
    "status": "active",
    "startsAt": "2026-10-01 00:00:00",
    "endsAt": "2026-11-01 00:00:00",
    "tier": {
      "publicId": "…",
      "name": "Superior",
      "price": "99.99",
      "currency": "USD",
      "isDefaultFree": false,
      "allocations": [
        { "componentCode": "DB", "accessType": "unlimited", "monthlyLimit": null }
      ]
    },
    "pendingTier": null,
    "pendingTierEffectiveAt": null,
    "downgradedFrom": null
  }
}
```

Freemium (and any other free tier after a lapse) has `"endsAt": null`.

**Errors:** `403 subscription_not_active` if the account has no subscription at all.

**`pendingTier` / `pendingTierEffectiveAt`** — a downgrade the subscriber has scheduled, and the
date it lands (always the current `endsAt`). Both are `null` on an ordinary subscription. When set,
`pendingTier` is a full tier object and **always includes `publicId`** (match it to `GET /tiers`,
never by name).

**`downgradedFrom`** — `{ "tierName": "Superior", "endedAt": "…" }` after a paid term lapsed onto
Freemium (or a scheduled free downgrade applied). `null` otherwise. Clear it from the UI once the
subscriber upgrades again.

---

### GET `/me/notification-preferences` / PATCH `/me/notification-preferences`
How often the subscriber wants emails when a new article is published.

**GET / PATCH response (`200`):**
```json
{ "data": { "newArticles": "daily", "components": null } }
```

| Field | Values | Meaning |
|---|---|---|
| `newArticles` | `each` \| `daily` \| `none` | One email per article, one digest a day, or off. Default when unset: **`daily`**. |
| `components` | `string[]` \| `null` | Component codes to include. `null` or omitted = every component their tier can read (not `denied`). |

**PATCH body (all optional):** `{ "newArticles": "each", "components": ["DB", "WH"] }`.

Signed unsubscribe links in the emails hit
`GET /notification-preferences/unsubscribe/{subscriber}?expires=…&signature=…` (no auth) and set
`newArticles` to `none`.

---

### POST `/me/subscription/renew`
Renew the current subscription for **another month on the same tier**. A month is added from
whichever is later — now or the current end date — so renewing early never loses remaining days.
Freemium renew confirms the open-ended free term (`endsAt` stays `null`).

**Body:** `payment_method` (optional, `mpesa` or `card`; only used for paid tiers). M-Pesa, the
default, needs a Kenyan mobile on the profile; without one this is `422` on `payment_method`: pay by
card or update the phone first.

**Response — Freemium (`200`):** renewed immediately, no payment.
```json
{ "message": "Subscription renewed.", "data": { "subscription": { "publicId": "…", "status": "active", "endsAt": null, "tier": { "name": "Freemium", "isDefaultFree": true } } } }
```

**Response — paid tier (`202`):** complete payment to finish (same pattern as sign-up).
```json
{ "message": "Complete payment to renew your subscription.", "data": { "payment": { "publicId": "…", "status": "pending", "amount": "49.99" }, "instructions": { "…": "…" } } }
```
Then poll `GET /payments/{payment}/status`; on success the term is extended. **Errors:** `403 subscription_not_active` if there's no subscription to renew.

---

### POST `/me/subscription/upgrade`
Move to a **higher tier, charged at the full price of the new tier**. The change takes effect once
payment clears, starting a **fresh one-month term** on the new tier.

**Body:** `tier` (required, target tier `publicId`), `payment_method` (optional, `mpesa`/`card`;
M-Pesa needs a Kenyan mobile on the profile, as for renew).

**Response (`202`):** always requires payment (upgrades are to a higher-priced tier).
```json
{ "message": "Complete payment to upgrade your subscription.", "data": { "payment": { "publicId": "…", "status": "pending", "amount": "199.99" }, "instructions": { "…": "…" } } }
```
Poll `GET /payments/{payment}/status`; on success the subscription switches to the new tier with a fresh month. The tier does **not** change until payment clears.

**Errors:**
- `422 invalid_tier_change` — target is the same tier (use renew) or a lower/equal-priced tier (not an upgrade). Comparison uses numeric list `price` (keep tiers on one list currency).
- `422 tier_not_purchasable` — target tier is inactive.
- `422 tier_not_priced` — target (or current) tier has no published price/currency.
- `422` validation — unknown `tier`.

> **Note:** upgrade always charges the full new-tier price (no proration). For a **lower**-priced tier use [`POST /me/subscription/downgrade`](#post-mesubscriptiondowngrade), which schedules the change for the end of the paid term instead of charging now.

---

### POST `/me/subscription/downgrade`
Move to a **cheaper tier at the end of the current term**. Nothing is charged and **nothing changes
today**: the access already paid for runs to `endsAt`, and the new tier starts from the next billing.

**Body:** `tier` (required, target tier `publicId`). No `payment_method` — there is nothing to pay
now.

**Response (`200`):** the subscription, unchanged except for its new `pendingTier`.
```json
{
  "message": "Downgrade to Freemium scheduled for 3 November 2026.",
  "data": { "subscription": {
    "publicId": "…", "status": "active", "endsAt": "2026-11-03 09:00:00",
    "tier": { "publicId": "…", "name": "Premium", "price": "49.99" },
    "pendingTier": { "publicId": "…", "name": "Freemium", "price": "0.00", "isDefaultFree": true },
    "pendingTierEffectiveAt": "2026-11-03 09:00:00"
  } }
}
```

**Cancelling.** Sending the subscriber's **current** tier cancels a scheduled downgrade and returns
`200` with `pendingTier: null` — so one tier picker covers scheduling and cancelling. `DELETE
/me/subscription/downgrade` does the same thing explicitly, and succeeds whether or not one was
scheduled.

**What happens when the term ends (`subscriptions:expire`):**

| Situation | What happens |
|---|---|
| Scheduled **free** pending tier | Applied automatically; account stays `active`, `endsAt: null`, `downgradedFrom` set. No “access closed” email. |
| **No** pending tier (plain lapse) | Moved onto the **`isDefaultFree`** tier; stays `active`, `endsAt: null`, emailed that they are now on Freemium. |
| Scheduled **paid** pending tier | Subscription **expires** until they renew into that pending tier (renew is priced against it). |

An **upgrade that is paid for cancels a scheduled downgrade** — paying to move up overtakes the
move down.

**Errors:**
- `422 invalid_tier_change` — target is a higher- or equal-priced tier (use upgrade), or is the current tier with nothing scheduled.
- `422 tier_not_purchasable` — target tier is inactive.
- `422 tier_not_priced` — target (or current) tier has no published price/currency.
- `403 subscription_not_active` — the subscription never started or has already ended; there is no term to schedule against.
- `422` validation — unknown `tier`.

---

### DELETE `/me/subscription/downgrade`
Call off a scheduled downgrade. **Response (`200`):** the subscription with `pendingTier: null`.
Succeeds whether or not one was scheduled — the outcome asked for is the outcome either way.

---

### GET `/me/invoices`
Paginated list of the user's invoices.

**Response (`200`):**
```json
{
  "data": [ { "publicId": "…", "number": "INV-2026-000001", "amount": "49.99", "currency": "USD", "issueDate": "2026-07-15", "lineItems": [ { "description": "Premium subscription (monthly)", "amount": "49.99" } ] } ],
  "links": { "…": "…" }, "meta": { "…": "…" }
}
```

### GET `/me/invoices/{invoice}`
One invoice (same object shape). **Errors:** `404` if it isn't the caller's invoice.

---

### GET `/products/{product}`  ⭐ the key content endpoint
Returns the **full document**, the **redacted document**, or the **abstract**, depending on entitlement — see [the content ladder](#the-content-ladder). `{product}` = product `publicId`.

Branch on `locked` and `redacted`, not on which fields happen to be present.

**Case A — full access (`200`):**
```json
{
  "data": {
    "publicId": "…", "code": "SGA.DB.003.08.26", "title": "…", "byline": "M. Aldous",
    "abstract": "…", "body": "…full article text…",
    "locked": false, "averageRating": 4.6, "ratingsCount": 12,
    "wordCount": 4820, "readMinutes": 22,
    "publishedAt": "…", "component": { "code": "DB", "name": "…" }
  },
  "meta": { "access": "unlimited" }
}
```
For a **metered** component the `meta` shows usage so you can render "3 of 10 this month":
```json
{ "data": { "…": "…", "locked": false }, "meta": { "access": "metered", "used": 3, "limit": 10 } }
```

**Case B — redacted access (`200`):** the tier withholds the full document (denied, or metered quota spent) **and** an approved redaction exists.
```json
{
  "data": {
    "publicId": "…", "code": "SGA.MF.001.08.26", "title": "…",
    "abstract": "…", "redactedBody": "…the separately proofread redacted document…",
    "locked": true, "redacted": true, "publishedAt": "…", "component": { "code": "MF", "name": "…" }
  },
  "meta": { "access": "denied", "reason": "redacted_access" }
}
```
Render the redacted text with an upgrade CTA above it. `body` is **not** present.

**Case C — abstract only (`200`):** denied or no active subscription, and no approved redaction.
```json
{
  "data": { "publicId": "…", "code": "…", "title": "…", "abstract": "…", "locked": true, "publishedAt": "…", "component": { "code": "MF", "name": "…" } },
  "meta": { "access": "denied", "reason": "denied" }
}
```
`reason` is `denied` or `preview_only`. Render the locked teaser + upgrade CTA.

**Case D — metered limit reached, no redaction to fall back to (`403`):**
```json
{ "message": "Monthly product limit reached for this component on your subscription tier.", "code": "quota_exhausted", "meta": { "used": 10, "limit": 10 } }
```

**Errors:** `404` if the product isn't published or is hidden.

> **Metering rule:** the limit is **per component per calendar month** — "DB max 10/month" is 10 Daily Brief products. Components no longer repeat, so there is exactly one DB. Re-reading a product you've already unlocked this month is free (doesn't consume quota again).

---

### GET `/payments/{payment}/status`  *(no token needed)*
Poll a payment while it settles. `{payment}` = payment `publicId`. Public, because a paid signup has
no token until it pays: the UUID is the key. It shares the public catalogue's limit (60/min per IP),
so poll every 3–5 seconds.

**Response (`200`):**
```json
{ "data": { "publicId": "…", "method": "mpesa", "amount": "6449.00", "currency": "KES", "listAmount": "49.99", "listCurrency": "USD", "status": "pending", "failureReason": null, "paidAt": null } }
```
Poll until `status` is `successful` (a signup can now log in) or `failed` (offer a retry). PGW never
reports an M-Pesa prompt nobody answers: the payment turns `failed` with `failureReason: "expired"`
once the payment timeout passes (30 minutes by default).

### POST `/payments/{payment}/retry`  *(no token needed)*
Start a new attempt at a **failed** payment. Body (optional): `payment_method` (`mpesa`/`card`,
defaults to the failed payment's) and `phone` (M-Pesa only: a different Kenyan number to prompt).

**Response (`202`):** the same `{ payment, instructions }` shape as sign-up, for a **new** payment
with its own `publicId`. Poll that one from now on.

**Errors:**
- `409 payment_not_retryable` — the payment is still pending, already paid, or a newer attempt exists.
- `422` — M-Pesa chosen without a Kenyan mobile.
- `429` — more than 5 retries a minute.

### Product ratings

A subscriber's own star rating of one product, 1–5. One rating per subscriber per product —
re-rating replaces it rather than stacking.

| Method | Path | Purpose |
|---|---|---|
| GET | `/products/{product}/rating` | The caller's own rating. `data` is `null` if they haven't rated — this is **not** a 404. |
| PUT | `/products/{product}/rating` | Rate or re-rate. **Body:** `stars` (required, integer 1–5). |
| DELETE | `/products/{product}/rating` | Withdraw the rating. `204`. |

**Response (`201` first time, `200` on re-rate):**
```json
{ "data": { "stars": 4, "ratedAt": "2026-08-25 14:02:11" } }
```

> **Rating requires read access.** The same entitlement check that gates the document gates the
> rating: a subscriber whose tier only ever showed them the locked abstract gets **`403`**. Show
> the star control only when the product came back with `"locked": false`, or when it came back
> redacted (`"redacted": true`) — both count as read.

**Errors:** `403` if the caller cannot read the product; `422` if `stars` is outside 1–5;
`401` for an anonymous visitor.

**Aggregates on product payloads.** `averageRating` (rounded to 2dp) and `ratingsCount` appear on
the catalogue listing, the public preview and the subscriber product view:
```json
{ "data": { "publicId": "…", "code": "SGA.DB.001.08.26", "averageRating": 4.5, "ratingsCount": 12 } }
```
Both keys are **absent** — not zero — on payloads that didn't request them, so treat a missing key
as "unknown" and `ratingsCount: 0` as "nobody has rated this yet".

---

## 9. Admin Portal endpoints

**All require a staff token.** Prefixed with `/admin`. Access is **permission-based, not role-based**: entry requires the `access admin portal` permission and each section requires its own on top of it — see [Permissions & access control](#permissions--access-control) below. Anything not granted returns `403`.

The built-in `admin` role holds all nine permissions, so an admin reaches everything here. A `System Admin` bypasses every check. Custom roles reach exactly what they were granted.

### Permissions & access control

Entry to `/admin/*` requires the **`access admin portal`** permission, and each section then requires its own:

| Section | Permission |
|---|---|
| `/admin/users`, `/admin/roles`, `/admin/permissions` | `manage users` |
| `/admin/tiers` | `manage subscription tiers` |
| `/admin/subscribers` | `manage subscribers` |
| `/admin/audit-logs` | `view audit logs` |
| `/admin/transactions/*` | `view transaction history` |
| `/admin/analytics/*` | `view analytics` |
| `/admin/vault/*`, `/admin/products/{product}/hide` \| `/unhide` | `manage vault` |
| `/admin/tasks/*`, `/admin/generation-queue` | `proofread products` |
| `/admin/topics/*`, `/admin/llm-providers` | `manage topics` |

So a role granting only `access admin portal` + `proofread products` can reach the task board and nothing else — everything else returns `403`. **A role without `access admin portal` cannot reach the admin portal at all**, however many other permissions it holds. Build your admin navigation from the user's `permissions` array and this table.

**Every `UserResource` carries three access fields:**
```json
{
  "roles": ["admin"],
  "permissions": ["access admin portal", "manage users", "…"],
  "directPermissions": ["proofread products"]
}
```
- `roles` — role names.
- `permissions` — **effective** permissions (from roles *plus* direct grants). Gate your UI on this one. For a `System Admin` this returns the complete permission list, because that role bypasses every check rather than holding permissions individually.
- `directPermissions` — granted to this user individually, on top of their roles. This is what the permissions editor edits.

### Users & roles

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin/users` | List admin/staff users. Paginated. Query: `search`, `status`. |
| POST | `/admin/users` | Create a staff user. |
| GET | `/admin/users/{user}` | One user. |
| PATCH | `/admin/users/{user}` | Update a user. |

**POST body:** `first_name`, `last_name`, `phone`, `country`, `email` (unique), `roles` (array of role names, ≥1 — any staff role, e.g. `["admin"]` or a custom `["Proofreader"]`). **No password** — the backend generates one; a `password` field sent anyway is ignored. Returns `201`. The account is created `active`, with no subscription.

The new user is **emailed their sign-in details** — their email, the generated temporary password,
and a link to the admin portal's sign-in page — and asked to change the password once signed in
(`PUT /me/password`). The response carries **`meta.accountEmailSent`**: `true` if the email went out,
`false` if mail failed. On `false` the account still exists and **`meta.temporaryPassword`** carries
the generated password — shown to the admin this once, to pass on another way. It is absent whenever
the email was sent.
**PATCH body (all optional):** `first_name`, `last_name`, `phone`, `country`, `status` (UserStatus), `roles` (array).
**Response:** `UserResource` (see `GET /me` shape). `{user}` = user `publicId`.

> ### ⚠️ These endpoints address **staff accounts only**
>
> `/admin/users` and its `roles`/`permissions` sub-routes operate exclusively on **staff** accounts — anyone holding a role other than `subscriber`, including custom roles you create.
>
> - Passing the `publicId` of a subscriber (or of an account with no role at all) returns **`404`**, not `403` — that account is simply not part of the staff collection. Manage subscribers under `/admin/subscribers`.
> - `subscriber` is **not an assignable role**: sending it in `roles` returns `422` with a `roles.0` validation error. Subscriber accounts are created by registration, which also creates their subscription — an admin-minted "subscriber" would have none.
> - The rule is symmetric: `/admin/subscribers/{subscriber}` returns `404` for a staff account.
> - Consequence: an existing subscriber cannot be promoted to staff through the API. Create a new staff account instead.

### Roles & permissions (FR-39)

Roles are referenced by **name**, not by id — there is no `publicId` on roles or permissions.

Admins define their own roles here — e.g. a Proofreader who may only work the task board — pick the permissions each grants, and assign staff to them.

**Managing roles**

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin/roles` | Every assignable role, what it grants, and how many users hold it. Builds the role picker. `subscriber` is not listed — it cannot be assigned. |
| POST | `/admin/roles` | Create a role. Body: `name` (unique), `permissions` (array of names; `[]` allowed), `description` (optional, ≤255). Returns `201`. |
| GET | `/admin/roles/{role}` | One role. |
| PUT | `/admin/roles/{role}` | Rename, and/or change the description. Body: `name` (required), `description` (optional). |
| DELETE | `/admin/roles/{role}` | Delete a role that no user holds. |
| GET | `/admin/roles/{role}/permissions` | What the role grants. |
| PUT | `/admin/roles/{role}/permissions` | **Replace** what it grants. Body: `permissions` (array of names; `[]` strips it bare). Takes effect immediately for every user holding the role. |
| GET | `/admin/permissions` | Every permission name in the system (the vocabulary for the two lists above). |

`{role}` is the role **name**, URL-encoded — `/admin/roles/Content%20Manager`.

**`description`** — free text the admin who creates the role types to say what it is for ("Full
editorial and account oversight"). Returned on every role payload; `null` when blank and on the
built-in roles. On `PUT`, **omitting** it leaves the stored one untouched (so a rename never wipes
copy the renamer did not see) and sending `null` clears it.

**Assigning to users**

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin/users/{user}/roles` | The user's current roles (returns the full `UserResource`). |
| PUT | `/admin/users/{user}/roles` | **Replace** the user's roles. Body: `roles` (array of names, ≥1). Any role except `subscriber` may be assigned, including ones you just created. |
| GET | `/admin/users/{user}/permissions` | The user's permissions (returns the full `UserResource`). |
| PUT | `/admin/users/{user}/permissions` | **Replace** the user's direct permissions — extras on top of their roles. Body: `permissions` (array of names; `[]` clears them). |

Every `PUT` replaces wholesale rather than adding — send the complete desired list, not a delta.

**`GET /admin/roles` response:**
```json
{
  "data": [
    { "name": "Proofreader", "isSystem": false, "usersCount": 3, "permissions": ["access admin portal", "proofread products"] },
    { "name": "admin", "isSystem": true, "usersCount": 2, "permissions": ["access admin portal", "manage users", "manage subscribers", "view audit logs", "view analytics", "manage vault", "manage topics", "proofread products"] },
    { "name": "System Admin", "isSystem": true, "usersCount": 1, "permissions": [] }
  ]
}
```
- `isSystem` — a built-in role. **Hide the rename, edit-permissions and delete controls for these**; the API rejects those with `protected_role`. The three built-ins are `admin`, `System Admin` and `subscriber`.
- `usersCount` — how many users hold it. Use it to warn before deleting; the API refuses while it is above zero.
- `System Admin` shows an empty permission list by design: it bypasses every gate rather than holding individual permissions, so treat it as "everything".

**Errors across these endpoints:**

| Status | `code` | Meaning |
|---|---|---|
| 422 | `protected_role` | Tried to rename, re-permission or delete a built-in role (`admin`, `System Admin`, `subscriber`). Create a new role instead. |
| 422 | `role_in_use` | Tried to delete a role users still hold. `meta.usersCount` says how many; move them first. |
| 422 | `self_access_change` | You tried to change your own roles/permissions. Another admin must do it — this prevents self-lockout and self-promotion. |
| 403 | `role_escalation` | Only a `System Admin` may grant or revoke the `System Admin` role, or modify a user who already holds it. |
| 422 | `last_system_admin` | Refused: this would remove the only remaining `System Admin`. Promote someone else first. |
| 422 | validation | Unknown or duplicate role name, or an unknown permission name. |

### Subscription tiers (FR-41)

What each tier costs and whether it can still be bought. Requires
`manage subscription tiers` — a separate permission from `manage subscribers`, because changing a
price is a commercial act rather than account administration.

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin/tiers` | Every tier in `sortOrder`, **including inactive ones**, each with its allocations and `subscribersCount`. |
| GET | `/admin/tiers/{tier}` | One tier. `{tier}` = tier `publicId`. |
| PATCH | `/admin/tiers/{tier}` | Edit it. Every field optional. |
| GET | `/admin/tiers/{tier}/allocations` | What this tier unlocks, component by component. |
| PUT | `/admin/tiers/{tier}/allocations` | **Replace** the whole matrix, including the metering. |

**PATCH body (all optional):** `name` (unique), `price` (≥ 0 or `null` to unpublish), `currency`
(3 letters, uppercase, or `null`), `billing_period` (`monthly` only), `is_active`, `sort_order`,
`featured`, `description`, `benefits` (string array), `is_default_free`.

What a change does, and does not, do:

- **It applies to the next payment, never to a term already paid for.** Price is read at signup,
  renewal and upgrade; a running subscription keeps the term it was charged for and picks the new
  price up when it renews.
- **`is_active: false` withdraws the tier from sale**: it disappears from the public `GET /tiers`,
  and signup or upgrade onto it is refused with `422 tier_not_purchasable`. Subscribers already on
  it keep their access and can still renew. Refused on the default free tier
  (`default_free_tier_price_locked`).
- **`price: null` / missing `currency` unpublishes pricing**: the tier disappears from public
  `GET /tiers`, and register / upgrade / downgrade / renew return `422 tier_not_priced`.
- **`price: 0` makes it free** — signup and renewal skip the gateway. The tier flagged
  `is_default_free` **must** stay at `0` (`422 default_free_tier_price_locked` otherwise). Setting
  another paid tier to 0 lets *its* subscribers renew for nothing, but does not make it the default
  free landing tier.
- **`featured: true`** clears `featured` on every other tier.
- **`is_default_free: true`** clears the flag on every other tier.
- `billing_period` accepts only `monthly`: terms are added a month at a time throughout billing, so
  any other value would be a label that disagrees with what is charged.

Tier payloads also carry `isActive`, `sortOrder`, `featured`, `description`, `benefits`,
`isDefaultFree` (and `subscribersCount` on admin listings).

**PUT `/admin/tiers/{tier}/allocations` body:**

```json
{
  "allocations": [
    { "component": "DB", "access_type": "metered", "monthly_limit": 10 },
    { "component": "WH", "access_type": "unlimited" },
    { "component": "9f8e7d6c-…", "access_type": "denied" }
  ]
}
```

- `component` is a component **`code` or `publicId`** — both work, as everywhere else.
- `access_type` is `unlimited`, `metered` or `denied`.
- `monthly_limit` is **required on `metered`** and **refused on the other two**: metering against
  no limit would deny everything, and a limit on an unlimited allocation is a number nobody reads.
- The submission is the **whole matrix**. A component left out loses its allocation, and no
  allocation is treated exactly like `denied`. `"allocations": []` is valid and opens nothing.

Metering is **per component, per calendar month**, counted from the subscriber's unlocks. Lowering a
limit mid-month applies immediately: a subscriber who has already read more than the new limit is
denied for the rest of that month (they keep anything they had already unlocked — re-reading never
costs quota again). Raising it takes effect just as immediately.

Both endpoints return the full `TierResource`, so the screen can re-render from the response.

### Subscribers (FR-41)

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin/subscribers` | List subscribers. Paginated. Query: `search`, `status`, `tier` (tier name). |
| GET | `/admin/subscribers/{subscriber}` | One subscriber (with subscription history). |
| PATCH | `/admin/subscribers/{subscriber}` | Edit / suspend. Body: `first_name`, `last_name`, `phone`, `country`, `status` — all optional. Set `status: "suspended"` to block login. |

### Audit log (FR-40)

`GET /admin/audit-logs` — paginated, newest first.

Every entry says **what changed, from what, to what, and who changed it**. Entries used to carry
only a description (`subscriber updated`) and an empty `properties`; they now carry a field-level
diff, the subject in a form that outlives the record itself, and where the change came from.

| Query | Rules |
|---|---|
| `description` | substring of the event, e.g. `tier` |
| `causer` | the actor's `publicId` — everything one person did |
| `subject` | a record's `publicId` — everything done to it, including after it is deleted |
| `subjectType` | class name: `User`, `Product`, `SubscriptionTier`, `GenerationTask`, `Role`, `Payment` |
| `search` | free text over the event and the subject's label |
| `from`, `to` | dates (inclusive) |
| `perPage` | default 50 |

**Response (`200`):**
```json
{
  "data": [
    {
      "id": 412,
      "event": "subscriber updated",
      "summary": "Grace Mwangi: subscriber updated on John Smith — Status pending → active, Country KE → UG",
      "subject": { "type": "User", "id": 88, "publicId": "…", "label": "John Smith" },
      "causer": { "name": "Grace Mwangi", "publicId": "…", "email": "grace@…" },
      "changes": [
        { "field": "status",  "label": "Status",  "from": "pending", "to": "active" },
        { "field": "country", "label": "Country", "from": "KE",      "to": "UG" }
      ],
      "context": { "via": "api", "ip": "41.90.…" },
      "properties": { "…": "everything the call site attached, diff included" },
      "createdAt": "2026-10-20 12:11:57"
    }
  ],
  "meta": { "currentPage": 1, "lastPage": 1, "total": 412, "current_page": 1, "last_page": 1, "per_page": 50 }
}
```

| Field | Notes |
|---|---|
| `event` | the old `description`, unchanged — existing filters still work |
| `summary` | one rendered line. Use it for a log table; use `changes` for a detail panel |
| `subject.label` | captured **when the entry was written**, so a deleted role or user is still named |
| `causer` | `{"name": "System", "publicId": null}` for an unattended change — a scheduled release, a gateway callback. Never blank |
| `changes[]` | only the fields that actually changed. A value sent unchanged is not listed |
| `changes[].from/to` | scalars, dates as `Y-m-d H:i:s`, enums as their wire value, lists as arrays |
| `context.via` | `api` (someone in the portal, with their `ip`) or `system` (scheduler, queue worker, artisan) |

**Credentials are never written.** `password`, tokens, API keys and raw gateway payloads are
replaced with `[redacted]` before the entry is stored — not when it is read.

**What is logged, and with what diff:**

| Event | Changes recorded |
|---|---|
| `subscriber updated`, `admin user updated` | each submitted field that differed |
| `roles updated`, `permissions updated`, `role permissions updated` | the whole list, before and after |
| `role created` / `role updated` / `role deleted` | name, description, permissions |
| `subscription tier updated` | each changed field (price, purchasable…) |
| `tier allocations updated` | the access matrix as `{"DB": "metered(10)", "WH": "unlimited"}`, before and after |
| `product hidden from subscribers` / `product unhidden` | the hidden flag |
| `product released` | `approved → published`, with the product `code` |
| `topic created`, `product generation queued` | what was created / which model it went to |
| `QA audit RED LIGHT (round 0)` | the verdict, the failed sections and what the gate did |
| `proofreading opened`, `document proofread…`, `product approved`, `product rejected` | the status transition, the document's length change, and the rejection note |
| `QA failure overridden…` | the transition and the reason the proofreader gave |
| `payment confirmed; subscription activated` | status, amount, transaction code, gateway reference |

> `meta` carries both key styles: `currentPage`/`lastPage`/`total` as this endpoint has always
> returned them, and the paginator's own `current_page`/`per_page`/… as every other paginated
> endpoint returns. Nothing that was reading the old keys needs to change.

### Transaction history (FR-42)

Every payment raised against the platform — subscription signups, renewals and upgrades — with
the payer and gateway reference, so finance and support can trace a payment end to end.
Requires the `view transaction history` permission.

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin/transactions` | Paginated (30/page), newest first. |
| GET | `/admin/transactions/{transaction}` | One transaction. `{transaction}` = payment `publicId`. |

**Query filters** (all optional, combinable):

| Param | Matches |
|---|---|
| `search` | gateway reference, the gateway's transaction code (the M-Pesa receipt), or the payer's first name / last name / email |
| `status` | `pending`, `successful`, `failed` |
| `method` | `mpesa`, `card` |
| `gateway` | gateway key (e.g. `fake`, `pgw`) |
| `subscriber` | a user `publicId` — that person's transactions only |
| `from`, `to` | dates (`YYYY-MM-DD`) |

```json
{
  "data": [
    {
      "publicId": "2fabe368-…", "amount": "6449.00", "currency": "KES",
      "listAmount": "49.99", "listCurrency": "USD", "exchangeRate": "129.0000",
      "method": "mpesa", "status": "successful", "failureReason": null,
      "gateway": "pgw", "gatewayRef": "SGA-D8PDRWURFQIE", "transactionCode": "SGX1234ABC",
      "what": "Subscription",
      "paidAt": "2026-08-03 11:58:25", "createdAt": "2026-08-03 11:57:51",
      "payer": { "publicId": "9ae6b8c0-…", "name": "Test Payer", "email": "payer@example.com" },
      "invoice": { "publicId": "1d73e64a-…", "number": "INV-2026-000001", "issueDate": "2026-08-03" }
    }
  ],
  "links": { "…": "…" },
  "meta": { "current_page": 1, "last_page": 1, "per_page": 30, "total": 1 }
}
```

Notes for the UI:

- **Pending and failed payments are included**, not just settled ones — an unsettled payment is
  usually the reason someone opens this screen. Filter with `status` if you want only successes.
- `invoice` is `null` until the payment settles; invoices are only raised on success.
- `what` says what the money bought: `Subscription` (signup or renewal) or `Tier upgrade`.
- `paidAt` is `null` for anything not successful. `createdAt` is when the payment was raised, and
  is what `from`/`to` filter on — bounding on `paidAt` would hide the unsettled rows.
- The raw gateway callback is **never** returned; it can contain payer PII.
- `transactionCode` is the gateway's receipt (the M-Pesa code), what a payer quotes to support.
  `failureReason` says why a `failed` row failed. `listAmount`/`exchangeRate` show the USD tier price
  a KES charge was converted from (`exchangeRate` is null when nothing was converted).

### LLM providers — Component→LLM assignment map (FR-20, §13.1)
`GET /admin/llm-providers` — lists the six LLM providers, each with the Components it is permanently
assigned to generate. Use this to show admins which model produces which component's content (e.g. in
the Product Generation Master, where the LLM is derived from the chosen component).

**Response (`200`):**
```json
{
  "data": [
    {
      "publicId": "…", "name": "Claude 3.5 Sonnet", "vendor": "Anthropic",
      "modelId": "claude-3-5-sonnet", "isActive": true,
      "components": [
        { "publicId": "…", "name": "Daily Strategic Intelligence Analytics Brief", "code": "DB", "batch": 1, "isTransactional": false, "sortOrder": 1 },
        { "publicId": "…", "name": "Strategic Analytics Research Papers", "code": "RP", "batch": 3, "isTransactional": false, "sortOrder": 7 }
      ]
    }
  ]
}
```
The binding is one component → exactly one LLM (a component appears under a single provider). The
reverse — which LLM a component uses — is read by finding the provider whose `components` contains it.

### LLM health (§13.1)

`GET /admin/analytics/llm-health` — one node per provider, its 24-hour traffic, and the failures
behind it. Permission: `view analytics`. No parameters. Cached server-side for 15 seconds; the
dashboard is expected to poll every 30.

Every number here is **measured**. `LlmCallRecorder` writes one row per request attempt wherever
the system calls a model — product generation, the QA audit, a rewrite, topic commissioning — and
a scheduled probe (`llm:probe`, every 5 minutes) keeps providers nobody is calling honest.

**Response (`200`):**
```json
{
  "data": {
    "generatedAt": "2026-10-20T10:55:12Z",
    "providers": [
      {
        "publicId": "01JABCD…",
        "name": "Gemini 3.6 Flash",
        "vendor": "Google",
        "status": "degraded",
        "requests24h": 268,
        "errors24h": 31,
        "avgLatencyMs": 4870,
        "lastCheckedAt": "2026-10-20T10:54:40Z",
        "credits": {
          "source": "inferred",
          "available": true,
          "balance": null,
          "currency": null,
          "checkedAt": "2026-10-20T10:54:40Z",
          "detail": "Latest call/probe succeeded — credits appear available."
        },
        "recentErrors": [
          { "occurredAt": "2026-10-20T10:43:05Z", "code": "429", "message": "Quota exceeded for requests per minute", "context": "Product generation" }
        ]
      }
    ]
  }
}
```

| Field | Notes |
|---|---|
| `publicId` | the same id `GET /admin/llm-providers` returns, so the two join |
| `status` | `healthy` \| `degraded` \| `down` \| `idle` — decided here, see below |
| `requests24h` | real attempts in a rolling 24 hours. **Retries count**: one call that failed and succeeded on its retry is 2 requests and 1 error. Probes are excluded |
| `errors24h` | failures among those. Always ≤ `requests24h` |
| `avgLatencyMs` | mean of **successful** calls only; `null` if there were none |
| `lastCheckedAt` | newest real call *or* probe; `null` if the provider has never been called |
| `credits` | spendable balance / credit signal — see below |
| `recentErrors` | up to 20, newest first, real calls and probes alike. `[]` if none |
| `recentErrors[].code` | HTTP status as a string (`"429"`), or `timeout`, `network`, `invalid_response`, `unknown` |
| `recentErrors[].context` | `Product generation`, `QA`, `Revision`, `Topic commissioning`, `Health probe`, `Manual check` |

**`credits` — how we know whether the account can still spend.**

| Vendor | `credits.source` | How |
|---|---|---|
| **DeepSeek** | `balance_api` | `GET /user/balance` — `balance` + `currency` from `balance_infos` (USD preferred) |
| **Moonshot / Kimi** | `balance_api` | `GET /v1/users/me/balance` — `available_balance` (USD on `.ai`, CNY on `.cn`) |
| **MiniMax** | `balance_api` | `GET /account/query_balance` — PAYG `available_amount` |
| **Anthropic, Gemini, OpenAI** | `inferred` | No balance endpoint on a normal API key. `available` is read from the latest probe/call: `false` on `402` or messages like “insufficient balance” / “exceeded_current_quota”; `true` after a success; `null` if unknown |

`credits.available: false` forces `status: "down"` (empty wallet = cannot generate). Show `balance` + `currency` when `source` is `balance_api`; for `inferred`, lean on `detail` and `recentErrors`.

**Status rules, in priority order.** These are the final thresholds; all of them are env-tunable
(`config/llm.php` → `health`).

| Status | Rule |
|---|---|
| `down` | `credits.available === false`, **or** the last **5** real calls all failed (and there were at least 5), **or** the newest probe in the window failed with `401`, `402`, `403`, any `5xx`, `timeout` or `network`, and nothing has succeeded since |
| `degraded` | not `down`, and the error rate over the window is **≥ 10 %**, **or** mean latency is more than **2×** the provider's own 7-day mean (needs ≥ 3 successes in the window and ≥ 10 over 7 days, or the comparison is noise), **or** the newest probe failed for any other reason and nothing has succeeded since |
| `idle` | no real calls in the window and no failing probe. A provider switched off with `isActive: false` lands here: it is not probed, so it has no failing probe to be `down` for |
| `healthy` | everything else |

> A provider with fewer than 5 real calls, all of which failed, is `degraded`, not `down` — one
> bad call on a quiet provider is not an outage. The probe is what catches a genuine one, within
> one 5-minute interval of a key being revoked.

**Errors:** `401` without a token, `403` without `view analytics`, `500` with the usual body.

**Operationally:**

- `php artisan llm:probe` — probe every active provider now (`--provider=` for one, `--force` to
  ignore `LLM_PROBE_ENABLED`). Each probe is one prompt line and a 5-token ceiling.
- Probing is **off outside production** by default (`LLM_PROBE_ENABLED`); there is nothing to learn
  from probing the local stub on a timer.
- Call history is pruned daily, keeping 30 days (`LLM_CALL_LOG_RETENTION_DAYS`). The floor is 7 —
  the latency rule compares against a 7-day baseline.
- **No secrets reach this endpoint.** Vendor messages are masked and truncated to 300 characters
  before they are stored, so a key a vendor echoed back is not in the database either.

### Analytics (FR-42, §14.8)

- `GET /admin/analytics/summary`
  ```json
  { "data": { "totalSubscribers": 42, "activeSubscriptions": 37, "productsPublished": 118, "pendingProofreading": 5 } }
  ```
- `GET /admin/analytics/subscriptions-by-tier`
  ```json
  { "data": [ { "tier": "Freemium", "activeSubscriptions": 20 }, { "tier": "Premium", "activeSubscriptions": 12 } ] }
  ```
- `GET /admin/analytics/products-by-component`
  ```json
  { "data": [ { "component": "Daily Strategic Intelligence Analytics Brief", "code": "DB", "productsPublished": 14 } ] }
  ```
- `GET /admin/analytics/subscribers-by-location` — subscriber count per country, busiest first.
  ```json
  { "data": [ { "country": "Kenya", "subscribers": 18 }, { "country": "Nigeria", "subscribers": 7 } ] }
  ```
  > `country` is free text captured at registration and is grouped exactly as stored, so
  > "UK" and "United Kingdom" are two rows. Blank values are bucketed as `"Unknown"`.
- `GET /admin/analytics/most-read-products?from=&to=&limit=` — ranked by actual reads.
  ```json
  { "data": [ { "publicId": "…", "code": "SGA.DB.001.08.26", "title": "…", "component": "DB", "reads": 412 } ] }
  ```
  | Query | Rules |
  |---|---|
  | `from`, `to` | optional dates; `to` must be on/after `from`. Omit **both** for the all-time ranking |
  | `limit` | optional, 1–100, default 10 |

  A "read" is a subscriber being served the full or redacted document. A locked preview is
  **not** a read, and neither is the public preview endpoint. Products with no reads are omitted.
- `GET /admin/analytics/product-ratings?limit=` — best average first; unrated products omitted.
  ```json
  { "data": [ { "publicId": "…", "code": "SGA.RP.003.08.26", "title": "…", "component": "RP", "averageRating": 4.5, "ratingsCount": 12 } ] }
  ```
- `GET /admin/analytics/rejections?limit=` — rejected products per component, plus recent notes.
  ```json
  {
    "data": {
      "byComponent": [ { "component": "Strategic Analytics Research Papers", "code": "RP", "rejected": 2 } ],
      "recent": [ {
        "taskPublicId": "…", "productCode": "SGA.RP.003.08.26", "title": "…", "component": "RP",
        "note": "Descends into tactical reporting in section 3.", "rejectedAt": "2026-08-25 14:02:11"
      } ]
    }
  }
  ```

All six require the `view analytics` permission.

### Vault — full content repository (FR-43, §14.11)
Drill-down that includes hidden and unpublished products (admins see everything).

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin/vault/components` | All 9 components, each with `productsCount`, `color`, and the component's `averageRating`/`ratingsCount` across every product it holds. |
| PATCH | `/admin/vault/components/{component}` | Set `color` (`component-1` … `component-12`, unique, or `null`). |
| GET | `/admin/vault/components/{component}/products` | All products of a component (paginated). Each row carries `status`, `isHidden` and `readsCount` on top of the public listing fields. `meta.statuses` (each product `publicId` → `{ status, isHidden }`) is still sent for clients written against it. |
| GET | `/admin/vault/products/{product}` | **One product in full, at every content level, whatever its status** — `body`, `redactedBody`, `redactionApproved`, `status`, `isHidden`, `readsCount`, `approvedAt`. This is the vault's article view. |
| POST | `/admin/products/{product}/hide` | Immediately hide a product from subscribers. |
| POST | `/admin/products/{product}/unhide` | Restore visibility. |

> **Use `/admin/vault/products/{product}`, not `/products/{product}`, for the vault article view.**
> `GET /products/{product}` is the subscriber portal's entitlement-checked reader and sits behind
> `role:subscriber`, so a staff token gets **403**, every time — staff hold no subscription to check
> against. There is no need to hunt the task board for a body any more. Opening a product here is
> also deliberately **not** counted as a read: `readsCount` measures subscribers consuming content,
> not editorial review.
>
> **`readsCount`** is the real read count behind `analytics/most-read-products` — every time a
> subscriber was served the full or redacted document, repeat reads included. A locked preview is
> not a read.

Hide/unhide return the product's `ProductListResource`. Hiding removes it from every subscriber and public endpoint at the data layer.

> **Three different product counts, deliberately.** Vault `productsCount` counts *every* product — drafts, awaiting-proofreading, awaiting-redaction, approved-but-unreleased, rejected and hidden included — matching the rows the vault itself lists. The one exception is `qa_failed`: a document the QA gate rejected is not listed in the vault and is not counted, because the vault is the record of what the system stands behind. Pass `?status=qa_failed` on `GET /admin/vault/components/{component}/products` to see them; the task board shows every one with its audit report. The public catalogue's `productsCount` counts only published, non-hidden ones, so **the two legitimately differ for the same component**. A third, `analytics/products-by-component` → `productsPublished`, counts published products *including* hidden ones (hiding is a subscriber-facing control, not a measure of editorial output). If you display more than one, label them.

### Quality control gate — failed audits never reach the vault

The QA pass (FR-26) audits each generated document against the client's SGA-QCP protocol and ends
with a `GREEN LIGHT` / `RED LIGHT` verdict. **That verdict is now acted on.** It used to be
advisory: the report was stored and the document went to a proofreader whatever it said.

```
generating → qa_running ─┬─ GREEN ──────────────→ awaiting_proofreading → …
                         │
                         ├─ RED, rounds left ───→ revising → qa_running   (back to the model
                         │                                                 with the audit attached)
                         └─ RED, out of rounds ─→ qa_failed
                                                      │
                                                      └── POST /tasks/{task}/qa-override
                                                          → in_proofreading
```

**What a RED LIGHT does.** The document goes back to the **same** model with the original
specification, the rejected draft and the full audit report, and the rewrite is audited again. By
default it gets **2** rewrites (`QA_MAX_REVISIONS`); if it is still failing it lands in `qa_failed`
and stops. A `qa_failed` product does **not** appear in the vault listing and no proofreader can
pick it off the board — `qa_failed` is a terminal status with no transitions.

**Two new statuses** appear in `TaskStatus` and one in `ProductStatus`:

| Status | Meaning |
|---|---|
| `revising` (task) | failed its audit and is being rewritten. Nothing to do; it moves on by itself |
| `qa_failed` (task, product) | out of rewrites and still failing. Needs a human decision or nothing |

**New task fields:**

```json
{ "qaVerdict": "red", "qaRound": 2, "revisionsRemaining": 0,
  "qaReviews": [
    { "round": 0, "verdict": "red", "failedSections": ["1. STRATEGIC-ONLY MANDATE VERIFICATION", "4. FACTUAL RIGOR & ANTI-HALLUCINATION AUDIT"],
      "rerunInstructions": "Cut the tactical inventory in paragraph 3…", "report": "…the full audit…", "auditedAt": "…" },
    { "round": 1, "verdict": "red", "…": "…" }
  ] }
```

`qaReviews` is on the **full task detail** only (`GET /admin/tasks/{task}`), oldest first — the
rewrite history is only legible as a series. `qaResult` still carries the latest report verbatim.

**Overriding a verdict.** `POST /admin/tasks/{task}/qa-override`, body `reason` (required, 10–2000
chars). Takes the document straight into `in_proofreading` with the caller named as proofreader,
and logs the reason. `409 invalid_task_transition` on any task that is not `qa_failed`.

> Why the override exists. The auditors are models too, and they are not deterministic — the same
> document has come back GREEN on one run and RED on the next with nothing about it changed. The
> gate is right to stop a failing document, but a verdict a proofreader has read and disagrees with
> must not be the end of the document. Every override is attributable and carries its reason.

**Switching the gate off.** `QA_ENFORCE_VERDICT=false` restores the old behaviour: the report is
still parsed, stored and shown, but the document goes to the proofreader whatever it says.
`QA_UNKNOWN_VERDICT` (`pass` by default) decides what happens when the auditor answered
off-template and no verdict could be read — an unreadable audit is a fault in the audit, and a
proofreader reads the document anyway.

**Cost.** Each rewrite is two more model calls on an already long document (a full rewrite and a
full re-audit), which is why the default is 2 and not 5.

> **Before enforcing this in production, run the loop live on each component.** Verified on
> 2026-10-20 against a real rejected Daily Brief and its real RED audit: Gemini returned a
> complete 34k-character corrected document — cover, Table of Contents, same reference code, no
> preamble — and the same auditor that rejected the original passed it with zero failed sections.
> But the first attempt came back RED, because the revision prompt told the model not to invent
> figures without also telling it to keep naming real actors, and it answered the audit by
> retreating into abstraction. That is one run each, and these auditors are not deterministic.
> A component whose protocol and prompt genuinely contradict each other would now park **every**
> edition in `qa_failed` rather than merely annoying a proofreader. The rollback is one env var.

### Task Board — proofreading workflow (FR-44/45, §18.4)

Review is now **two stages**: the abstract + document, then the redacted document. The status flow is

```
awaiting_proofreading → in_proofreading → awaiting_redaction → approved → published
                             ↓                    ↓
                          rejected ────────→ in_proofreading
```

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin/tasks` | Board of generation tasks. Paginated. Query: `status` (TaskStatus). **Card view** — each task's product is a short preview only. |
| GET | `/admin/tasks/{task}` | **Full task detail for review** — the complete product body, the redacted body, the originating topic (with its prompt + QA prompt), and the QA result. Read-only: does **not** change the task status. |
| POST | `/admin/tasks/{task}/open` | Start proofreading — captures proofreader + timestamp, returns the full detail. → `in_proofreading` |
| POST | `/admin/tasks/{task}/proofread` | **Stage 1.** Submit the corrected title, byline, abstract and document. **Body:** `title` (required, ≤255), `byline` (optional, ≤500), `abstract` (required, ≤5000), `body` (required). → `awaiting_redaction` |
| POST | `/admin/tasks/{task}/redact` | **Stage 2.** Submit the redacted document. **Body:** `redacted_body` (required). Approves the product. → `approved` |
| POST | `/admin/tasks/{task}/approve` | Approve without a redaction pass. → `approved`. **Refused with `409 product_not_proofread` unless `/proofread` was submitted for this task** — it cannot stand in for proofreading |
| POST | `/admin/tasks/{task}/reject` | Reject. **Body:** `note` (required, ≤2000). Returns the task to the board. |
| POST | `/admin/tasks/{task}/qa-override` | Overrule a failed QA audit. **Body:** `reason` (required, 10–2000). → `in_proofreading`, caller named as proofreader. Only from `qa_failed`. |

`{task}` = task `publicId`. An out-of-order transition (e.g. `/redact` before `/proofread`) returns
`409` with `"code": "invalid_task_transition"`.

> **`abstract` is mandatory and is written here.** The LLM never produces one, so a generated product
> has `"abstract": null` until stage 1 is submitted — and a product without an abstract will never be
> released. Prefill the editor with the abstract field empty; do not paste the body into it.

> **Nothing unproofread is ever published.** Approval is refused for a task with no proofread
> submission, and `products:release` independently skips any approved product whose task carries
> none — so raw model output cannot reach subscribers by either route. The release command names
> what it is holding back and why.

> **Approving does not publish.** The product becomes `approved` and joins the FIFO release queue;
> a scheduled job takes it live. See [§12](#12-the-content-lifecycle-how-products-appear).

**Board list item (`GET /admin/tasks`)** — lightweight card; the product is a preview (no body):
```json
{ "publicId": "…", "status": "awaiting_proofreading", "queuedAt": "…",
  "proofreadAt": null, "redactedAt": null,
  "topic": { "title": "…", "component": { "code": "DB", "name": "…" } },
  "product": { "publicId": "…", "code": "SGA.DB.001.08.26", "title": "…", "abstract": null, "locked": true } }
```

**Full detail (`GET /admin/tasks/{task}`, and the open/approve/reject responses)** — includes the
complete article `body` so the proofreader can review everything:
```json
{
  "data": {
    "publicId": "…", "status": "in_proofreading", "attempts": 1, "lastError": null,
    "qaResult": "…QA prompt output…", "rejectionNote": null,
    "proofreader": { "publicId": "…", "name": "System Admin" },
    "proofreadAt": "2026-07-15 12:11:57",
    "redactor": null, "redactedAt": null,
    "queuedAt": "…", "completedAt": null,
    "llmProvider": { "publicId": "…", "name": "Claude 3.5 Sonnet", "vendor": "Anthropic" },
    "topic": { "publicId": "…", "title": "…", "frequency": "weekly", "source": "auto", "variables": { "PRIMARY_TOPIC": "…", "BYLINE": "…" }, "promptText": null, "qaPromptText": null, "component": { "code": "DB", "name": "…" } },
    "product": {
      "publicId": "…", "code": "SGA.DB.001.08.26", "title": "…", "byline": "…",
      "abstract": null, "body": "…the full article text…",
      "redactedBody": null, "redactionApproved": false,
      "status": "in_proofreading", "isHidden": false, "approvedAt": null,
      "locked": false, "component": { "code": "DB", "name": "…" }
    }
  }
}
```
> This is the only place all three content levels appear together — it is admin-only for that reason.
> Use `GET /admin/tasks/{task}` to let a proofreader read the whole article before claiming it; use `open` when they start proofreading (it records who + when). Both return the full body; the board list does not.

**Errors:** `409 invalid_task_transition` if you call an action that isn't valid from the current status. Valid order: `awaiting_proofreading` → **open** → `in_proofreading` → **proofread** → `awaiting_redaction` → **redact** (or **approve**) → `approved` → *released* → `published`. **reject** is available from `in_proofreading` and `awaiting_redaction`.

### Product Generation Master (FR-46, §14.10)

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin/topics` | List topics. Paginated. |
| POST | `/admin/topics` | Create a topic. |
| POST | `/admin/topics/{topic}/queue` | Kick off generation now (creates a task + enqueues the AI job). |
| GET | `/admin/generation-queue` | Same board as `/admin/tasks` (the generation queue view). |

**POST `/admin/topics` body:**

| Field | Rules |
|---|---|
| `title` | required, string, ≤255 |
| `component` | required, component `publicId` |
| `frequency` | **optional**, one of `daily`/`weekly`/`monthly`/`quarterly`. Omit it and the component's own cadence is used, or `monthly` for a component the client gave none |
| `prompt_text` | optional, string — a prompt of this topic's own. Omit it to render the component's client-supplied template instead, and send `variables` |
| `qa_prompt_text` | optional, string — same rule |
| `variables` | optional object of the component's declared placeholders, e.g. `{"PRIMARY_TOPIC": "…"}`. Required when `prompt_text` is omitted |

**A title and a component are enough.** `POST /admin/topics` with just
`{ "title": "…", "component": "<publicId>" }` is valid and is the normal case: the cadence comes
from the component, and the prompt variables are filled when generation runs — the title answers
whichever slot means "the subject" (`PRIMARY_TOPIC`, or `DOCUMENT_TITLE`, or `PROJECT_FILE`), and
the component's own model is asked for the rest (a byline, the four themes of a Close-Circuit
brief). Send `variables` yourself only to override that. The one case that still needs
`prompt_text` is a component with no prompt template of its own, and the 422 says so by name.

**`createdBy`** — every topic payload carries `{ publicId, name }` for the admin who filed it,
resolved server-side so a topics editor never needs `manage users` to show a name. It is **`null` on
an auto topic**: the scheduler commissioned that edition and no person filed it (`source: "auto"`).

Returns a `TopicResource`. `POST …/queue` returns the created `GenerationTaskResource` (status `queued`).

---

## 10. Webhooks

### POST `/webhooks/payments/{gateway}`
Server-to-server: the payment gateway calls this to confirm a payment. **Not a frontend concern** — listed for completeness. `{gateway}` must be the configured gateway (`pgw` in production, `fake` locally); any other returns `404`. Idempotent. Returns `{ "message": "Callback processed.", "status": "successful" }`.

PGW authenticates with `Authorization: Bearer base64(callbackKey:callbackSecret)`; a missing or wrong
credential is `401 payment_callback_unauthorized`. A success that reports less than was charged fails
the payment with `amount_mismatch` instead of activating it. A success that arrives after the payment
expired still activates it: the money has moved.

In local/UAT you can simulate the gateway yourself — see below.

---

## 11. The payment flow (step by step)

Production uses **PGW**, TechBiz's gateway. Both M-Pesa and card go through its **hosted payment
page**: the page collects the M-Pesa number and sends the STK push, or takes card details. Locally a
**fake gateway** stands in, so the whole flow works end to end.

**Paid subscription:**
1. `POST /auth/register` with a paid `tier` → `data.payment.publicId` and `data.instructions`.
   - `instructions.checkoutUrl` present (the normal case, both methods): send the browser there.
     PGW brings the payer back to `/payment/return/{publicId}` on the subscriber portal.
   - No `checkoutUrl` (server-side M-Pesa push, off by default; and the local fake gateway): show
     `instructions.message` — the prompt is already on their phone.
2. The account is `pending`; the user **cannot log in yet** (`403 payment_pending`, with `meta.payment`).
3. Poll `GET /payments/{publicId}/status` (no token) every few seconds.
4. When the money arrives the gateway calls the webhook and the status turns `successful`: the user is
   activated, an invoice is raised, and they can `POST /auth/login`.
5. If the status turns `failed` (declined, expired unanswered, or the gateway wouldn't start it), offer
   `POST /payments/{publicId}/retry`, optionally switching to card. Poll the new payment it returns.

### Sending the payer to PGW

`checkoutUrl` is **already complete** — the gateway session token is in it. There is no token for you
to read, store or append; treat the whole string as opaque.

```js
// Keep the id before leaving: the SPA is about to be unloaded.
sessionStorage.setItem('pendingPayment', payment.publicId);
window.location.href = instructions.checkoutUrl;   // full-page navigation
```

Rules that matter:

- **Navigate, don't fetch.** `checkoutUrl` is a page, not an API call. `fetch`/`axios` against it is
  blocked by CORS and would achieve nothing — the payer has to *see* it.
- **Don't put it in an iframe.** The gateway sets framing headers; embedding it will render blank.
- **One URL, one payment.** Never cache a `checkoutUrl` or reuse one across payments. If the payment
  ends `failed`, call `POST /payments/{publicId}/retry` — it returns a **new** payment with a fresh
  `checkoutUrl`. A stale token will be rejected by the gateway.
- **Never call PGW's API yourself.** Checkout is authenticated with the merchant credential, which
  lives server-side only. The backend is the only thing that talks to PGW.

What the payer sees on that page: a method list (M-Pesa Express, M-Pesa, card), the amount, and —
for M-Pesa — a field for their number with a **Send Payment Request** button, which triggers the STK
push to their handset. They approve with their PIN. The page then returns them to
`/payment/return/{publicId}`, which is where your polling resumes.

If they abandon the page instead, nothing is reported back: the payment stays `pending` until it
expires (default 30 minutes), then turns `failed` with `failureReason: "expired"`.

**To simulate the gateway locally**, POST to `/webhooks/payments/fake` with the payment's `gatewayRef`
(from `GET /admin/transactions`, or the `payments` table):
```json
{ "gateway_ref": "FAKE-XXXX", "result": "success" }
```
`"result": "failed"` simulates a decline; adding `"amount"` exercises the amount check.

**Renewals and upgrades** follow steps 3–5, with the subscriber already signed in.

**Freemium:** no payment — `POST /auth/register` returns a token and an active account immediately. Skip straight to using it.

### What the subscriber is emailed

Sent automatically, on the `default` queue — the portal does not trigger any of them, but its copy
should agree with them.

| When | Email | Carries |
|---|---|---|
| An account is created — **every** subscriber, freemium included | "Welcome to Spectrum Global Analytics" | the tier, what it unlocks component by component, the date the term runs to, and a sign-in link |
| An account is created on a **paid** tier, before the payment clears | "Your account — one step left" | that the account is **reserved, not open**, the amount outstanding, and a link to `/payment/return/{publicId}`. Deliberately promises no access |
| A downgrade is scheduled | "Your move to {tier} is scheduled" | that **nothing has changed yet**, the date it lands, and how to call it off |
| A payment settles | "Your subscription is active" / "…has been renewed" / "…has been upgraded" / "Your new tier has started" (a scheduled downgrade landing) | the amount charged, the M-Pesa reference, the date access runs to, and **the invoice as a PDF attachment** |
| A payment fails (declined, expired, short) | "Your payment did not go through" | why, and a link to `/payment/return/{publicId}` to try again |
| 7 days before a term ends | "Your subscription ends in N days" | the end date, and a link to `{portal}/subscription` |
| The last day | "Your subscription ends tomorrow" | as above; each notice is sent once |
| A paid term lapses onto Freemium | "Your subscription moved to Freemium" | that the previous plan ended, the account is now on Freemium, and how to upgrade |
| A paid pending downgrade is still unpaid at lapse | "Your subscription has ended" | that paid access has closed until they renew |
| A product is **first** published | "New: {title}" or a daily digest | title, component, date, **abstract only**, link to `{portal}/portal/products/{publicId}`, unsubscribe. Honours `GET /me/notification-preferences`. Edit/re-publish does **not** re-send. |

Because the PDF is attached, the portal does **not** need to offer an invoice download to close the
loop — though `GET /me/invoices/{invoice}` still carries the same data as JSON.

All of them render in the house email theme — navy `#10172D`, brass `#AA8940`, serif headings — so
the inbox matches the site rather than Laravel's stock indigo.

### The `/payment/return/{publicId}` page (subscriber portal)
PGW's hosted page redirects here after **either** payment method, with the payment's `publicId` as
the **last path segment** — `/payment/return/9f8e7d6c-…`. It is in the path rather than a query
parameter on purpose: PGW appends its own `checkOut` parameter to the redirect URL, so the page will
usually be entered as `/payment/return/{publicId}?checkOut=…`. Ignore `checkOut` entirely — it is an
encrypted blob for merchants who settle on the redirect, which we do not. The
redirect itself proves nothing:
only the webhook settles a payment. The page polls the status and shows pending, success (on to
login or the dashboard) or failure (offer a retry). The path is configurable
(`FRONTEND_PAYMENT_RETURN_PATH`) if the portal names it differently.

---

## 12. The content lifecycle (how products appear)

Understanding this explains why a product may not be visible yet:

```
Topic exists, one of two ways:
  (a) An admin files one           POST /admin/topics  →  /queue
  (b) The scheduler commissions it  ← DB, WH and MF only; see below
        │
        ▼
Generation task: queued → generating → qa_running → awaiting_proofreading
        │  (the component's assigned LLM writes the body against the client's
        │   prompt template, then the QC vetting protocol runs as a QA pass —
        │   automatic, background. No abstract is produced.)
        ▼
Admin Task Board (awaiting_proofreading)
        │  POST /admin/tasks/{task}/open       → in_proofreading  (captures who + when)
        │  POST /admin/tasks/{task}/proofread  → awaiting_redaction
        │        └─ the ABSTRACT is written here, with the corrected document
        │  POST /admin/tasks/{task}/redact     → approved
        │        └─ the redacted document, reviewed separately
        ▼
Product status = approved  →  in the FIFO release queue. NOT yet visible.
        │  scheduled job `products:release`, hourly, oldest approval first
        ▼
Product status = published  →  now visible in the catalogue,
                               previews, and to entitled subscribers.
```

Two things commonly explain "why isn't my product showing":

1. **It is `approved`, not `published`.** Approval ends editorial review; publication happens on the
   next scheduled release. Releases run in **first-in-first-out order of approval** and take a fixed
   batch each run (`PUBLISHING_RELEASE_BATCH`, default 5), so a just-approved product may wait for
   several runs behind older ones. The vault shows it immediately; the catalogue does not.
2. **It has no abstract.** A product with `"abstract": null` is skipped by the release job entirely,
   however long it waits. Submit stage 1 (`/proofread`) to give it one.

Rejected tasks (`POST …/reject`) go back to the board and the product stays unpublished.

### Unattended generation (the pulse products)

**`DB`, `WH` and `MF` commission their own topics.** Their prompts have a fixed title and only the
subject changes edition to edition, so a nightly job asks the component's assigned model to pick
that subject, writes it to a new topic, and queues generation — no admin action at all. `DB` runs
daily, `WH` weekly, `MF` monthly.

What this means for the frontend:

- Topics on those components appear on their own, with `"source": "auto"`. A hand-filed topic is
  `"source": "manual"`.
- An auto topic has `promptText: null` and carries `variables` instead — the values interpolated
  into the component's prompt template. Don't render `promptText` as "the prompt"; for an auto
  topic there isn't one to show.
- They still land on the Task Board and still need a human through both review stages. Nothing is
  published without a proofreader.
- The other six components (`CC`, `ES`, `BS`, `RP`, `WP`, `HM`) are unchanged: an admin files the
  topic. `CC` is monthly in the client's own title and may be switched to unattended later —
  that's a config change, not an API change.

`prompt_text` and `qa_prompt_text` are now **optional** on `POST /admin/topics`. Omit them and the
component's client-supplied prompt is used, which is what you almost always want. Send them only
to override for a one-off.

---

## 13. Appendix: subscription tier matrix

Per-component monthly access, seeded from the blueprint's Annex 3 and re-keyed onto the nine components of the client's prompt pack. `∞` = unlimited, a number = metered monthly limit, `—` = not included (denied).

A `—` no longer means the subscriber sees nothing: where the product has an **approved redaction**, they get the redacted document instead of the abstract. See [the content ladder](#the-content-ladder).

| Component | Freemium | Premium | Superior | Platinum |
|---|---|---|---|---|
| DB | 10 | ∞ | ∞ | ∞ |
| WH | 3 | ∞ | ∞ | ∞ |
| MF | 2 | ∞ | ∞ | ∞ |
| CC | — | — | 10 | ∞ |
| ES | — | ∞ | ∞ | ∞ |
| BS | — | 5 | ∞ | ∞ |
| RP | — | 2 | ∞ | ∞ |
| WP | — | 2 | ∞ | ∞ |
| HM | — | — | 10 | ∞ |

> Prices are placeholders except Freemium (0) — final pricing is client-supplied. Fetch live values from `GET /tiers`; don't hardcode them.

---

*Generated from the live route definitions, FormRequest validation rules, and API Resource shapes. If an endpoint's behaviour ever seems to differ from this document, the code is the source of truth — regenerate the interactive docs with `php artisan scribe:generate` and cross-check.*
