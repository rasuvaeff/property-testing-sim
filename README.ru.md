# rasuvaeff/property-testing-sim

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/property-testing-sim/v)](https://packagist.org/packages/rasuvaeff/property-testing-sim)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/property-testing-sim/downloads)](https://packagist.org/packages/rasuvaeff/property-testing-sim)
[![Build](https://github.com/rasuvaeff/property-testing-sim/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/property-testing-sim/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/property-testing-sim/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/property-testing-sim/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/property-testing-sim/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/property-testing-sim/php)](https://packagist.org/packages/rasuvaeff/property-testing-sim)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)

[English version](README.md)

Помощники для детерминированной симуляции в property-тестах: виртуальное время, разовые сбои, ledger lease для воркеров с работой «в полёте», счётчик эффектов и trace, с которым сжатый контрпример читается как история.

> Работаете с AI-ассистентом? [llms.txt](llms.txt) — компактный справочник по API, его можно дать модели.

## Зачем

Model-based property-тест (`Gen::rules()` из [rasuvaeff/property-testing-core](https://github.com/rasuvaeff/property-testing-core)) прогоняет систему через случайные последовательности шагов. *Симуляция* добавляет то, из чего состоит инцидент в проде — запись, упавшую один раз; воркер, не уложившийся в lease; воркер, умерший с работой на руках, — и проверяет гарантии после каждого шага. Всё управляется seed'ом, поэтому упавший прогон воспроизводится и сжимается как любое другое свойство.

Подход взят из VOPR TigerBeetle и уменьшен до возможностей PHP-тестов: один процесс, шаги чередуются на границах, которые выбирает тест. В пакете — то, что нужно любой такой симуляции; машина, её правила и декораторы вокруг ваших интерфейсов остаются в ваших тестах.

Два пилота нашли с ним реальные дефекты:

| Пакет | Находка | Сжато до |
|---|---|---|
| `rasuvaeff/yii3-outbox` | Разовый сбой записи итога сообщения оставляет его в `Processing` навсегда | 4 шагов |
| `rasuvaeff/yii3-webhooks` | При overrun lease устаревший воркер снимает свежий lease другого, а устаревшая копия откатывает счётчик попыток | 8–9 шагов |

## Требования

- PHP 8.3+
- `psr/clock` ^1.0
- Для самих property-тестов: `rasuvaeff/property-testing-core` (напрямую или через `rasuvaeff/property-testing-testo` / `-phpunit`)

## Установка

```bash
composer require --dev rasuvaeff/property-testing-sim
```

## Использование

Симуляция — это rule-машина. Помощники ниже — её части.

```php
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultMode;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\PropertyTesting\Sim\Trace;
use Rasuvaeff\PropertyTesting\StateMachine\Invariant;
use Rasuvaeff\PropertyTesting\StateMachine\Rule;

final class OutboxMachine
{
    private SimClock $clock;
    private Faults $faults;
    private Trace $trace;
    private FaultyStorage $storage;   // ваш декоратор, см. «Faults»
    private Processor $worker;        // тестируемый код

    public function __construct()
    {
        $this->clock = new SimClock();
        $this->faults = new Faults();
        $this->trace = new Trace();
        $this->storage = new FaultyStorage(new InMemoryStorage(), $this->faults);
        $this->worker = new Processor($this->storage, new Publisher(), $this->clock);
    }

    #[Rule]
    public function work(): void
    {
        try {
            $this->worker->process();
            $this->trace->add('worker ok');
        } catch (\Throwable $e) {
            $this->trace->add('worker threw: ' . $e->getMessage());
        }
    }

    #[Rule]
    public function saveFails(): void
    {
        $this->faults->arm('save');
    }

    #[Rule]
    public function saveReplyLost(): void
    {
        $this->faults->arm('save', FaultMode::FailAfterWrite);
    }

    #[Invariant]
    public function nothingIsLeftProcessing(): void
    {
        foreach ($this->storage->processing() as $message) {
            throw new SimulationViolation($message->id . ' stays Processing', $this->trace);
        }
    }
}

// В тесте:
#[Property(runs: 300)]
public function theOutboxSurvivesOneShotFaults(RuleSequence $sequence): void
{
    $sequence->run(factory: static fn(): OutboxMachine => new OutboxMachine());
}

public static function theOutboxSurvivesOneShotFaultsGenerators(): array
{
    return ['sequence' => Gen::rules(OutboxMachine::class, maxLength: 40)];
}
```

Каждому виду сбоя — своё правило. Правило с параметром для `Gen::swarm()` — один вариант, а однострочные правила сжимаются в читаемые контрпримеры.

### SimClock

Часы PSR-20, которые двигаются только по команде правила. Отдайте один экземпляр всем компонентам.

```php
$clock = new SimClock(startSeconds: 0);
$clock->advance(60);
$clock->now();                                    // DateTimeImmutable на 60 с
$moved = $clock->advanceBefore(500, [300, 900]);  // 239: останавливается за секунду до 300
```

`advanceBefore()` держит прогон внутри допущения — «lease переживает самую медленную попытку», — а не в обход него: передайте сроки всех lease в полёте (`LeaseLedger::deadlines()`).

### Faults

Разовые сбои. Ваш декоратор проводит каждый вызов через `around()`; правило взводит следующий вызов операции.

```php
final class FaultyStorage implements StorageInterface
{
    public function __construct(private StorageInterface $inner, private Faults $faults) {}

    public function save(Message $message): void
    {
        $this->faults->around('save', fn() => $this->inner->save($message));
    }

    public function claim(int $limit): array
    {
        return $this->faults->around(
            'claim',
            fn(): array => $this->inner->claim($limit),
            onLostReply: function (array $claimed): void { /* строки, которых вызывающий не увидит */ },
        );
    }
}

$faults->arm('save');                                   // следующий save() бросает до записи
$faults->arm('save', FaultMode::FailAfterWrite);        // следующий save() пишет, потом бросает
$faults->arm('save', throw: fn(string $op, FaultMode $m) => new DeadlockException());
$faults->arm('save', throw: fn(string $op, FaultMode $m) => new ErrorReply(false)); // save() вернёт false
$faults->fired();                                       // ['save', ...] по порядку
$faults->disarm();                                      // для дренажа без сбоев
```

Сбой срабатывает один раз и исчезает: следующие вызовы проходят, как deadlock или ошибка сериализации, которую переживает повтор. Без фабрики исключение — `InjectedFault` (`->operation`, `->mode`).

### FaultSweep

`Faults` роняет вызов, о котором вы подумали. `FaultSweep` роняет каждый по очереди: выполняет сценарий один раз без сбоев, затем по разу на каждый вызов через `Faults::around()` и каждый `FaultMode`. Машина с правилами не нужна, только декоратор и сценарий, который проверяет свои гарантии.

```php
$report = (new FaultSweep())->run(function (Faults $faults): void {
    $store = new InMemoryStore(['currency' => 'USD']);
    $settings = new CachedSettings($store, new FaultyCache($faults));

    Assert::same($settings->read('currency'), 'USD');
    $settings->write('currency', 'EUR');
    Assert::same($store->get('currency'), 'EUR');
});
$report->cases;        // 6
$report->operations;   // ['cache.get', 'cache.set', 'cache.delete']
```

Все случаи, сломавшие сценарий, собираются, и один `SimulationViolation` группирует их по тому, что было брошено. Внесённый сбой, который сценарий не поймал, — тоже нарушенная гарантия ([код](examples/fault_sweep.php)):

```
php examples/fault_sweep.php
Bad key only: 6 of 6 fault cases broke the scenario
- the injected cache.get failure was not caught [2, first: cache.get #0 (fail)]
- the injected cache.set failure was not caught [2, first: cache.set #1 (fail)]
- the injected cache.delete failure was not caught [2, first: cache.delete #2 (fail)]
Any failure:  6 cases passed: cache.get, cache.set, cache.delete
```

- `depth: 2` роняет ещё и каждый следующий вызов после первого сбоя, включая вызовы, которые этот сбой породил: повтор, обработчик ошибок. Число прогонов растёт как квадрат числа вызовов.
- `failures: ['timeout' => fn(string $op, FaultMode $m) => new TimeoutException()]` задаёт исключения. Дайте то, которое код **не** называет в `catch`: тест, бросающий ожидаемое исключение, доказывает лишь, что ловится именно оно.
- `failures: ['returned' => fn(string $op, FaultMode $m) => new ErrorReply(false)]` — вызов **возвращает** ошибку. Это для клиентов, которые не бросают: `apcu_store()` и phpredis возвращают `false`, Predis с `exceptions => false` — `Predis\Response\Error`. Код, который ловит только исключения, принимает такое значение за ответ. Значение должно подходить под тип результата метода; фабрика может выбрать его по `$op`.
- Сценарий строит всё заново и до сбоя каждый раз делает одни и те же вызовы, иначе перебор бросает `LogicException`. Какой сбой впереди, он не знает; `$faults->fired()` говорит, какие уже случились, а `$faults->disarm()` прекращает их для повтора без сбоев.
- Падение без единого сбоя пробрасывается как есть: значит, неверна проверка или код сломан и так.
- **Что может упасть, решаете вы.** Вызов в обход `Faults` не упадёт никогда. У HTTP-клиента это `sendRequest()` *и* чтение тела.

Что перебор нашёл в пакетах с зелёной сборкой — в [issue #10](https://github.com/rasuvaeff/property-testing-sim/issues/10).

### LeaseLedger

Сторона воркеров в протоколе lease: что каждый считает своим, от старого к новому. Держите рядом с настоящим хранилищем и сравнивайте.

```php
$leases = new LeaseLedger();
$preempted = $leases->grant('d0', 'w1', now: $clock->seconds(), ttl: 300);
if ($preempted !== null) {
    // хранилище отдало d0 воркеру w1, пока $preempted->holder держал действующий lease
}

$lease = $leases->take('w0');     // w0 завершает самую старую доставку
$lease?->isValidAt($clock->seconds()) === false;   // ...после истечения lease: overrun
$leases->forget('w0');            // w0 упал
$leases->deadlines();             // для SimClock::advanceBefore()
```

### EffectLedger

Считает внешний эффект по id — POST, который принял получатель, сообщение, которое получил потребитель, — чтобы гарантии проверялись по тому, что произошло, а не по тому, что говорит хранилище.

```php
$received = new EffectLedger();
$received->record('d0');
$received->count('d0');            // 1
$received->duplicates();           // id, сработавшие больше одного раза
$received->missing(['d0', 'd1']);  // ['d1']
```

### InFlight и RetryingClient

Работа, которая остаётся «в полёте» между шагами, — запрос, который воркер ещё обрабатывает, вебхук, обработка которого не вернулась, — выполняется в Fiber. Тестируемый код отмечает точку, где его можно застать, вызовом `InFlight::pause()` (вне симуляции ничего не делает), а что будет дальше, решают правила.

```php
// внутри фейкового обработчика или маппера:
InFlight::pause();

// в машине: $this->inFlight = new InFlight(); $this->provider = new RetryingClient($this->trace);

private function answer(?Completion $done): void {
    if ($done === null) {
        return;                                          // всё ещё «в полёте» (остановился снова)
    }
    $status = $done->failed() ? 503 : 204;
    $this->provider->receive($done, final: $status === 204, answer: (string) $status); // ответ, которого никто не ждёт, не считается
}

#[Rule] public function deliver(): void {
    if ($this->provider->wants('evt_1', $this->inFlight)) { // нет финального ответа и не ждёт уже
        // Completion, если вызов не остановился, null — если он теперь «в полёте»
        $this->answer($this->inFlight->start('evt_1', fn() => $this->processor->process($this->input), now: $this->clock->seconds(), label: '#1 evt_1', owner: 'w0'));
    }
}
#[Rule] #[Precondition('hasInFlight')] public function finish(int $n): void { $this->answer($this->inFlight->finish($n)); }
#[Rule] public function timeOut(int $n): void { $this->inFlight->timeOut($n, now: $this->clock->seconds(), after: 10); } // воркер продолжает
#[Rule] #[Precondition('hasInFlight')] public function crash(int $n): void { $this->inFlight->crash($n); } // не закончится и не выполнит `finally`
// $inFlight->crashOwner('w0') снимает всё, что выполнял один воркер
// $clock->advanceBefore($seconds, $inFlight->deadlines(60)) держит каждый вызов короче lease
// $this->provider->unanswered(['evt_1', 'evt_2']) для Drain
```

`RetryingClient::receive()` бросает `SimulationViolation`, когда второй финальный ответ по одному ключу отличается от первого: клиент действовал бы по обоим. Пилоты payments и идемпотентности нашли свои баги именно этой парой: провайдер, который останавливается на первом 2xx, и клиент, повторяющий платёж под одним ключом.

### Trace и SimulationViolation

```php
$trace = new Trace();
$trace->add('w0 claims [d0]');
$trace->add('+300s');
throw new SimulationViolation('d0 delivered twice', $trace);
// "d0 delivered twice; trace: w0 claims [d0] | +300s"; ->steps — список
```

### Drain

Живучесть нельзя проверить после произвольного префикса шагов; можно — когда сбои прекратились и время прошло все backoff.

```php
$faults->disarm();
(new Drain(maxRounds: 12))->run(
    settled: fn(): bool => $storage->pending() === [],
    step: function (int $round) use ($clock, $worker): void {
        $clock->advance(61);
        $worker->process();
    },
    trace: $trace,
);   // бросает SimulationViolation, если система так и не устоялась
```

### Публичный API

| Класс | Описание |
|---|---|
| `SimClock` | Виртуальные часы PSR-20: `now()`, `seconds()`, `advance()`, `advanceBefore()` |
| `Faults` | Разовые сбои: `arm()`, `around()`, `isArmed()`, `fired()`, `disarm()`; по номеру вызова: `armCall()`, `calls()`, `firedAt()` |
| `FaultSweep` | Роняет каждый вызов сценария по очереди: `run()`; `failures`, `depth` |
| `FaultSweepReport` | Чистый перебор: `cases`, `operations` — что роняли |
| `FaultMode` | `Fail` (бросить до вызова) или `FailAfterWrite` (выполнить, потом бросить; исключение самого вызова пробрасывается как есть и в `fired()` не попадает) |
| `ErrorReply` | Возвращается фабрикой сбоя: вызов вернёт `value`, а не бросит |
| `InjectedFault` | Исключение взведённого сбоя по умолчанию: `operation`, `mode` |
| `LeaseLedger` | Lease, которые считает своими каждый воркер: `grant()` (возвращает самый ранний перехваченный lease), `take()`, `forget()`, `heldBy()`, `deadlines()`, `isEmpty()` |
| `Lease` | `key`, `holder`, `grantedAt`, `expiresAt`, `isValidAt()` |
| `EffectLedger` | Счётчик эффектов по id: `record()`, `count()`, `duplicates()`, `missing()`, `all()` |
| `InFlight` | Вызовы «в полёте» в Fiber: `pause()`, `start()`, `finish()`, `timeOut()`, `crash()`, `crashOwner()`, `awaits()`, `hasAwaited()`, `calls()`, `deadlines()`, `count()`, `isEmpty()` |
| `InFlightCall` | `key`, `label`, `owner`, `startedAt`, `awaited`, `abandoned()` (копия, которую никто не ждёт) |
| `Completion` | Чем закончился вызов: `call`, `value`, `error`, `failed()` |
| `RetryingClient` | Повторяет под одним ключом до финального ответа: `wants()`, `receive()`, `isAnswered()`, `answers()`, `unanswered()` |
| `Trace` | Шаги по порядку; `Countable`, `Stringable` |
| `SimulationViolation` | Инвариант нарушен; в сообщении trace, в `steps` — список |
| `Drain` | `run(settled, step, trace)` до устойчивого состояния, иначе нарушение живучести |

## Два дефекта по шагам

Обе находки пилотов собраны в небольшие запускаемые примеры. Каждый прогоняет одну машину против дефектного и исправленного кода, а движок сжимает найденное.

**Сообщение, потерянное из-за двух обычных сбоев** ([код](examples/outbox_stranded_message.php), оригинал: [yii3-outbox#49](https://github.com/rasuvaeff/yii3-outbox/issues/49)). Воркер повторял запись итога после удачной публикации, но не после неудачной:

```
php examples/outbox_stranded_message.php
Second try after a publish:  m0 is stuck in processing; trace: next publish fails | add m0 | next record fails | worker threw: Injected record failure (fail)
Second try on both paths:    300 runs passed
```

**Опоздавший воркер портит не только свою доставку** ([код](examples/webhook_lease_overrun.php), оригинал: [yii3-webhooks#38](https://github.com/rasuvaeff/yii3-webhooks/issues/38)). Первый прогон зелёный, потому что остаётся внутри допущения. Третий терпит первый дефект, чтобы дойти до того, что за ним:

```
php examples/webhook_lease_overrun.php
No worker is late: 500 runs passed
A worker is late:  w0 claimed the delivery inside the lease of w1; trace: w2 claims | +300s | w1 claims | w2 fails, 1 attempts recorded | w0 claims
Preemption aside:  attempts went 2 -> 1; trace: w2 claims | +300s | w1 claims | w2 fails, 1 attempts recorded | w0 claims | w0 fails, 2 attempts recorded | w1 fails, 1 attempts recorded
Token checked:     500 runs passed
```

Исправление в обоих пакетах такое же, как в примерах: повтор на каждом пути и токен захвата, который проверяет каждая запись.

## Правила честной симуляции

- **Детерминизм.** Любой выбор идёт от seed'а: порядок правил, их параметры, `Gen::draw()`. Никаких `random_int()`, системных часов и `new DateTimeImmutable()` без аргумента. Режимы («соблюдать lease», «допустить известную находку») передаются через конструктор машины в фабрике `RuleSequence::run()`, а не статическими флагами.
- **Решите, что считается находкой, до первого прогона.** Поведение, описанное контрактом (дубли at-least-once, строки, которые *лежащее* хранилище не может освободить), находкой не является.
- **Сначала внутри допущения, потом в обход.** Пилот webhooks был чист, пока lease соблюдались, и нашёл оба дефекта, как только воркер смог не уложиться.
- **Ломайте систему намеренно.** Зелёная симуляция ничего не доказывает, пока не была красной. Уберите защиту — проверку токена, повтор — и посчитайте, за сколько прогонов машина это заметит. Машина outbox была зелёной и пропускала три убранные защиты из трёх.
- **Запоминайте состояние и внутри шага.** Инвариант выполняется между шагами. Если за один шаг второй воркер закончил работу, а первый затем отменил её итог, оба события случатся до проверки. Записывайте состояние в колбэке, который прерывает шаг.
- **Измеряйте длину последовательности.** С одной убранной защитой машина webhooks ничего не нашла за 9 000 прогонов по 40 шагов, а при 120 шагах находила за 46–900 прогонов.
- **Число раундов `Drain` считайте от длины очереди.** При постоянном `maxRounds` длинная очередь выглядит как зависшая.
- **Декораторы — по интерфейсу.** Типизированный декоратор держит статический анализ честным; пакет намеренно не даёт reflection-прокси.
- PHP выполняет одно действие за раз: шаги чередуются только там, где их разделили ваши правила. Гонки базы данных (snapshot isolation, ожидание блокировок) остаются задачей интеграционных тестов.

## Политика совместимости

С версии 1.0 пакет следует SemVer. Минорный релиз не меняет:

- каждый тип с меткой `@api`: его публичные методы и свойства, имена параметров, значения по умолчанию и описанные исключения. Новые параметры конструктора добавляются в конец и со значением по умолчанию;
- поведение помощника на данной последовательности вызовов: симуляция, которая воспроизводится по seed'у, продолжит воспроизводиться. Ни один помощник не читает часы, окружение и источник случайности.

Минорный релиз может менять тексты исключений, добавлять методы, необязательные параметры, новых помощников и поддержку новой версии PHP. Отказ от версии PHP — только в мажоре. Последовательность за seed'ом принадлежит `rasuvaeff/property-testing-core` и подчиняется его политике.

## Безопасность

Код только для тестов: он вносит сбои и двигает время для объектов, которые вы создали в тесте. Сеть, файловую систему и глобальное состояние не трогает.

## Примеры

См. [examples/](examples/README.md). Все скрипты работают без сервера.

## Разработка

```bash
make build           # validate, normalize, require-checker, cs, psalm, тесты
make test            # unit-набор
make mutation        # Infection с pcov
make release-check   # build, rector, BC check, mutation
```

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
