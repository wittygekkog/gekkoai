<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\GithubDeployer;
use App\Services\GithubDeployRemote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use RuntimeException;

/**
 * GitHub webhook that redeploys main to the live application directory.
 *
 * The superadmin page only reports how the webhook is wired; it does not deploy.
 *
 * Security notes:
 * - Signature verification is fail-closed: a missing or wrong X-Hub-Signature-256 is rejected.
 * - The webhook secret and deploy token are read from config (so `config:cache` works) and must be present.
 * - Only pushes to refs/heads/main are honored.
 * - Git, Composer, and Artisan run through Symfony Process with explicit argument arrays.
 * - The deploy token is passed through an ephemeral fetch URL, never written to .git/config.
 */
class DeployController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly GithubDeployer $deployer,
        private readonly GithubDeployRemote $remote,
    ) {}

    public function index(): View
    {
        return view('admin.deploy.index', [
            'owner' => (string) config('services.github.deploy_owner', ''),
            'repo' => (string) config('services.github.deploy_repo', ''),
            'secretConfigured' => (string) config('services.github.webhook_secret', '') !== '',
            'tokenConfigured' => (string) config('services.github.deploy_token', '') !== '',
        ]);
    }

    public function webhook(Request $request): JsonResponse
    {
        $secret = (string) config('services.github.webhook_secret', '');
        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $payload = $request->getContent();

        if ($secret === '') {
            Log::warning('GitHub deploy refused: webhook secret is not configured.', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['status' => 'error', 'message' => 'Webhook not configured'], 503);
        }

        $expected = 'sha256='.hash_hmac('sha256', $payload, $secret);
        if ($signature === '' || ! hash_equals($expected, $signature)) {
            Log::warning('GitHub deploy refused: invalid signature.', [
                'ip' => $request->ip(),
                'user-agent' => $request->userAgent(),
                'signature_present' => $signature !== '',
            ]);

            return response()->json(['status' => 'error', 'message' => 'Invalid signature'], 403);
        }

        $data = json_decode($payload, true);
        if (! is_array($data)) {
            return response()->json(['status' => 'error', 'message' => 'Invalid payload'], 400);
        }

        $branch = (string) ($data['ref'] ?? '');
        $pusher = (string) ($data['pusher']['name'] ?? 'unknown');
        $commit = substr((string) ($data['after'] ?? ''), 0, 7);
        $timestamp = now()->format('Y-m-d H:i:s');
        $logFile = storage_path('logs/deployments-'.date('Y-m-d').'.log');

        // Local audit relation. Values are already bounded; the raw payload and token are never stored.
        $this->audit->log(null, null, 'deploy.webhook', 'github', null, null, [
            'ref' => mb_substr($branch, 0, 120),
            'pusher' => mb_substr($pusher, 0, 100),
            'commit' => $commit,
            'delivery' => mb_substr((string) $request->header('X-GitHub-Delivery', ''), 0, 80),
        ]);

        // GitHub sends a ping when the hook is created or tested. Do not change the tree.
        if ($branch === '' && isset($data['zen'])) {
            return response()->json([
                'status' => 'ok',
                'message' => 'Webhook received. A push to main updates the server.',
            ]);
        }

        if ($branch !== 'refs/heads/main') {
            file_put_contents($logFile, "[$timestamp] Ignored push to '$branch' by $pusher | Commit: $commit\n", FILE_APPEND);

            return response()->json(['status' => 'ignored', 'message' => 'Not main branch']);
        }

        $token = (string) config('services.github.deploy_token', '');
        try {
            $remote = $this->remote->url($token !== '' ? $token : null);
        } catch (RuntimeException $exception) {
            Log::error('GitHub deploy refused: '.$exception->getMessage());

            return response()->json(['status' => 'error', 'message' => $exception->getMessage()], 503);
        }

        // GitHub closes the delivery after about 10 seconds. Keep running so Composer and migrations finish.
        ignore_user_abort(true);
        set_time_limit(0);

        $result = $this->deployer->pullMain(base_path(), $remote);
        $logged = $result['output'];
        if ($token !== '') {
            $logged = str_replace([$token, rawurlencode($token)], '[redacted]', $logged);
        }
        $logMessage = "[$timestamp] Deployment triggered by $pusher | Branch: $branch | Commit: $commit | OK: "
            .($result['ok'] ? 'yes' : 'no')."\n".$logged."\n\n";
        file_put_contents($logFile, $logMessage, FILE_APPEND);

        if (! $result['ok']) {
            Log::error('GitHub deploy command failed.', [
                'pusher' => mb_substr($pusher, 0, 100),
                'commit' => $commit,
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Deployment failed.',
                'output' => mb_substr($logged, 0, 4000),
                'timestamp' => $timestamp,
            ], 500);
        }

        Log::info('GitHub deploy succeeded.', [
            'pusher' => mb_substr($pusher, 0, 100),
            'branch' => $branch,
            'commit' => substr($result['head'], 0, 7) ?: $commit,
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Deployment completed',
            'timestamp' => $timestamp,
            'commit' => substr($result['head'], 0, 7) ?: $commit,
        ]);
    }
}
