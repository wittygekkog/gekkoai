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
3. `McpOperationAdapter` maps a registered operation to one allowlisted MCP tool.
4. The signed `/api/ai/v1/operations/execute` path uses the same MCP adapter. Local simulation is not used.
5. Writes also require `GEKKO_ALLOW_LIVE_CONNECTORS=true`.
6. GekkoAI sets MCP `confirm=true` only after its own approval. The SBU confirm flag is not a substitute for Approval Center.

The model cannot supply the MCP URL, token, or tool name.

## Allowlisted tools

Health checks use only that SBU's own required tools. An SBU with no mapped operations is ready when its MCP answers `initialize` and `tools/list` with at least one tool. It does not inherit Inner Cove booking tools.

| SBU | Operation | MCP tool |
|---|---|---|
| The Inner Cove | `booking.check_availability` | `quote-booking` |
| The Inner Cove | `booking.create` | `create-booking` |
| The Inner Cove | `booking.get` | `get-booking` |
| The Inner Cove | `booking.cancel` | `cancel-booking` |
| Ticketbooth | `order.search` | `search_orders` |
| Ticketbooth | `order.get` | `get_order` |
| Masterchefs | health only | `whoami`, `list_merchants` |
| Any other SBU | none yet | channel tools only |

Inner Cove `booking.update` stays registered and fails closed until that MCP exposes an update tool.

## Admin setup

1. Open **SBU Connectors**.
2. Save the HTTPS MCP URL and a dedicated administrator bearer token.
3. Run **Check**. A successful `initialize` + `tools/list` marks the channel `ready`.
4. Select the SBU.

Tokens are never shown again after save, and they are never returned to Android.
