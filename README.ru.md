# rasuvaeff/idempotency

[![Stable Version](https://img.shields.io/packagist/v/rasuvaeff/idempotency.svg?label=stable)](https://packagist.org/packages/rasuvaeff/idempotency)
[![Total Downloads](https://img.shields.io/packagist/dt/rasuvaeff/idempotency.svg)](https://packagist.org/packages/rasuvaeff/idempotency)
[![Build](https://img.shields.io/github/actions/workflow/status/rasuvaeff/idempotency/build.yml?branch=master)](https://github.com/rasuvaeff/idempotency/actions)
[![Static analysis](https://img.shields.io/badge/psalm-level-1-blue)](https://psalm.dev)
[![Coverage](https://img.shields.io/badge/coverage-100%25-brightgreen)](https://github.com/rasuvaeff/idempotency)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/idempotency/php)](https://packagist.org/packages/rasuvaeff/idempotency)
[![License](https://img.shields.io/packagist/l/rasuvaeff/idempotency.svg)](https://github.com/rasuvaeff/idempotency/blob/master/LICENSE.md)
[English version](README.md)

Middleware ключа идемпотентности для приложений на PSR-15, без зависимости от фреймворка. Предотвращает повторную обработку POST/PUT/PATCH-запросов.

> Используете AI-ассистента? В [llms.txt](llms.txt) — компактный API-справочник, который можно передать модели.
> Проекты с Composer-плагином [llm/skills](https://github.com/roxblnfk/skills) дополнительно получают agent-скилл этого пакета в `.agents/skills/` автоматически при установке.

## Требования

- PHP 8.3 – 8.6
- `psr/clock` ^1.0
- `psr/http-message` ^2.0
- `psr/http-server-middleware` ^1.0

## Установка

```bash
composer require rasuvaeff/idempotency
```

## Использование

### Базовая настройка

```php
use Rasuvaeff\Idempotency\HeaderIdempotencyKeyExtractor;
use Rasuvaeff\Idempotency\IdempotencyMiddleware;
use Rasuvaeff\Idempotency\InMemoryIdempotencyStorage;
use Rasuvaeff\Idempotency\RequestAttributeScopeResolver;

$middleware = new IdempotencyMiddleware(
    keyExtractor: new HeaderIdempotencyKeyExtractor(),
    storage: new InMemoryIdempotencyStorage($clock),
    responseFactory: $responseFactory,
    clock: $clock,
    // обязательный: кому принадлежит ключ. См. «Скоуп по клиенту» ниже
    scopeResolver: new RequestAttributeScopeResolver(attribute: 'user'),
    ttlSeconds: 3600,
);
```

### Как это работает

| Сценарий | Результат |
|---|---|
| Нет ключа идемпотентности, политика `PassThrough` | Запрос проходит дальше |
| Нет ключа идемпотентности: политика `Reject` или экстрактор, который требует ключ | 400 Bad Request |
| Первый запрос с ключом | Обработчик выполняется, ответ сохраняется. Заголовок: `Idempotency-Replay: false` |
| Тот же ключ + тот же payload | Воспроизводится сохранённый ответ (обработчик не вызывается). Заголовок: `Idempotency-Replay: true` |
| Тот же ключ + другой payload | 422 Unprocessable Content |
| Тот же ключ + тот же payload во время обработки первого запроса | 409 Conflict, с заголовком `Retry-After`, если сторедж реализует `ClaimedDeadlineProvider` |
| Тот же ключ + другой payload во время обработки первого запроса | 422 Unprocessable Content, если storage реализует `ClaimedFingerprintProvider`, иначе 409 Conflict |
| Некорректный ключ (слишком длинный, недопустимые символы) | 400 Bad Request |
| Тот же ключ + тот же payload, но другой клиент | Обработчик выполняется снова — два клиента никогда не делят одну запись |
| Ответ обработчика не 2xx (3xx/4xx/5xx) | Ответ НЕ сохраняется — захват освобождается, клиент может повторить запрос с тем же ключом. Исключение: 3xx-статусы из `cacheableRedirectStatuses` сохраняются и воспроизводятся как успех. Если `release()` бросил исключение, ответ всё равно возвращается, а ключ отвечает 409 до дедлайна захвата в хранилище |
| Обработчик бросил исключение, `DomainFailureRenderer` не задан | Захват освобождается, исключение пробрасывается — повтор снова выполняет обработчик |
| Обработчик отработал успешно, но `store()` бросил исключение | `store()` вызывается ещё раз; если и он падает, клиент всё равно получает ответ обработчика, а захват **остаётся** — побочные эффекты уже зафиксированы, и освобождённый ключ выполнил бы их при повторе второй раз. Дубликат получает 409, пока не истёк срок захвата в хранилище, после чего ключ обрабатывается как новый — то же окно, что оставляет упавший worker. Об ошибке хранилища ответ не сообщает; хранилище, которое продолжает лежать, уронит следующий запрос в `load()`/`claim()` |
| Обработчик завершился после того, как его захват перехватили: хранилище отвергает запись (`store()` возвращает `false`) | 409 Conflict вместо собственного ответа обработчика. Захват пережил срок хранилища, ключом владеет другой запрос, и запись под ним принадлежит ему; повтор вернёт её, поэтому ключ никогда не отвечает двумя разными результатами |
| Обработчик бросил доменную ошибку, renderer задан | Отрендеренный ответ сохраняется и воспроизводится как успех (см. ниже) |
| Не сконфигурированный метод (например `GET`, `DELETE`) | Проходит нетронутым — идемпотентность применяется только к `methods` (по умолчанию POST/PUT/PATCH) |
| Запись с истёкшим TTL | Запрос обрабатывается как новый |

### Классификация ошибок

По умолчанию любое исключение освобождает захват, поэтому детерминированный
бизнес-исход (`PaymentDeclined`, `InsufficientFunds`) при повторе выполняется
заново. Чтобы такая ошибка стала частью кэшируемого результата, передайте
middleware **и** `DomainFailureRenderer`, **и** классы доменных ошибок:

```php
use Rasuvaeff\Idempotency\DefaultFailureClassifier;
use Rasuvaeff\Idempotency\FailureKind;
use Rasuvaeff\Idempotency\IdempotencyMiddleware;

$middleware = new IdempotencyMiddleware(
    keyExtractor: new HeaderIdempotencyKeyExtractor(),
    storage: $storage,
    responseFactory: $responseFactory,
    clock: $clock,
    scopeResolver: new RequestAttributeScopeResolver(attribute: 'user'),
    domainFailureRenderer: $renderer,                     // ваш DomainFailureRenderer
    failureClassifier: new DefaultFailureClassifier([     // что разрешено кэшировать
        PaymentDeclined::class => FailureKind::Domain,
        InsufficientFunds::class => FailureKind::Domain,
    ]),
);
```

`DefaultFailureClassifier` решает по порядку:

| Throwable | Kind | Эффект |
|---|---|---|
| Реализует `RetryableFailure` | `Infrastructure` | Захват освобождается, повтор снова выполняет обработчик |
| Совпал с объявленным классом (`instanceof`, порядок объявления) | как объявлено | `Domain`: рендерится, сохраняется, воспроизводится весь TTL |
| Всё остальное | `Infrastructure` | Захват освобождается, повтор снова выполняет обработчик |

Без объявленных классов не кэшируется ничего, даже если renderer задан: обрыв
соединения и отклонённый платёж — одинаково обычные исключения, и ошибочная
догадка воспроизводила бы обрыв до истечения записи. `RetryableFailure` помечает
временные ошибки внутри объявленного семейства — например, таймаут шлюза,
унаследованный от вашего исключения платежа. `Bug` и `Infrastructure` одинаково
освобождают захват и пробрасывают исключение; различие нужно для вашей
отчётности.

Middleware кэширует ровно то, что вернул renderer, поэтому первая попытка и
любое воспроизведение побайтово совпадают. Renderer, вернувший `null`,
отказывается от ошибки: захват освобождается, исходное исключение
пробрасывается. Без renderer'а ничего не меняется — любое исключение остаётся
повторяемым.

Классифицируется только путь с исключением. Обработчик, *вернувший* 4xx-ответ,
по-прежнему освобождает захват.

### Формы Post/Redirect/Get

Сервер-рендерная форма обычно отвечает на POST редиректом `303 See Other` — на
страницу с результатом. Такой редирект и есть *исход*, но по умолчанию он не 2xx:
захват освобождается, и повтор с тем же ключом (двойной клик, повторная
отправка формы после медленной сети) снова выполняет обработчик и пишет вторую
запись. Защищён был только конкурентный дубль.

Перечислите статусы, означающие «готово, смотри туда», — и они будут кэшироваться
и воспроизводиться точно так же, как успех:

```php
use Rasuvaeff\Idempotency\IdempotencyMiddleware;

$middleware = new IdempotencyMiddleware(
    // ... keyExtractor, storage, responseFactory, clock, scopeResolver ...
    cacheableRedirectStatuses: [303],
);
```

- Сохранённый и воспроизводимый снапшот сохраняет заголовок `Location` и тело;
  replay несёт `Idempotency-Replay: true`, как и любой другой.
- Каждое значение обязано быть 3xx-кодом и уникальным — иначе конструктор
  бросает `InvalidArgumentException`.
- Меняется только то, что вы перечислили. Редирект на логин (302) или
  редирект «доступ запрещён» никогда не закрепляется за ключом, пока вы не
  внесёте его сами — намеренно: редирект может значить и «готово», и «сначала
  туда», и знает это только приложение.
- `Set-Cookie`, `Date` и hop-by-hop заголовки остаются исключёнными из
  снапшота — встроенный deny-list неотключаем — поэтому воспроизведённый
  редирект не трогает сессию.

### Скоуп по клиенту

У `scopeResolver` намеренно нет значения по умолчанию. Общее на всех клиентов
пространство ключей позволяет одному клиенту получить кэшированный ответ
другого — а путь воспроизведения отдаёт сохранённый ответ, вообще не заходя в
обработчик, то есть и в его проверки авторизации. Та же дыра позволяет занять
чужой ключ и заблокировать владельца на весь TTL.

```php
use Rasuvaeff\Idempotency\RequestAttributeScopeResolver;

// аутентифицированный принципал, который положил в атрибут запроса ваш auth-middleware
scopeResolver: new RequestAttributeScopeResolver(attribute: 'user');

// в атрибуте лежит объект пользователя, а не идентификатор
scopeResolver: new RequestAttributeScopeResolver(
    attribute: 'user',
    identity: static fn (mixed $user): ?int => $user?->getId(),
);
```

Запрос без принципала попадает в пространство `anonymous`, общее для всех
анонимных клиентов — разделить их не по чему. Не отдавайте приватные для
клиента данные под ключом идемпотентности на эндпоинте, доступном анонимно.
Пространство помечено состоянием клиента (`caller:identity:<id>` против
`caller:anonymous:<name>`), поэтому аутентифицированный клиент с
идентификатором `anonymous` в него не попадёт.

**Opt-out.** `SharedKeyspaceScopeResolver` помещает всех клиентов в одно
пространство ключей: клиентов ничто не разделяет. Это безопасно, только если до
middleware доходит один принципал: single-tenant-развёртывание, внутренний
сервис с одним доверенным клиентом или эндпоинт, в ответах которого нет ничего
приватного для клиента.

```php
use Rasuvaeff\Idempotency\SharedKeyspaceScopeResolver;

scopeResolver: new SharedKeyspaceScopeResolver();
```

### Скоуп по эндпоинту

Ключ также идентифицирует запрос, но не эндпоинт, поэтому один и тот же ключ,
отправленный на два эндпоинта, попал бы в одну запись. `CompositeScopeResolver`
кладёт пространство имён эндпоинта поверх клиентского:

```php
use Rasuvaeff\Idempotency\CompositeScopeResolver;
use Rasuvaeff\Idempotency\IdempotencyScope;
use Rasuvaeff\Idempotency\RequestTargetScopeResolver;

// клиент + "METHOD /path" — то, что по умолчанию собирает rasuvaeff/yii3-idempotency
scopeResolver: new CompositeScopeResolver(
    new RequestAttributeScopeResolver(attribute: 'user'),
    new RequestTargetScopeResolver(),
);

// клиент + явное пространство имён, общее для связанных эндпоинтов
scopeResolver: new CompositeScopeResolver(
    new RequestAttributeScopeResolver(attribute: 'user'),
    new IdempotencyScope('orders'),
);
```

Ключ хранения становится `sha256(scope . "\0" . key)` — фиксированные 64
символа, поэтому длинный, но валидный клиентский ключ невозможно вытолкнуть за
предел в 255 символов. Как следствие, сохранённые ключи непрозрачны: скоупы
меняют читаемость ключей на отсутствие коллизий. Имя скоупа, которое само
превысило бы 1024 символа (длинный путь, длинный идентификатор принципала,
несколько склеенных измерений), сворачивается в хэш, а не отвергается — то есть
одной только длиной данные запроса не могут превратить запрос в 500. Прочие
сбои разрешения скоупа (например, атрибут с значением, которое resolver не
может привести к строке) по-прежнему остаются ошибками: это ошибки развёртывания,
а не клиентский ввод.

Каждое измерение перед склейкой снабжается префиксом длины
(`21:caller:identity:alice | 16:POST /api/orders`), поэтому разделитель внутри
имени не может свести две разные композиции в один скоуп.

### Ключи из payload

В обработчиках очередей и command-bus ключ лежит внутри payload, а не в
заголовке:

```php
use Rasuvaeff\Idempotency\PayloadIdempotencyKeyExtractor;

$extractor = new PayloadIdempotencyKeyExtractor('command.orderId');
```

Путь читается из распарсенного тела в dot-нотации. Сегменты сопоставляются
буквально, поэтому до ключа payload с точкой в имени не добраться. Значение,
которое не разрешилось (отсутствует, `null` или не строка/int), приводит к
`MissingKeyException`, на которое middleware отвечает 400; передайте
`required: false`, чтобы вместо этого получить `null` и отдать решение политике
middleware. Код, который вызывает экстрактор сам, ловит исключение сам.

### Хранилища и подключение к фреймворку

| Пакет | Что даёт |
|---|---|
| `rasuvaeff/idempotency-redis` | `RedisIdempotencyStorage` поверх `ext-redis` или `predis/predis` |
| `rasuvaeff/idempotency-pdo` | `PdoIdempotencyStorage` поверх обычного PDO: MySQL, MariaDB, PostgreSQL, SQLite |
| `rasuvaeff/yii3-idempotency-db` | `DbIdempotencyStorage` поверх `yiisoft/db` с миграциями |
| `rasuvaeff/yii3-idempotency` | Подключение middleware через config-plugin Yii3: определения DI и ключи `params`. Контейнер отказывается собирать middleware, пока не задан `callerAttribute` |

### Своё хранилище

```php
interface IdempotencyStorage
{
    public function load(IdempotencyKey $key): ?IdempotencyRecord;
    public function claim(IdempotencyKey $key, IdempotencyFingerprint $fingerprint): ?IdempotencyClaim;
    public function store(IdempotencyClaim $claim, IdempotencyRecord $record): bool;
    public function release(IdempotencyClaim $claim): bool;
}
```

| Метод | Контракт |
|---|---|
| `load()` | Готовая запись или `null`: неизвестный ключ, истёкшая запись, незавершённый захват |
| `claim()` | Атомарен. `IdempotencyClaim` с токеном, который читает только хранилище, или `null`, если ключ занят |
| `store()` | Пишет, пока захват владеет ключом, либо когда захвата уже нет и ключ свободен. `false` без изменений, если ключом владеет другой захват или запись |
| `release()` | Удаляет только этот захват. `false`, если его уже нет |

Токен передаётся вместе с запросом, а не хранится в объекте хранилища: один
экземпляр обслуживает любое число одновременных запросов, а захват, перехваченный
после срока, не может ни перезаписать, ни освободить захват нового владельца.

## Публичный API

| Класс | Описание |
|---|---|
| `IdempotencyMiddleware` | PSR-15 middleware |
| `IdempotencyKey` | Валидируемый value object ключа (1-255 символов, `[A-Za-z0-9._-]+`) |
| `IdempotencyFingerprint` | Fingerprint запроса (method + path + query + хеш body) |
| `IdempotencyRecord` | Сохраняемая запись с TTL |
| `IdempotencyResponse` | Захваченный ответ (status, headers, body) |
| `IdempotencyStorage` | Интерфейс: load, claim, store, release |
| `IdempotencyClaim` | Квитанция успешного `claim()`: ключ, отпечаток и токен владения хранилища; передаётся обратно в `store()` и `release()` |
| `ClaimedFingerprintProvider` | Опциональная capability storage: fingerprint захваченного claim — позволяет middleware ответить 422 вместо повторяемого 409, когда ключ переиспользован с другим payload во время обработки |
| `ClaimedDeadlineProvider` | Опциональная capability storage: deadline захваченного claim — позволяет middleware добавить `Retry-After` (оставшиеся секунды) к in-flight 409. Реализовано в `RedisIdempotencyStorage` (`rasuvaeff/idempotency-redis`), `PdoIdempotencyStorage` (`rasuvaeff/idempotency-pdo`) и `DbIdempotencyStorage` (`rasuvaeff/yii3-idempotency-db`) |
| `IdempotencyKeyExtractor` | Интерфейс стратегий извлечения ключа |
| `InMemoryIdempotencyStorage` | In-memory реализация (для тестов) |
| `HeaderIdempotencyKeyExtractor` | Извлекает ключ из заголовка запроса |
| `PayloadIdempotencyKeyExtractor` | Извлекает ключ из распарсенного тела по dot-пути |
| `IdempotencyScope` | Валидируемое имя скоупа; сам себе resolver. `of()` сворачивает слишком длинное имя в хэш |
| `IdempotencyScopeResolver` | Интерфейс разрешения скоупа по запросу |
| `RequestAttributeScopeResolver` | Задаёт ключу пространство имён по принципалу из атрибута запроса |
| `SharedKeyspaceScopeResolver` | Помещает всех клиентов в одно пространство ключей — документированный opt-out |
| `CompositeScopeResolver` | Склеивает несколько измерений скоупа в одно |
| `RequestTargetScopeResolver` | Выводит скоуп из `METHOD /path` |
| `IdempotencyPolicy` | Enum: `PassThrough`, `Reject` |
| `FailureKind` | Enum: `Domain`, `Infrastructure`, `Bug` |
| `FailureClassifier` | Интерфейс: классифицирует throwable в `FailureKind` |
| `DefaultFailureClassifier` | Классификатор по объявленным классам; необъявленное остаётся повторяемым |
| `RetryableFailure` | Маркер-интерфейс для исключений, которые может разрешить повтор |
| `DomainFailureRenderer` | Интерфейс: рендерит доменную ошибку в кэшируемый ответ |
| `MissingKeyException` | Бросает экстрактор, когда обязательного ключа нет; middleware отвечает 400 |

## Безопасность

- Ключи скоупятся по клиенту: `scopeResolver` — обязательный аргумент конструктора, поэтому общее на всех клиентов пространство ключей становится осознанным документированным выбором (`SharedKeyspaceScopeResolver`), а не случайностью. Без него один клиент может получить кэшированный ответ другого, а путь воспроизведения не заходит в обработчик — то есть и в его проверки авторизации
- `Set-Cookie`, `Date` и hop-by-hop заголовки ответа никогда не сохраняются: идентификатор, который переносят именно *эти* заголовки (прежде всего сессионная кука), не попадает в строку хранилища на весь TTL, а протухшая кука не воспроизводится. Идентификаторы в теле ответа или в ваших собственных заголовках сохраняются и воспроизводятся как есть — перечислите их в `additionalExcludedResponseHeaders`: он дополняет встроенный список и не может его отключить
- Некорректный или отсутствующий ключ в недоверенном запросе даёт 400, а не 500 — клиент не может заголовком или полем payload генерировать неперехваченные исключения
- Fingerprint включает method, path, query string и body — предотвращает подмену payload
- Stream тела запроса перематывается после снятия fingerprint — обработчики могут читать его повторно
- Кэшируются только 2xx-ответы, **которые вернул обработчик**; не-2xx (включая повторяемые 409/423/429 и любые 5xx) освобождают захват, поэтому временный сбой не воспроизводится весь TTL. Два осознанных исключения, оба opt-in: отрендеренная доменная ошибка — с тем статусом, который выбрал renderer, — и 3xx-статусы, перечисленные в `cacheableRedirectStatuses`; редирект вне списка никогда не закрепляется за ключом
- Брошенные исключения кэшируются, только если настроен `DomainFailureRenderer` **и** классификатор назвал их `Domain`. Всё, что вы не объявили, и всё помеченное `RetryableFailure` освобождает захват — временный сбой по-прежнему невозможно закрепить на весь TTL. Классифицируйте консервативно: ошибка, закэшированная как `Domain`, воспроизводится до истечения записи
- Скоуп хеширует клиентский ключ вместе с именем скоупа, поэтому имя скоупа никогда не возвращается наружу, а длинный ключ не может выйти за предел длины
- Идемпотентность применяется только к сконфигурированным `methods` (по умолчанию POST/PUT/PATCH) — безопасные методы проходят дальше
- Атомарный claim предотвращает состояния гонки (в персистентных storage-адаптерах)
- TTL предотвращает бессрочное хранение

## Примеры

См. [`examples/`](examples/) — запускаемые скрипты.

## Разработка

```bash
make install
make build
make cs-fix
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` и `make mutation` поднимают `pcov` внутри контейнера
`composer:2`, потому что в базовом образе нет драйвера покрытия.

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
