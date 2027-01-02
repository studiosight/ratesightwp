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

## CRM pages the site collects itself

An accepted answer may also carry `crmPagesWaiting: <count>`. It is the only other thing read from
the answer; without the field nothing waits. The request is not changed by this.

When pages wait, `Ratesight_CRM_Page_Queue` runs on the same hourly hook, after the heartbeat
(contract `ratesight-wordpress-crm-pages-v1`):

1. One signed `POST https://dash.ratesight.com/api/public/wordpress/crm-pages/collect` (same headers
   as the heartbeat) with `{ contract, oid, siteOrigin, sentAt, want: 0|1, results: [...] }`.
2. The answer `{ ok, code: "wordpress_crm_pages_answer", body: "<JSON text>", signed: {...} }` is
   used only when its text is signed with this site's secret (rs-hmac-v2 form, route string
   `/ratesight/v1/crm-pages-answer`, which is never a route of this site), is at most 300 seconds
   old, names this site and the request just sent, and the page matches its digest. Otherwise
   nothing is created and only a short code is stored.
3. The item id is claimed with `add_option()` before anything is created. The page is created by
   the `create-page` handler under the rules of a CRM post that arrives directly: always a new post
   under an unused slug, no stylesheet link, the site's hold switch, the same daily limit (then a
   draft). The item id is stored on the post (`_rs_crm_page_item`) by the insert.
4. Results: `received` at once; the final status on a later run, read from the post: `published`
   with its address; `draft` only when a draft is what the post ends in (hold switch, daily limit,
   a requested draft, the site's setting); `failed` with a code when the publish step and its
   hourly retry are over and the post is still not public. While the site still means to publish,
   nothing final is reported. `needs_person` when an item was claimed and no post is known. Such
   an item is never created again, and a post that already carries the item id is never made twice.

At most five pages per run. With nothing waiting and nothing to report there is no request and no
write. The signed status body carries `crmPages: { waiting, open, lastRunAt, lastCode }` (no ids,
no titles). A claim is removed 30 days after it was made, and only once its final status was
acknowledged; deactivation keeps claims; uninstall removes them.
