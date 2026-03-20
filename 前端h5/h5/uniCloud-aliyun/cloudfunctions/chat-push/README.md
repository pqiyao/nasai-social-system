# chat-push

Signed uniPush 2.0 HTTP gateway used by the Hyperf `UniPushService`.

Required cloud-function environment variables:

- `UNIPUSH_WEBHOOK_SECRET`: same secret as Hyperf, at least 16 characters.
- `APP_ID`: defaults to `__UNI__200F612`. uniCloud reserves the `UNI_` prefix for platform variables.

Optional variables:

- `UNIPUSH_ALLOWED_CLOCK_SKEW_SECONDS`: defaults to `300`.
- `UNIPUSH_IDEMPOTENCY_LEASE_SECONDS`: processing lease, defaults to `60`.
- `UNIPUSH_IDEMPOTENCY_TTL_SECONDS`: retention time, defaults to `604800` (7 days).
- `UNIPUSH_CATEGORY_JSON`: vendor message category JSON configured from official vendor values.
- `UNIPUSH_OPTIONS_JSON`: vendor-specific uniPush options JSON.
- `UNIPUSH_SOUND`: notification sound configured in the packaged app.

Upload `database/chat_push_idempotency.schema.json` before deploying the function. The collection uses `request_id` as `_id`, so its built-in unique index is the atomic idempotency key. Successful responses are persisted and returned to later retries without calling uniPush again; concurrent requests are held by a short processing lease, and failed attempts can be retried.

Create a scheduled cleanup for records whose numeric `expires_at` is older than the current Unix timestamp, or add an equivalent TTL policy in the uniCloud console. Do not delete non-expired `processing` records. Keep the retention period longer than the Hyperf retry/dead-letter replay window.

The function does not hard-code vendor marketing categories or default low-priority channels. There is still an unavoidable crash window between uniPush accepting a request and the gateway persisting `sent`; the stable provider `request_id` limits duplication in that window.
