# Long-form generation — how it runs, and how to run it

The six client products — Essay `ES`, Book `BS`, Research Paper `RP`,
Close-Circuit Brief `CC`, White Paper `WP`, Crisis Simulation `HM` — are
written in stages by Claude Opus 5.5, with the model doing its own web
research, and audited by a second pass that returns exact corrections instead
of ordering a rewrite.

The Daily Brief `DB`, Weekly Highlights `WH` and Monthly Focus `MF` are
**unchanged**: one prompt, one call, one QA prompt, full rewrite on a RED
LIGHT. Everything below applies only to components whose `workflow` is not
`legacy`.

**Nothing in the API changed.** No new statuses, no new endpoints, no new
required fields. The portal sees `generating → qa_running →
awaiting_proofreading` exactly as it always has.

---

## What runs, in order

```text
topic filed → queued once by the scheduler → stages → awaiting_proofreading
```

| Workflow | Components | Stages |
|---|---|---|
| `single` | ES, CC, RP | draft → audit → assemble |
| `parts` | WP, HM | part 1–3 → audit 1–3 → assemble |
| `book` | BS | intake → blueprint → *(auto-approved)* → chapters 1…n → matter → audits → assemble |

Each stage is its own queue job on the component's own queue, so a Daily
Brief still runs between two book chapters rather than waiting two hours
behind one.

A book's chapters do not exist until the blueprint does — how many there are
is decided by the plan the model writes, and the blueprint's own completion
creates them.

### Why each chapter starts a fresh conversation

One conversation for a whole book reached 968,596 tokens in the client's test
run and was compacted during chapter 13; the closing matter then no longer
had the earlier chapters to work from. Each chapter instead gets the approved
blueprint, every earlier chapter's continuity ledger, and the last ~1,000
words of the chapter before it. A summary written on purpose beats a summary
imposed by a context limit.

---

## Two ways to reach the model

`LONGFORM_TRANSPORT` picks one. The pipeline above is identical either way.

| | `api` | `claude-code` |
|---|---|---|
| Route | Messages API, Anthropic PHP SDK | the Claude Code CLI, shelled out to |
| Pays with | Console credit balance | a claude.ai subscription's weekly allowance |
| Per-call overhead | none | the CLI's own system prompt, ~60k cache tokens a call |
| Search counts | reported | **always 0** — the CLI's web tools are harness tools, not the API's server tools, so a run with 107 citations still reads as 0 searches |
| Costs recorded | real charges | list prices, for comparison only; nobody is billed |

### Running on the subscription

The CLI prefers an API key over a claude.ai login, and Laravel exports `.env`
into every subprocess — so `ANTHROPIC_API_KEY` must be **removed** from the
child environment or generation silently reaches for the Console balance and
fails on credit. The transport does that.

It also needs a login of its own, or it spends whichever account the person
at the keyboard is signed into:

```bash
mkdir -p ~/.claude-spectrum
CLAUDE_CONFIG_DIR=~/.claude-spectrum claude auth login --claudeai --email <work address>
```

```dotenv
LONGFORM_TRANSPORT=claude-code
LONGFORM_CLI_CONFIG_DIR=/Users/hillary/.claude-spectrum
```

Check it with `CLAUDE_CONFIG_DIR=~/.claude-spectrum claude auth status` — it
costs nothing and names the account.

Two flags matter and are easy to confuse: `--tools` makes a tool *available*,
`--allowedTools` *permits* it. With only the first, the model asks, nothing
answers, and it writes from memory — the first live run came back with 32
`[VERIFY]` markers and a note that it had no access to live sources.

### Measured, 7 December 2026

One Analytics Essay, end to end on a Pro subscription:

| | |
|---|---|
| Draft | 393s |
| Audit | 277s |
| Assemble | instant (no model) |
| **Total** | **11 minutes** |
| Output | 5,277 words, 2 tables, 107 citations, 20 sources |
| Audit | 20 fixes offered, 20 applied, 0 skipped, GREEN LIGHT |
| List-price equivalent | $2.13 (not charged) |

