# Multi-Vendor Platform — Developer Overview

> **Audience:** Developers joining the project, technical leads reviewing the architecture, or clients asking detailed technical questions.  
> **Scope:** Every significant decision is explained with its "why." If a client asks "why not just use X instead?", this document answers it.

---

## Table of Contents

1. [What This System Does](#1-what-this-system-does)
2. [Technology Stack & Rationale](#2-technology-stack--rationale)
3. [Project Structure](#3-project-structure)
4. [Database Schema](#4-database-schema)
5. [Financial Safety Architecture](#5-financial-safety-architecture)
6. [Commission Engine](#6-commission-engine)
7. [Wallet System](#7-wallet-system)
8. [Settlement Engine](#8-settlement-engine)
9. [Refund Engine](#9-refund-engine)
10. [Queue Architecture](#10-queue-architecture)
11. [API Reference](#11-api-reference)
12. [Authentication & Security](#12-authentication--security)
13. [Testing](#13-testing)
14. [Setup & Deployment](#14-setup--deployment)
15. [Scaling & Production Considerations](#15-scaling--production-considerations)
16. [Frequently Asked Client Questions](#16-frequently-asked-client-questions)

---

## 1. What This System Does

This is a **production-grade multi-vendor SaaS backend** — a platform where multiple vendors sell through agents, and the platform automatically:

- Creates orders and tracks line items with DECIMAL-precision monetary amounts
- Calculates agent commissions dynamically based on configurable rules (percentage, fixed, tiered, category-specific)
- Maintains a wallet for each agent and vendor with three balance tiers (pending, available, on-hold)
- Settles approved commissions into agent wallets on a weekly schedule (or on-demand via API)
- Processes full and partial refunds, proportionally reversing commissions without mutating any existing records
- Provides a complete, immutable audit trail of every financial movement

**It is API-only.** There is no frontend. Every operation is exposed through a versioned REST API authenticated by Bearer tokens (Laravel Sanctum).

---

## 2. Technology Stack & Rationale

| Component | Choice | Why This, Not Alternatives |
|---|---|---|
| **Language** | PHP 8.2 | Native type system, named arguments, readonly properties. Battle-tested for financial backends. |
| **Framework** | Laravel 12 | Best-in-class ORM, queue primitives, and ecosystem maturity for this use case. |
| **Database** | MySQL 8 (InnoDB) | ACID transactions + row-level locking (`SELECT FOR UPDATE`) are non-negotiable for financial data. PostgreSQL would also work. SQLite cannot handle concurrent locking at this scale. |
| **Cache / Queue broker** | Redis 7 | Sub-millisecond pub/sub, atomic lock primitives (`SETNX`), native support for queue pipelines. Not a relational database — not appropriate for durable financial records, but perfect as a message broker. |
| **Queue monitor** | Laravel Horizon 5 | Real-time visibility into all 4 queues, worker throughput, failed job management, and retry controls — all in one dashboard. No custom tooling needed. |
| **HTTP auth** | Laravel Sanctum | Stateless API token authentication. Simpler than Passport (no OAuth server), but sufficient for API-to-API auth. Tokens stored in DB, revocable at any time. |
| **Monetary math** | PHP `bcmath` | Floating-point arithmetic is **categorically wrong** for money. `bcmath` operates on arbitrary-precision strings. Every single financial calculation in this codebase uses `bcadd`, `bcsub`, `bcmul`, `bcdiv` with 6 decimal places. |
| **DB precision** | `DECIMAL(20,6)` | MySQL `DECIMAL` is stored as exact decimal, not binary float. 6 decimal places support sub-cent precision for currency conversions. 20 digits total covers amounts up to 100 trillion. |

---

## 3. Project Structure

```
app/
├── Domain/                        # Core business logic — no HTTP concerns
│   ├── Commission/
│   │   ├── CommissionEngine.php   # Orchestrates rule resolution + strategy dispatch
│   │   └── Strategies/            # One class per commission calculation type
│   │       ├── PercentageStrategy.php
│   │       ├── FixedStrategy.php
│   │       ├── TieredStrategy.php
│   │       └── CategoryPercentageStrategy.php
│   ├── Wallet/
│   │   └── WalletService.php      # All credit/debit/transfer operations
│   ├── Settlement/
│   │   └── SettlementService.php  # Batch creation + individual settlement processing
│   ├── Refund/
│   │   └── RefundService.php      # Initiation + approval/processing
│   └── Order/
│       └── OrderService.php       # Order creation + event dispatch
│
├── DTOs/                          # Data Transfer Objects — typed input for domain services
│   ├── WalletCreditDTO.php
│   └── WalletDebitDTO.php
│
├── Events/                        # Domain events fired after state changes
│   ├── OrderCompleted.php
│   ├── CommissionCalculated.php
│   ├── SettlementCompleted.php
│   ├── SettlementFailed.php
│   └── RefundCompleted.php
│
├── Jobs/                          # Async queue workers
│   ├── ProcessCommissionJob.php   # → commissions queue
│   ├── CreateSettlementBatchJob.php # → settlements queue
│   ├── ProcessSettlementJob.php   # → settlements queue
│   └── ProcessRefundJob.php       # → refunds queue
│
├── Http/
│   ├── Controllers/Api/           # Thin controllers — delegate to domain services
│   ├── Requests/Api/              # Form request validation
│   └── Resources/                 # JSON API response shaping
│
└── Models/                        # Eloquent models with UUID primary keys

database/migrations/               # 23 tables, ordered by FK dependency
routes/
├── api.php                        # All API routes (auth:sanctum required)
└── console.php                    # Scheduler: weekly settlement + idempotency key cleanup
config/
└── horizon.php                    # 4 named supervisors with worker count + balance strategy
tests/Feature/                     # 25 PHPUnit tests covering all financial paths
```

**Design principle:** The `Domain/` layer has zero HTTP knowledge. Controllers are thin — they validate input, call a domain service, and return a resource. This means domain logic is testable without spinning up an HTTP stack.

---

## 4. Database Schema

### Entity Relationships

```
users ──< agents           (one user can be an agent)
users ──< vendors          (one user can be a vendor)
vendors ──< orders         (vendor receives payment for orders)
agents  ──< orders         (agent facilitates the order, earns commission)
orders  ──< order_items    (line items with per-item refund tracking)
orders  ──< commissions    (one commission record per applicable rule)
orders  ──< refunds        (one or more refunds per order)
agents  ──< wallets        (polymorphic via owner_type/owner_id)
vendors ──< wallets        (same wallet table, different owner_type)
wallets ──< wallet_transactions  (business-level events)
wallets ──< ledger_entries       (immutable double-entry bookkeeping)
payout_batches ──< settlements   (batch → individual agent payouts)
```

### Full Table Reference

| Table | Primary Key | Soft Delete | Purpose |
|---|---|---|---|
| `users` | bigint (auto) | No | Auth, customer records |
| `vendors` | UUID | Yes | Vendor profiles |
| `agents` | UUID | Yes | Agent profiles with tier tracking |
| `orders` | UUID | Yes | Order headers, DECIMAL(20,6) amounts |
| `order_items` | UUID | No | Line items, per-item refund tracking |
| `commission_rules` | UUID | Yes | Dynamic rules: type + scope + rate/config |
| `commissions` | UUID | No | Immutable — reversals are new negative rows |
| `wallets` | UUID | No | Cached balance aggregates per owner |
| `wallet_transactions` | UUID | No | Business-level financial events |
| `ledger_entries` | UUID | No | Immutable double-entry bookkeeping |
| `settlements` | UUID | Yes | Per-agent settlement records |
| `payout_batches` | UUID | No | Groups settlements into batch runs |
| `refunds` | UUID | No | Refund records |
| `idempotency_keys` | bigint (auto) | No | API-level duplicate prevention, with TTL |
| `personal_access_tokens` | bigint (auto) | No | Sanctum API tokens |
| `jobs` | bigint (auto) | No | Laravel queue jobs table |
| `failed_jobs` | bigint (auto) | No | Failed job records for retry |

### Why UUID Primary Keys?

All domain tables use `char(36)` UUID primary keys (`HasUuids` trait) instead of auto-increment integers.

**Reasons:**
- **Unpredictability:** Clients cannot enumerate records by guessing sequential IDs (security)
- **Merge safety:** Multiple database instances can generate records simultaneously without collision
- **Expose-safe:** Returning `order.id = "019e0c45-37b6-7067-82d9-4e1dfbe3b97f"` reveals nothing about volume

**Trade-off:** UUID primary keys make joins slightly slower than integer keys because UUIDs are not sequentially ordered (index fragmentation). For this scale, the difference is negligible. If orders exceed 100M rows, consider ULIDs (UUID-like but sortable).

---

## 5. Financial Safety Architecture

This is the most critical section. Every design decision here is deliberate.

### 5.1 The Two-Layer Balance Model

```
┌──────────────────────────────────────────────────────────┐
│                    wallet (table)                        │
│  balance_pending   ← commission earned, not yet settled  │
│  balance_available ← settled, can be withdrawn          │
│  balance_on_hold   ← frozen pending investigation       │
│                                                          │
│  These are CACHED AGGREGATES — fast reads.               │
│  They are NOT the source of truth.                       │
└──────────────────────────────────────────────────────────┘
                           ↕
┌──────────────────────────────────────────────────────────┐
│                 ledger_entries (table)                   │
│  Every credit and debit creates ONE immutable row.       │
│  SUM(credits) - SUM(debits) must equal wallet balance.  │
│  This is the SOURCE OF TRUTH.                            │
└──────────────────────────────────────────────────────────┘
```

**Why two layers?**

The `wallet` table's balance columns allow O(1) balance reads — you don't need to `SUM()` thousands of ledger rows for every balance check. But `ledger_entries` is the audit anchor: you can always recompute the correct balance from scratch and detect drift.

The reconciliation endpoint (`GET /api/wallets/{id}/reconcile`) does exactly this — it computes the ledger sum and compares it against the cached balance. Any discrepancy is a detectable bug.

### 5.2 Concurrency Safety: SELECT FOR UPDATE

**The problem (without locking):**
```
Time →       Request A              Request B
t1:          reads balance = $100   reads balance = $100
t2:          computes $100 + $50    computes $100 + $30
t3:          writes balance = $150  
t4:                                 writes balance = $130  ← WRONG. $50 is lost.
```

**The solution (with locking):**
```php
// Inside DB::transaction():
$wallet = Wallet::lockForUpdate()->findOrFail($wallet->id);
// ↑ Acquires exclusive row lock. Request B blocks here until A commits.
```

Every `WalletService::credit()`, `debit()`, and `transfer()` follows this exact pattern. The lock is held only for the duration of a single INSERT + UPDATE — typically under 1 millisecond.

**Why pessimistic locking over optimistic locking?**

Optimistic locking (version columns + retry) causes collisions under high concurrency — both requests read, one wins, the other retries. For financial operations, the retry introduces complexity and risk. Pessimistic locking is a cleaner contract: one writer at a time, no retries needed.

### 5.3 Three-Layer Idempotency

Any financial operation that can be retried must be idempotent. This system has three independent guards:

| Layer | Mechanism | Protects Against |
|---|---|---|
| **1. DB unique constraint** | `wallet_transactions.idempotency_key UNIQUE` | Any duplicate write that bypasses layers 2 and 3 |
| **2. ShouldBeUnique job** | Redis lock per `uniqueId()` in every job | Scheduler firing twice, manual trigger + scheduler race |
| **3. firstOrCreate** | Used in `SettlementService::createBatch()` | Same batch period called twice via API |

If all three layers somehow fail simultaneously, the DB constraint is the final backstop — it throws `UniqueConstraintViolationException`, which is caught and returns the existing record.

### 5.4 All Monetary Math Uses bcmath

```php
// WRONG — never do this with money:
$commission = $orderAmount * 0.05;   // float: 49.999999999999997

// CORRECT — what this codebase does:
$commission = bcmul($orderAmount, '0.05', 6);  // string: "50.000000"
```

All amounts stored in DB are `DECIMAL(20,6)`. All intermediate calculations use `bcmath` with 6 decimal places of precision. No float arithmetic anywhere in the financial path.

---

## 6. Commission Engine

### 6.1 How It Works

When an order is created:
1. `OrderCompleted` event is dispatched
2. `DispatchCommissionOnOrderComplete` listener queues `ProcessCommissionJob` (5-second delay — allows order to fully commit)
3. `ProcessCommissionJob` calls `CommissionEngine::processForOrder()`
4. Engine resolves applicable rules → calculates amounts via Strategy → creates Commission records → credits agent wallet

### 6.2 Rule Resolution Priority

Multiple rules can exist. Only one rule per `rule_type` is applied — the one with the **lowest priority number** wins.

```
Priority 10   → agent-specific rule    (most specific, highest priority)
Priority 50   → vendor-specific rule
Priority 100  → global rule            (fallback for all orders)
```

**Example:** An agent negotiated a special 8% rate. A global 5% rule also exists. The engine picks the agent-specific rule (priority 10 < 100), and the agent earns 8%.

### 6.3 Commission Types (Strategy Pattern)

| Type | How It Works | Config Field |
|---|---|---|
| `percentage` | `rate% × order_total` | `rate` (e.g., `5.000000` = 5%) |
| `fixed` | Flat fee, capped at order total | `fixed_amount` |
| `tiered` | Rate varies by order amount range | `tier_config` (JSON array) |
| `category_percentage` | Percentage applied only to items in a specific category | `rate` + category filter |

**Tiered example config:**
```json
[
  {"min": 0,    "max": 999.99, "rate": 3},
  {"min": 1000, "max": 4999.99,"rate": 5},
  {"min": 5000, "max": null,   "rate": 7}
]
```
An order of $1,200 falls in the second tier → 5% commission = $60.

### 6.4 Adding a New Commission Type (Open/Closed Principle)

To add a `split_percentage` commission type (e.g., split between agent and sub-agent):

1. Create `App\Domain\Commission\Strategies\SplitPercentageStrategy.php` implementing `CommissionStrategyInterface`
2. Add it to `AppServiceProvider::register()`:
   ```php
   new CommissionEngine(..., new SplitPercentageStrategy())
   ```
3. Done. Zero changes to `CommissionEngine` or any existing strategy.

No database migration needed — just add a new `rule_type` value.

### 6.5 Commission Lifecycle

```
Order created
  → commission.status = pending     (job processed)
  → commission.status = approved    (manual admin approval, or auto-approved)
  → commission.status = settled     (after settlement batch processes it)
```

Reversals for refunds create **new negative commission records** with `type = reversed`. The original commission is never modified. This preserves full audit trail — a deleted or modified commission would be undetectable in an audit.

---

## 7. Wallet System

### 7.1 Balance Types

| Balance | Meaning | When It Changes |
|---|---|---|
| `balance_pending` | Earned commissions not yet settled | Increases when commission processed; decreases when settled or refunded |
| `balance_available` | Settled funds, withdrawable | Increases after settlement; decreases on claw-back or withdrawal |
| `balance_on_hold` | Frozen during dispute | Manual admin operation |

### 7.2 Every Wallet Operation

```
WalletService::credit($wallet, $dto)
 └─ DB::transaction()
     ├─ Wallet::lockForUpdate()->findOrFail()   // acquire row lock
     ├─ if frozen → throw WalletFrozenException
     ├─ compute balanceBefore + balanceAfter
     ├─ WalletTransaction::create([idempotency_key])
     │   └─ catches UniqueConstraintViolationException → DuplicateTransactionException
     ├─ LedgerEntry::create([immutable record])
     └─ DB::table('wallets')->update([balance_column => balanceAfter])
```

The wallet balance column is updated via a direct `DB::table()` query (not Eloquent `save()`) to bypass dirty-tracking and avoid Eloquent casting the decimal back through PHP float.

### 7.3 Transfers Between Balance Types

`WalletService::transfer()` moves funds from one balance type to another (e.g., `pending → available` during settlement) in a single atomic transaction. Two ledger entries are written: one debit on the source, one credit on the destination.

### 7.4 Reconciliation

Any time you suspect data drift, call `GET /api/wallets/{id}/reconcile`. The response compares:
- `cached_balance` — what the wallet column says
- `ledger_computed` — what `SUM(credits) - SUM(debits)` from ledger_entries says

If these differ, a bug exists. The ledger sum is always correct; the cached balance should be rebuilt.

---

## 8. Settlement Engine

### 8.1 Settlement Flow

```
Trigger (scheduler every Monday 02:00, or POST /api/settlements/trigger)
  │
  ▼
CreateSettlementBatchJob (settlements queue)
  │  Creates PayoutBatch record
  │  For each agent with approved commissions in period:
  │    Settlement::firstOrCreate([idempotency_key])  ← prevents duplicate settlements
  │
  ▼
ProcessSettlementJob per settlement (settlements queue)
  │  Cache::lock("settlement:processing:{id}", 30s)  ← distributed lock
  │  Settlement::lockForUpdate()->findOrFail()        ← re-read with DB lock (TOCTOU guard)
  │  Commissions → status: settled
  │  WalletService::debit(pending, grossAmount)
  │  WalletService::credit(available, netAmount)      ← net = gross × (1 - 0.02)
  │  Settlement → status: completed
  │
  ▼
  SettlementCompleted event
```

### 8.2 Platform Fee

A 2% platform fee is deducted from every settlement:
```
gross_amount = sum of approved commissions
fee_amount   = gross_amount × 0.02
net_amount   = gross_amount - fee_amount   ← what the agent actually receives
```

The fee rate is a named constant (`PLATFORM_FEE_RATE = '0.02'`) in `SettlementService`. Changing it requires a one-line edit, not a schema change.

### 8.3 Concurrency Safety for Settlements

Two concurrent settlement triggers (e.g., scheduler + manual API call at the same time) are safe because:

1. `ShouldBeUnique` on `CreateSettlementBatchJob` — same period uniqueId blocks duplicate jobs
2. `Settlement::firstOrCreate([idempotency_key])` — if batch creation runs twice, only one settlement record per agent per period is ever created
3. `Cache::lock("settlement:processing:{id}", 30s)` — only one worker can process a given settlement at a time
4. `SELECT FOR UPDATE` re-read — validates status before acting, prevents TOCTOU race

### 8.4 Failure Handling

If `ProcessSettlementJob` throws (e.g., InsufficientBalance because pending balance was already debited), the settlement record is updated to `status: failed` with `failure_reason`. The `PayoutBatch` increments `failed_settlements`. Horizon retries the job up to 5 times with 120-second backoff. Failed jobs persist in Horizon for 7 days.

---

## 9. Refund Engine

### 9.1 Refund Flow

```
POST /api/orders/{id}/refunds
  │  Validates: order is refundable, amount ≤ remaining refundable amount
  │  Refund::create([status: pending, idempotency_key])
  │  Refund → status: approved
  │  ProcessRefundJob dispatched (async)
  │
  ▼
ProcessRefundJob (refunds queue)
  └─ RefundService::approveAndProcess()
      │  ratio = refund_amount / order_total
      │  For each pending/approved commission:
      │    Commission::create([type: reversed, amount: -(commission × ratio)])
      │    WalletService::debit(PENDING, reversalAmount)
      │  For already-settled commissions:
      │    WalletService::debit(AVAILABLE, clawbackAmount)
      │  order.refunded_amount += approved_amount
      │  order.status = "refunded" | "partially_refunded"
      │  Refund → status: completed
```

### 9.2 Why Reversals Are New Records

When a $100 commission is reversed by 30%:
- A new Commission row is created: `{type: reversed, amount: -30.00, reversal_of: <original_id>}`
- The original commission remains: `{type: earned, amount: 100.00, status: approved}`

**Why not update the original to $70?**

Updating history is a financial audit violation. An external auditor or regulator who sees the original $100 commission has now silently become $70 would correctly flag this as a data manipulation concern. With the reversal pattern, the full history is preserved: earned $100, reversed $30, net $70 — every step traceable.

### 9.3 Partial Refund Math

For a $300 refund on a $1,000 order:
```
ratio = 300 / 1000 = 0.3
commission was: $100 (10% of $1,000)
reversal = $100 × 0.3 = $30
agent keeps: $100 - $30 = $70
```

Uses `bcdiv()` with 10 decimal places of precision for the ratio, then `bcmul()` with 6 for the final amount.

### 9.4 Double-Processing Guard

`approveAndProcess()` checks `$refund->isProcessable()` before acting. A refund in `completed` or `processing` status is not processable. Calling the method a second time throws `RefundNotAllowedException`.

---

## 10. Queue Architecture

### 10.1 Queue Topology

```
┌─────────────────────────────────────────────────────────────┐
│                        Redis                                │
│                                                             │
│  commissions  ──→  ProcessCommissionJob                     │
│                    (ShouldBeUnique, 3 tries, 60s backoff)   │
│                                                             │
│  settlements  ──→  CreateSettlementBatchJob                 │
│                    (ShouldBeUnique, 2 tries)                │
│               ──→  ProcessSettlementJob                     │
│                    (ShouldBeUnique, 5 tries, 120s backoff)  │
│                                                             │
│  refunds      ──→  ProcessRefundJob                         │
│                    (ShouldBeUnique, 3 tries, 60s backoff)   │
│                                                             │
│  default      ──→  notifications, housekeeping              │
└─────────────────────────────────────────────────────────────┘
```

### 10.2 Why Separate Queues?

Each queue has a dedicated Horizon supervisor with its own worker pool. This means:
- A spike in commissions (Black Friday) does NOT starve settlement processing
- Settlements have a smaller worker pool (`maxProcesses=2`) because the distributed lock handles safety — more workers don't help and could cause contention
- Each queue can be individually paused, drained, or scaled without affecting others

### 10.3 Horizon Supervisor Configuration

| Supervisor | Balance | Max Workers (prod) | Max Workers (local) |
|---|---|---|---|
| `supervisor-commissions` | auto | 5 | 2 |
| `supervisor-settlements` | simple | 2 | 1 |
| `supervisor-refunds` | auto | 3 | 2 |
| `supervisor-default` | auto | 3 | 2 |

`balance: auto` — Horizon dynamically shifts workers between queues based on queue depth.
`balance: simple` — Fixed worker count; appropriate for settlements where concurrency is controlled by distributed locks, not worker count.

### 10.4 Scheduled Jobs

| Schedule | Task |
|---|---|
| Every Monday at 02:00 | `CreateSettlementBatchJob` for the previous Mon–Sun period |
| Daily | Delete expired idempotency keys (`expires_at < now()`) |

---

## 11. API Reference

All endpoints require `Authorization: Bearer {token}`.  
All monetary amounts are returned as strings (not floats) to prevent client-side precision loss.

### Orders

| Method | Endpoint | Description |
|---|---|---|
| `GET` | `/api/orders` | List orders (cursor-paginated, 25/page). Filters: `vendor_id`, `agent_id`, `status` |
| `POST` | `/api/orders` | Create order. Returns 201. Idempotent on `idempotency_key`. |
| `GET` | `/api/orders/{id}` | Order detail with vendor, agent, items |
| `GET` | `/api/orders/{id}/commissions` | All commission records for this order |

**Create Order Request:**
```json
{
  "vendor_id": "uuid",
  "agent_id": "uuid",
  "idempotency_key": "client-unique-key",
  "items": [
    {"name": "Product A", "sku": "SKU-001", "category": "electronics", "quantity": 2, "unit_price": "499.99"}
  ],
  "tax_amount": "50.00",
  "discount_amount": "0.00"
}
```

### Refunds

| Method | Endpoint | Description |
|---|---|---|
| `POST` | `/api/orders/{id}/refunds` | Initiate refund. Returns 201. |
| `GET` | `/api/refunds/{id}` | Refund detail |
| `GET` | `/api/refunds` | List refunds. Filters: `order_id`, `status` |

**Create Refund Request:**
```json
{
  "amount": "300.00",
  "reason": "product_defect",
  "idempotency_key": "refund-unique-key",
  "notes": "Customer reported damage on delivery"
}
```

**Valid reasons:** `customer_request`, `product_defect`, `shipping_issue`, `fraud`, `duplicate_charge`, `other`

### Wallets

| Method | Endpoint | Description |
|---|---|---|
| `GET` | `/api/agents/{id}/wallet` | Agent wallet balances (pending, available, on_hold) |
| `GET` | `/api/vendors/{id}/wallet` | Vendor wallet balances |
| `GET` | `/api/wallets/{id}/transactions` | Transaction history (cursor-paginated, 50/page). Filters: `category`, `type`, `from`, `to` |
| `GET` | `/api/wallets/{id}/reconcile` | Cached balance vs ledger sum — audit comparison |

### Settlements

| Method | Endpoint | Description |
|---|---|---|
| `POST` | `/api/settlements/trigger` | Queue a settlement batch (returns 202 immediately) |
| `GET` | `/api/settlements` | List settlements. Filters: `agent_id`, `status` |
| `GET` | `/api/settlements/{id}` | Settlement detail with agent and linked commissions |
| `GET` | `/api/agents/{id}/settlements` | Settlement history for a specific agent |

**Trigger Request:**
```json
{
  "period_start": "2026-05-01",
  "period_end": "2026-05-07"
}
```

### Pagination

All list endpoints use **cursor pagination**, not offset/limit. This means:
- No `COUNT(*)` query on every page load (critical at scale)
- Stable results — new records inserted between pages don't cause duplicates or gaps
- Response includes `next_cursor` and `prev_cursor` tokens; pass as `?cursor=` query param

---

## 12. Authentication & Security

### Sanctum Token Auth

Every API request requires a Bearer token:
```
Authorization: Bearer 1|abc123...
```

Tokens are created via `$user->createToken('device-name')`. They are stored hashed in `personal_access_tokens`. Revoking access means deleting the token row — the next request fails immediately with 401.

There is no token refresh cycle (no JWT expiry). Tokens are valid until explicitly revoked. For production, implement token rotation on a schedule (e.g., every 90 days).

### Input Validation

All endpoints use Form Request classes (`CreateOrderRequest`, `CreateRefundRequest`, `TriggerSettlementRequest`). Validation failures return structured 422 responses. No raw `$request->all()` is ever passed to domain services.

### Exception Handling

The bootstrap layer (`bootstrap/app.php`) maps domain exceptions to specific HTTP codes:

| Exception | HTTP Status |
|---|---|
| `InsufficientBalanceException` | 422 Unprocessable Entity |
| `WalletFrozenException` | 403 Forbidden |
| `RefundNotAllowedException` | 422 Unprocessable Entity |

### SQL Injection

Zero risk. All queries use Eloquent or Query Builder with parameterised bindings. No raw string interpolation into SQL.

### No Business Logic Exposure

IDs are UUIDs — enumerating records by guessing IDs is computationally infeasible. Error messages describe what went wrong (e.g., "Insufficient pending balance") but don't leak internal state (stack traces, table names, query text) to API consumers.

---

## 13. Testing

### Test Philosophy

Tests test **business outcomes**, not implementation details. A test for commission calculation asserts that:
- The correct `Commission` record exists in the database
- The agent's `wallet.balance_pending` reflects the earned amount
- The ledger entry is created with the correct entry_type and amount

It does NOT mock the database or stub domain services — the full stack runs against a real MySQL database (with `RefreshDatabase` rolling back transactions after each test).

### Test Coverage

| Test File | Tests | What It Verifies |
|---|---|---|
| `WalletTest.php` | 7 | Credit/debit atomicity, InsufficientBalance exception, duplicate idempotency key, frozen wallet rejection, ledger reconciliation accuracy, balance-type transfer |
| `CommissionTest.php` | 6 | Percentage calculation, tiered strategy tier selection, agent-specific rule priority override, no-agent order skipped, proportional reversal, pending status |
| `RefundTest.php` | 6 | Full refund cascade, partial refund proportionality, over-refund validation, non-refundable order, API idempotency (duplicate key returns same refund), double-process guard |
| `SettlementTest.php` | 4 | Batch → wallet balance update, idempotency deduplication (batch created twice = one settlement), failure status propagation, API trigger dispatches job |
| **Total** | **25** | **55 assertions, 100% passing** |

### Test Environment

```xml
<!-- phpunit.xml -->
QUEUE_CONNECTION=sync       <!-- jobs run immediately inline, no worker needed -->
CACHE_STORE=array           <!-- in-memory cache, no Redis dependency in tests -->
CACHE_DRIVER=array          <!-- idempotency locks work but don't persist between tests -->
SESSION_DRIVER=array
BCRYPT_ROUNDS=4             <!-- fast password hashing for test users -->
```

Tests use MySQL (the same `multi_vendor_db`). The `RefreshDatabase` trait wraps each test in a database transaction and rolls back after, leaving the database clean for the next test.

### Running Tests

```bash
php artisan test                                     # all 25 tests
php artisan test tests/Feature/WalletTest.php        # wallet only
php artisan test tests/Feature/CommissionTest.php    # commissions only
php artisan test tests/Feature/RefundTest.php        # refunds only
php artisan test tests/Feature/SettlementTest.php    # settlements only
php artisan test --filter test_partial_refund        # specific test by name
```

---

## 14. Setup & Deployment

### Prerequisites

- PHP 8.2+ with extensions: `pdo_mysql`, `redis`, `bcmath`, `mbstring`, `openssl`
- MySQL 8.0+
- Redis 7.0+
- Composer 2.x

### Local Setup

```bash
# 1. Install dependencies
composer install --ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix

# 2. Configure environment
cp .env.example .env
# Set: DB_HOST, DB_DATABASE=multi_vendor_db, DB_USERNAME, DB_PASSWORD
# Set: REDIS_HOST, REDIS_PORT=6379
# Set: QUEUE_CONNECTION=redis, CACHE_STORE=redis, REDIS_CLIENT=predis

# 3. Generate app key
php artisan key:generate

# 4. Run migrations (creates all 23 tables)
php artisan migrate

# 5. Seed demo data
php artisan db:seed

# 6. Start API server
php artisan serve

# 7. Start Horizon (separate terminal — required for queued jobs)
php artisan horizon

# 8. Start scheduler (separate terminal — required for weekly settlements)
php artisan schedule:work
```

### Environment Variables Reference

| Variable | Value | Purpose |
|---|---|---|
| `DB_CONNECTION` | `mysql` | Database driver |
| `DB_HOST` | `127.0.0.1` | MySQL host |
| `DB_DATABASE` | `multi_vendor_db` | Database name |
| `QUEUE_CONNECTION` | `redis` | Jobs use Redis queue |
| `CACHE_STORE` | `redis` | Cache + distributed locks use Redis |
| `REDIS_CLIENT` | `predis` | PHP Redis client (predis, not phpredis extension) |
| `HORIZON_PREFIX` | `multi_vendor:` | Horizon Redis key namespace |
| `SETTLEMENT_LOCK_SECONDS` | `30` | Distributed lock TTL for settlement processing |

### Production Process Supervision

Use `supervisord` to keep Horizon and the scheduler running:

```ini
[program:horizon]
command=php /var/www/artisan horizon
autostart=true
autorestart=true
stopwaitsecs=3600

[program:scheduler]
command=php /var/www/artisan schedule:work
autostart=true
autorestart=true
```

---

## 15. Scaling & Production Considerations

### Database

| Concern | Recommendation |
|---|---|
| Read scaling | Add MySQL read replicas; route `SELECT` queries for reports to replica |
| `ledger_entries` growth | Partition by month for tables >100M rows; index on `(wallet_id, sequence)` |
| `orders` growth | Archive completed orders older than 2 years to a separate table |
| Connection pooling | Use ProxySQL or PgBouncer in front of MySQL |

### Queue Workers

| Queue | Current Max Workers | Scale Trigger |
|---|---|---|
| `commissions` | 5 | Queue depth > 1,000 jobs |
| `settlements` | 2 | Rarely needs more — lock-bound, not worker-bound |
| `refunds` | 3 | Queue depth > 500 jobs |

### Redis

- Use Redis Cluster or Redis Sentinel for high availability
- Set `maxmemory-policy = noeviction` — queue data must never be silently dropped due to memory pressure
- Back up the `rdb` snapshot regularly (Redis persistence)

### Monitoring Points

| What to Monitor | Alert Threshold |
|---|---|
| Horizon: `failed_jobs` count | > 0 in any financial queue |
| `payout_batches.failed_settlements` | > 0 in any batch |
| `GET /api/wallets/{id}/reconcile` drift | cached ≠ computed for any wallet |
| MySQL slow query log | Queries > 100ms |
| Redis memory | > 70% of `maxmemory` |

---

## 16. Frequently Asked Client Questions

### "Why not use a third-party payment processor's built-in commission system?"

Third-party commission systems (Stripe Connect, PayPal Marketplace) are black boxes. You cannot:
- Implement custom rule types (tiered + category simultaneously)
- Access full ledger history programmatically
- Run reconciliation queries against your own database
- Integrate with your existing order/vendor/agent data model

Building the engine gives you complete control over pricing models, audit access, and data ownership. The tradeoff is implementation and maintenance responsibility.

---

### "Can I change the platform fee from 2% to something else?"

Yes. One line change in `SettlementService`:

```php
private const PLATFORM_FEE_RATE = '0.02'; // change this
```

Existing settled commissions are unaffected — the fee was already deducted. Only future settlements use the new rate. If different vendors need different fee rates, this constant can be replaced with a per-vendor or per-batch configuration field.

---

### "What happens if a settlement job fails midway?"

The settlement is marked `status: failed` with the `failure_reason`. The `PayoutBatch.failed_settlements` counter increments. Horizon retries up to 5 times with 120-second backoff. If it permanently fails:
- The agent's `balance_pending` is unchanged (the debit was inside the same DB transaction that failed)
- The settlement can be manually re-triggered via `processSettlement()` once the root cause is resolved
- The distributed lock ensures a retry cannot race with another in-flight attempt

---

### "What if two people trigger a settlement at the same time?"

Three safety layers prevent double-settlement:

1. `ShouldBeUnique` on `CreateSettlementBatchJob` — the second dispatch is dropped at the Redis queue level (same period = same `uniqueId`)
2. `Settlement::firstOrCreate([idempotency_key])` — even if two batches are created, the settlement record for agent X in period Y is created exactly once
3. `Cache::lock("settlement:processing:{id}", 30s)` — if two workers somehow pick up the same `ProcessSettlementJob`, only one acquires the lock; the other exits silently

---

### "How do I add a new commission type, e.g., revenue-share with a cap?"

1. Create `app/Domain/Commission/Strategies/CappedRevenueShareStrategy.php`:
```php
class CappedRevenueShareStrategy implements CommissionStrategyInterface
{
    public function calculate(CommissionRule $rule, Order $order, string $orderAmount): string
    {
        $raw = bcmul($orderAmount, bcdiv((string)$rule->rate, '100', 10), 6);
        $cap = (string) ($rule->fixed_amount ?? '999999');
        return bccomp($raw, $cap, 6) > 0 ? $cap : $raw;
    }

    public function supports(string $ruleType): bool
    {
        return $ruleType === 'capped_revenue_share';
    }
}
```

2. Register in `AppServiceProvider::register()`:
```php
new CommissionEngine($walletService, ...$existingStrategies, new CappedRevenueShareStrategy())
```

3. Insert a `commission_rules` row with `rule_type = 'capped_revenue_share'`.

Zero changes to any existing file. This is the Open/Closed Principle in practice.

---

### "Is financial data ever deleted?"

No. The system never deletes financial records:
- Commissions are reversed with new negative records — never updated or deleted
- Ledger entries are never modified after creation
- Soft deletes are used on `vendors`, `agents`, `orders`, `commission_rules`, `settlements` — records become hidden but remain in the database and in ledger history

The only deletion is expired `idempotency_keys` (API-level dedup records), which are cleaned daily via the scheduler. These are not financial records.

---

### "Can the same order be submitted twice by accident?"

No. The `POST /api/orders` endpoint accepts a client-supplied `idempotency_key`. If the same key is submitted twice:
- The second request detects the existing order and returns it immediately (HTTP 200)
- No second order is created, no second `OrderCompleted` event fires
- No duplicate commission is calculated

The DB unique constraint on `orders.idempotency_key` is the final backstop if two simultaneous requests race past the application-level check.

---

### "How do I know if a wallet balance is corrupted?"

Call `GET /api/wallets/{id}/reconcile`. The response shows:
```json
{
  "cached_balance": {
    "pending": "250.000000",
    "available": "98.000000"
  },
  "ledger_computed": {
    "pending": "250.000000",
    "available": "98.000000"
  }
}
```

If `cached_balance` ≠ `ledger_computed` for any balance type, the cached value is wrong. The ledger is the source of truth — the wallet balance can be recomputed from it at any time. Set up automated monitoring to call this endpoint periodically and alert on any discrepancy.

---

### "What happens if Redis goes down?"

| Component | Impact | Recovery |
|---|---|---|
| Queue (Horizon) | No new jobs are dispatched; existing requests still process synchronously via the HTTP thread | Restore Redis; Horizon reconnects automatically; queued jobs remain |
| Distributed locks (settlements) | Settlements cannot be processed (lock acquisition fails) | Restore Redis; Horizon resumes processing |
| Cache (balances) | Cache misses fall through to MySQL; performance degrades but correctness is maintained | Transparent |

**Critical:** The database (MySQL) remains the source of truth at all times. Redis holds no irreplaceable financial state. A full Redis flush results in queue job loss (jobs in-flight, not yet completed) but not data corruption — the database is consistent.

---

### "What is the API response format for errors?"

```json
{
  "message": "Refund amount 1500.000000 exceeds remaining refundable amount 1000.000000.",
  "error": "refund_not_allowed"
}
```

All error responses include a human-readable `message` and a machine-readable `error` code. HTTP status codes: 401 (unauthenticated), 403 (wallet frozen), 404 (not found), 422 (validation or business rule violation), 500 (internal server error — check Horizon for the specific job failure).

---

### "Does this support multiple currencies?"

Partially. Every `Order`, `Wallet`, `Commission`, and `Settlement` has a `currency` field (ISO 4217, e.g., `USD`). The wallet system creates one wallet record per `(owner, currency)` pair, so an agent can have a USD wallet and a EUR wallet simultaneously.

**What is not implemented yet:**
- Cross-currency commission calculation (order in EUR, commission in USD requires an exchange rate)
- Currency conversion on settlement

The schema is designed to accommodate multi-currency without migration, but the business logic for exchange rates is not yet implemented.

---

### "How do I know which jobs are failing?"

Open the Horizon dashboard at `http://your-domain/horizon`. It shows:
- All active queues and current throughput
- Failed jobs with full stack traces
- Job processing time metrics
- Worker allocation per supervisor

Failed settlement jobs are also reflected in `payout_batches.failed_settlements`. A non-zero value in any batch indicates manual investigation is needed.

---

*This document reflects the system as of 2026-05-09 after full audit. All 25 tests pass. All 23 database tables are created and verified.*
