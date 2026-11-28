# Braintree request logging

The Braintree provider automatically writes API operation logs through Pantono's
database logger with `service = braintree`. It uses the existing `log` table;
no additional configuration or migration is required when Pantono Logger is installed.

```sql
SELECT date, level, message, context
FROM log
WHERE service = 'braintree'
ORDER BY date DESC;
```

Each operation writes a `Braintree request` entry before calling the SDK and a
`Braintree response` entry afterwards. Their JSON contexts share a `request_id`
and `operation` (for example, `transaction.refund`). The response includes
`duration_ms`. Validation failures use the `error` level and include validation
codes and attributes. Exceptions produce `Braintree request failed`, recording
the exception class and code before rethrowing the original exception.

For a partial refund of 1,234 pence, the request context contains:

```json
{
  "operation": "transaction.refund",
  "request": {"transactionId": "sale123", "amount": "12.34"}
}
```

A full refund requested with zero pence omits `amount`. The response's
`transaction.amount` records the amount returned by Braintree.

The logs cover the provider's sales, refunds, transaction lookups, customer
creation/search (including fetching the first search result), payment method
creation and client token generation. These are SDK operation logs in `log`,
not raw HTTP exchanges in `http_log`: HTTP headers, status codes and XML are not
captured. Calls made directly through `createClient()` are not intercepted.
Webhook signature parsing is local and is not logged as an outgoing request.

Only approved diagnostic fields are retained. Credentials, card and bank details,
payment tokens, device data, personal details and unknown fields are replaced
with `[REDACTED]`. Free-text error and exception messages are also excluded because
they can echo submitted data. Logging does not change the data sent to Braintree
or the returned result. Logger failures are ignored so they cannot turn a
successful payment into an apparent failure that might be retried.

The provider now requires `Pantono\Logger\Logger` as its third constructor
argument. The module's service locator autowires this dependency; code that
constructs the provider manually must supply it.