Caught by the script checks and passed to the proofreader: 327 words over the
4,950 ceiling, no "indicator" section, 4 unresolved `[UNVERIFIED]` markers.

---

## Length, and where the numbers come from

Straight from the "Output length" line of each prompt in the client's own
library (`docs/docx/Saturn_Prompt_Library.docx`) — **not** derived from the
target variable, which is the mistake that cost the first essay.

| Product | Client's length | Pages | Target sent to the model |
|---|---|---|---|
| ES Essay | 4,000–6,000 | 10–14 | `WORD_COUNT` 5,500 |
| CC Close-Circuit Brief | 3,500–5,500 | 8–12 | set in the prompt |
| RP Research Paper | 8,000–14,000 | 15–40 | `LENGTH` 12,000 |
| WP White Paper | 12,000–18,000 | 30–45 | set in the prompt |
| HM Crisis Simulation | 12,000–20,000 | — | set in the prompt |
| BS Book | 70,000–100,000 | ~165 | `WORDS_PER_CHAPTER` 6,500 × 14 |

Two things to keep straight, because getting either wrong shortens every
document this system writes:

**The range is the product's, not the target's.** The essay range was first
set to the target plus or minus ten per cent (4,050–4,950) because that is
what the prompt text says about its own target. The client specifies
4,000–6,000. The derived band is a third as wide, and a perfectly good
5,277-word essay was reported as over-length.

**The target is an instruction, not a hope.** A model told "about 4,500
words" writes about 4,500 words. The first essays landed at 4,785 and 5,277
because that is what they were asked for. Targets now sit near the top of
each client range, so a document that drifts low still lands inside it.

---

## Loading the client's topics

Six hundred topics, one list per product, extracted from the client's `.docx`
files into `database/seeders/topics/*.json` so the production host needs no
converter and six hundred rows can be reviewed in a diff first.

Every topic carries its working tagline. The white paper list is a table
rather than a numbered list, so those also carry `COUNTRY`, `POLICY_DOMAIN`
and `CORE_PROBLEM` — three of the seven values that prompt would otherwise
ask the model to invent.

```bash
php artisan topics:import --dry-run        # all six, changes nothing
php artisan topics:import ES --only=12     # one topic
php artisan topics:import ES --limit=5 --activate
```

**Imported inactive by default.** An active topic is a document the
scheduler will start and pay for, and the client's plan is to sign off each
product type before any of them run unattended. `--activate` is the
deliberate second step. Titles are matched loosely on re-import, so running
it twice does not write the same document twice.

Regenerating the JSON after a new list arrives needs `pandoc` and the script
in this session's scratchpad; it is a one-off per delivery, not part of a
deploy.

---

## Money

A book measured at roughly **$43** in the client's test run, across about
forty calls. A hundred of them is about $4,300.

Three guards, in `config/longform.php`:

| Guard | Default | What it does |
|---|---|---|
| `cost_limits_usd` per component | BS 60, WP/HM 20, RP 12, ES/CC 8 | Stops one document between stages once it passes its ceiling |
| `daily_budget_usd` | 60 | Pauses **new** starts for the day; a document already running finishes |
| `max_concurrent` | 1 | How many long-form documents may be unfinished at once |
| `max_starts_per_run` | 3 | How many a single scheduler tick may start |

The per-task ceiling is **copied onto the task when it is queued**, so raising
a limit in config does not lift the ceiling on a document already being
written. Raise it and retry the task to carry on from where it stopped —
finished stages are not re-run or re-billed.

Prices live in `config/llm.longform.pricing` and are list prices. Four token
bands are charged separately because they cost differently: fresh input,
output, cache reads (a twentieth of input) and cache writes (twice it), plus
searches at $10 per thousand. **Confirm them against Anthropic's pricing page
before trusting a total.**

---

## Starting documents

The portal files topics and never calls the queue endpoint, so the 00:05
scheduler tick is what starts a document.

