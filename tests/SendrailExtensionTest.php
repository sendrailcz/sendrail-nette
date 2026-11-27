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

    private static function event(int $timestamp): string
    {
        return '{"id":"evt_77","timestamp":' . $timestamp . ',"event":"call.missed","data":{"id":77}}';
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
        $body = self::event(time());
        self::assertTrue($verifier->isValid($body, Signature::compute($body, 'whsec_1')));
        self::assertFalse($verifier->isValid($body, Signature::compute($body, 'other')));
        self::assertSame(300, self::property($verifier, 'tolerance'));
        self::assertFalse(self::property($verifier, 'allowMissingTimestamp'));

        $stale = self::event(time() - 301);
        self::assertFalse($verifier->isValid($stale, Signature::compute($stale, 'whsec_1')), 'older than the default 300 s');
        $old = '{"event":"call.missed","data":{"id":77}}';
        self::assertFalse($verifier->isValid($old, Signature::compute($old, 'whsec_1')), 'no timestamp');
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
        $body = self::event(time());
        self::assertTrue($container->getByType(Verifier::class)->isValid($body, Signature::compute($body, 'whsec_from_env')));
    }

    public function testWebhookToleranceCanBeConfigured(): void
    {
        $container = $this->container(<<<'NEON'
            sendrail:
                apiKey: sr_test_abc123
                webhookSecret: whsec_1
                webhookTolerance: 600
                webhookAllowMissingTimestamp: true
            NEON);
        $verifier = $container->getByType(Verifier::class);

        self::assertSame(600, self::property($verifier, 'tolerance'));
        $body = self::event(time() - 500);
        self::assertSame('evt_77', $verifier->parse($body, Signature::compute($body, 'whsec_1'))->id);
        $stale = self::event(time() - 700);
        self::assertFalse($verifier->isValid($stale, Signature::compute($stale, 'whsec_1')));
        $old = '{"event":"call.missed","data":{"id":77}}';
        self::assertTrue($verifier->isValid($old, Signature::compute($old, 'whsec_1')), 'a body without a timestamp is allowed explicitly');
    }

    public function testWebhookToleranceZeroSwitchesTheAgeCheckOff(): void
    {
        $container = $this->container("sendrail:\n\tapiKey: sr_test_abc123\n\twebhookSecret: whsec_1\n\twebhookTolerance: 0\n");
        $verifier = $container->getByType(Verifier::class);

        $ancient = self::event(1000000000);
        self::assertTrue($verifier->isValid($ancient, Signature::compute($ancient, 'whsec_1')));
    }

    public function testNegativeToleranceIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->container("sendrail:\n\tapiKey: sr_test_abc123\n\twebhookSecret: whsec_1\n\twebhookTolerance: -5\n");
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
