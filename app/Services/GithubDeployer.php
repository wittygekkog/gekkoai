<?php

namespace App\Services;

use Symfony\Component\Process\Process;

/**
 * Pulls origin/main into the application directory, then runs the production
 * install commands. Git must run with that directory as its working directory.
 *
 * PHP-FPM sets PHP_BINARY to php-fpm, which cannot run artisan. Deploy always
 * uses the CLI binary.
 */
class GithubDeployer
{
    /**
     * @return array{ok: bool, output: string, head: string}
     */
    public function pullMain(string $projectPath, string $remote): array
    {
        $projectPath = realpath($projectPath) ?: $projectPath;
        $gitDir = $projectPath.DIRECTORY_SEPARATOR.'.git';
        if (! is_dir($gitDir) && ! is_file($gitDir)) {
            return [
                'ok' => false,
                'output' => 'No git repository at '.$projectPath,
                'head' => '',
            ];
        }

        $lockPath = $projectPath.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'framework'.DIRECTORY_SEPARATOR.'deploy.lock';
        $lockDir = dirname($lockPath);
        if (! is_dir($lockDir)) {
            @mkdir($lockDir, 0775, true);
        }
        $lock = @fopen($lockPath, 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }

            return [
                'ok' => false,
                'output' => 'A deployment is already running.',
                'head' => '',
            ];
        }

