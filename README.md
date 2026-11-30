# Pixelforge image generator

Laravel 12 + Vue 3 + Inertia app for the PromptEdit take-home. Users sign in, see what an image will cost,
generate it through Pixelforge, and are charged Pixelforge's exact cost plus 25%. Failed images are free.

## How the money works

- **Integers only.** All amounts are integer **nanodollars** (1 USD = 10⁹). Pixelforge reports costs with
  nine decimals, so a nanodollar is the smallest unit we ever need, and integers never drift
  (`app/Support/Money.php`). The browser estimate uses `BigInt` for the same reason.
- **Provider cost** = Σ tokens × rate for each token type, using the `rates` Pixelforge returns on the
  generation (fixed at creation), not today's price list (`CostCalculator::providerCost`).
- **User price** = provider cost × 1.25, **rounded up** to the next nanodollar, so we never undercharge by a
  rounding error (`Money::withMarkup`). Markup is configurable (`PIXELFORGE_MARKUP_BPS`).
- **Estimate before submitting.** Output and reference-image tokens are exact. Prompt tokens are
  `ceil(chars / 4)` ± 15% and reasoning tokens fall in the published range for the quality, so the app shows
  a **range** (min–max) and reserves the **max**.
- **Balances (stretch goal)** are an append-only ledger (`credit_entries`): `purchase`, `hold` (−max at
  submit), `release` (+max when final) and `charge` (−actual on success). A unique index on
  `(generation_id, type)` means a hold, release or charge can only ever be written once per generation.
  Submitting locks the user row, so two tabs can't spend the same credit.

## Webhooks and Pixelforge's failures

- **Signatures**: HMAC-SHA256 of `"{t}.{raw body}"` with the key's signing secret, compared with
  `hash_equals`, and timestamps older than 5 minutes are rejected (`PixelforgeWebhookController`).
- **Duplicates**: every event id is stored with a unique index. A redelivered event hits the index and is
  acknowledged without doing anything. Recording the event and applying it are one transaction, so if
  applying fails nothing is recorded and Pixelforge retries.
- **Out of order**: all state changes go through `GenerationUpdater::apply`, which locks the row and only
  moves status forward (`submitting → queued → processing → succeeded|failed`). A late `processing` can't
  undo `succeeded`. The charge is computed the moment a generation first becomes `succeeded`, so even the
  same outcome under a *different* event id can't charge twice.
- **Webhook before the POST returns**: we send our own uuid as `metadata.local_id`, so an early webhook
  still finds its row.
- **Submitting** runs in a queued job (`SubmitGeneration`) with our uuid as the **Idempotency-Key**, so
  retries never create a second generation. 429 / 503 are retried after `Retry-After` (or exponential
  backoff), at most 6 attempts, then the generation fails and the hold is released. Content-policy and
  daily-limit rejections fail immediately and cost nothing.
- **Missed webhooks**: delivery isn't guaranteed, so `PendingSync` polls generations that haven't changed
  for a while. It runs when a user opens their history (throttled to once per 15s per user) and from
  `php artisan pixelforge:sync` for hosts that keep a scheduler running. The deployed app sleeps when idle,
  so it doesn't rely on a scheduler: Pixelforge's own webhook retries wake it up, and the history page
  catches anything still missing.

## Operator report (stretch goal)

`/admin/report` (emails in `ADMIN_EMAILS`) shows, per UTC day and per user, what users were charged,
what Pixelforge charged, and profit. A generation counts on the UTC day it **completed**, the same rule as
`GET /v1/usage`, and each day shows Pixelforge's own figure next to ours with ✓/✗.

## Decisions I made where the brief was open

- Rounding: charge rounds **up** to the nanodollar; provider cost is exact (no rounding needed with 2-dp rates).
- Users are charged per generation from their balance; with no balance they can't generate.
- Images are shown from Pixelforge's signed URL; after 24h the card says the link expired (allowed by the brief).
- `ADMIN_EMAILS` instead of a roles table, to keep the scope small.

## Running it

```bash
composer install && npm install && npm run build
cp .env.example .env && php artisan key:generate && php artisan migrate
# .env: PIXELFORGE_API_KEY, PIXELFORGE_WEBHOOK_SECRET, ADMIN_EMAILS
php artisan serve
php artisan queue:work      # submits generations
php artisan schedule:work   # polls missed webhooks
php artisan test            # money, webhook and retry tests
```

Test prompts: `[fail]`, `[slow]`, `[duplicate]`, `[overloaded]`, `[blocked]`, `[succeed]`.
