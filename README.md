# MultiVendor Platform — Production-Grade Backend

A fintech-quality multi-vendor SaaS backend built with Laravel 12, featuring
atomic wallet operations, ledger-based financial tracking, idempotent settlement
processing, and dynamic commission calculation via the Strategy pattern.

---

## Architecture Overview

```
┌─────────────────────────────────────────────────────────────────┐
│                        HTTP Layer (API)                         │
│  OrderController · RefundController · WalletController          │
│  SettlementController — Form Requests — API Resources           │
└─────────────────────────┬───────────────────────────────────────┘
                          │ dispatches events / jobs
┌─────────────────────────▼───────────────────────────────────────┐
│                      Domain Layer                               │
│  OrderService · CommissionEngine · SettlementService            │
│  RefundService · WalletService                                  │
└─────────────────────────┬───────────────────────────────────────┘
                          │ Eloquent models
┌─────────────────────────▼───────────────────────────────────────┐
│                    Persistence Layer                            │
│  MySQL (InnoDB) · Redis (queues/cache/locks) · Horizon (UI)     │
└─────────────────────────────────────────────────────────────────┘
```

### Queue Architecture

```
Redis Queue Topology:

commissions  --- ProcessCommissionJob (ShouldBeUnique)
                 ^ dispatched by OrderCompleted event (5s delay)

settlements  --- CreateSettlementBatchJob (ShouldBeUnique)
             --- ProcessSettlementJob (ShouldBeUnique, distributed lock)
                 ^ dispatched weekly by scheduler or manual API trigger

refunds      --- ProcessRefundJob (ShouldBeUnique)
                 ^ dispatched by RefundController

default      --- notifications, housekeeping
```

---

## Financial Safety Architecture

### Why Ledger Entries?

The wallet table has cached balance columns (balance_pending, balance_available,
balance_on_hold). These are NOT the source of truth -- they are fast-read aggregates.

The source of truth is ledger_entries. Every debit/credit creates an immutable
ledger entry. This enables:

1. Reconciliation: SUM(credits) - SUM(debits) must equal wallet.balance_available
2. Audit trail: Full history of every financial movement, who caused it, and when
3. Corruption detection: Any discrepancy between cached balance and ledger sum signals a bug
4. Point-in-time queries: Reconstruct exact balance at any historical moment

### Concurrency Safety: SELECT FOR UPDATE

Without locking:
  Request A reads balance = $100, prepares to add $50
  Request B reads balance = $100, prepares to add $30
  Request A writes balance = $150
  Request B writes balance = $130  <- LOST $50!

With SELECT FOR UPDATE:
  Request A acquires row lock, reads $100, writes $150, releases lock
  Request B waits for lock, reads $150, writes $180  <- CORRECT

All wallet mutations use Wallet::lockForUpdate()->findOrFail($id) inside a DB transaction.

### Idempotency Layers (Three Layers of Defense)

1. DB unique constraint on wallet_transactions.idempotency_key -- last line of defense
2. ShouldBeUnique jobs -- prevents duplicate jobs in the Redis queue
3. firstOrCreate with idempotency_key -- prevents duplicate settlement/refund records

---

## Commission Engine

Uses the Strategy Pattern -- adding a new commission type requires:
1. Create a class implementing CommissionStrategyInterface
2. Register it in AppServiceProvider::register()
No existing code changes. Open/Closed Principle.

Rule Resolution Priority (lower number = higher priority):
  agent-specific (priority 10) > vendor-specific (priority 50) > global (priority 100)

Supported strategies:
- PercentageStrategy    -- rate% of order total
- FixedStrategy         -- flat fee (capped at order amount)
- TieredStrategy        -- rate varies by order value ranges
- CategoryPercentageStrategy -- rate applies only to items of a specific category

---

## Settlement Lifecycle

Order Completed
  -> ProcessCommissionJob (async, 5s delay)
  -> Commission created (status: pending)
  -> Manual/auto approval -> status: approved
  -> CreateSettlementBatchJob (weekly scheduler or API trigger)
     -> Creates PayoutBatch
     -> Creates Settlement per agent (idempotency_key prevents duplicates)
     -> ProcessSettlementJob per settlement (distributed Redis lock)
        -> SELECT FOR UPDATE re-read
        -> Commissions -> status: settled
        -> Debit agent.balance_pending (gross)
        -> Credit agent.balance_available (net = gross - 2% fee)
        -> Settlement -> status: completed

---

## Refund Lifecycle

POST /api/orders/{id}/refunds
  -> Validates order is refundable and amount <= remaining
  -> Creates Refund (status: pending)
  -> ProcessRefundJob (async)
     -> ratio = refund_amount / order_total
     -> For each pending/approved commission:
        -> Creates negative Commission (type: reversed)
        -> Debits agent.balance_pending proportionally
     -> For already-settled commissions:
        -> Debits agent.balance_available (claw-back)
     -> order.refunded_amount += approved_amount
     -> order.status = refunded | partially_refunded
     -> Refund.status = completed

