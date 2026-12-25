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

## Откат

- Код: `git reset --hard v3-core-start` (при необходимости с `--force` пуше).
- Данные: `composer update` вернёт состояние по нужному коммиту.
- Старый пакет `andrey-tech/` удалён — откат теперь касается только
  `alexandrezaytsev/`.

## Прочее

- `composer self-update` — держать composer свежим.
- Метод `rest.documentation.openapi` — справочник методов REST 3.0.
