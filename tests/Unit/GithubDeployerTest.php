<?php

namespace Tests\Unit;

use App\Services\GithubDeployer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class GithubDeployerTest extends TestCase
{
    private string $temp = '';

    protected function tearDown(): void
    {
        if ($this->temp !== '' && is_dir($this->temp)) {
            $this->deleteTree($this->temp);
        }

        parent::tearDown();
    }

    public function test_pull_updates_files_inside_the_project_directory(): void
    {
        if (! $this->gitAvailable()) {
            $this->markTestSkipped('git is not available to PHP.');
        }

        $this->temp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gk-deploy-'.bin2hex(random_bytes(4));
        mkdir($this->temp);
        $origin = $this->temp.DIRECTORY_SEPARATOR.'origin.git';
        $seed = $this->temp.DIRECTORY_SEPARATOR.'seed';
        $live = $this->temp.DIRECTORY_SEPARATOR.'live';

        $this->git($this->temp, ['git', 'init', '--bare', '-b', 'main', $origin]);
        $this->git($this->temp, ['git', 'clone', $origin, $seed]);
        file_put_contents($seed.DIRECTORY_SEPARATOR.'marker.txt', "one\n");
        $this->git($seed, ['git', 'add', 'marker.txt']);
        $this->commit($seed, 'one');
        $this->git($seed, ['git', 'push', 'origin', 'main']);
        $this->git($this->temp, ['git', 'clone', $origin, $live]);

        file_put_contents($seed.DIRECTORY_SEPARATOR.'marker.txt', "two\n");
        $this->git($seed, ['git', 'add', 'marker.txt']);
        $this->commit($seed, 'two');
        $this->git($seed, ['git', 'push', 'origin', 'main']);

        $result = (new GithubDeployer)->pullMain($live, $origin);

        $this->assertTrue($result['ok'], $result['output']);
        $this->assertSame('two', trim((string) file_get_contents($live.DIRECTORY_SEPARATOR.'marker.txt')));
        $this->assertNotSame('', $result['head']);
    }

    public function test_php_cli_binary_is_never_php_fpm(): void
    {
        $binary = (new GithubDeployer)->phpCliBinary();

        $this->assertNotSame('', $binary);
        $this->assertStringNotContainsString('php-fpm', strtolower($binary));
    }

    public function test_pull_reports_failure_when_the_directory_is_not_a_repository(): void
    {
        $this->temp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gk-deploy-empty-'.bin2hex(random_bytes(4));
        mkdir($this->temp);

        $result = (new GithubDeployer)->pullMain($this->temp, $this->temp);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('No git repository', $result['output']);
    }

    private function gitAvailable(): bool
    {
        $process = new Process(['git', '--version']);
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * @param  list<string>  $command
     */
    private function git(string $cwd, array $command): void
    {
        $process = new Process($command, $cwd, null, null, 30);
        $process->run();
        if (! $process->isSuccessful()) {
            $this->fail(trim($process->getErrorOutput()."\n".$process->getOutput()));
        }
    }

    private function commit(string $cwd, string $message): void
    {
        $this->git($cwd, [
            'git',
            '-c', 'user.email=deploy-test@example.com',
            '-c', 'user.name=Deploy Test',
            'commit', '-m', $message,
        ]);
    }

    private function deleteTree(string $path): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($path);
    }
}
