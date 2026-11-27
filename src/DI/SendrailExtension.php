<?php

declare(strict_types=1);

namespace Sendrail\Nette\DI;

use Nette\DI\CompilerExtension;
use Nette\DI\Definitions\Statement;
use Nette\DI\InvalidConfigurationException;
use Nette\Schema\Expect;
use Nette\Schema\Schema;
use Sendrail\Client;
use Sendrail\Webhook\Verifier;

/**
 * Registers the Sendrail client, and the webhook verifier when a signing secret is configured.
 *
 *     extensions:
 *         sendrail: Sendrail\Nette\DI\SendrailExtension
 *
 *     sendrail:
 *         apiKey: %sendrailApiKey%
 *         webhookSecret: %sendrailWebhookSecret%   # optional
 *         webhookTolerance: 300                    # optional: seconds a webhook body may be old, 0 = not checked
 *
 * A PSR-18 client and PSR-17 factories registered in the container are autowired into the client;
 * without them the SDK finds an installed HTTP client itself.
 *
 * @property-read \stdClass $config
 */
final class SendrailExtension extends CompilerExtension
{
    public function getConfigSchema(): Schema
    {
        return Expect::structure([
            'apiKey' => Expect::string()->dynamic()->required(),
            'baseUrl' => Expect::string(Client::DEFAULT_BASE_URL)->dynamic(),
            'webhookSecret' => Expect::string()->nullable()->dynamic(),
            'webhookTolerance' => Expect::int(Verifier::DEFAULT_TOLERANCE)->min(0),
            'webhookAllowMissingTimestamp' => Expect::bool(false),
            'maxRetries' => Expect::int(2)->min(0),
            'httpClient' => Expect::anyOf(Expect::string(), Expect::type(Statement::class))->nullable(),
        ]);
    }

    public function loadConfiguration(): void
    {
        $builder = $this->getContainerBuilder();
        $config = $this->config;

        if ($config->apiKey === '') {
            throw new InvalidConfigurationException("The item '{$this->name} › apiKey' must not be empty.");
        }

        $arguments = [
            'apiKey' => $config->apiKey,
            'baseUrl' => $config->baseUrl,
            'maxRetries' => $config->maxRetries,
        ];
        if ($config->httpClient !== null) {
            // "@service", a class name, or an entity such as GuzzleHttp\Client([timeout: 20])
            $arguments['httpClient'] = is_string($config->httpClient) && !str_starts_with($config->httpClient, '@')
                ? new Statement($config->httpClient)
                : $config->httpClient;
        }

        $builder->addDefinition($this->prefix('client'))
            ->setFactory(Client::class, $arguments);

        if ($config->webhookSecret !== null && $config->webhookSecret !== '') {
            $builder->addDefinition($this->prefix('webhookVerifier'))
                ->setFactory(Verifier::class, [
                    'secret' => $config->webhookSecret,
                    'tolerance' => $config->webhookTolerance,
                    'allowMissingTimestamp' => $config->webhookAllowMissingTimestamp,
                ]);
        }
    }
}
