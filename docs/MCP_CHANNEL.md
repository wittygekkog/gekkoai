# MCP channel

GekkoAI executes SBU operations only through the `mcp` channel.

## Selection rule

An SBU can be selected in the workspace, Android tenant list, and agent binding only when all of these are true:

- Connector `mode` is `mcp`
- `base_url` is an HTTPS MCP URL saved for that SBU
- An encrypted bearer token is stored
- The last health check succeeded (`status = ready`)

SBUs without a valid MCP channel stay visible in General Administration so a connector can be configured. They do not appear in the workspace switcher.

## Execution

1. The instruction pipeline authorizes and, when required, waits for approval.
2. `ConnectorGateway` refuses any connector that is not a valid MCP channel.
3. `McpOperationAdapter` maps a registered operation to one MCP tool.
4. The signed `/api/ai/v1/operations/execute` path uses the same MCP adapter. Local simulation is not used.
5. Writes also require `GEKKO_ALLOW_LIVE_CONNECTORS=true`.
6. GekkoAI sets MCP `confirm=true` only after its own approval. The SBU confirm flag is not a substitute for Approval Center.

The model cannot supply the MCP URL, token, or tool name.

## Autodiscovery

A successful health check calls `tools/list` and auto-adds one tenant operation per usable tool.

- Operation name = MCP tool name
- Read/write and risk come from MCP annotations, then name heuristics
- Unknown tools fail closed as writes that need approval
- Tools that require passwords, tokens, or other secrets are stored disabled for chat
- Tools that disappear on a later check are turned off, not deleted
- Inner Cove keeps the catalog aliases `booking.*` for the existing booking phrases

Chat matches an instruction to one enabled operation using the tool name, description, and a small synonym list (`ads` → activities, `events` → products). If no operation matches, the request is escalated.

### Follow-up questions and answers

- `list_*` and `search_*` tools answer questions about many records. `get_*` tools that take an ID answer questions about one record, such as "details of this campaign".
- Follow-ups resolve "this campaign", "it", "the second one", or a record name against recent reads in the same conversation.
- When the conversation has no match, chat may run that record type's list tool to find it. This lookup passes the same authorization and policy checks as any read.
- When several records fit, chat lists them and asks which one to use.
- Only fields declared in the tool schema are sent, converted to the declared type. `field=value` sets any declared field.
- Answers show the record's fields. Secrets and internal identifiers are left out.
- Reads can be repeated and always fetch fresh data. The duplicate guard applies to writes only.

Existing ready channels can be rediscovered with:

```bash
php artisan mcp:discover
php artisan mcp:discover --tenant=campaigniq
```

Workspace chat also discovers operations the first time a ready SBU has none yet.

### Reply cards

The web workspace and the Android app show replies as interactive cards: sortable, filterable tables with CSV export, detail cards, dashboards with metrics and charts, clickable choices, and approval cards. `ReplyArtifactBuilder` derives each card from the stored result when the thread loads, so earlier replies get cards too. It hides the same sensitive fields as the plain-text reply. `public/js/reply-artifacts.js` draws the cards and inserts every value as text.

`GET /api/v1/conversations/{id}` and `POST /api/v1/conversations/{id}/messages` return the same cards in `messages[].artifact`. The Android app draws them with native views. `MobileChatService` adds a `channel` block (connector mode and status, read-only starter shortcuts, and which actions to show) and `latest_operation.field_inputs` for follow-up forms. Only the 60 newest cards in a thread are sent to the app. Starting a conversation from the app discovers the SBU's operations when it has none; reading a conversation never contacts the SBU. `PlatformPayload` removes credential-like keys from stored results before they leave the server.

Clicking a row or suggestion sends an ordinary chat message, so the usual permission and approval checks apply. A result that cannot be turned into a card keeps the plain-text answer.

## Catalog aliases

Health checks still require that SBU's own required tools. An SBU with no catalog aliases is ready when its MCP answers `initialize` and `tools/list` with at least one tool. It does not inherit Inner Cove booking tools.

| SBU | Operation | MCP tool |
|---|---|---|
| The Inner Cove | `booking.check_availability` | `quote-booking` |
| The Inner Cove | `booking.create` | `create-booking` |
| The Inner Cove | `booking.get` | `get-booking` |
| The Inner Cove | `booking.cancel` | `cancel-booking` |
| Ticketbooth | `order.search` | `search_orders` |
| Ticketbooth | `order.get` | `get_order` |
| Any SBU | discovered tool name | same MCP tool |

Inner Cove `booking.update` stays registered and fails closed until that MCP exposes an update tool.

## Admin setup

1. Open **SBU Connectors**.
2. Save the HTTPS MCP URL and a dedicated administrator bearer token.
3. Run **Check**. A successful `initialize` + `tools/list` marks the channel `ready` and auto-adds operations.
4. Select the SBU.

Tokens are never shown again after save, and they are never returned to Android.
