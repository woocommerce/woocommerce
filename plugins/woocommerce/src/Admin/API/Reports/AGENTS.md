# Analytics reports

These data stores sync orders and refunds into the Analytics lookup tables and query them for reports.

## Refunds

Before changing how a refund is synced, read [REFUNDS.md](REFUNDS.md). It covers the rule every refund row has to keep (an order and its refunds add up to zero, column by column), how each kind of refund reaches each table, known gaps, and the past cases that broke it.

When you fix a refund bug in these tables, add it to the past cases in `REFUNDS.md`, and add or remove a known gap if the fix changes one.
