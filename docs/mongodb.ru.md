[English](mongodb.md) | Русский

# MongoDB

Асинхронная работа с MongoDB поверх официального Rust-драйвера — одна из фич
расширения (модуль с PHP-API в `src/Features/Mongodb/` и обработчиком в ядре на
Rust). Каждая операция уходит в расширение и выполняется в задаче рантайма, пока
корутина (PHP-файбер, который планировщик приостанавливает, пока работает
расширение) ждёт; внутри `WaitGroup` операции идут параллельно, и общее время
ограничено самой медленной. Вне `WaitGroup` тот же API работает синхронно.

> `SConcur\Features\Mongodb\Bson\*` повторяет API `MongoDB\BSON\*` один в один — те же
> конструкторы, геттеры, строковая и JSON-формы, — поэтому переход с нативного
> драйвера сводится к правке `use`-строк. Никаких PHP-расширений, кроме
> собственного расширения SConcur, фиче не нужно. Как объект-значение пересекает
> границу и как добавить тип — в разделе [Конвертация объектов](#конвертация-объектов).

При обновлении с версий до 0.18.2 замените импорты `SConcur\Bson\`
на `SConcur\Features\Mongodb\Bson\`. Старое пространство имён больше не предоставляется.

## Быстрый старт

```php
use SConcur\Features\Mongodb\Connection\Client;

$collection = new Client('mongodb://localhost:27017')
    ->selectDatabase('app')
    ->selectCollection('users');

$result = $collection->insertOne(['name' => 'Ann', 'age' => 30]);
echo $result->insertedId; // SConcur\Features\Mongodb\Bson\ObjectId

$user = $collection->findOne(['name' => 'Ann']);

foreach ($collection->find(['age' => ['$gt' => 18]]) as $document) {
    echo $document['name'] . PHP_EOL;
}
```

## Соединение

`Client` → `Database` → `Collection`:

```php
$client     = new Client(uri: 'mongodb://user:pass@localhost:27017');
$database   = $client->selectDatabase('app');
$collection = $database->selectCollection('users');
```

| Параметр `Client` | По умолчанию | Назначение |
|---|---|---|
| `uri` | — | строка подключения MongoDB |
| `timeoutMs` | 30000 | дедлайн каждого вызова (включая начальное подключение) и каждого батча курсора, соблюдаемый расширением; превышение завершается ошибкой `operation timed out` или `cursor error: timeout`. `null` (не передан) задаёт `30000`; `0` отключает дедлайн |
| `serverSelectionTimeoutMs` | 10000 | сколько ждать доступный сервер (`server_selection_timeout` драйвера), чтобы недоступная MongoDB давала ошибку быстро, а не ждала значения драйвера по умолчанию, 30 с. `null` (не передан) задаёт `10000`; `0` оставляет значение драйвера по умолчанию (30 с или `serverSelectionTimeoutMS` из URI) |

Клиенты переиспользуются на стороне расширения по ключу
`uri + serverSelectionTimeoutMs`, поэтому создавать `Client` на запрос
дёшево.

## Документы и типы BSON

Документ — это PHP-массив; вложенные документы и массивы тоже массивы.
BSON-значения, которых PHP-массив выразить не может, — это объекты из
`SConcur\Features\Mongodb\Bson\`:

```php
use SConcur\Features\Mongodb\Bson\ObjectId;
use SConcur\Features\Mongodb\Bson\UTCDateTime;

$collection->insertOne([
    '_id'       => new ObjectId(),
    'name'      => 'Ann',
    'createdAt' => new UTCDateTime(),       // сейчас
    'tags'      => ['a', 'b'],
]);

$document = $collection->findOne(['name' => 'Ann']);
$document['_id'];       // SConcur\Features\Mongodb\Bson\ObjectId
$document['createdAt']; // SConcur\Features\Mongodb\Bson\UTCDateTime
$document['tags'];      // ['a', 'b']
```

| Тип BSON | PHP |
|---|---|
| double, string, bool, null, int32 | нативные скаляры |
| document, array | `array` |
| int64 | `SConcur\Features\Mongodb\Bson\Int64` |
| objectId | `SConcur\Features\Mongodb\Bson\ObjectId` |
| date | `SConcur\Features\Mongodb\Bson\UTCDateTime` |
| binary | `SConcur\Features\Mongodb\Bson\Binary` |
| regex | `SConcur\Features\Mongodb\Bson\Regex` |
| timestamp | `SConcur\Features\Mongodb\Bson\Timestamp` |
| decimal128 | `SConcur\Features\Mongodb\Bson\Decimal128` |
| javascript | `SConcur\Features\Mongodb\Bson\Javascript` |
| minKey / maxKey | `SConcur\Features\Mongodb\Bson\MinKey` / `MaxKey` |

Пустой документ читается пустым массивом — у PHP один тип и для `{}`, и для `[]`,
так что различить их можно только по содержимому. Запись такого массива обратно
сохранит пустой BSON-массив, а не пустой документ.

Там, где ожидается документ, принимается и обычный объект — `(object) [...]` или
то, что возвращает `json_decode()` без `associative: true`, — он сохраняется
поддокументом. Читается обратно массивом, как любой документ. Любой другой объект
в документе — ошибка: такому значению нечем стать в BSON.

У каждого класса те же методы, что у его аналога `MongoDB\BSON\*` —
`getData()`/`getType()` у `Binary`, `getPattern()`/`getFlags()` у `Regex`,
`toDateTime()`/`toDateTimeImmutable()` у `UTCDateTime`, `__toString()` и
`jsonSerialize()` везде, где они есть у драйвера. `int64` завёрнут по той же
причине, по которой его заворачивает драйвер: без обёртки тип не пережил бы
чтение с последующей записью — значение, влезающее в int32, вернулось бы им.

PHP-`int` сохраняется как int32, если влезает, иначе как int64; чтобы сохранить
int64 в любом случае, передайте `Int64`. PHP-строка не в UTF-8 сохраняется как
generic binary и читается обратно как `Binary`.

## Операции коллекции

```php
// вставка
$collection->insertOne(['name' => 'Ann']);                        // InsertOneResult
$collection->insertMany([['name' => 'Ann'], ['name' => 'Bob']]);  // InsertManyResult

// чтение
$collection->findOne(
    filter: ['name' => 'Ann'],
    projection: ['name' => 1, '_id' => 0],   // опц.
    hint: ['name' => 1],                     // опц.
    collation: ['locale' => 'en'],           // опц.
);

$collection->find(                            // курсор (Iterator), батчами
    filter: ['age' => ['$gt' => 18]],
    projection: null,
    sort: ['age' => 1],
    limit: 0,
    skip: 0,
    batchSize: 50,
    hint: null,
    collation: null,
);

$collection->aggregate(                       // курсор (Iterator)
    pipeline: [
        ['$match' => ['age' => ['$gt' => 18]]],
        ['$group' => ['_id' => '$city', 'count' => ['$sum' => 1]]],
    ],
    batchSize: 50,
);

$collection->distinct('city', filter: ['age' => ['$gt' => 18]], collation: null);  // массив значений

// подсчёт
$collection->countDocuments(['age' => ['$gt' => 18]]);  // int (точно)
$collection->estimatedDocumentCount();                  // int (по метаданным, быстро)

// изменение
$collection->updateOne(
    filter: ['name' => 'Ann'],
    update: ['$set' => ['age' => 31]],
    upsert: false,
    arrayFilters: null,
    hint: null,
    collation: null,
);                                                       // UpdateResult

$collection->updateMany(filter: ['active' => true], update: ['$inc' => ['score' => 1]]);
$collection->replaceOne(filter: ['name' => 'Ann'], replacement: ['name' => 'Ann', 'age' => 31], upsert: false);
$collection->deleteOne(['name' => 'Ann'], hint: null, collation: null);               // DeleteResult
$collection->deleteMany(['active' => false]);

// find-and-modify (возвращает документ или null)
$collection->findOneAndUpdate(
    filter: ['name' => 'Ann'],
    update: ['$inc' => ['age' => 1]],
    projection: null,
    upsert: false,
    returnDocument: true,   // true — новая версия, false — предыдущая
    arrayFilters: null,
    hint: null,
    collation: null,
);

$collection->findOneAndReplace(filter: ['name' => 'Ann'], replacement: ['name' => 'Ann', 'age' => 31], returnDocument: true);
$collection->findOneAndDelete(filter: ['name' => 'Ann'], projection: null);

// индексы
$collection->createIndex(['name' => 1], name: null);     // имя индекса (string)
$collection->createIndexes([
    ['keys' => ['name' => 1]],
    ['keys' => ['city' => 1, 'age' => -1], 'name' => 'city_age'],
]);                                                       // массив имён
$collection->listIndexes();                               // массив документов индексов
$collection->dropIndex(['name' => 1]);                    // по ключам или по строке имени
$collection->makeIndexNameByKeys(['name' => 1]);          // вычислить имя локально

// вся коллекция
$collection->drop();
$collection->rename(target: 'users_archive', dropTarget: false);
```

`bulkWrite` принимает список операций, каждая — карта
`['<тип>' => [аргументы...]]`:

```php
$collection->bulkWrite([
    ['insertOne'  => [['name' => 'Ann']]],
    ['updateOne'  => [['name' => 'Ann'], ['$set' => ['age' => 31]], ['upsert' => true]]],
    ['updateMany' => [['active' => true], ['$inc' => ['score' => 1]]]],
    ['replaceOne' => [['name' => 'Bob'], ['name' => 'Bob', 'age' => 40], ['upsert' => false]]],
    ['deleteOne'  => [['name' => 'Cleo']]],
    ['deleteMany' => [['active' => false]]],
]); // BulkWriteResult
```

Третий элемент `updateOne`/`updateMany`/`replaceOne` — опции
(`['upsert' => bool]`); неизвестный тип операции или некорректная структура
записи (отсутствующие или немассивные обязательные аргументы) бросают
`InvalidMongodbBulkWriteOperationException`. `bulkWrite` использует серверную
команду `bulkWrite` из MongoDB 8.0 и требует MongoDB 8.0+.

`Database` даёт `listCollections()` (список имён коллекций),
`command(['ping' => 1])` (произвольная команда → документ результата) и
`selectCollection()`. `Client` даёт `listDatabases()` (список имён баз) и
`selectDatabase()`.

## Результаты

| Метод | Результат | Поля |
|--------|--------|--------|
| `insertOne` | `InsertOneResult` | `insertedId` (`ObjectId\|Int64\|string\|int\|float\|null`) |
| `insertMany` | `InsertManyResult` | `insertedIds`, `insertedCount` |
| `updateOne`/`updateMany`/`replaceOne` | `UpdateResult` | `matchedCount`, `modifiedCount`, `upsertedCount`, `upsertedId` |
| `deleteOne`/`deleteMany` | `DeleteResult` | `deletedCount` |
| `bulkWrite` | `BulkWriteResult` | `insertedCount`, `matchedCount`, `modifiedCount`, `deletedCount`, `upsertedCount`, `upsertedIds` |
| `findOne*` | `array\|null` | документ |
| `find`/`aggregate` | `Iterator` | курсор по документам |
| `countDocuments`/`estimatedDocumentCount` | `int` | |
| `distinct` | `array` | значения |

## Курсоры и стриминг

`find()` и `aggregate()` возвращают `Iterator`, который лениво тянет следующие
батчи из расширения (по `batchSize`), поэтому крупная выборка не буферизуется
целиком ни в расширении, ни в PHP:

```php
foreach ($collection->find(['active' => true], batchSize: 100) as $document) {
    if ($enough) {
        break; // ранний выход — курсор корректно закрывается
    }
}
```

Ранний `break`, исключение или остановка `WaitGroup` закрывают курсор на стороне
расширения, когда заканчивается его флоу (флоу — группа задач, которой владеет
`WaitGroup` на стороне расширения): курсор отбрасывается, и драйвер шлёт
`killCursors`. Курсоры в конкурентных флоу друг от друга не зависят.

## Конкурентность

Внутри `WaitGroup` операции из разных корутин идут параллельно:

```php
$waitGroup = WaitGroup::create();

$waitGroup->add(fn () => $collection->insertOne(['name' => 'Ann']));
$waitGroup->add(fn () => $collection->countDocuments(['active' => true]));
$waitGroup->add(function () use ($collection) {
    $items = [];

    foreach ($collection->aggregate([['$match' => ['active' => true]]]) as $document) {
        $items[] = $document;
    }

    return $items;
});

$waitGroup->waitAll();
```

Выигрыш растёт с ценой операций — общее время стремится к самой медленной, а не к
их сумме. Что это значит в цифрах (и где нативный драйвер всё же выигрывает) — в
[бенчмарках](benchmarks.ru.md#mongodb).

## Внутреннее устройство

- Реестр клиентов (`ext/src/features/mongodb/clients.rs`) — один
  `mongodb::Client` на ключ `uri + serverSelectionTimeoutMs`, общий для всех
  задач с этим ключом. Сам `Client` драйвера уже держит пул соединений, поэтому
  этот слой только не даёт двум задачам построить две топологии на один URI.
  Кеш хранит до 64 разных ключей (вытесняя существующую запись при превышении);
  вытеснения по времени простоя нет, а при остановке расширения все клиенты
  освобождаются.
- Курсоры (`ext/src/features/mongodb/states.rs`) — расширение держит курсор
  состоянием и отдаёт батчи по запросу `next`; закрывается при исчерпании, раннем
  выходе или остановке флоу.
- Документы конвертируются между BSON и PHP-значениями ровно один раз на сообщение,
  на внешней границе (`serializer/from_value.rs` на входе, `serializer/to_value.rs`
  на выходе). Всё внутри — фильтры, обновления, стадии пайплайна, разбор bulkWrite,
  парсеры опций — читает обычный BSON, поэтому новой команде собственный код
  конвертации не нужен. См. [Конвертация объектов](#конвертация-объектов).

## Ограничения

- Из типов BSON, объявленных спецификацией устаревшими, `symbol` читается строкой,
  `undefined` — как `null`; `dbPointer` читается как `null`, его содержимое
  теряется. Встречаются они только в данных очень старых драйверов.
- Действуют общие ограничения библиотеки — см. [README](../README.ru.md).

## Конвертация объектов

Значения, которых PHP-массив выразить не может, пересекают границу объектами
`SConcur\Features\Mongodb\Bson\*`; механизм и его требования (публичные свойства, `readonly`,
конструктор на выходе не вызывается) — в
[Значения через границу](value-conversion.ru.md#классы-значения). Две ветки MongoDB —
`bson_from_object` в `ext/src/features/mongodb/serializer/from_value.rs`, читающая
свойства функциями `property_*`, которые падают на отсутствующем или не того типа
свойстве, и `bson_value` в `serializer/to_value.rs`.

Новый тип — класс в `src/Features/Mongodb/Bson/`, точно повторяющий двойника из `MongoDB\BSON\*`
(конструктор, геттеры, `__toString()`, `jsonSerialize()`), плюс ветка в каждом
файле; расширяются юнит-тесты сериализатора на обе ветки,
`tests/feature/Features/Mongodb/Bson/BsonDriverParityTest.php` (против двойника из
`MongoDB\BSON\*`) и
`tests/feature/Features/Mongodb/Serialization/MongodbDocumentSerializerTest.php`
(круговой рейс через живую MongoDB).
