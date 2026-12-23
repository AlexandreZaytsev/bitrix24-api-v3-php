# WORKFLOW: форк bitrix24-api-v3-php → боевой проект → FTP-сервер

> Обновлено 23.12.2026 после закрытия первой итерации v3 (локальный контур доказан:
> test_v3_live.php — легаси OK, v3 OK, СОВПАДАЮТ). Особенности REST 3.0 — в файле
> `V3-MIGRATION.md`, который лежит рядом с этим файлом.

## Четыре места, четыре роли

| Место | Путь / адрес | Роль |
|---|---|---|
| GitHub (форк) | github.com/AlexandreZaytsev/bitrix24-api-v3-php | Хранилище исходников библиотеки, ветка `v3` — разработка |
| Клон форка | `D:\RicWork\Project Bitrix24\bitrix24-api-v3-php` | Редактирование библиотеки, коммиты, пуш |
| Боевой проект (локальный) | `D:\RicWork\Project Bitrix24\b24-local` | Рабочая копия сайта: здесь идёт composer и правки кода |
| Сервер (FTP) | `/b24/bitrix24/wrapperB24/` и выше | Прод. Только заливка проверенного |

## Ключевые принципы

1. Сервер получает только проверенное локально. Никаких правок напрямую на FTP.
2. Старые методы библиотеки (`request()`, трейты, getList, fetchList) не редактируются никогда. Новая функциональность только добавляется рядом (`buildV3Url()`, `requestV3()`).
3. Перед каждой FTP-заливкой — свежая датированная копия `wrapperB24` на сервере (существующая привычка).
4. Кэш `C:\Users\zaytsev\AppData\Local\Composer\files` больше не источник правды. Не копировать из него ничего: composer сам раскладывает пакеты в `vendor/` боевого проекта.
5. Суффикс `.json` в REST 3.0 НЕ используется: метод в URL передаётся голым именем, суффикс строит только `buildV3Url()`. Подробнее — `V3-MIGRATION.md`.

## Первичная настройка (однократно — ВЫПОЛНЕНО)

