# eHealth request limits

## Source

The official [Rate Limits](https://e-health-ua.atlassian.net/wiki/spaces/EH/pages/583761951)
page publishes limits **by token**. The page does not describe the response of an
exceeded limit; preprod answers HTTP 429 with `{"message":"API rate limit exceeded"}`.

| Group (`ehealth.request_quotas`) | Requests | Official limit | Configured |
|---|---|---|---|
| `employee` | `GET /api/employees`, `GET /api/employees/{id}` | 30/min each | 29/min shared |
| `division` | `GET /api/divisions`, `GET /api/divisions/{id}` | 20/min | 19/min |
| `division_change` | `POST /api/divisions`, `PATCH /api/divisions/{id}[/actions/{action}]` | 20/min per method | 19/min shared |
| `declaration` | `GET /api/declarations`, `GET /api/declarations/{id}` | 10/min, 100/h | 9/min, 99/h |
| `declaration_request` | `GET /api[/vN]/declaration_requests[/{id}]` | 20/min, 150/h | 19/min, 149/h |
| `person_search` | `GET /api[/vN]/persons` | 40/min | 39/min |
| `legal_entity` | `GET /api[/vN]/legal_entities[/{id}]` | 200/min | 199/min |
| `remote_job` | `GET /api/jobs/{id}`, `GET /jobs/{id}` | not published | 60/min, `EHEALTH_REMOTE_JOB_REQUESTS_PER_MINUTE` |

The official table has no entries for employee requests, party verifications,
contracts, procedures, connections or service requests. They keep the queue
limits of `ehealth.rate_limit` and are not counted per token.

A group defines `methods`, anchored `paths` and `limits`, the maximum requests keyed
by window seconds:

```php
'declaration' => [
    'methods' => ['GET'],
    'paths' => ['~^/api/declarations(?:/[^/]+)?$~i'],
    'limits' => [60 => 9, 3600 => 99],
],
```

## Background and user requests

Every HTTP request of a group is counted under one key built from the API host,
the group and a SHA-256 hash of the final bearer token.

- A request from a queue worker or another console process reserves capacity first.
  It may use `request_quota_background_share` of every limit (0.8 by default,
  `EHEALTH_REQUEST_QUOTA_BACKGROUND_SHARE`). Without capacity it is not sent and
  `EHealthRateLimitedException` tells the job how long to wait.
- A request from a web request (a user action) is always sent and only counted.
  It reduces the capacity left to background requests with the same token, while
  the background share keeps the rest of the quota available to user actions.

Counting happens after Laravel resolves the URL and runs `beforeSending`, so every
HTTP attempt is counted, including Laravel retries, redirects and fallback URLs.
Multiple Authorization values are rejected before sending.

## Rolling windows

`EHealthRateLimiter` keeps the request times of the longest window under a shared
cache lock and checks every window. Each request expires separately, so two full
bursts cannot meet at a window boundary, unlike the fixed-window counter of
Laravel's `RateLimited` job middleware. A busy lock defers a background request
for one second without counting it; a user request is then sent uncounted.

All workers and web processes must share a cache store with reliable atomic locks.
Use shared Redis or database cache for multi-host deployments.

## HTTP 429 and queue behavior

An HTTP 429 records the `Retry-After` cooldown for the key (integer seconds or an
HTTP date; 60 seconds when missing). Background requests with the key wait for
the cooldown; a later shorter value does not shorten it. A user request is still
sent and receives the eHealth message about too many requests.

`EHealthJob` releases a job for the required delay after a local capacity wait or
an HTTP 429. It does not switch to another user's token on 429. Jobs have unlimited
attempts for these waits, while `maxExceptions = 3` still limits unhandled failures
and worker timeouts. Remote job polling keeps its 5-to-300-second pending backoff,
and a worker outage no longer expires a poll after 24 hours.

Every limiter name used by `RateLimited` job middleware is registered: Laravel runs
a job without limits when its limiter name is not defined.
