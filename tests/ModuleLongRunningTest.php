<?php

namespace Flyo\Yii\Tests;

use Flyo\Model\ConfigResponse;
use Flyo\Model\VersionResponse;
use Flyo\Yii\Module;
use GuzzleHttp\ClientInterface;
use ReflectionProperty;

/**
 * The parts of the module which matter when one process serves many requests (FrankenPHP worker mode, RoadRunner,
 * Swoole): a test "request" is a new module instance bootstrapped on the same application, like a worker does it.
 */
class ModuleLongRunningTest extends BaseTestCase
{
    public function testTheHttpClientIsSharedByAllApiCalls()
    {
        $client = Module::getHttpClient();

        $this->assertInstanceOf(ClientInterface::class, $client);
        $this->assertSame($client, Module::getHttpClient());
    }

    public function testTheHttpClientKeepsItsConnectionsInAPersistentCurlShare()
    {
        if (!function_exists('curl_share_init_persistent')) {
            $this->markTestSkipped('persistent curl share handles need PHP 8.5');
        }

        /** @var \GuzzleHttp\Client $client */
        $client = Module::getHttpClient();
        $curl = $client->getConfig('curl');

        $this->assertInstanceOf(\CurlSharePersistentHandle::class, $curl[CURLOPT_SHARE]);
    }

    public function testTheConfigMemoryCacheIsDisabledByDefault()
    {
        $this->assertSame(0, (new Module('flyo', null, ['token' => 'foobar']))->configMemoryCacheDuration);
    }

    public function testWithoutAMemoryCacheEveryRequestAsksTheApi()
    {
        $first = $this->bootstrapRequest('token-without-memory-cache', 0);
        $second = $this->bootstrapRequest('token-without-memory-cache', 0);

        $this->assertSame(1, $first->configCalls);
        $this->assertSame(1, $second->configCalls);
    }

    public function testTheMemoryCacheReusesTheConfigOfAnEarlierRequest()
    {
        $first = $this->bootstrapRequest('token-with-memory-cache', 60);
        $second = $this->bootstrapRequest('token-with-memory-cache', 60);

        $this->assertSame(1, $first->configCalls);
        $this->assertSame(0, $second->configCalls);
        $this->assertSame($first->getConfig(), $second->getConfig());
    }

    public function testTheMemoryCacheIsKeptPerToken()
    {
        $this->bootstrapRequest('token-a', 60);
        $other = $this->bootstrapRequest('token-b', 60);

        $this->assertSame(1, $other->configCalls);
    }

    public function testAnExpiredConfigIsRequestedAgain()
    {
        $this->bootstrapRequest('token-expired', 60);

        $property = new ReflectionProperty(Module::class, 'memoryConfigs');
        $configs = $property->getValue();
        $configs['token-expired|'][0] = time() - 1;
        $property->setValue(null, $configs);

        $this->assertSame(1, $this->bootstrapRequest('token-expired', 60)->configCalls);
    }

    public function testTheVersionOfTheLastRequestIsForgottenOnBootstrap()
    {
        $property = new ReflectionProperty(Module::class, 'versionApi');
        $property->setValue(null, new VersionResponse(['version' => 1, 'updated_at' => 0]));

        $this->bootstrapRequest('token-version', 0);

        $this->assertNull($property->getValue());
    }

    private function bootstrapRequest(string $token, int $configMemoryCacheDuration): CountingConfigModule
    {
        $module = new CountingConfigModule('flyo', null, [
            'token' => $token,
            'configMemoryCacheDuration' => $configMemoryCacheDuration,
        ]);
        $module->bootstrap($this->app);

        return $module;
    }
}

class CountingConfigModule extends Module
{
    public int $configCalls = 0;

    protected function getNitroConfig(): ConfigResponse
    {
        $this->configCalls++;

        return new ConfigResponse(['pages' => []]);
    }
}
