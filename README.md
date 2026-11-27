# Sendrail for Nette

[Sendrail](https://sendrail.cz) je české SMS API. Tento balíček je rozšíření Nette DI, které zaregistruje klienta z [`sendrail/sendrail-php`](https://github.com/sendrailcz/sendrail-php) jako službu.

English: [see below](#english).

## Instalace

```
composer require sendrail/nette
```

Knihovna potřebuje HTTP klienta podle PSR-18. Pokud v projektu žádný není, přidejte třeba `composer require guzzlehttp/guzzle`.

## Konfigurace

```neon
extensions:
    sendrail: Sendrail\Nette\DI\SendrailExtension

sendrail:
    apiKey: %sendrail.apiKey%          # sr_live_… nebo testovací sr_test_…
    webhookSecret: %sendrail.secret%   # nepovinné: podpisový klíč webhooku
```

Klíč nepatří do repozitáře. Dejte ho do `local.neon`, do dynamického parametru, nebo ho čtěte z prostředí: `apiKey: ::getenv(SENDRAIL_API_KEY)`.

| Položka | Výchozí | |
|---|---|---|
| `apiKey` | povinné | API klíč |
| `baseUrl` | `https://api.sendrail.cz` | měňte jen na pokyn podpory |
| `webhookSecret` | – | podpisový klíč webhooku; zaregistruje službu `Sendrail\Webhook\Verifier` |
| `webhookTolerance` | `300` | o kolik sekund se smí lišit `timestamp` webhooku od hodin serveru; `0` = stáří se nekontroluje |
| `webhookAllowMissingTimestamp` | `false` | přijmout i správně podepsané tělo bez `timestamp` (starý formát); nechte vypnuté |
| `maxRetries` | `2` | kolikrát se zopakuje volání, které je bezpečné opakovat (`0` = nikdy) |
| `httpClient` | – | vlastní PSR-18 klient: `@sluzba`, třída, nebo např. `GuzzleHttp\Client([timeout: 20])` |

Když je v kontejneru zaregistrovaný PSR-18 klient nebo PSR-17 továrny, použijí se automaticky (autowiring). Jinak si knihovna nainstalovaného klienta najde sama. Nastavte mu timeout aspoň 20 sekund.

## Použití

```php
use Sendrail\Client;

final class OrderFacade
{
    public function __construct(private Client $sendrail)
    {
    }

    public function notify(Order $order): void
    {
        $this->sendrail->messages->send(
            $order->phone,
            "Objednávka {$order->number} je připravena k vyzvednutí.",
            idempotencyKey: "order-{$order->id}-ready",
        );
    }
}
```

Ověřovací kódy, šablony, opt-outy, kontrolu čísla a výjimky popisuje [README knihovny](https://github.com/sendrailcz/sendrail-php#readme).

## Webhook

Presenter, který přijímá události, ověřuje podpis `X-Sendrail-Signature` a stáří požadavku:

```php
use Nette\Application\UI\Presenter;
use Sendrail\Exception\SignatureVerificationException;
use Sendrail\Webhook\Event;
use Sendrail\Webhook\Verifier;

final class SendrailWebhookPresenter extends Presenter
{
    public function __construct(private Verifier $verifier)
    {
        parent::__construct();
    }

    public function actionDefault(): void
    {
        $request = $this->getHttpRequest();
        try {
            // surové tělo požadavku, ne znovu zakódovaný JSON
            $event = $this->verifier->parse((string) $request->getRawBody(), $request->getHeader('X-Sendrail-Signature'));
        } catch (SignatureVerificationException) {
            $this->error('Invalid signature', 401);
        }

        // $event->id je stejné při každém opakování události: už zpracovanou jen potvrďte
        if ($this->handledEvents->has($event->id)) {
            $this->sendJson(['ok' => true]);
        }

        if ($event->is(Event::MESSAGE_FINAL)) {
            // $event->data['id'], $event->data['status']
        }

        $this->sendJson(['ok' => true]);
    }
}
```

`$this->handledEvents` je vaše vlastní úložiště zpracovaných id (tabulka s unikátním sloupcem, cache).

Odpovězte do 5 sekund stavem 2xx, jinak Sendrail událost pošle znovu. Stejná událost tedy může přijít víckrát: deduplikujte podle `$event->id` (`evt_…`), které se při opakování nemění.

`Verifier` kromě podpisu kontroluje i stáří: `timestamp` v podepsaném těle se smí od hodin serveru lišit nejvýš o `webhookTolerance` sekund (výchozí 300), takže zachycený požadavek nejde později přehrát. Tělo bez `timestamp` se odmítá, dokud nenastavíte `webhookAllowMissingTimestamp: true`; `webhookTolerance: 0` kontrolu stáří vypne úplně. Při odmítnutí vyhodí `Sendrail\Exception\WebhookTimestampException`, což je potomek `SignatureVerificationException`.

## English

Nette DI extension for [Sendrail](https://sendrail.cz), the Czech SMS API. It registers the client from [`sendrail/sendrail-php`](https://github.com/sendrailcz/sendrail-php) as a service.

```
composer require sendrail/nette
```

```neon
extensions:
    sendrail: Sendrail\Nette\DI\SendrailExtension

sendrail:
    apiKey: %sendrail.apiKey%          # sr_live_… or a test key sr_test_…
    webhookSecret: %sendrail.secret%   # optional: signing secret of the webhook
```

| Option | Default | |
|---|---|---|
| `apiKey` | required | API key; keep it out of the repository (`local.neon`, a dynamic parameter or `::getenv(SENDRAIL_API_KEY)`) |
| `baseUrl` | `https://api.sendrail.cz` | change only if support tells you to |
| `webhookSecret` | – | signing secret; registers the `Sendrail\Webhook\Verifier` service |
| `webhookTolerance` | `300` | seconds the `timestamp` of a webhook may differ from the server clock; `0` = age is not checked |
| `webhookAllowMissingTimestamp` | `false` | also accept a correctly signed body without a `timestamp` (old format); leave it off |
| `maxRetries` | `2` | how many times a call that is safe to repeat is tried again (`0` = never) |
| `httpClient` | – | your own PSR-18 client: `@service`, a class, or e.g. `GuzzleHttp\Client([timeout: 20])` |

A PSR-18 client and PSR-17 factories registered in the container are autowired; otherwise the SDK discovers an installed client. Give it a timeout of at least 20 seconds.

Ask for `Sendrail\Client` in a constructor and use it as described in the [SDK README](https://github.com/sendrailcz/sendrail-php#readme):

```php
$this->sendrail->messages->send('+420777123456', 'Your order is ready.', idempotencyKey: 'order-1042-ready');
```

For webhooks ask for `Sendrail\Webhook\Verifier` and call `parse($rawBody, $signatureHeader)`; see the presenter above. It checks the signature and that the signed `timestamp` is at most `webhookTolerance` seconds from the server clock, which stops replays of a recorded request; a body without a timestamp is refused unless `webhookAllowMissingTimestamp` is on. An event can arrive more than once: deduplicate by `$event->id`, which stays the same for every repeat.

## Development

```
composer install
composer check   # composer validate, PHPStan, PHPUnit
```

## License

MIT, see [LICENSE](LICENSE).