        try {
            return $this->runDeploy($projectPath, $remote);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * CLI php, never php-fpm. PHP-FPM cannot execute artisan.
     */
    public function phpCliBinary(): string
    {
        $binary = PHP_BINARY;
        $normalized = str_replace('\\', '/', $binary);
        if (preg_match('/php-fpm/i', $normalized) === 1) {
            $candidates = [];
            if (preg_match('/php-fpm(\d+(?:\.\d+)?)/i', $normalized, $match) === 1) {
                $candidates[] = '/usr/bin/php'.$match[1];
                $candidates[] = PHP_BINDIR.DIRECTORY_SEPARATOR.'php'.$match[1];
            }
            $candidates[] = '/usr/bin/php';
            $candidates[] = PHP_BINDIR.DIRECTORY_SEPARATOR.'php';
            $candidates[] = preg_replace('/php-fpm[\d.]*/i', 'php', $binary) ?: '';
            foreach ($candidates as $candidate) {
                if (is_string($candidate) && $candidate !== '' && is_file($candidate)) {
                    return $candidate;
                }
            }

            return 'php';
        }

        return $binary !== '' ? $binary : 'php';
    }

    /**
     * @return array{ok: bool, output: string, head: string}
     */
    private function runDeploy(string $projectPath, string $remote): array
    {
        $safe = str_replace('\\', '/', $projectPath);
        $git = ['git', '-c', 'safe.directory='.$safe];
        $steps = [
            // Fetch by URL so an https token is not written into .git/config.
            [...$git, 'fetch', $remote, '+refs/heads/main:refs/remotes/origin/main'],
            [...$git, 'reset', '--hard', 'origin/main'],
        ];

        $chunks = [];
        foreach ($steps as $command) {
            $process = new Process($command, $projectPath, $this->environment(), null, 180);
            $process->run();
            $chunks[] = trim($process->getOutput()."\n".$process->getErrorOutput());
            if (! $process->isSuccessful()) {
                return [
                    'ok' => false,
                    'output' => $this->join($chunks),
                    'head' => '',
                ];
            }
        }

        $head = new Process([...$git, 'rev-parse', 'HEAD'], $projectPath, $this->environment(), null, 30);
        $head->run();
        $sha = trim($head->getOutput());
        if (! $head->isSuccessful() || $sha === '') {
            $chunks[] = trim($head->getErrorOutput());

            return [
                'ok' => false,
                'output' => $this->join($chunks),
                'head' => '',
            ];
        }

        $post = $this->runPostDeployCommands($projectPath);
        $chunks[] = $post['output'];
        if (! $post['ok']) {
            return [
                'ok' => false,
                'output' => $this->join($chunks),
                'head' => $sha,
            ];
        }

        return [
            'ok' => true,
            'output' => $this->join($chunks),
            'head' => $sha,
        ];
    }

    /**
     * Install dependencies, migrate, seed, refresh the storage link, and rebuild caches.
     *
     * @return array{ok: bool, output: string}
     */
    private function runPostDeployCommands(string $projectPath): array
    {
        $artisan = $projectPath.DIRECTORY_SEPARATOR.'artisan';
        if (! is_file($artisan)) {
            return ['ok' => true, 'output' => ''];
        }

        $php = $this->phpCliBinary();
        $chunks = [];

        $composer = $this->composerBinary();
        if ($composer === null) {
            return [
                'ok' => false,
                'output' => 'composer was not found on this server.',
            ];
        }

        $composerCommand = str_ends_with(strtolower($composer), '.phar')
            ? [$php, $composer, 'install', '--no-dev', '--no-interaction', '--prefer-dist', '--optimize-autoloader']
            : [$composer, 'install', '--no-dev', '--no-interaction', '--prefer-dist', '--optimize-autoloader'];
        $composerResult = $this->runCommand($composerCommand, $projectPath, 300);
        $chunks[] = $composerResult['output'];
        if (! $composerResult['ok']) {
            return ['ok' => false, 'output' => $this->join($chunks)];
        }

        $artisanSteps = [
            ['migrate', '--force'],
            ['db:seed', '--force'],
            ['storage:link'],
            ['optimize:clear'],
            ['config:cache'],
            ['route:cache'],
            ['view:cache'],
            ['queue:restart'],
        ];

        foreach ($artisanSteps as $arguments) {
            $result = $this->runCommand([$php, $artisan, ...$arguments], $projectPath, 180);
            $chunks[] = $result['output'];
            $label = implode(' ', $arguments);
            // An existing public/storage link is success, not a failed deploy.
            if (! $result['ok'] && $arguments[0] === 'storage:link' && $this->storageLinkAlreadyPresent($result['output'])) {
                continue;
            }
            if (! $result['ok']) {
                $chunks[] = 'Command failed: php artisan '.$label;

                return ['ok' => false, 'output' => $this->join($chunks)];
            }
        }

        return ['ok' => true, 'output' => $this->join($chunks)];
    }

    /**
     * @param  list<string>  $command
     * @return array{ok: bool, output: string}
     */
    private function runCommand(array $command, string $projectPath, int $timeout): array
    {
        $process = new Process($command, $projectPath, $this->environment(), null, $timeout);
        $process->run();
        $output = trim($process->getOutput()."\n".$process->getErrorOutput());

        return [
            'ok' => $process->isSuccessful(),
            'output' => $output,
        ];
    }

    private function composerBinary(): ?string
    {
        $candidates = [
            '/usr/bin/composer',
            '/usr/local/bin/composer',
            '/usr/bin/composer.phar',
            'composer',
        ];
        foreach ($candidates as $candidate) {
            if ($candidate === 'composer') {
                $which = new Process(
                    PHP_OS_FAMILY === 'Windows' ? ['where', 'composer'] : ['which', 'composer'],
                    null,
                    $this->environment(),
                    null,
                    15
                );
                $which->run();
                if ($which->isSuccessful() && trim($which->getOutput()) !== '') {
                    return 'composer';
                }

                continue;
            }
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function storageLinkAlreadyPresent(string $output): bool
    {
        return str_contains(strtolower($output), 'already exists')
            || str_contains(strtolower($output), 'the [public/storage] link already exists');
    }

    /**
     * PHP-FPM often has an empty HOME, so git and composer need a usable environment.
     *
     * @return array<string, string>
     */
    private function environment(): array
    {
        $env = getenv();
        if (! is_array($env)) {
            $env = [];
        }

        $home = (string) ($env['HOME'] ?? $env['USERPROFILE'] ?? '');
        if ($home === '' && function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = posix_getpwuid(posix_geteuid());
            if (is_array($info) && ! empty($info['dir'])) {
                $home = (string) $info['dir'];
            }
        }
        if ($home !== '') {
            $env['HOME'] = $home;
        }
        $env['GIT_TERMINAL_PROMPT'] = '0';
        $env['COMPOSER_ALLOW_SUPERUSER'] = '1';
        $env['COMPOSER_NO_INTERACTION'] = '1';

        $path = (string) ($env['PATH'] ?? getenv('PATH') ?: '');
        $extra = PHP_OS_FAMILY === 'Windows'
            ? ''
            : '/usr/local/bin:/usr/bin:/bin';
        if ($extra !== '' && ! str_contains($path, '/usr/bin')) {
            $path = $path === '' ? $extra : $path.':'.$extra;
        }
        if ($path !== '') {
            $env['PATH'] = $path;
        }

        $clean = [];
        foreach ($env as $name => $value) {
            if (is_string($name) && (is_string($value) || is_numeric($value))) {
                $clean[$name] = (string) $value;
            }
        }

        return $clean;
    }

    /**
     * @param  list<string>  $chunks
     */
    private function join(array $chunks): string
    {
        return trim(implode("\n", array_filter($chunks, static fn (string $line): bool => $line !== '')));
    }
}