---

## Database Schema

| Table                | Purpose                                               |
|----------------------|-------------------------------------------------------|
| users                | Authentication, customer records                      |
| vendors              | Vendor profiles (UUID primary key)                    |
| agents               | Agent profiles with tier tracking                     |
| orders               | Order headers, DECIMAL(20,6) monetary precision       |
| order_items          | Line items with per-item refund tracking              |
| commission_rules     | Dynamic rules: type + scope + rate/config             |
| commissions          | Immutable; reversals are new negative rows            |
| wallets              | Cached balance aggregates per owner (morph)           |
| wallet_transactions  | Business-level financial events                       |
| ledger_entries       | Immutable double-entry bookkeeping lines              |
| settlements          | Settlement records with idempotency                   |
| payout_batches       | Groups settlements into batch runs                    |
| refunds              | Refund records with line-item support                 |
| idempotency_keys     | API-level duplicate request prevention                |

---

## Setup Instructions

### Prerequisites
- PHP 8.2+, MySQL 8.0+, Redis 7.0+, Composer 2.x

```bash
# 1. Install dependencies
composer install

# 2. Configure environment
cp .env.example .env
# Edit DB_*, REDIS_* in .env

# 3. Generate app key
php artisan key:generate

# 4. Run migrations
php artisan migrate

# 5. Seed demo data
php artisan db:seed

# 6. Start development server
php artisan serve

# 7. Start Horizon (separate terminal)
php artisan horizon

# 8. Start scheduler (separate terminal)
php artisan schedule:work
```

Horizon dashboard: http://localhost:8000/horizon

---

## API Reference

All endpoints require: Authorization: Bearer {token}

### Orders
| Method | Endpoint                         | Description              |
|--------|----------------------------------|--------------------------|
| GET    | /api/orders                      | List (cursor-paginated)  |
| POST   | /api/orders                      | Create order             |
| GET    | /api/orders/{id}                 | Order details            |
| GET    | /api/orders/{id}/commissions     | Order commissions        |

Create Order body:
{
  "vendor_id": "uuid",
  "agent_id": "uuid",
  "idempotency_key": "unique-client-key",
  "items": [{"name": "Product", "quantity": 2, "unit_price": 499.99}],
  "tax_amount": 50.00
}

### Refunds
| Method | Endpoint                         | Description              |
|--------|----------------------------------|--------------------------|
| POST   | /api/orders/{id}/refunds         | Initiate refund          |
| GET    | /api/refunds/{id}                | Refund details           |

Refund body:
{
  "amount": 300.00,
  "reason": "product_defect",
  "idempotency_key": "refund-key-001"
}

### Wallets
| Method | Endpoint                           | Description              |
|--------|------------------------------------|--------------------------|
| GET    | /api/agents/{id}/wallet            | Agent wallet balance     |
| GET    | /api/vendors/{id}/wallet           | Vendor wallet balance    |
| GET    | /api/wallets/{id}/transactions     | Transaction history      |
| GET    | /api/wallets/{id}/reconcile        | Audit vs ledger          |

### Settlements
| Method | Endpoint                           | Description              |
|--------|------------------------------------|--------------------------|
| POST   | /api/settlements/trigger           | Trigger batch (202)      |
| GET    | /api/settlements                   | List settlements         |
| GET    | /api/settlements/{id}              | Settlement details       |
| GET    | /api/agents/{id}/settlements       | Agent history            |

Trigger Settlement body:
{
  "period_start": "2026-05-01",
  "period_end": "2026-05-07"
}

---

## Testing

```bash
php artisan test                                    # all tests
php artisan test tests/Feature/WalletTest.php       # wallet only
php artisan test tests/Feature/CommissionTest.php   # commissions only
php artisan test tests/Feature/RefundTest.php       # refunds only
php artisan test tests/Feature/SettlementTest.php   # settlements only
```

Test coverage:
- Wallet credit/debit atomicity and ledger reconciliation
- Idempotency key enforcement and duplicate rejection
- Frozen wallet rejection
- Percentage, tiered, agent-scoped commission calculation
- Commission reversal on partial and full refunds
- Settlement batch deduplication (idempotency_key unique constraint)
- Settlement failure status update and retry handling
- API duplicate refund request idempotency

---

## Production Considerations

Scaling queues:
- commissions: up to 15 workers (high volume, small jobs)
- settlements: max 4 workers (distributed lock handles safety)
- refunds: up to 8 workers

Database:
- Add read replicas for reporting queries
- Partition ledger_entries by month for tables >100M rows
- Index wallet_id + sequence for fast balance reconstruction

Monitoring:
- Horizon dashboard for queue health
- GET /api/wallets/{id}/reconcile for balance drift detection
- Alert on failed_settlements > 0 in any PayoutBatch
