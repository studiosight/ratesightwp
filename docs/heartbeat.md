# Signed hourly heartbeat (site to dashboard)

A paired site tells the Ratesight dashboard "I am alive" once an hour, so the dashboard does not
depend only on reaching into the site. Sender only: no queue, no retry, no backoff. A missed report
is the signal; the dashboard's outside check is the fallback when a report is overdue.

Source: `includes/class-ratesight-heartbeat.php`. Tests: `tests/test-heartbeat.php`.

## When it is sent

- On the existing hourly hook `ratesight_retry_pending`, priority 30 (after the publication-event
  drain at 20). No new cron schedule.
- Only when the site is paired (`Ratesight_Pairing::is_connected()`), the pairing secret is set and
  the Ratesight id is numeric.
- At most one attempt per 50 minutes (`ratesight_heartbeat_last_attempt`, autoload off), whatever
  the answer was.

## Request

`POST https://dash.ratesight.com/api/public/wordpress/heartbeats` (filter:
`ratesight_heartbeat_endpoint`), timeout 10 seconds, no redirects.

Headers: `Content-Type: application/json`, `Accept: application/json`, plus the `rs-hmac-v2` headers
from `Ratesight_Request_Auth::signed_headers( $secret, 'POST', '/api/public/wordpress/heartbeats', array(), $body )`:
`X-Ratesight-Auth-Version`, `X-Ratesight-Key-Id`, `X-Ratesight-Timestamp`, `X-Ratesight-Nonce`,
`X-Ratesight-Content-SHA256`, `X-Ratesight-Signature`. Same signing as publication events.

Body (JSON, slashes not escaped, refused locally at 32768 bytes or more):

```json
{
  "contract": "ratesight-wordpress-heartbeat-v1",
  "oid": "123",
  "siteOrigin": "https://example.com",
  "sentAt": "2026-12-22T17:00:00.000Z",
  "status": { "contract": "ratesight-connection-status-v1", "...": "the exact GET /connection-status body" }
}
```

`siteOrigin` is `untrailingslashit( home_url( '/' ) )`, the same value publication events send.
`status` comes from `Ratesight_Webhook_Handler::connection_status_body()`, the one builder also used
by the signed `GET /connection-status` route. No secrets, no personal data, no post content.

## Answer

Accepted: HTTP 200 with JSON `{"code":"wordpress_heartbeat_accepted"}`. Anything else (a 404 from a
dashboard without the route, a refusal, a network error) is only written to the receipt option
`ratesight_heartbeat_receipt` (`attempted_at`, `http_status`, `code`, `accepted`,
`last_accepted_at`; autoload off). Nothing is retried before the next window.

The connection card shows "Last check-in with Ratesight: <time>" only once a report has been
accepted, and always the last accepted time; failures are never shown there. A site that is not
paired stores nothing.

## Capability

`GET /capabilities` reports `heartbeat: { supported: true, contract: "ratesight-wordpress-heartbeat-v1" }`.
