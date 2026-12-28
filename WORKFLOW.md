# WORKFLOW — регламент работы над форком bitrix24-api-v3-php

> **Форк публичный.** В файлах и истории коммитов не должно быть локальных
> путей, имён хостов и секретов. Используем плейсхолдеры:
> `<КЛОН ФОРКА>`, `<БОЕВОЙ ПРОЕКТ>/wrapperB24`, `<ПОРТАЛ>.bitrix24.ru`.

## Контуры

| Контур | Назначение | Как запускается тест |
|---|---|---|
| Локальный | Разработка и отладка | `php -d display_errors=1 test_v3_live.php` |
| Сервер | Подтверждение на проде | То же, по SSH |

## Первичная настройка — выполнено

- [x] Пакет подключён через VCS-репозиторий форка, ветка `v3`.
- [x] Легаси-пакет `andrey-tech/` удалён, `composer.lock` перегенерирован.
- [x] `settings.php` загружает вебхук; добавлена константа `USE_API_V3`.
- [x] Локальный тест `test_v3_live.php` (легаси vs v3) — СОВПАДАЮТ.
- [x] Серверный тест — СОВПАДАЮТ.

## Цикл разработки (шпаргалка)

Правка выполняется в клоне форка, тестируется в боевом проекте.

```powershell
# 1. Клон форка
cd "<КЛОН ФОРКА>"

# 2. Синтаксис (путь с вложенностью src\App\Bitrix24\!)
php -l src\App\Bitrix24\Bitrix24API.php

# 3. Коммит и пуш
git add src/App/Bitrix24/Bitrix24API.php
git commit -m "..."
git push origin v3
git status

# 4. Обновление пакета в боевом проекте
cd "<БОЕВОЙ ПРОЕКТ>\wrapperB24"
composer update alexandrezaytsev/bitrix24-api-v3-php

# 5. Локальный тест
php -d display_errors=1 -d error_reporting=E_ALL test_v3_live.php

# 6. FTP-заливка на сервер:
#    composer.json и composer.lock
#    vendor/composer/ целиком
#    vendor/alexandrezaytsev/bitrix24-api-v3-php/ с заменой
```

## Правила и особенности

- **REST 3.0**: суффикс `.json` в URL **не используется** —
  `/rest/api/{user}/{code}/{method}` (принцип п. 5).
- **`settings.php`** лежит в `b24/bitrix24/`, тест — на уровень ниже.
- После `composer update` сверять хеш пакета в `composer.lock`
  с последним коммитом форка.
- Если `composer update` ничего не подхватил («Nothing to modify») —
  `composer clear-cache` и повторить.
- `display_errors` в php.ini не включён — флаги `-d display_errors=1`
  в командах обязательны.
- **Серверный тест**: копия `test_v3_live.php` + `settings.php` в ту же
  структуру; запуск по SSH с теми же флагами. Если запускали через
  браузер — сразу удалить с сервера.
- `.gitignore`: `vendor/` и `composer.lock` не трекаем.
- Предупреждение `LF will be replaced by CRLF` — норма для Windows,
  на работу не влияет.
- **Правки конвертера и конфига — сверять парами**: при правках
  `convertRecordV3ToLegacy()` проверять, что ветки 1–8 на месте и порядок
  сохранён (инцидент 2026-12-25: ветка 6 rename выпала при правке, вторая
  копия 6b осталась — симптом: missing/extra парами при расхождениях 0,
  «зелёный» прогон обманчив, т. к. поля не сравниваются).
- **Диагностика конфига без сети**: чистый `toLegacy()` на фиктивном ответе
  (ReflectionClass — путь загруженного файла класса; `php -r` в PowerShell
  искажает кавычки — использовать файл-скрипт, не однострочник).
- **Правки UTF-8-файлов в PowerShell 5.1 — только через
  `[IO.File]::ReadAllText/WriteAllText` с явной кодировкой**
  (`UTF8Encoding($false)` — запись без BOM): `Get-Content`/`Set-Content`
  молча читают ANSI и портят кириллицу (инцидент 2026-12-28:
  V3-MIGRATION.md ушёл в кракозябры после замены маркеров через
  `Get-Content | Set-Content`; восстановлен из внешней копии).
- **Пакет на время спринта подключён path-репозиторием** — `composer update`
  забирает правки из локального клона мгновенно, без пушей и лимитов
  GitHub API; перед выкаткой на прод path-запись убрать и вернуть
  vcs-GitHub (детали: V3-MIGRATION.md, «Работа с пакетом»).
- Тестовые скрипты (`test_v3_*.php`) лежат в `<БОЕВОЙ ПРОЕКТ>/wrapperB24`,
  в репозиторий форка не входят.


## История итераций