1. Создать `D:\RicWork\Project Bitrix24\b24-local` — полной копией с FTP (структура: `/b24/bitrix24/wrapperB24/...`). ✅
2. В `b24/bitrix24/wrapperB24/composer.json`: удалён `andrey-tech/bitrix24-api-php`, добавлен репозиторий форка и `alexandrezaytsev/bitrix24-api-v3-php: dev-v3`. ✅
3. `composer update` в папке wrapperB24. ✅
4. Проверено: `vendor/alexandrezaytsev/bitrix24-api-v3-php` появился, старый пакет исчез, неймспейс `App\Bitrix24\` один. ✅
5. PHP 8.2 установлен локально; в тестах ошибки показывать флагами: `php -d display_errors=1 -d error_reporting=E_ALL` (display_errors в php.ini пока не включён). ✅

## Цикл разработки (повторять на каждую итерацию)

1. **Правка библиотеки** в клоне форка (VS Code, ветка `v3`).
2. **Синтаксис**: `php -l src/App/Bitrix24/Bitrix24API.php` в корне клона.
3. **Коммит и пуш**: `git add src/App/Bitrix24/Bitrix24API.php`, `git commit -m "..."`, `git push origin v3`. Контроль — новый хеш в выводе push.
4. **Обновление пакета** в боевом проекте: `cd D:\RicWork\Project Bitrix24\b24-local\b24\bitrix24\wrapperB24`, затем `composer update alexandrezaytsev/bitrix24-api-v3-php`.
   - Контроль: в блоке «Lock file operations» — свежий хеш коммита (история: `57c8ada` → `27e253e` → `e332307` → ...).
   - Если «Nothing to modify in lock file», хотя push был: `composer clear-cache` и повторить update. Кеш VCS иногда держит старые ref'ы ветки.
5. **Локальный тест (смоук)**: `php -d display_errors=1 -d error_reporting=E_ALL test_v3_live.php` из папки `wrapperB24`. Тест: легаси-запрос vs v3-запрос по одной сделке, таблица сравнения полей, итог «СОВПАДАЮТ» / «ЕСТЬ РАЗЛИЧИЯ».
   - `settings.php` лежит в `b24/bitrix24/` (на уровень выше теста); в тесте — `require_once dirname(__DIR__, 1) . '/settings.php';`.
   - ID сделки для теста — реальная существующая (сейчас 13568).
6. **FTP-заливка минимальным набором** (см. ниже).
7. **Проверка на сервере** штатными обработчиками + копией теста.

## FTP-заливка (минимальный набор)

Копировать по FTP из локального боевого проекта на сервер:

- `composer.json`, `composer.lock`;
- `vendor/composer/` — ОБЯЗАТЕЛЬНО (автозагрузчик, без него сервер даст class not found);
- `vendor/alexandrezaytsev/` — папка пакета целиком;
- правленные файлы самого проекта (обработчики, шаблоны и т. п.).

Не копировать: `vendor` целиком, локальные логи, `test_v3_live.php`, `test_v3.php`.

Проверка на сервере: копия `test_v3_live.php` кладётся рядом с боевыми обработчиками (settings.php — на уровень выше, как локально). Запуск по SSH:
`php -d display_errors=1 -d error_reporting=E_ALL test_v3_live.php`.
Если SSH нет — временный запуск через браузер, и сразу удалить тест с сервера (печатает дампы). В вебхуке из settings.php на сервере ничего не меняется — тот же код вебхука.

## Откат (если что-то пошло не так)

1. До заливки: переименовать на сервере `vendor/alexandrezaytsev/` в `alexandrezaytsev.bak` вместо удаления (старый `andrey-tech/` уже удалён после переключения).
2. Откат = переименовать обратно + восстановить старый `composer.json`/`composer.lock` и `vendor/composer/` из датированной копии.
3. После стабилизации `.bak`-папку удалить.

## Теги форка (после стабилизации этапов)

```powershell
git tag v3.0.0-alpha.1
git push origin v3.0.0-alpha.1
```

В composer.json боевого проекта тогда можно указать тег вместо ветки: `"alexandrezaytsev/bitrix24-api-v3-php": "v3.0.0-alpha.1"`.

## Прочее

- Composer устарел (предупреждение от packagist): после стабильной итерации выполнить `composer self-update` — обновит сам composer, не пакеты.
- Список всех v3-методов портала: вызвать `rest.documentation.openapi` через `requestV3` — вернёт OpenAPI-документ. Пригодится при переносе обработчиков.

## Шпаргалка итерации

```powershell
# 1. Клон форка
cd "D:\RicWork\Project Bitrix24\bitrix24-api-v3-php"
git status                # убедиться: On branch v3
# ... правки кода ...
php -l src/App/Bitrix24/Bitrix24API.php
git add src/App/Bitrix24/Bitrix24API.php
git commit -m "..."
git push origin v3

# 2. Боевой проект
cd "D:\RicWork\Project Bitrix24\b24-local\b24\bitrix24\wrapperB24"
composer update alexandrezaytsev/bitrix24-api-v3-php
#   если "Nothing to modify": composer clear-cache, затем повторить update

# 3. Локальный тест
php -d display_errors=1 -d error_reporting=E_ALL test_v3_live.php

# 4. FTP: composer.json, composer.lock, vendor/composer/, vendor/alexandrezaytsev/
# 5. Проверка на сервере штатными обработчиками + копией теста
```

## История итераций v3

| Дата | Хеш | Что сделано | Результат |
|---|---|---|---|
| 23.12 | `57c8ada` | Скелет `buildV3Url()` + `requestV3()`, троттлинг, парсинг ошибок v3 | Пайплайн собран |
| 23.12 | `27e253e` | Убран двойной суффикс `.json` (вызов buildV3Url без суффикса) | URL собрался верно, 404 на `crm.deal.get.json` |
| 23.12 | `e332307` | `buildV3Url`: суффикс `.json` не используется в REST 3.0 + Accept header | Локальный тест: СОВПАДАЮТ, 9 полей OK |
