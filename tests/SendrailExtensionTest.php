<?php

declare(strict_types=1);

namespace Sendrail\Nette\Tests;

use Nette\DI\Compiler;
use Nette\DI\Container;
use Nette\DI\ContainerLoader;
use Nette\DI\InvalidConfigurationException;
use Nette\DI\MissingServiceException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Sendrail\Client;
use Sendrail\Nette\DI\SendrailExtension;
use Sendrail\Webhook\Signature;
use Sendrail\Webhook\Verifier;

final class SendrailExtensionTest extends TestCase
{
    private static int $counter = 0;

    /**
     * @param array<string, mixed> $parameters dynamic parameters
     */
    private function container(string $neon, array $parameters = []): Container
    {
        $temp = __DIR__ . '/temp/' . getmypid();
        @mkdir($temp, 0777, true);
        $loader = new ContainerLoader($temp, true);
        $key = [$neon, array_keys($parameters), ++self::$counter];
        $class = $loader->load(static function (Compiler $compiler) use ($neon, $parameters): ?string {
            $compiler->addExtension('sendrail', new SendrailExtension());
            $compiler->setDynamicParameterNames(array_keys($parameters));
            $compiler->loadConfig(self::file($neon));

            return null;
        }, $key);

        $container = new $class($parameters);
        assert($container instanceof Container);

        return $container;
    }

    private static function file(string $neon): string
    {
        $temp = __DIR__ . '/temp/' . getmypid();
        @mkdir($temp, 0777, true);
        $file = $temp . '/' . md5($neon) . '.neon';
        file_put_contents($file, $neon);

        return $file;
    }

    private static function property(object $object, string $name): mixed
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }

    public function testRegistersClientWithDefaults(): void
    {
        $container = $this->container("sendrail:\n\tapiKey: sr_test_abc123\n");

        $client = $container->getByType(Client::class);
        self::assertSame($client, $container->getService('sendrail.client'));
        self::assertTrue($client->isTestMode());
        self::assertSame('sr_test_abc123', self::property($client, 'apiKey'));
        self::assertSame('https://api.sendrail.cz', self::property($client, 'baseUrl'));
        self::assertSame(2, self::property($client, 'maxRetries'));
    }

    public function testVerifierIsNotRegisteredWithoutSecret(): void
    {
        $container = $this->container("sendrail:\n\tapiKey: sr_test_abc123\n");

        self::assertFalse($container->hasService('sendrail.webhookVerifier'));
        $this->expectException(MissingServiceException::class);
        $container->getByType(Verifier::class);
    }

    public function testAllOptions(): void
    {
        $container = $this->container(<<<'NEON'
            sendrail:
                apiKey: sr_live_abc123
                baseUrl: http://localhost:8080/
                webhookSecret: whsec_1
                maxRetries: 0
            NEON);

        $client = $container->getByType(Client::class);
        self::assertFalse($client->isTestMode());
        self::assertSame('http://localhost:8080', self::property($client, 'baseUrl'));
        self::assertSame(0, self::property($client, 'maxRetries'));

        $verifier = $container->getByType(Verifier::class);
        self::assertSame($verifier, $container->getService('sendrail.webhookVerifier'));
        $body = '{"event":"call.missed","data":{"id":77}}';
        self::assertTrue($verifier->isValid($body, Signature::compute($body, 'whsec_1')));
        self::assertFalse($verifier->isValid($body, Signature::compute($body, 'other')));
    }

    public function testDynamicParametersAndStatements(): void
    {
        putenv('SENDRAIL_TEST_SECRET=whsec_from_env');
        $container = $this->container(<<<'NEON'
            sendrail:
                apiKey: %sendrailKey%
                webhookSecret: ::getenv(SENDRAIL_TEST_SECRET)
            NEON, ['sendrailKey' => 'sr_test_dynamic']);

        self::assertSame('sr_test_dynamic', self::property($container->getByType(Client::class), 'apiKey'));
        $body = '{}';
        self::assertTrue($container->getByType(Verifier::class)->isValid($body, Signature::compute($body, 'whsec_from_env')));
    }

    public function testPsr18ClientFromTheContainerIsAutowired(): void
    {
        $container = $this->container(<<<'NEON'
            services:
                http: Sendrail\Nette\Tests\FakeHttpClient
                - Nyholm\Psr7\Factory\Psr17Factory
            sendrail:
                apiKey: sr_test_abc123
            NEON);

        $client = $container->getByType(Client::class);
        $http = $container->getByType(FakeHttpClient::class);
        self::assertSame($http, self::property($client, 'httpClient'));

        $account = $client->account->get();
        self::assertSame(['credit' => 10], $account);
        self::assertSame('https://api.sendrail.cz/v1/account', (string) $http->requests[0]->getUri());
        self::assertSame('Bearer sr_test_abc123', $http->requests[0]->getHeaderLine('Authorization'));
    }

    public function testHttpClientOptionAsServiceReference(): void
    {
        $container = $this->container(<<<'NEON'
            services:
                first: Sendrail\Nette\Tests\FakeHttpClient
                second:
                    factory: Sendrail\Nette\Tests\FakeHttpClient
                    autowired: false
            sendrail:
                apiKey: sr_test_abc123
                httpClient: @second
            NEON);

        self::assertSame($container->getService('second'), self::property($container->getByType(Client::class), 'httpClient'));
    }

    public function testHttpClientOptionAsClassAndEntity(): void
    {
        $container = $this->container(<<<'NEON'
            sendrail:
                apiKey: sr_test_abc123
                httpClient: Sendrail\Nette\Tests\FakeHttpClient
            NEON);
        self::assertInstanceOf(FakeHttpClient::class, self::property($container->getByType(Client::class), 'httpClient'));

        $container = $this->container(<<<'NEON'
            sendrail:
                apiKey: sr_test_abc123
                httpClient: GuzzleHttp\Client([timeout: 20])
            NEON);
        $http = self::property($container->getByType(Client::class), 'httpClient');
        self::assertInstanceOf(\GuzzleHttp\Client::class, $http);
        self::assertInstanceOf(ClientInterface::class, $http);
    }

    public function testWithoutHttpServicesTheSdkDiscoversAClient(): void
    {
        $container = $this->container("sendrail:\n\tapiKey: sr_test_abc123\n");

        self::assertInstanceOf(ClientInterface::class, self::property($container->getByType(Client::class), 'httpClient'));
    }

    public function testApiKeyIsRequired(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->container("sendrail:\n\tbaseUrl: http://localhost\n");
    }

    public function testEmptyApiKeyIsRefusedAtCompileTime(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('apiKey');
        $this->container("sendrail:\n\tapiKey: ''\n");
    }

    public function testUnknownOptionIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->container("sendrail:\n\tapiKey: sr_test_abc123\n\tapikey: typo\n");
    }

    public static function tearDownAfterClass(): void
    {
        $temp = __DIR__ . '/temp/' . getmypid();
        foreach (glob($temp . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($temp);
        @rmdir(dirname($temp));
    }
}
