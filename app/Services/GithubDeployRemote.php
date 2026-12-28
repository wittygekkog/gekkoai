<?php

namespace App\Services;

use RuntimeException;

/**
 * Builds the git remote used by the deploy webhook.
 * The repository identity comes from configuration. No GitHub username is stored in source.
 * Prefer an SSH deploy key (git@github.com:org/repo.git). An https remote receives the
 * token at runtime and must never be written to the deploy log.
 */
class GithubDeployRemote
{
    public function url(?string $token): string
    {
        $configured = trim((string) config('services.github.deploy_url'));

        if ($configured === '') {
            $owner = trim((string) config('services.github.deploy_owner'));
            $repository = trim((string) config('services.github.deploy_repo'));
            if (! $this->isName($owner) || ! $this->isName($repository)) {
                throw new RuntimeException('Set GITHUB_DEPLOY_URL, or both GITHUB_DEPLOY_OWNER and GITHUB_DEPLOY_REPO, before deploying.');
            }

            $configured = 'https://github.com/'.$owner.'/'.$repository.'.git';
        }

        if (str_contains($configured, '@') && ! str_starts_with($configured, 'git@github.com:')) {
            throw new RuntimeException('GITHUB_DEPLOY_URL must not contain a username or token. Use git@github.com:org/repo.git or https://github.com/org/repo.git.');
        }

        if (preg_match('#^git@github\.com:[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:\.git)?$#', $configured) === 1) {
            return str_ends_with($configured, '.git') ? $configured : $configured.'.git';
        }

        if (preg_match('#^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:\.git)?$#', $configured) === 1) {
            $secret = trim((string) $token);
            if ($secret === '') {
                throw new RuntimeException('An https GitHub remote needs GITHUB_DEPLOY_TOKEN. Prefer an SSH deploy key so the token is not required.');
            }

            $path = substr($configured, strlen('https://github.com/'));
            if (! str_ends_with($path, '.git')) {
                $path .= '.git';
            }

            return 'https://x-access-token:'.rawurlencode($secret).'@github.com/'.$path;
        }

        throw new RuntimeException('GITHUB_DEPLOY_URL must be git@github.com:org/repo.git or https://github.com/org/repo.git.');
    }

    private function isName(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9_.-]+$/', $value) === 1;
    }
}
