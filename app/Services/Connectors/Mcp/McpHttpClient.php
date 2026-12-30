<?php

declare(strict_types=1);

namespace App\Services\Connectors\Mcp;

use App\Models\TenantConnector;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use WittyGekko\SbuConnector\Exceptions\BusinessRuleException;
use WittyGekko\SbuConnector\Exceptions\ConnectorTimeoutException;

/**
 * Minimal MCP Streamable HTTP client.
 * The URL and token always come from the saved connector row.
 */
final class McpHttpClient
{
    private const PROTOCOL = '2025-03-26';

    public function __construct(private readonly McpChannel $channel) {}

    /**
     * @return list<string>
     */
    public function listTools(TenantConnector $connector): array
    {
        $names = [];
        foreach ($this->listToolDefinitions($connector) as $tool) {
            $names[] = $tool['name'];
        }

        return $names;
    }

    /**
     * Full tools/list records, including schema and annotations used for discovery.
     *
     * @return list<array<string, mixed>>
     */
    public function listToolDefinitions(TenantConnector $connector): array
    {
        $session = $this->open($connector);
        $result = $this->rpc($connector, $session, 'tools/list', new \stdClass);
        $tools = [];
        foreach ($result['tools'] ?? [] as $tool) {
            if (is_array($tool) && is_string($tool['name'] ?? null) && $tool['name'] !== '') {
                $tools[] = $tool;
            }
        }

        return $tools;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function callTool(TenantConnector $connector, string $tool, array $arguments, string $operationId): array
    {
        $session = $this->open($connector);
        $result = $this->rpc($connector, $session, 'tools/call', [
            'name' => $tool,
            'arguments' => $arguments,
        ], $operationId);

        if (($result['isError'] ?? false) === true) {
            throw new BusinessRuleException('mcp', $this->errorText($result));
        }

        return $this->decodeToolResult($result);
    }

    /**
     * @return array{session: ?string, protocol: string}
     */
    private function open(TenantConnector $connector): array
    {
        $url = $this->channel->httpsUrl($connector);
        $token = $this->channel->token($connector);
        if ($url === null || $token === '') {
            throw new BusinessRuleException('connector', 'This SBU does not have a valid MCP channel.');
        }

        $response = $this->post($url, $token, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => self::PROTOCOL,
                'capabilities' => new \stdClass,
                'clientInfo' => ['name' => 'GekkoAI', 'version' => '1.0'],
            ],
        ]);

        $payload = $this->jsonRpc($response);
        $protocol = (string) ($payload['result']['protocolVersion'] ?? self::PROTOCOL);
        $session = $response->header('MCP-Session-Id') ?: null;

        $this->post($url, $token, [
            'jsonrpc' => '2.0',
            'method' => 'notifications/initialized',
        ], $session, $protocol);

        return ['session' => $session, 'protocol' => $protocol];
    }

    /**
     * @param  array{session: ?string, protocol: string}  $session
     * @param  array<string, mixed>|\stdClass  $params
     * @return array<string, mixed>
     */
    private function rpc(TenantConnector $connector, array $session, string $method, array|\stdClass $params, string $operationId = ''): array
    {
        $url = (string) $this->channel->httpsUrl($connector);
        $response = $this->post($url, $this->channel->token($connector), [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => $method,
            'params' => $params,
        ], $session['session'], $session['protocol'], $operationId);

        $payload = $this->jsonRpc($response);
        if (isset($payload['error'])) {
            $message = is_array($payload['error']) ? (string) ($payload['error']['message'] ?? 'The MCP server rejected the request.') : 'The MCP server rejected the request.';
            throw new BusinessRuleException('mcp', $message);
        }

        return is_array($payload['result'] ?? null) ? $payload['result'] : [];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function post(string $url, string $token, array $body, ?string $session = null, ?string $protocol = null, string $operationId = ''): Response
    {
        $headers = [
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => 'Bearer '.$token,
        ];
        if (is_string($session) && $session !== '') {
            $headers['MCP-Session-Id'] = $session;
        }
        if (is_string($protocol) && $protocol !== '') {
            $headers['MCP-Protocol-Version'] = $protocol;
        }

        try {
            $pending = Http::timeout(15)->withHeaders($headers);
            if ($operationId !== '') {
                $pending = $pending->withHeaders(['X-Gekko-Operation-Id' => $operationId]);
            }

            return $pending->post($url, $body);
        } catch (BusinessRuleException|ConnectorTimeoutException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new ConnectorTimeoutException($operationId !== '' ? $operationId : 'mcp');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonRpc(Response $response): array
    {
        if ($response->status() === 401 || $response->status() === 403) {
            throw new BusinessRuleException('connector', 'The MCP channel rejected the saved token.');
        }
        if ($response->serverError() || $response->status() === 0) {
            throw new ConnectorTimeoutException('mcp');
        }
        if (! $response->successful() && $response->status() !== 202) {
            throw new BusinessRuleException('connector', 'The MCP channel returned HTTP '.$response->status().'.');
        }

        $body = trim($response->body());
        if ($body === '') {
            return [];
        }
        if (str_contains((string) $response->header('Content-Type'), 'text/event-stream')) {
            $body = $this->firstSseData($body);
        }

        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            throw new ConnectorTimeoutException('mcp');
        }

        return $payload;
    }

    private function firstSseData(string $body): string
    {
        foreach (preg_split("/\r\n|\n|\r/", $body) ?: [] as $line) {
            if (str_starts_with($line, 'data:')) {
                return trim(substr($line, 5));
            }
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function decodeToolResult(array $result): array
    {
        if (is_array($result['structuredContent'] ?? null)) {
            return $result['structuredContent'];
        }

        foreach ($result['content'] ?? [] as $block) {
            if (! is_array($block) || ($block['type'] ?? '') !== 'text' || ! is_string($block['text'] ?? null)) {
                continue;
            }
            $decoded = json_decode($block['text'], true);
            if (is_array($decoded)) {
                return $decoded;
            }

            return ['success' => true, 'message' => $block['text'], 'data' => []];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function errorText(array $result): string
    {
        foreach ($result['content'] ?? [] as $block) {
            if (is_array($block) && is_string($block['text'] ?? null) && $block['text'] !== '') {
                return $block['text'];
            }
        }

        return 'The MCP tool refused the request.';
    }
}
