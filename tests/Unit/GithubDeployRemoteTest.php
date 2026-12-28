<?php

namespace Tests\Unit;

use App\Services\GithubDeployRemote;
use RuntimeException;
use Tests\TestCase;

class GithubDeployRemoteTest extends TestCase
{
    public function test_owner_and_repository_build_an_https_remote_without_a_username(): void
    {
        config([
            'services.github.deploy_url' => '',
            'services.github.deploy_owner' => 'wittygekkog',
            'services.github.deploy_repo' => 'gekkoai',
        ]);

        $url = (new GithubDeployRemote)->url('deploy-token');

        $this->assertSame('https://x-access-token:deploy-token@github.com/wittygekkog/gekkoai.git', $url);
        $this->assertStringNotContainsString('wittygekkog:deploy-token', $url);
    }

    public function test_an_https_remote_rejects_an_embedded_username(): void
    {
        config(['services.github.deploy_url' => 'https://someone:token@github.com/wittygekkog/gekkoai.git']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must not contain a username');

        (new GithubDeployRemote)->url('token');
    }
}
