# rasuvaeff/ab-testing-clickhouse

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/ab-testing-clickhouse/v)](https://packagist.org/packages/rasuvaeff/ab-testing-clickhouse)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/ab-testing-clickhouse/downloads)](https://packagist.org/packages/rasuvaeff/ab-testing-clickhouse)
[![Build](https://github.com/rasuvaeff/ab-testing-clickhouse/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/ab-testing-clickhouse/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/ab-testing-clickhouse/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/ab-testing-clickhouse/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/ab-testing-clickhouse/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/ab-testing-clickhouse/php)](https://packagist.org/packages/rasuvaeff/ab-testing-clickhouse)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)
[English version](README.md)

ClickHouse для [`rasuvaeff/ab-testing`](https://github.com/rasuvaeff/ab-testing):
таблицы показов, конверсий и возвратов, маршруты доставки и числа теста: участники,
конверсии и чистая выручка по вариантам. Вердикт по ним выносит
[`rasuvaeff/ab-testing-stats`](https://github.com/rasuvaeff/ab-testing-stats).

> Используете AI-ассистента? В [llms.txt](llms.txt) — краткий справочник по API, который можно передать модели.
> В проектах с Composer-плагином [llm/skills](https://github.com/roxblnfk/skills) скилл пакета появляется в `.agents/skills/` при установке.

## Требования

- PHP 8.3 – 8.6, 64 бита
- ClickHouse 24.8 или новее; проверено на 24.8 и 25.6
- `rasuvaeff/ab-testing` ^0.2, `rasuvaeff/ab-testing-stats` ^0.2
- `rasuvaeff/clickhouse-toolkit` ^1.14 и HTTP-клиент PSR-18, например `guzzlehttp/guzzle`

## Установка

```bash
composer require rasuvaeff/ab-testing-clickhouse
```

## Использование

### Таблицы

```php
use Rasuvaeff\AbTesting\ClickHouse\AnalyticsSchema;
use Rasuvaeff\AbTesting\ClickHouse\SchemaMigrations;

$schema = new AnalyticsSchema(); // ab_exposures, ab_conversions, ab_refunds
(new SchemaMigrations($client, $schema))->apply();
```

`$client` — это `SimPod\ClickHouseClient\Client\ClickHouseClient`, например из
`ClickHouseClientFactory` тулкита. Что уже применено, записано в таблице
`_ab_testing_migrations`, повторный вызов ничего не делает. Другие имена задаются в
конструкторе: `new AnalyticsSchema('shop.exposures', 'shop.conversions', 'shop.refunds')`.
Подойдёт любое имя таблицы, в том числе `orders` или `refunds`: отчёт не примет его за
часть собственного запроса.

Второму набору таблиц нужна своя таблица миграций:
`new SchemaMigrations($client, $schema, migrationsTable: '_shop_migrations')`. Применённое
запоминается вместе с именами таблиц, поэтому с одной таблицей миграций на два набора
второй `apply()` остановится с ошибкой «was changed after it was applied».

Колонки — это поля
[контракта](https://github.com/rasuvaeff/ab-testing/blob/master/docs/contract-v1.md)
и `ingested_at`, время доставки.

### Доставка

| Способ | Что сделать |
|---|---|
| Очередь: `rasuvaeff/ab-testing-outbox` | Передать маршруты экспортёру `rasuvaeff/yii3-outbox-clickhouse` |
| Лог: `LoggerTracker` ядра | Загружать строки по [`vector.toml`](https://github.com/rasuvaeff/ab-testing/blob/master/examples/vector.toml) |

```php
use Rasuvaeff\Yii3OutboxClickHouse\MapClickHouseMessageRouter;

$router = new MapClickHouseMessageRouter([...$schema->routes(), ...$otherRoutes]);
```

Событие может быть доставлено дважды. Отчёт считает его один раз, слил сервер строки
или нет. Если событие записано повторно с другим временем — так делает повторный вызов
`convert()` для того же заказа без `occurredAt`, — оно считается по самому раннему
времени, в обоих отчётах и при любом порядке доставки строк.

### Конверсии

```php
use Rasuvaeff\AbTesting\ClickHouse\ResultsReader;
use Rasuvaeff\Duration\Duration;

$results = (new ResultsReader($client, $schema))->conversions(
    experiment: $abTesting->experiments()->get('checkout'),
    goal: 'purchase',
    attributionWindow: Duration::days(7),
);

$results->variants['green']->participants; // 5120
$results->variants['green']->converted;    // 402
```

| Поле варианта | Что значит |
|---|---|
| `assigned` | Кому достался вариант и кто его видел. Для проверки долей |
| `participants` | Те из них, чьё окно закрылось |
| `converted` | Участники, достигшие цели в своём окне |

`$results->mixed` — сколько человек видели два варианта. Они не считаются ни в одном.
Цель — любой текст: с обратной косой чертой, табуляцией или кавычкой она находится
такой, какой записана.

`asOf` даёт отчёт на заданный момент. Если события доставляются с задержкой, передайте
момент до неё: в только что закрытом окне может не хватать последних конверсий.

### Выручка

```php
$results = (new ResultsReader($client, $schema))->revenue(
    experiment: $abTesting->experiments()->get('checkout'),
    goal: 'purchase',
    currency: 'EUR',
    attributionWindow: Duration::days(7),
    refundWindow: Duration::days(14),
    capPerParticipant: 100_000, // 1000.00 EUR
);

$results->variants['green']->net; // 1849300
$results->isSound();              // true
```

| Поле варианта | Что значит |
|---|---|
| `assigned`, `participants` | Как выше; здесь у участника закрылись оба окна |
| `converted` | Участники, достигшие цели, даже если заказ вернули. Строка таблицы с людьми и деньгами собирается из одного этого отчёта |
| `gross`, `refunds` | Заказы и возвраты по ним, в минимальных единицах валюты |
| `net` | `gross - refunds` каждого участника, не больше потолка |
| `orders` | Заказы, возвращённые не полностью |
| `capped` | Скольких участников потолок урезал |
| `netSquares`, `orderSquares`, `netOrderProducts` | Суммы по участникам, нужные для вердикта |

| Поле отчёта | Что значит |
|---|---|
| `otherCurrencies`, `withoutAmount` | Заказы, которые не вошли: другая валюта или нет суммы |
| `refundsAboveOrders` | Заказы, по которым вернули больше, чем заплатили, или в другой валюте |
| `lateRefunds`, `lateRefundAmount` | Возвраты после окна. Они не вычитаются: не у каждого заказа было на них время |
| `preliminary` | Сумма прочитана без окна возврата, см. ниже |

`isSound()` равно false, если хотя бы одно из первых трёх не ноль. Сначала найдите
причину, потом смотрите на победителя.

Участник считается, когда закрылись оба окна. `refundWindow: Duration::zero()` не ждёт
возвратов и не вычитает их: годится следить за тестом, но не принимать решение.
У такого результата `preliminary === true`, и его `verdict()` решения не даёт: иначе
лучшим был бы назван вариант, который продаёт больше и получает больше возвратов.

**Потолок.** Один оптовый заказ перевешивает тысячу обычных, и без потолка сравнение
выручки ошибается чаще, чем заявлено. Выберите его до старта, например как сумму,
которую превышает 1 покупатель из 100, и не меняйте во время теста.

### Кто считается

| Случай | Считается |
|---|---|
| Вариант выпал в этом распределении, и человек его видел | Да, с первого показа |
| Вариант сохранён от прежнего распределения, `carried_over` | Нет: он выпал при других весах |
| Вариант задан принудительно | Нет |
| Запасной вариант: таргетинг, эксперимент выключен | Нет: это сайт, каким он был до теста |
| Окно ещё открыто | Только в `assigned` |
| Конверсия до первого показа или после окна | Нет |
| Тот же заказ или возврат записан повторно с другим временем | Один раз, по самому раннему из доставленных времён |

Повторяйте событие с тем же временем и тем же содержанием. С другим временем уже показанный
вердикт может измениться: более раннее время выводит заказ из окна или вносит в него, а
более поздний повтор сумму не исправляет. Из двух разных строк с одним временем может быть
учтена любая.

**Одно распределение — один отчёт.** Смена весов, соли или таргетинга начинает новое
распределение, и числа начинаются с нуля. Для прежнего передайте прежнее определение
эксперимента. Без хранилища назначений посетитель после смены может получить другой
вариант и станет участником обоих отчётов.

### Вердикт

```php
use Rasuvaeff\AbTesting\Stats\TestPlan;

// сохранён при запуске теста; веса — те, с которыми он начался
$plan = new TestPlan(
    control: 'control',
    weights: ['control' => 1, 'green' => 1],
    plannedParticipants: 20_000,
    decidingMetrics: ['purchase', 'net_revenue'],
);

$conversions->verdict($plan, 'purchase')->comparisons['green']->outcome;
$revenue->verdict($plan, 'net_revenue')->comparisons['green']->outcome;
// BetterThanControl, WorseThanControl, NoDecisionYet или SampleRatioMismatch;
// цель, где меньше — лучше, например ошибку, назовите в lowerIsBetter плана
```

`$conversions` и `$revenue` — два отчёта выше. План составляют до старта, хранят вместе с
тестом и не меняют; как посчитать размер и как читать ответ, описано в
`rasuvaeff/ab-testing-stats`. Веса плана — веса того распределения, по которому читаются
отчёты, без вариантов с весом 0: `array_filter($experiment->variants)` на момент запуска.
Не стройте план из текущего определения при каждом просмотре: смена весов начинает новое
распределение, а это новый тест с новым планом.

Если суммам нельзя верить, ответ — `NoDecisionYet` с причиной `DataProblem`; то же для
предварительной суммы. Какая именно причина, говорит `$report->problems`: `MixedCurrencies`,
`MissingAmounts`, `RefundsAboveOrders` или `PreliminaryAmounts`. Весь путь от события до
вердикта: [examples/verdict.php](examples/verdict.php).

### Срок хранения

По умолчанию ничего не удаляется. В [retention/](retention) два шаблона: `keep_for.sql`
удаляет строки старше заданного числа дней, `keep_forever.sql` это отменяет. Применяйте
их сами, к каждой таблице. Возвраты храните не меньше, чем конверсии, а всё вместе —
дольше самого длинного теста с обоими окнами.

### Объём

Отчёт по 10 миллионам показов 2 миллионов участников занял 1,6 с и 2,5 ГиБ памяти
сервера на 22 ядрах. Память растёт с числом участников и событий цели: цель, которой все
достигают много раз, обходится дороже заказов.

Суммы — 64-битные целые: до 9,2e18 минимальных единиц на вариант. Не включайте на сервере
`aggregate_functions_null_for_empty` (по умолчанию выключена): отчёт о выручке с ней не
работает.

## Безопасность

- Значения уходят на сервер связанными параметрами, текст экранируется так, как его
  читает сервер. Имена таблиц проверяет `AnalyticsSchema`.
- `ResultsReader` только читает: дайте отчётам пользователя с `readonly = 1`.
- `SchemaMigrations` создаёт таблицы: запускайте при выкладке, а не со страницы.
- `subject_id` хранится как есть. Используйте внутренние id. Чтобы удалить события
  одного человека: `ALTER TABLE ab_exposures DELETE WHERE subject_id = …` и то же для
  `ab_conversions`; у возврата субъекта нет.

## Примеры

См. [examples/](examples/README.md).

## Разработка

```bash
make install
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

Интеграционным тестам нужен сервер; таблицы, с которыми они работают, они удаляют:

```bash
CLICKHOUSE_HOST=127.0.0.1 CLICKHOUSE_PASSWORD=secret composer test:integration
```

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
