# Napkin Runbook — CashIko

## Curation Rules
- Re-prioritize on every read.
- Keep recurring, high-value notes only.
- Max 10 items per category.
- Each item includes date + "Do instead".

## Execution & Validation (Highest Priority)
1. **[2026-12-09] Verify with the two commands, always**
   Do instead: `npm run build` then `php artisan test`; 80 tests / 536 assertions is the current green baseline.
2. **[2026-11-28] PowerShell rewrites corrupt UTF-8 and add a BOM**
   Do instead: after any `Set-Content`, strip the BOM and grep for `chr(0xE2)+chr(0x20AC)` — mojibake em dashes break `php -l` (BOM) and render as garbage.
3. **[2026-11-28] Build hash differs Windows vs Linux**
   Do instead: never treat a chunk-hash mismatch as a stale deploy — fetch the deployed chunk and grep for a known string.
4. **[2026-11-28] npm version mismatch breaks `npm ci` on Render**
   Do instead: regenerate the lock with `npx npm@10.9.9 install`; the image ships npm 10.9.9, local is 11.x.
5. **[2026-11-28] PowerShell `rg` fails on nested quotes**
   Do instead: run `rg` with one simple pattern per call; no `class="..."` inside a double-quoted command.
6. **[2026-12-09] Every write screen sends `branch`; never trust `$fallback` alone**
   Do instead: Sales (`SaleSheet`), Stock, Expenses and Utang post `branch` from `?branch=`; controllers resolve `$selected ?: $fallback` (staff stay pinned by `Period::branch`). A bare `$fallback` writes to the first branch no matter what the owner picked.
7. **[2026-12-09] The assistant is a deterministic intent engine, not a tip generator**
   Do instead: extend `AssistantService::answerFromData` for new questions and add the case to `CashIkoFlowTest`; default period is "this month", Filipino uses "Ang kita mo", and answers only contain data the snapshot proves.
8. **[2026-12-09] Data reset needs the typed phrase server-side**
   Do instead: `DataController::reset` compares `confirm` to `reset my store data`; both the Settings sheet and the test must send it, and a wrong phrase must leave the business intact.

## UI & Mobile Guardrails
1. **[2026-11-28] `window.confirm()` is banned — use `ConfirmDialog`**
   Do instead: set `pending = { title, message, confirmLabel, run }` and render `<ConfirmDialog :open="!!pending" @confirm="runPending" @cancel="pending = null" />`; for chained confirmations clear `pending` *before* running the job.
2. **[2026-11-28] A record detail is a `Sheet`, never a second route**
   Do instead: customer ledgers, sale details and forms open over the list (bottom sheet on phone, centred on desktop); only list pages are routes.
3. **[2026-11-28] Phones have no drawer — bottom tabs plus `/more` only**
   Do instead: never re-add a burger/drawer; a new secondary screen goes on the More hub, and the mobile header stays a brand strip with the branch switch.
4. **[2026-11-28] Long names: two clamped lines, not `truncate`**
   Do instead: `line-clamp-2` on the name with the amount `shrink-0` beside it, and push status/tag pills to their own line — a single-line ellipsis hides who owes what.
5. **[2026-11-28] Branch changes must remount the page**
   Do instead: `router.reload({ preserveState: false })` — every page reads `?branch=` on setup, so a preserved component keeps filtering by the old branch.
6. **[2026-11-28] Component classes must live in `@layer components`**
   Do instead: a bare `.input`/`.chip` rule is emitted after `@tailwind utilities` and silently kills every non-`!` override (`w-auto`, `pl-9`, `text-xs`).
7. **[2026-11-28] iOS zooms the page on any focused control under 16px**
   Do instead: `.input` is `text-[16px]`; never add `text-sm`/`text-[15px]` to an input, select or textarea.
8. **[2026-11-28] `:root { font-size: 17px }` scales every rem utility**
   Do instead: `h-16` renders 68px and `pb-24` renders 102px; size fixed bars in px or check the math.
9. **[2026-11-28] The shell breakpoint is `lg:` (1024), content grids use `md:` (768)**
   Do instead: sidebar/header/tabs stay `lg:`; an iPad in portrait keeps the bottom tabs on purpose.
10. **[2026-11-28] Global `button { min-height: 44px }` is the touch floor**
    Do instead: do not re-add `tap-target` to plain buttons; it is only needed on anchors and icon-only controls. Use `h-[18px] w-[18px]` for lucide — `h-4.5` does not exist, and this lucide build has no `XMark` (import `X`).

## Domain Behavior Guardrails
1. **[2026-11-28] Utang rows are voidable, sale-linked rows are not**
   Do instead: `utang.void` deletes the ledger row; if `sale_id` is set, refuse with "void the sale instead" so stock and debt cannot diverge.
2. **[2026-11-28] Nothing pretends to send a reminder**
   Do instead: there is no SMS/email provider — the customer modal offers copy-to-clipboard and the phone's own `sms:` link; never re-add a Reminders tab or a `reminders.store` endpoint.
3. **[2026-11-28] Customer tags are `none | trusted | watch`**
   Do instead: show a pill on every row (including "No tag"), set it in the customer modal and on new-customer creation; the column defaults to `none`.
4. **[2026-11-28] Dead stock is a 30-day clock, not a missing sale**
   Do instead: anchor on `last_sold_at ?? created_at`; a product added today is never dead, and only `quantity > 0` counts — one helper `isDeadStock()` feeds both the filter and the payload.
5. **[2026-11-28] Categories and units are vocabulary strings, not foreign keys**
   Do instead: keep `products.category` / `products.unit` as strings (the POS and reports read them); `stock_options` holds the lists, a rename cascades with one `UPDATE`, and a delete is refused while `used > 0`. Expense categories mirror the pattern in `expense_categories`, and "Other" plus a typed name is stored as a real category.
6. **[2026-11-28] Cash is the built-in default payment method**
   Do instead: it is always active, never deletable, and never carries a QR — `PaymentMethod::qrUrl()` returns null for `code === 'cash'`.
7. **[2026-11-28] The POS is a three-step flow on phones only**
   Do instead: below `lg`, `SaleSheet.vue` steps `catalog` → `cart` → `payment` (Escape/back walk one step); at `lg` the same markup is forced into the split view by `lg:` classes — never add a second copy of the panel markup.
8. **[2026-11-28] `Toaster` is mounted per page, not in the layout**
   Do instead: any page that can receive `with('success')` must render `<Toaster />`.
9. **[2026-11-28] `t()` keys are the exact English sentence**
   Do instead: match punctuation, `−` (U+2212) and curly quotes; new user-facing strings need a `lib/locales/fil/*.js` entry.
10. **[2026-11-28] Never name a variable `t` in a component that imports `t()`**
    Do instead: the page renders blank; use `tab`, `item`, `line`.

## User Directives
1. **[2026-11-28] Sans-serif only — Inter with Helvetica/Arial fallbacks**
   Do instead: never introduce a display serif; the font stack lives in `tailwind.config.js`.
2. **[2026-11-28] No invented proof in marketing copy**
   Do instead: no testimonials, logos, ratings or unsourced stats; label illustrative data.
3. **[2026-11-28] Staging, commits and pushes need explicit authorization**
   Do instead: stop and ask before `git add`, `git commit` or `git push`.