| Коммит | Суть | Результат |
|---|---|---|
| `57c8ada` | `requestV3()` + `buildV3Url()` | Локальный тест OK |
| `27e253e` | Правки после таблицы сравнения | Локальный тест OK |
| `e332307` | `test_v3_live.php` + сводка | Локально и сервер: СОВПАДАЮТ |
| `d710928` | WORKFLOW.md, V3-MIGRATION.md | Документация в репозитории |
| `e3ab794` | `.gitignore` | Рабочее дерево чистое |
| `cc07eaa` | V3-PLAN.md | Тег отката `v3-core-start` |
| `34ea3c7` | Шлюз `useV3` + `$v3Methods` | Прогон A/B подтверждён |
| `6f723cf` | Ветка money в конвертере ответа + пакет-мост | Batch и money подтверждены прогонами |
| `32dfd5c` | `toV3Key()`: UPPER_SNAKE без `_` → нижний регистр | cmd-строки с легаси-ключами прошли |
| `24fcd89` | Подстановка маркеров, алиасы `as` | Подстановка в batch подтверждена |
| `65642d4` | `toV3Key()`: UPPER_SNAKE с `_` → camelCase | COMPANY_ID/STAGE_ID прошли валидатор |
| `2553ffd` | `convertFieldsV3()`: float-конверсия записи | Запись через шлюз подтверждена |
| `70a8e21` | Очистка полей: money → `null`, `''` → `0.0` | Очистка через шлюз совпадает с легаси |
| `f81a96a` | Нормализация order в toLegacyParams, crm.deal.list в v3Methods | order, -1 и fetchList через шлюз: порядок совпал с легаси |
| `1e18158` | int-нормализация id-подобных значений фильтра | полный обход: 123 стр./6131 эл., последовательности идентичны |
| `f6e3399` | Этап 2: сущность-конфиг crm.contact (карты, мультиполя, объекты), фикс elseif select | сравнение вскрыло 5 расхождений — 4 системных паттерна |
| `9a98c01` (+ слот-коммит) | Фиксы: CREATED_BY_ID, слоты пустот, формат lastCommunication; crm.contact в v3Methods | сравнение: 0 расхождений, list топ-10 OK |
| `df9fa3f` | Слот-коммит этапа 2: UF_CRM_63A41C6FCB31D в пустотный слот, GET/LIST через шлюз | шлюз contact: GET 9 полей OK, LIST топ-5 OK (50/50) |
| `5bb3856` | Факты 29–33 в V3-MIGRATION.md, сравнение CONTACT | контакт: 0 расхождений, missing 10 контрактных; шаг 2 закрыт |
| `211c76f` | Этап 3: сущность-конфиг crm.company (карты, мультиполя, refObject, numberToMoney, OPENED bool) | сравнение вскрыло: 12 «недоступных» полей из-за пропущенной карты, 4 расхождения (2 новых класса) |
| `4522a3c` | Карта легаси→v3 для company, слоты refObject/numberToMoney, OPENED bool | конфиг компании дополнен |
| `030258a` | Фикс refObject (isset → in_array), rename ById для company | REVENUE/OPENED починились, list с UTM_SOURCE прошёл; rename-ветки не сработали (missing/extra парами) |
| `1e31148` | Попытка «восстановления» ветки crm.company в v3FieldRename | файл был корректен: 2 deletions, прогон без изменений — указало на конвертер |
| `ab7f94a` | Восстановлена ветка rename (6) в конвертере, удалён дубликат 6b (isset-вариант) | company: 0 расхождений, missing 23 контрактных; contact: 0 расхождений — честный ноль |
| `0ba2397` | crm.company.get/list в v3Methods, дефолтный select компании | шлюз company: GET 12 полей OK, LIST топ-5 OK (50/50); шаг 3 закрыт |
| `93fce23` | WORKFLOW.md — история итераций этапов 2–3, уроки инцидента rename | документация синхронизирована |
| `6f0f16f` | Пересборка дефолтного select из field.list (v3FullSelect) | первая попытка: 400 на trackingTrace (271-е поле перечня) |
| `b28c82e` | Адаптивная зачистка select в v3FullSelect (v3 валидирует поля по одному) | полная зачистка прошла; deal: 78 расхождений (нет конфига) |
| `dbc31f3` | Сущность-конфиг crm.deal (rename, мультиполя, юзеры, bool, money) | deal: 78 -> 3 расхождений |
| `92a4c67` | Нормализация IS_NEW (пустота -> N), date-only -> ISO (BEGINDATE/CLOSEDATE) | get без select: 0 расхождений на deal/contact/company; кандидат №1 закрыт |
| `2be2bca` | Слот: IS_NEW добавлен в $v3BoolLegacy['crm.deal'] | пустота IS_NEW заработала (N); сообщение продублировано ошибочно |
| `1f379cb` | Кандидат №2: фильтрация явного select (.list) по перечню field.list, слот $v3SelectDropped; .get — игнор select и полный перечень (легаси-паритет); guard: методам записи select не назначается. Тест test_v3_selectfilter.php: 3 секции OK |
| `a88086a` → `f5d1b21` | Этап 4: сущность-конфиг crm.lead (rename, bool, money, мультиполя, userRef, развёртка address, exclude), реестр crm.lead.get/list. Сравнение: 0 расхождений, missing 3 контрактных (DATE_CLOSED, ADDRESS_COUNTRY_CODE, ADDRESS_LOC_ADDR_ID), list 50/50 |
| `f61d492` | V3-MIGRATION.md: факт 49 — строковые UF принимают '' и null в v3 без 400, семантика совпадает с легаси (вопрос 3 решён для строковых UF) | док синхронизирован (v3.2.1) |
| `b81ce1a` | Факты 50–51 (код + док): запись и очистка привязки контактов — convertFieldsV3() принимает сущность; CONTACT_ID → contactsId [int] на сделке (contactId v3-readonly), contactId int на прочих; строки из цифр → int на скаляре и в элементах массива; пустота CONTACT_ID (''/null) → contactsId: [] (null отвергается 400, как у money) | пробники test_v3_write_id_probe2 / test_v3_clear_contact_probe зелёные; факт 50 подтверждён в бою, вопрос 9 закрыт (факт 51); этап записи через шлюз закрыт; док — v3.2.2 |

## Откат

- Код: `git reset --hard v3-core-start` (при необходимости с `--force`-пушем).
- Данные: `composer update` вернёт состояние по нужному коммиту.
- Старый пакет `andrey-tech/` удалён — откат теперь касается только
  `alexandrezaytsev/`.

## Прочее

- `composer self-update` — держать composer свежим.
- Метод `rest.documentation.openapi` — справочник методов REST 3.0.