Long-form topics start **once each, ever**. Frequency is deliberately ignored
for them: a book is written once, and `Frequency::isDue(null)` is true, so
without this every filed topic would start tonight and start again next
month.

```bash
# What would start, and what it would cost
php artisan tinker --execute="echo App\Models\Topic::active()->where('source','manual')->whereNull('last_generated_at')->whereDoesntHave('generationTasks')->whereHas('component', fn(\$q) => \$q->longForm())->count();"
```

---

## When something stops

```bash
php artisan longform:resume --dry-run    # what would be picked up
php artisan longform:resume              # pick it up
```

Scheduled every ten minutes. A stage left `running` by a killed worker looks
exactly like one in progress, so only the clock tells them apart; this
compares `started_at` against the job timeout. **Finished stages are never
re-run**, so resuming an interrupted book costs only what is left.

`php artisan generation:diagnose` shows the task-level picture as before.

---

## What the proofreader is handed

`qa_result` carries three things they cannot see by reading the document:

1. **Checks that failed** — word count, table minimum, required sections,
   missing citations, repeated paragraphs, the wrong company name.
2. **Corrections that could not be applied** — a fix is applied only when its
   quoted text appears *exactly once*. A skipped fix means the audit found a
   real error and the correction did not land, which is invisible in the
   finished text.
3. **Unresolved markers** — `[UNVERIFIED]`, `[VERIFY]`, `[VERIFY LAW]`.
   `[SIMULATED]` and the analyst markers are meant to stay.

The model's own text is always kept: `generation_stages.output` holds it as
first written and `final_output` holds it after fixes, so a correction can be
inspected or undone without regenerating anything.

---

## Prompts

Files in `database/seeders/prompts/v2/`, one per component plus
`QC-LONGFORM.txt` for the audit. `App\Services\Generation\LongFormPromptPack`
is the single definition of which file, variables, defaults and quality rules
each component gets — read by both the seeder (fresh installs) and the data
migration (production).

Slots are `{{VARIABLE}}`, **not** `[TOKEN]`. The new prompts instruct the
model to write `[UNVERIFIED]`, `[VERIFY]` and `[SIMULATED]` in its own text,
and the renderer the recurring products use treats every bracketed uppercase
word as a slot it must fill — all six prompts would fail before reaching the
model. `LongFormPromptRenderer` leaves square brackets alone.

To ship new wording from the client: replace the file, bump
`LongFormPromptPack::VERSION`, add a data migration that reapplies the pack.
Every task records the version that wrote it.

---

## Settings worth knowing

```dotenv
LONGFORM_MODEL=claude-opus-5-5
LONGFORM_EFFORT=high          # the model's own default is medium
LONGFORM_MAX_TOKENS=64000
LONGFORM_TIMEOUT=1800
LONGFORM_DAILY_USD=60
LONGFORM_MAX_CONCURRENT=1

DB_QUEUE_RETRY_AFTER=2400     # MUST exceed the longest job timeout
```

`DB_QUEUE_RETRY_AFTER` is not optional. Laravel's default is 90 seconds
against a job timeout of 720 or more: a long model call gets handed to a
second worker and is **paid for twice**. Raise it whenever a job timeout goes
up.

Three things this model rejects outright, so none is ever sent: `thinking` in
any form (both `disabled` and a token budget return HTTP 400 at every effort
level), `temperature`/`top_p`, and a forced `tool_choice` or assistant
prefill. Depth is set with effort alone.

---

## Before the client's topic lists are loaded

- [ ] A **funded** Anthropic API key with billing — not a subscription login
- [ ] `DB_QUEUE_RETRY_AFTER` set in production
- [ ] `php artisan migrate` run (seven additive migrations)
- [ ] One ES and one CC generated and compared with the client's samples
- [ ] One RP, WP and HM each
- [ ] Three book chapters, to prove the fresh-conversation design
- [ ] One full book
- [ ] Client sign-off per product type

The fresh-conversation book design is the one part of this that has **not**
been tested against a live model — the client's own run used a single long
conversation. Test three chapters before committing to a full book.
