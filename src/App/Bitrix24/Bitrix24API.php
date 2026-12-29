<?php

/**
 * Класс Bitrix24API. Выполняет запросы к REST API системы Битрикс24 с использованием механизма входящих вебхуков.
 *
 * @author    andrey-tech
 * @copyright 2019-2024 andrey-tech
 * @see       https://github.com/andrey-tech/bitrix24-api-php
 * @license   MIT
 *
 * @version 1.6.1
 *
 * v1.0.0 (13.10.2019) Начальный релиз
 * v1.1.0 (31.10.2019) Добавлен метод getLastResponse()
 * v1.2.0 (04.11.2019) Добавлено свойство $debugLevel
 * v1.2.1 (07.11.2019) Имя файла лога перенесено в свойство $debugFileName
 * v1.2.2 (09.11.2019) В метод to JSON добавлен параметр prettyPrint; добавлено свойство $enableDebugLog
 * v1.2.3 (11.11.2019) Удалено свойство $enableDebugLog
 * v1.2.4 (17.11.2019) Изменен формат логирования запросов и ответов
 * v1.2.5 (25.11.2019) Теперь свойства debugLogger и http публичные
 * v1.2.6 (03.12.2019) Теперь метод request() публичный
 * v1.3.0 (09.06.2020) Изменен метод логирования запросов и ответов, добавлен метод fetchList()
 * v1.3.1 (15.06.2020) Исправлено логирование ответа
 * v1.3.2 (23.01.2021) Исправлены сообщения об ошибках
 * v1.4.0 (03.02.2021) Добавлены свойства класса, задающие имена полей связанных сущностей
 * v1.5.0 (06.02.2021) Изменения для классов: HTTP 3.0 и DebugLogger 2.0; добавлен метод setLogger()
 * v1.6.0 (20.02.2021) Добавлены трейты Lead, ProductRow
 * v1.6.1 (07.04.2024) Добавлен HTTP-заголовок "Connection: close"
 *
 * v3.0.0 (24.12.2026) Поддержка REST 3.0: requestV3(), buildV3Url(), генераторы getListV3/fetchListV3,
 *                     конвертер toLegacy, шлюз в request() по флагу self::$useV3
 *
 * v3.1.0 (25.12.2026) Этап 2: сущность-конфиг (crm.contact): карта нерегулярных
 *                     имён, мультиполя, объекты-пользователи/utm/lastCommunication,
 *                     нормализация bool/пустот UF; int-нормализация id-фильтров. 
 * v3.1.1 (28.12.2026) Запись через шлюз: BEGINDATE -> beginTime (date-only),
 *                     bool Y/N -> true/false, энум '' -> null (SOURCE_ID);
 *                     факты 52-56.
*/

declare(strict_types=1);

namespace App\Bitrix24;

use App\HTTP\HTTP;
use Generator;

class Bitrix24API
{
    use Company;
    use Contact;
    use Deal;
    use Product;
    use Catalog;
    use ProductSection;
    use User;
    use Disk;
    use Activity;
    use Task;
    use Lead;
    use ProductRow;

    /**
     * Имя поля для массива связанных сущностей типа контакт
     * @var string
     */
    public static $WITH_CONTACTS = 'CONTACTS';

    /**
     * Имя поля для массива связанных сущностей типа компания
     * @var string
     */
    public static $WITH_COMPANIES = 'COMPANIES';

    /**
     * Имя поля для массива связанных сущностей типа товар
     * @var string
     */
    public static $WITH_PRODUCTS = 'PRODUCTS';

    /**
     * Объект класса, выполняющего логирование
     *
     * @param \App\DebugLogger\DebugLoggerInterface
     */
    public $logger;

    /**
     * Количество команд в одном пакете запросов (batch)
     *
     * @var integer
     */
    public $batchSize = 50;

    /**
     * Объект класса \App\HTTP\HTTP
     * @param HTTP
     */
    public $http;

    /**
     * URL входящего вебхука
     *
     * @var string
     */
    protected $webhookUrl;

    /**
     * Последний ответ от API Битрикс24
     *
     * @var array
     */
    protected $lastResponse;

    /**
     * Общий переключатель режима REST 3.0: true — подтверждённые методы
     * идут через requestV3(), остальные — через легаси request()
     *
     * @var bool
     */
    public static $useV3 = false;

    /**
     * Методы, подтверждённые в REST 3.0 живым тестом (см. V3-MIGRATION.md).
     * ВНИМАНИЕ: метод добавляется сюда ТОЛЬКО после конвертера параметров,
     * иначе шлюз отправит в v3 легаси-параметры, которые API не поймёт.
     *
     * @var array
     */
    protected static $v3Methods = [
      'crm.deal.get',
      'crm.deal.update',
      'crm.deal.add',
      'crm.deal.list',
      'crm.contact.add',
      'crm.contact.get',
      'crm.contact.list',
      'crm.contact.update',
      'crm.company.get',
      'crm.company.list',
      'crm.company.update',
      'crm.company.add',
      'crm.company.delete',
      'crm.lead.add',
      'crm.lead.get',
      'crm.lead.list',
      'crm.lead.update',
    ];

    /**
     * Дефолтный select для методов, вызываемых через шлюз без select.
     * В v3 отсутствие select означает "только id" — легаси-обработчики
     * этого не ожидают, поэтому шлюз подставляет явный список.
     *
     * ВАЖНО: v3 строго валидирует поля (select ['*'] даёт HTTP 400),
     * поэтому сюда включены только поля, подтверждённые живым тестом.
     * Полный перечень полей в v3 доступен через crm.deal.field.list (280 имён,
     * разведка 2026-12-25) — пересборка дефолтного select из перечня отдельно.
     *
     * @var array
     */
    protected static $v3DefaultSelect = [
        'crm.deal.get' => [
            'id', 'title', 'opportunity', 'currencyId',
            'stageId', 'categoryId', 'contactId', 'companyId',
        ],
        'crm.deal.list' => [
            'id', 'title', 'opportunity', 'currencyId',
            'stageId', 'categoryId', 'contactId', 'companyId',
        ],
        'crm.company.get' => [
            'id', 'title', 'companyId', 'contactId', 'industryId',
        ],
        'crm.company.list' => [
            'id', 'title', 'companyId', 'contactId', 'industryId',
        ],
    ];

    /**
     * Слот расширения дефолтного select: UF-поля конкретного портала.
     * Заполняется в боевом проекте, например:
     *   Bitrix24API::$
     * ['crm.deal.get'] = ['UF_CRM_1668666965'];
     * Значения добавляются к $v3DefaultSelect в toLegacyParams().
     *
     * @var array
     */
    public static $v3SelectExtra = [];

    /** Кэш перечней полей v3 по сущностям (в пределах процесса). */
    protected static array $v3FieldCache = [];

    /**
     * Поля из перечня v3, которые get/list-DTO отвергает (заполняется
     * по прогонам сравнения). Вычитаются из пересобранного select.
     * @var array
     */
    public static array $v3SelectExclude = [
        'crm.contact' => ['UF_CRM_1670322710'],
        'crm.lead'    => ['trackingTrace', 'closed', 'taxValue'], // get-DTO отвергает (проба 2026-12-28)
    ];    

    /** Поля явного select, вычтенные фильтром по перечню (кандидат №2):
     *  сущность => список v3-имён (накапливается за процесс). */
    public static array $v3SelectDropped = [];


    /**
     * Слот money-полей конкретного портала (UF_CRM_...), которые v3
     * принимает только структурой MoneyDto. Заполняется в боевом проекте:
     *   Bitrix24API::$v3MoneyWriteFields = ['UF_CRM_1669274926', ...];
     * Пустая строка или null для этих полей конвертируются в null (очистка).
     *
     * @var array
     */
    public static $v3MoneyWriteFields = [];

    // ===== V3: сущность-конфиг (этап 2) =====

    /** Нерегулярные переименования v3 -> легаси. Регулярные — в toLegacyKey(). */
    public static array $v3FieldRename = [
        'crm.contact' => [
            'birthdayTime' => 'BIRTHDATE',
            'createdTime'  => 'DATE_CREATE',
            'updatedTime'  => 'DATE_MODIFY',
            'createdById'  => 'CREATED_BY_ID',
            'updatedById'  => 'MODIFY_BY_ID',
            'sourceId'     => 'SOURCE_ID',
            'hasIm'        => 'HAS_IMOL',
        ],
        'crm.company' => [
            'createdTime' => 'DATE_CREATE',
            'updatedTime' => 'DATE_MODIFY',
            'createdById' => 'CREATED_BY_ID',
            'updatedById' => 'MODIFY_BY_ID',
            'hasIm'       => 'HAS_IMOL',
            'typeId' => 'COMPANY_TYPE',   // факт 74: чтение typeId -> COMPANY_TYPE
        ],
        'crm.deal' => [
            'createdTime' => 'DATE_CREATE',
            'updatedTime' => 'DATE_MODIFY',
            'createdById' => 'CREATED_BY_ID',
            'updatedById' => 'MODIFY_BY_ID',
            'beginTime'   => 'BEGINDATE',
            'closeTime'   => 'CLOSEDATE',
            'myCompanyId' => 'MYCOMPANY_ID',
        ],
         'crm.lead' => [
            'birthdayTime' => 'BIRTHDATE',
            'stageId'      => 'STATUS_ID',      // лид: единые имена stage, statusId в v3 нет
            'stageSemanticId' => 'STATUS_SEMANTIC_ID', // легаси-имя STATUS_*, не STAGE_*
            'createdTime'  => 'DATE_CREATE',
            'updatedTime'  => 'DATE_MODIFY',
            'createdById'  => 'CREATED_BY_ID',  // is_int -> строка (ветка 6)
            'updatedById'  => 'MODIFY_BY_ID',
            'movedById'    => 'MOVED_BY_ID',
            'assignedById' => 'ASSIGNED_BY_ID',
            'isManualOpportunity' => 'IS_MANUAL_OPPORTUNITY',
            'isReturnCustomer'    => 'IS_RETURN_CUSTOMER',
            'contactsId'               => 'CONTACT_IDS',          // не CONTACTS_ID — обычный toUpper мимо
            'relatedSmartProcess187Id' => 'PARENT_ID_187',        // смарт-связь у лида жива
            'hasIm'       => 'HAS_IMOL',       // v3 hasIm, легаси HAS_IMOL
            'honorific'   => 'HONORIFIC',      // не honorificId (двойник, уходит в HONORIFIC_ID extra)
        ],
    ];

    /** Мультиполя: v3-имя => [легаси-имя, TYPE_ID]. */
    public static array $v3Multipoly = [
        'crm.contact' => [
            'phone' => ['PHONE', 'PHONE'],
            'email' => ['EMAIL', 'EMAIL'],
            'web'   => ['WEB',   'WEB'],
            'im'    => ['IM',    'IM'],
        ],
        'crm.company' => [
            'phone' => ['PHONE', 'PHONE'],
            'email' => ['EMAIL', 'EMAIL'],
            'web'   => ['WEB',   'WEB'],
            'im'    => ['IM',    'IM'],
        ],
        'crm.deal' => [
            'phone' => ['PHONE', 'PHONE'],
            'email' => ['EMAIL', 'EMAIL'],
            'web'   => ['WEB',   'WEB'],
            'im'    => ['IM',    'IM'],
        ],
        'crm.lead' => [
            'phone' => ['PHONE', 'PHONE'],
            'email' => ['EMAIL', 'EMAIL'],
            'web'   => ['WEB',   'WEB'],
            'im'    => ['IM',    'IM'],
        ],
    ];

    /** Объекты-пользователи: v3-имя => легаси-имя (легаси-значение — строка id или null). */
    public static array $v3UserRef = [
        'crm.contact' => [
//            'createdBy'      => 'CREATED_BY',
            'createdBy'      => 'CREATED_BY_ID',
            'updatedBy'      => 'MODIFY_BY_ID',
            'lastActivityBy' => 'LAST_ACTIVITY_BY',
        ],
        'crm.company' => [
            'createdBy'      => 'CREATED_BY_ID',
            'updatedBy'      => 'MODIFY_BY_ID',
            'lastActivityBy' => 'LAST_ACTIVITY_BY',
        ],
        'crm.deal' => [
            'createdBy'      => 'CREATED_BY_ID',
            'updatedBy'      => 'MODIFY_BY_ID',
            'lastActivityBy' => 'LAST_ACTIVITY_BY',
        ], 
         'crm.lead' => [
            'createdBy'      => 'CREATED_BY_ID',
            'updatedBy'      => 'MODIFY_BY_ID',
            'assignedBy'     => 'ASSIGNED_BY_ID',
            'movedBy'        => 'MOVED_BY_ID',
            'lastActivityBy' => 'LAST_ACTIVITY_BY',
        ],       
    ];

    /** Стандартные bool-поля легаси Y/N (v3 отдаёт true/false). */
    public static array $v3BoolLegacy = [
        'crm.contact' => ['EXPORT', 'HAS_PHONE', 'HAS_EMAIL', 'OPENED', 'HAS_IMOL'],
        'crm.company' => ['EXPORT', 'HAS_PHONE', 'HAS_EMAIL', 'HAS_IMOL', 'OPENED'],
        'crm.deal' => ['OPENED', 'CLOSED', 'IS_MANUAL_OPPORTUNITY', 'IS_NEW', 'IS_REPEATED_APPROACH', 'IS_RETURN_CUSTOMER'],
        'crm.lead' => ['OPENED', 'IS_MANUAL_OPPORTUNITY', 'IS_RETURN_CUSTOMER', 'HAS_PHONE', 'HAS_EMAIL', 'HAS_IMOL'],
    ];

/** Списковые UF, где легаси-пустота = false (v3 отдаёт []); заполняется по порталу. */
    public static array $v3UfListToFalse = [
//        'crm.contact' => ['UF_CRM_1667061803'],
        'crm.contact' => ['UF_CRM_1667061803', 'UF_CRM_63A41C6FCB31D'],
//        'crm.company' => ['UF_CRM_1667137027'],
        'crm.company' => ['UF_CRM_1667137027', 'UF_CRM_63A41C701E76C'], // легаси false, v3 []
        'crm.lead' => ['UF_CRM_1670314278856'], // легаси false, v3 []
    ];

/** Справочные поля: v3-объект {id,name,sort} -> легаси-код (строка). */
    public static array $v3RefObject = [
        'crm.company' => ['industry', 'employees'],
    ];

    /** Числовые поля, легаси-формат которых "0.00" (v3 отдаёт число). */
    public static array $v3NumberToMoney = [
        'crm.company' => ['REVENUE'],
        'crm.deal' => ['OPPORTUNITY', 'TAX_VALUE'],
        'crm.lead' => ['OPPORTUNITY'], // taxValue get-DTO отвергает — в чтение не попадает
    ];

/** v3 date-only ("YYYY-MM-DD") -> легаси ISO-момент ("YYYY-MM-DDT00:00:00+00:00",
     *  тот же момент, что у легаси: полночь UTC в смещении портала). */
    public static array $v3DateOnlyToIso = [
        'crm.deal' => ['BEGINDATE', 'CLOSEDATE'],
    ];    

 /** Запись: нерегулярные имена легаси -> v3 (поля, ломающиеся в toV3Key).
     *  BEGINDATE -> beginTime подтверждено пробником test_v3_begintime_probe
     *  (2026-12-28, D1). CLOSEDATE -> closeTime — по аналогии чтения,
     *  перед боем промерить отдельным пробником. */
    public static array $v3WriteFieldRename = [
        'crm.deal' => ['BEGINDATE' => 'beginTime', 'CLOSEDATE' => 'closeTime'],
        'crm.lead' => ['STATUS_ID' => 'stageId'],   // обратный ход факта 47 (чтение stageId -> STATUS_ID)
        'crm.company' => ['COMPANY_TYPE' => 'typeId'],   // факт 74: легаси COMPANY_TYPE <-> v3 typeId
    ];

    /** Запись: энум-поля, где легаси-очистка '' -> v3 null (проба F2:
     *  SOURCE_ID = null принята и очистила поле; '' отвергается валидатором
     *  энума с 400). Пополняется по мере прогонов. */
    public static array $v3EnumNullOnEmpty = [
        'crm.deal' => ['SOURCE_ID'],
    ];    

    /** Нерегулярные пустоты: v3 null -> легаси '' (легаси отдаёт пустую строку). */
    public static array $v3NullToEmpty = [
        'crm.contact' => ['BIRTHDATE'],
        'crm.lead' => ['BIRTHDATE'],   // null -> ''; текстовые UF покрывает общая ветка UF_ null -> ''
    ];

    /** Нерегулярные пустоты: v3 '' -> легаси null (легаси отдаёт null). */
    public static array $v3EmptyToNull = [
        'crm.contact' => ['SOURCE_DESCRIPTION'],
    ];

    /** Развёртка объекта utm (сущностно-независимо). */
    public static array $v3UtmMap = [
        'source'   => 'UTM_SOURCE',
        'medium'   => 'UTM_MEDIUM',
        'campaign' => 'UTM_CAMPAIGN',
        'content'  => 'UTM_CONTENT',
        'term'     => 'UTM_TERM',
    ];

    /** Развёртка адреса (этап 4): v3-поле (объект) => [подключ => легаси-поле].
     *  ADDRESS_COUNTRY_CODE / ADDRESS_LOC_ADDR_ID в v3-объекте нет — контрактные потери. */
    public static array $v3AddressFlat = [
        'crm.lead' => [
            'address' => [
                'address1'   => 'ADDRESS',
                'address2'   => 'ADDRESS_2',
                'city'       => 'ADDRESS_CITY',
                'postalCode' => 'ADDRESS_POSTAL_CODE',
                'region'     => 'ADDRESS_REGION',
                'province'   => 'ADDRESS_PROVINCE',
                'country'    => 'ADDRESS_COUNTRY',
            ],
        ],
    ];

    /** Карта легаси -> v3 для select/filter/order (зеркало переименований + объекты). */
    public static array $v3FieldMapLegacy = [
        'crm.contact' => [
            'BIRTHDATE'             => 'birthdayTime',
            'DATE_CREATE'           => 'createdTime',
            'DATE_MODIFY'           => 'updatedTime',
            'CREATED_BY'            => 'createdById',
            'MODIFY_BY_ID'          => 'updatedById',
            'SOURCE_ID'             => 'sourceId',
            'HAS_IMOL'              => 'hasIm',
            'LAST_COMMUNICATION_TIME' => 'lastCommunication',
            'UTM_SOURCE'            => 'utm',
            'UTM_MEDIUM'            => 'utm',
            'UTM_CAMPAIGN'          => 'utm',
            'UTM_CONTENT'           => 'utm',
            'UTM_TERM'              => 'utm',
        ],
        'crm.company' => [
            'DATE_CREATE'             => 'createdTime',
            'DATE_MODIFY'             => 'updatedTime',
            'MODIFY_BY_ID'            => 'updatedById',
            'HAS_IMOL'                => 'hasIm',
            'UTM_SOURCE'              => 'utm',
            'UTM_MEDIUM'              => 'utm',
            'UTM_CAMPAIGN'            => 'utm',
            'UTM_CONTENT'             => 'utm',
            'UTM_TERM'                => 'utm',
            'LAST_COMMUNICATION_TIME' => 'lastCommunication',
        ],
        'crm.deal' => [
            'BEGINDATE' => 'beginTime',  // факты 1, 52: имя в v3 — beginTime
            'CLOSEDATE' => 'closeTime',  // предположение — промерить
        ],
        'crm.lead' => [
            'BIRTHDATE'      => 'birthdayTime',
            'STATUS_ID'      => 'stageId',
            'STATUS_SEMANTIC_ID' => 'stageSemanticId',
            'CREATED_BY'     => 'createdById',
            'MODIFY_BY_ID'   => 'updatedById',
            'MOVED_BY_ID'    => 'movedById',
            'CONTACT_IDS'    => 'contactsId',
            'PARENT_ID_187'  => 'relatedSmartProcess187Id', // toV3Key дал бы parentId187 — не тот ключ
            'IS_MANUAL_OPPORTUNITY' => 'isManualOpportunity',
            'IS_RETURN_CUSTOMER'    => 'isReturnCustomer',
            'HAS_IMOL'       => 'hasIm',
            'LAST_COMMUNICATION_TIME' => 'lastCommunication',
            'UTM_SOURCE'     => 'utm',
            'UTM_MEDIUM'     => 'utm',
            'UTM_CAMPAIGN'   => 'utm',
            'UTM_CONTENT'    => 'utm',
            'UTM_TERM'       => 'utm',
        ],
    ];

        /**
     * Проверяет, подтверждён ли метод в REST 3.0
     *
     * @param  string $function Имя метода
     * @return bool
     */
    protected function hasV3(string $function): bool
    {
        return in_array($function, self::$v3Methods, true);
    }
    
    /**
     * Полный select для сущности из crm.*.field.list (v3) —
     * эмуляция легаси-семантики «без select = все поля».
     * Перечень кэшируется; из него вычитаются поля $v3SelectExclude.
     * @return string[]|null null — перечень недоступен (фолбэк на дефолт)
     */
    /*
    protected function v3FullSelect(string $function): ?array
    {
        $entity = self::v3EntityOf($function);
        if (!isset(self::$v3FieldCache[$entity])) {
            $parts   = explode('.', $entity);
            $fr      = $this->requestV3($parts[0] . '.' . $parts[1] . '.field.list', []);
            $names   = [];
            foreach (($fr['items'] ?? []) as $k => $v) {
                $names[] = is_string($k) ? $k : (string) ($v['name'] ?? '');
            }
            $names = array_values(array_filter($names));
            $names = array_values(array_diff(
                $names,
                self::$v3SelectExclude[$entity] ?? []
            ));
            self::$v3FieldCache[$entity] = $names;
        }
        return self::$v3FieldCache[$entity];
    }
    */
    /**
     * Полный select для сущности из crm.*.field.list (v3) —
     * эмуляция легаси-семантики «без select = все поля».
     *
     * Перечень шире допустимого select: часть полей get/list-DTO
     * отвергает (400, по одному за запрос). Поэтому после вычитания
     * $v3SelectExclude набор зачищается адаптивно: пробный list с
     * pagination limit=1, имя отвергнутого поля разбирается из ошибки
     * ("Не удается распознать выражение select `X`" /
     *  "Неизвестное поле `X` для сущности `...Dto`"), поле вычитается,
     * повтор — до валидного набора. Результат кэшируется на процесс.
     *
     * @return array v3-имена полей
     */
    protected function v3FullSelect(string $function): array
    {
        $entity = self::v3EntityOf($function);
        if (isset(self::$v3FieldCache[$entity])) {
            return self::$v3FieldCache[$entity];
        }

        $parts = explode('.', $entity);
        $fr    = $this->requestV3($parts[0] . '.' . $parts[1] . '.field.list', []);

        $names = [];
        foreach (($fr['items'] ?? []) as $k => $v) {
            $names[] = is_string($k) ? $k : (string) ($v['name'] ?? '');
        }
        $names = array_values(array_filter($names));
        $names = array_values(array_diff($names, self::$v3SelectExclude[$entity] ?? []));

        // Адаптивная зачистка: 400 -> вычитаем поле из ошибки -> повтор
        $attempt = 0;
        while (true) {
            try {
                $this->requestV3($parts[0] . '.' . $parts[1] . '.list', [
                    'select'     => $names,
                    'pagination' => [ 'limit' => 1, 'page' => 1 ],
                ]);
                break; // select валиден
            } catch (Bitrix24APIException $e) {
                if (!preg_match('/`([^`]+)`/', $e->getMessage(), $m)) {
                    throw $e; // не могу разобрать — наверх, там фолбэк на дефолт
                }
                $field = $m[1];
                $pos   = array_search($field, $names, true);
                if ($pos === false) {
                    throw $e; // защита от зацикливания
                }
                unset($names[$pos]);
                $names = array_values($names);
                $attempt++;
                if ($attempt > 40) {
                    throw $e; // аномалия — наверх
                }
            }
        }

        self::$v3FieldCache[$entity] = $names;
        return $names;
    }





    /**
     * Конструктор
     *
     * @param string $webhookUrl URL входящего вебхука
     */
    public function __construct(string $webhookUrl)
    {
        // Нормализация для / в конце URL
        $this->webhookUrl = rtrim($webhookUrl, '/');

        $this->http = new HTTP();
        // Не более 2-х запросов в секунду (https://dev.1c-bitrix.ru/rest_help/rest_sum/index.php)
        $this->http->throttle = 2;
        $this->http->useCookies = false;
    }

    /**
     * Устанавливает объект класса, выполняющего логирование
     * @param \App\DebugLogger\DebugLoggerInterface $logger
     */
    public function setLogger($logger)
    {
        if (!($logger instanceof \App\DebugLogger\DebugLoggerInterface)) {
            throw new Bitrix24APIException(
                "Объект класса логгера должен реализовывать интерфейс \App\DebugLogger\DebugLoggerInterface"
            );
        }
        $this->logger = $logger;
    }

    /**
     * Возвращает последний ответ от API Битрикс24
     *
     * @return mixed
     */
    public function getLastResponse()
    {
        return $this->lastResponse;
    }

    /**
     * Отправляет запрос в API системы Битрикс24
     *
     * Шлюз REST 3.0: при self::$useV3 = true подтверждённые методы ($v3Methods)
     * уходят в requestV3(), а ответ конвертируется к легаси-виду.
     * Вызывающий код обработчиков при этом не меняется.
     *
     * @param  string $function Имя метода (функции) запроса
     * @param  array  $params   Параметры запроса (легаси-формат: UPPER_SNAKE, start и т.д.)
     * @return array|null
     */
    public function request(string $function, array $params = [])
    {
        
        // batch: легаси-пакет через v3 (спец-метод, не через $v3Methods)
        if (self::$useV3 && $function === 'batch' && isset($params['cmd']) && is_array($params['cmd']) && $params['cmd'] !== []) {
            return $this->requestBatchViaV3($params);
        }
    
    
    // Шлюз REST 3.0: подтверждённые методы уводим в requestV3()
        // с конвертацией параметров (легаси -> v3) и ответа (v3 -> легаси)
        if (self::$useV3 && $this->hasV3($function)) {
            return $this->toLegacy($function, $this->requestV3($function, $this->toLegacyParams($function, $params)));
        }

        $function .= '.json';
        $url = $this->webhookUrl . '/' . $function;

        // Логирование запроса
        if (isset($this->logger)) {
            $jsonParams = urldecode($this->toJSON($params, true));
            $this->logger->save("ЗАПРОС: {$function}" . PHP_EOL . $jsonParams, $this);
        }

        // POST запрос
        $this->lastResponse = $this->http->request($url, 'POST', $params, [ 'Connection: close' ]);

        // Логирование ответа
        if (isset($this->logger)) {
            $jsonResponse = $this->toJSON($this->lastResponse, true);
            $this->logger->save("ОТВЕТ: {$function}" . PHP_EOL . $jsonResponse, $this);
        }

        // Проверка кода состояния HTTP
        if (! $this->http->isSuccess()) {
            $httpCode = $this->http->getHTTPCode();
            $jsonParams = $this->toJSON($params);
            $jsonResponse = $this->toJSON($this->lastResponse);
            throw new Bitrix24APIException(
                "Ошибка: HTTP код {$httpCode} при запросе '{$function}' ({$jsonParams}): {$jsonResponse}"
            );
        }

        // Проверка наличия ошибок в ответе
        if (! empty($this->lastResponse['error']) || ! empty($this->lastResponse['error_description'])) {
            $jsonParams = $this->toJSON($params);
            $jsonResponse = $this->toJSON($this->lastResponse);
            throw new Bitrix24APIException("Ошибка при запросе '{$function}' ({$jsonParams}): {$jsonResponse}");
        }

        return $this->lastResponse['result'];
    }

    /**
     * Легаси-пакет (cmd со строками) через v3-batch.
     *
     * Контракт v3 подтверждён живыми прогонами (см. V3-MIGRATION.md):
     *  - тело: JSON-массив {"method","query"} в корне;
     *  - результат: массив в порядке подзапросов;
     *  - пакет атомарен: падение одного подзапроса = HTTP 400 на весь пакет.
     *
     * Подстановка результатов: легаси-маркеры "$result[алиас][ПОЛЕ]"
     * конвертируются в v3-ссылки {"$ref": "алиас.поле"} (метод
     * convertRefsV3() ПОСЛЕ toLegacyParams(); ключи уже в v3-виде).
     * Алиасы cmd передаются подзапросам в "as", поэтому имена в путях
     * $ref совпадают с легаси-алиасами один в один. Списочные подстановки
     * ($result[алиас][N][ПОЛЕ]) и маркеры без поля вызывают ЯВНОЕ
     * исключение, а не уходят литералами.
     *
     * Семантика легаси (halt=0, частичный успех) воспроизводится фолбэком:
     * упавший пакет добирается поштучно, ошибки собираются в result_error.
     *
     * Ограничения первой итерации:
     *  - вложенный batch (cmd внутри cmd) не поддержан;
     *  - as не влияет на нумерацию результата (сопоставление по индексам);
     *  - фолбэк медленный: поштучный добор вместо одного запроса.
     */
    private function requestBatchViaV3(array $params): array
    {
        $cmd = $params['cmd'];
        if (!is_array($cmd) || $cmd === []) {
            throw new Bitrix24APIException('batch: ожидается непустой массив cmd');
        }

        // 1. Парсинг строк cmd: "crm.deal.get?ID=13568&select[]=TITLE"
        $subqueries = [];
        foreach ($cmd as $alias => $url) {
            $method = (string) $url;
            $query  = [];
            $pos = strpos($method, '?');
            if ($pos !== false) {
                parse_str(substr($method, $pos + 1), $query);
                $method = substr($method, 0, $pos);
            }
            $subqueries[] = [ 'alias' => (string) $alias, 'method' => $method, 'query' => $query ];
        }

        $results = [];
        $errors  = [];

        // 2. Отправка пакетами до batchSize
        foreach (array_chunk($subqueries, (int) $this->batchSize, true) as $chunk) {
            $items = [];
            foreach ($chunk as $sq) {
                $items[] = [
                    // Маркеры $result[...] конвертируются ПОСЛЕ toLegacyParams():
                    // ключи уже в v3-виде, маркеры — значения и не тронуты конвертером ключей
                    'method' => $sq['method'],
                    'query'  => $this->convertRefsV3($this->toLegacyParams($sq['method'], $sq['query'])),
                    'as'     => $sq['alias'],
                ];
            }

            try {
                $raw = $this->requestV3('batch', $items);
                foreach ($chunk as $i => $sq) {
                    $results[$sq['alias']] = $this->toLegacy($sq['method'], $raw[$i] ?? []);
                }
            } catch (\Throwable $e) {
                // 3. Атомарность v3: пакет упал целиком — поштучный фолбэк (halt=0)
                foreach ($chunk as $sq) {
                    try {
                        $results[$sq['alias']] = $this->request($sq['method'], $sq['query']);
                    } catch (\Throwable $e2) {
                        $errors[$sq['alias']] = $e2->getMessage();
                    }
                }
            }
        }

        // 4. Легаси-форма ответа (один уровень result — как в легаси batch)
        $legacyResult = [ 'result' => $results ];
        if ($errors !== []) {
            $legacyResult['result_error'] = $errors;
        }
        $this->lastResponse = [
            'result' => $legacyResult,
            'time'   => $this->getLastResponse()['time'] ?? [],
        ];

        return $legacyResult;
    }

    /**
     * Рекурсивно конвертирует легаси-маркеры подстановки в v3-ссылки.
     *
     * Поддержано: строка целиком вида "$result[алиас][ПОЛЕ]" ->
     * {"$ref": "алиас.поле"} (ПОЛЕ конвертируется через toV3Key(),
     * UF_* не трогаются). Алиас берётся как есть — он совпадает
     * с ключом cmd и передаётся подзапросу в "as".
     *
     * НЕ поддержано (явное исключение, не молча):
     *  - "$result[алиас][0][ПОЛЕ]" — подстановка из списочного результата
     *    (в v3 это $refArray, семантика отличается — см. V3-MIGRATION.md);
     *  - "$result[алиас]" без поля;
     *  - маркер внутри более длинной строки ("prefix$result[...]".
     *    и т. п.) — останется литералом.
     */
    private function convertRefsV3(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->convertRefsV3($v);
            }
            return $out;
        }

        if (!is_string($value)) {
            return $value;
        }

        // Полная форма маркера: $result[алиас][ПОЛЕ]
        if (preg_match('/^\$result\[([^\]]+)\]\[([^\]]+)\]$/', $value, $m)) {
            return ['$ref' => $m[1] . '.' . $this->toV3Key($m[2])];
        }

        // Списочная форма: $result[алиас][индекс][ПОЛЕ] — не поддержана
        if (preg_match('/^\$result\[[^\]]+\]\[\d+\]/', $value)) {
            throw new Bitrix24APIException(
                "batch: подстановка из списочного результата '{$value}' не поддержана (v3: \$refArray)"
            );
        }

        // Маркер без поля — не поддержан
        if (preg_match('/^\$result\[[^\]]+\]$/', $value)) {
            throw new Bitrix24APIException(
                "batch: маркер подстановки без поля '{$value}' не поддержан"
            );
        }

        return $value;
    }

    /**
     * Конвертация полей записи (fields) для v3:
     *  - ключи через toV3Key() (TITLE -> title, COMPANY_ID -> companyId, UF_* не трогаются);
     *  - числовые поля (v3NumericWriteFields()): пустая строка -> 0.0 (семантика легаси:
     *    легаси OPPORTUNITY="" зануляет), строка числа -> float (v3-валидатор строг);
     *  - money-поля портала ($v3MoneyWriteFields): пустая строка и null -> null
     *    (очистка в v3 выполняется null, пустая строка v3 отвергает с 400);
     *  - строка денег легаси "сумма|валюта" -> структура v3 {"sum": N, "currencyId": "..."}.
     * Даты (BEGINDATE/CLOSEDATE): rename записи (факт 52) + легаси-момент ISO ->
     *  date-only. Пустота даты не конвертируется — очистки через v3 нет (факт 53).
     *  Bool-поля Y/N -> true/false (факт 54). Энум '' -> null (факт 55).
     * Прочие значения идут как есть.
     */
    
    /**
     * Конвертирует легаси-fields в v3-вид (этап 4).
     * $entity — имя сущности из self::v3EntityOf($function): нужно для
     * сущность-зависимых имён полей (факт 50: у сделки контакт — contactsId).
     */
    private function convertFieldsV3(array $fields, string $entity): array
    {
        $numericFields = $this->v3NumericWriteFields();

        // Строгость элементов массива (проба G): строка из цифр -> int
        $toIntList = static fn (array $items): array => array_map(
            static fn ($v) => (is_string($v) && ctype_digit($v)) ? (int) $v : $v,
            $items
        );
/*
        $out = [];
        foreach ($fields as $key => $value) {
            $key = $this->toV3Key((string) $key);
*/

        $writeRename = self::$v3WriteFieldRename[$entity] ?? [];
        $enumNull    = self::$v3EnumNullOnEmpty[$entity] ?? [];
        $boolLegacy  = self::$v3BoolLegacy[$entity] ?? [];

        $out = [];
        foreach ($fields as $key => $value) {
            $legacyKey = strtoupper((string) $key);

            // 0) нерегулярные имена записи (факт 52): BEGINDATE -> beginTime.
            //    toV3Key дал бы 'begindate' — v3-DTO это имя не знает
            //    («Неизвестное поле `begindate` для сущности `EntityTypeDealDto`»)
            if (isset($writeRename[$legacyKey])) {
                $key = $writeRename[$legacyKey];
            } else {
                $key = $this->toV3Key((string) $key);
            }

            // 0a) bool-поля Y/N (факты 54, 57, фикс 29f79e5 + этот фикс):
            //     строка 'Y'/'N' -> true/false (v3-валидатор строг,
            //     «требуется boolean»); пустота: '' v3 отвергает 400,
            //     null — каноническая очистка (проба B4: после
            //     принудительного true запись null вернула флаг в N).
            //     Нормализуем '' -> null по образцу энум-слота (факт 55):
            //     легаси-пустота bool в чтении не встречается (легаси
            //     отдаёт Y/N всегда, факт 40), реальный легаси-код пустоту
            //     не шлёт — нормализация снимает 400 и даёт сброс флага.
            //     null идёт как есть (v3 принимает и очищает).
            if (in_array($legacyKey, $boolLegacy, true)) {
                if (is_string($value) && ($value === 'Y' || $value === 'N')) {
                    $out[$key] = ($value === 'Y');
                    continue;
                }
                if ($value === '') {
                    $out[$key] = null;
                    continue;
                }
            }

            // 0b) энум-поля: легаси-очистка '' -> v3 null (факт 55, проба F2:
            //     SOURCE_ID = null принята и очистила; '' даёт 400)
            if ($value === '' && in_array($legacyKey, $enumNull, true)) {
                $out[$key] = null;
                continue;
            }

            // 0c) даты записи (факт 52): легаси-момент ISO-8601 -> date-only
            //     YYYY-MM-DD (beginTime принимает date-only — проба D1).
            //     Пустота (''/null) идёт как есть и даёт 400: путь очистки
            //     даты через v3 не найден (факт 53, открытый вопрос)
            if (isset($writeRename[$legacyKey]) && ($value === null || $value === '')) {
                $out[$key] = $value;
                continue;
            }
            if (isset($writeRename[$legacyKey]) && is_string($value)) {
                $dt = \DateTime::createFromFormat(\DateTimeInterface::ATOM, $value);
                $out[$key] = ($dt !== false) ? $dt->format('Y-m-d') : $value;
                continue;
            }

            // 1) числовые поля: пустая строка -> 0.0 (легаси-семантика зануления:
            //    живой тест — легаси OPPORTUNITY="" даёт в поле 0.00)
            if ($value === '' && in_array($key, $numericFields, true)) {
                $out[$key] = 0.0;
                continue;
            }

            // 2) money-поля портала: пустая строка и null -> null (v3-очистка:
            //    живой тест — UF-поле = null принято, поле опустело)
            if (in_array($key, self::$v3MoneyWriteFields, true) && ($value === '' || $value === null)) {
                $out[$key] = null;
                continue;
            }

            // 3) строка денег легаси "сумма|валюта" -> структура v3 {"sum": N, "currencyId": "..."}
            if (is_string($value) && preg_match('/^(\d+(?:\.\d+)?)\|([A-Z]{3})$/', $value, $m)) {
                $out[$key] = ['sum' => (float) $m[1], 'currencyId' => $m[2]];
                continue;
            }

            // 4) числовые поля: строка -> float (v3-валидатор строг:
            //    "В поле `opportunity` требуется тип данных `float`")
            if (is_string($value) && in_array($key, $numericFields, true)) {
                $out[$key] = (float) $value;
                continue;
            }

            // 5) id-подобные поля записи (факт 50, пробники B–G, 2026-12-28):
            //    v3 требует строгий int и сущность-зависимые имена;
            //    легаси-код передаёт ID строками.
            if (!str_starts_with($key, 'UF_')) {
                // 5.1) контакты: CONTACT_ID -> contactId / contactsId
                if ($key === 'contactId' || $key === 'contactIds') {
                    //if ($entity === 'deal') {
                    if ($entity === 'crm.deal') {

                        // Сделка: contactId readonly («не доступно к заполнению»),
                        // привязка — contactsId: array<int> (field.list:
                        // type array, elementType int, editable true).
                        // Очистка привязки (факт 51, пробник
                        // test_v3_clear_contact_probe, 2026-12-28):
                        // каноническая форма — contactsId: [] (принято, обе
                        // стороны читают пустоту); null отвергается 400
                        // «требуется тип данных array», как у money-полей.
                        // Легаси-семантика CONTACT_ID = '' (отвязать контакт)
                        // разворачивается в пустой массив.
                        if ($value === '' || $value === null) {
                            $out['contactsId'] = [];
                            continue;
                        }
                        $items = ($key === 'contactIds' && is_array($value)) ? $value : [$value];
                        $out['contactsId'] = $toIntList($items);
                        continue;
                    }
                    // Лид и прочие: контакт — одиночное поле contactId: int
                    // (строгость типа подтверждена пробой B; заполняемость
                    // поля на конкретных сущностях — по мере прогонов).
                    if (is_string($value) && ctype_digit($value)) {
                        $out[$key] = (int) $value;
                        continue;
                    }
                    if ($key === 'contactIds' && is_array($value)) {
                        $out[$key] = $toIntList($value);
                        continue;
                    }
                }
                // 5.2) COMPANY_ID -> companyId: int (editable: true на сделке,
                //      подтверждено field.list 2026-12-28)
                if ($key === 'companyId' && is_string($value) && ctype_digit($value)) {
                    $out[$key] = (int) $value;
                    continue;
                }
            }

            $out[$key] = $value;

        }
        return $out;
    }

    /**
     * Список стандартных полей, требующих числового типа при записи.
     * Пополняется по мере подтверждения живыми прогонами.
     */
    private function v3NumericWriteFields(): array
    {
        return ['opportunity', 'probability', 'taxValue'];
    }

    /**
     * Строит URL для метода REST API v3
     *
     * @param  string $function Имя метода (функции) запроса, без ".json"
     * @return string
     * @throws Bitrix24APIException
     */
    public function buildV3Url(string $function): string
    {
        // webhookUrl вида https://www.example.com/rest/1/u7ngxagzrhpuj31a
        // заменяем сегмент /rest/ на /rest/api/ только один раз
        $v3Url = str_replace('/rest/', '/rest/api/', $this->webhookUrl);

        if ($v3Url === $this->webhookUrl) {
            throw new Bitrix24APIException(
                "Не удалось построить URL для REST API v3: в webhookUrl нет сегмента '/rest/': {$this->webhookUrl}"
            );
        }

        // В REST 3.0 суффикс .json не используется: /rest/api/{user}/{code}/{method}
        return $v3Url . '/' . $function;
    }

    /**
     * Отправляет запрос в REST API v3
     *
     * Тело запроса — JSON (заголовок Content-Type: application/json
     * переключает HTTP-клиент в режим json_encode).
     *
     * @param  string $function Имя метода (функции) запроса, без ".json"
     * @param  array  $params   Параметры запроса (camelCase; UF_CRM_... не изменяются)
     * @param  array  $headers  Дополнительные HTTP-заголовки (например, [ 'Idempotency-Key: <uuid>' ])
     * @return array
     * @throws Bitrix24APIException
     */
    public function requestV3(string $function, array $params = [], array $headers = []): array
    {
        $url = $this->buildV3Url($function);

        // Логирование запроса
        if (isset($this->logger)) {
            $jsonParams = urldecode($this->toJSON($params, true));
            $this->logger->save("ЗАПРОС(v3): {$function}" . PHP_EOL . $jsonParams, $this);
        }

        // POST запрос с JSON-телом (троттлинг 2 req/sec действует автоматически)
        $this->lastResponse = $this->http->request(
            $url,
            'POST',
            $params,
            array_merge(
                [ 'Connection: close', 'Content-Type: application/json', 'Accept: application/json' ],
                $headers
            )
        );

        // Логирование ответа
        if (isset($this->logger)) {
            $jsonResponse = $this->toJSON($this->lastResponse, true);
            $this->logger->save("ОТВЕТ(v3): {$function}" . PHP_EOL . $jsonResponse, $this);
        }

        // Проверка кода состояния HTTP
        if (! $this->http->isSuccess()) {
            $httpCode = $this->http->getHTTPCode();
            $jsonParams = $this->toJSON($params);
            $jsonResponse = $this->toJSON($this->lastResponse);
            throw new Bitrix24APIException(
                "Ошибка: HTTP код {$httpCode} при запросе(v3) '{$function}' ({$jsonParams}): {$jsonResponse}"
            );
        }

        // Проверка ошибок в ответе v3: { "error": { "code": ..., "message": ... } }
        $error = $this->lastResponse['error'] ?? null;
        if (! empty($error)) {
            if (is_array($error)) {
                $code = $error['code'] ?? $error['error_code'] ?? '';
                $message = $error['message'] ?? $error['error_description'] ?? '';
            } else {
                $code = (string) $error;
                $message = $this->lastResponse['error_description'] ?? '';
            }

            $jsonParams = $this->toJSON($params);
            throw new Bitrix24APIException(
                "Ошибка при запросе(v3) '{$function}' ({$jsonParams}): [{$code}] {$message}"
            );
        }

        return $this->lastResponse['result'] ?? [];
    }

    /**
     * Возвращает список всех сущностей
     *
     * @param  string $function Имя метода (функции) запроса
     * @param  array  $params   Параметры
     *                          запроса
     * @return Generator
     * @see    https://dev.1c-bitrix.ru/rest_help/general/lists.php
     */
    public function getList(string $function, array $params = []): Generator
    {
        do {
            // До 50 штук на 1 запрос
            $result = $this->request(
                $function,
                $params
            );

            $start = $params['start'] ?? 0;
            if ($this->logger) {
                $this->logger->save(
                    "По запросу (getList) {$function} (start: {$start}) получено сущностей: " . count($result) .
                    ", всего существует: " . $this->lastResponse['total'],
                    $this
                );
            }

            yield $result;

            if (empty($this->lastResponse['next'])) {
                break;
            }

            $params['start'] = $this->lastResponse['next'];
        } while (true);
    }

    /**
     * Возвращает список всех сущностей используя быстрый метод
     *
     * @see    https://dev.1c-bitrix.ru/rest_help/rest_sum/start.php
     * @param  string $function Имя метода (функции) запроса
     * @param  array  $params   Параметры
     *                          запроса
     * @return Generator
     * @see    https://dev.1c-bitrix.ru/rest_help/general/lists.php
     */
    public function fetchList(string $function, array $params = []): Generator
    {
        $params['order']['ID'] = 'ASC';
        $params['filter']['>ID'] = 0;
        $params['start'] = -1;

        $totalCounter = 0;

        do {
            // До 50 штук на 1 запрос
            $result = $this->request(
                $function,
                $params
            );

            $resultCounter = count($result);
            $totalCounter += $resultCounter;
            if ($this->logger) {
                $this->logger->save(
                    "По запросу (fetchList) {$function} получено сущностей: {$resultCounter}, " .
                    "всего получено: {$totalCounter}",
                    $this
                );
            }

            yield $result;

            if ($resultCounter < 50) {
                break;
            }

            $params['filter']['>ID'] = $result[ $resultCounter - 1 ]['ID'];
        } while (true);
    }

    /**
     * Возвращает список всех сущностей через REST 3.0 (постранично)
     *
     * Пагинация: pagination {limit, page}, стоп — когда порция короче лимита.
     * Ответ: массив элементов внутри result.items.
     *
     * @param  string $function Имя метода v3 (без ".json"), например crm.deal.list
     * @param  array  $params   Параметры запроса v3 (select, filter в формате v3)
     * @param  int    $limit    Размер страницы
     * @return Generator
     */
    public function getListV3(string $function, array $params = [], int $limit = 50): Generator
    {
        $page = 1;

        do {
            $params['pagination'] = [ 'limit' => $limit, 'page' => $page ];

            $result = $this->requestV3($function, $params);
            $items  = $result['items'] ?? [];

            if ($this->logger) {
                $this->logger->save(
                    "По запросу (getListV3) {$function} (page: {$page}) получено сущностей: " . count($items),
                    $this
                );
            }

            yield $items;

            if (count($items) < $limit) {
                break;
            }

            $page++;
        } while (true);
    }

    /**
     * Возвращает список всех сущностей через REST 3.0 (keyset-пагинация)
     *
     * Аналог fetchList(): фильтр ['id', '>', lastId] + маленькая страница.
     * Устойчив к добавлению/удалению записей между запросами.
     *
     * @param  string $function Имя метода v3 (без ".json"), например crm.deal.list
     * @param  array  $params   Параметры запроса v3 (select, filter в формате v3)
     * @param  int    $limit    Размер порции
     * @return Generator
     */
    public function fetchListV3(string $function, array $params = [], int $limit = 50): Generator
    {
        // Исходный фильтр сохраняем: каждый следующий запрос — исходный + порог по id
        $baseFilter = $params['filter'] ?? [];
        $lastId     = 0;

        do {
            $params['filter']     = array_merge($baseFilter, [ [ 'id', '>', $lastId ] ]);
            $params['pagination'] = [ 'limit' => $limit, 'page' => 1 ];

            $result = $this->requestV3($function, $params);
            $items  = $result['items'] ?? [];
            $count  = count($items);

            if ($this->logger) {
                $this->logger->save(
                    "По запросу (fetchListV3) {$function} получено сущностей: {$count} (порог >{$lastId})",
                    $this
                );
            }

            yield $items;

            if ($count < $limit) {
                break;
            }

            $last = $items[ $count - 1 ]['id'] ?? null;
            if ($last === null) {
                break;
            }

            $lastId = (int) $last;
        } while (true);
    }

    /**
     * Преобразует ответ v3 к легаси-виду (конвертер для шлюза)
     *
     * Форма ответа совпадает с легаси:
     * - для *.list — плоский массив записей (легаси request('crm.deal.list') отдаёт список сделок);
     * - для *.get  — одиночная запись.
     *
     * Ключи: camelCase -> UPPER_SNAKE (currencyId -> CURRENCY_ID).
     * Поля UF_* остаются без изменений.
     * Числовые значения приводятся к строке — как отдаёт легаси.
     *
     * Этап 2 (сущность-конфиг): имя метода передаётся в convertRecordV3ToLegacy()
     * для выбора конфига сущности (мультиполя, объекты-пользователи, utm,
     * нерегулярные переименования, нормализация bool/пустот UF — для сущностей,
     * перечисленных в $v3FieldRename). Для остальных сущностей — только
     * регулярная конвертация ключей и money-ветка.
     *
     * Известное ограничение: денежные поля легаси отдаёт строками вида "25075.00",
     * конвертер даёт "25075" — тип и значение совместимы, но не побайтовый формат.
     *
     * @param  string $function Имя метода (например 'crm.deal.get', 'crm.contact.list')
     * @param  array  $v3Data   Ответ v3 (сырой result)
     * @return array Ответ в легаси-формате
     */
    public function toLegacy(string $function, array $v3Data): mixed
    {
        // .list: список записей -> плоский массив (как отдаёт легаси)
        if (isset($v3Data['items']) && is_array($v3Data['items'])) {
            $out = [];
            foreach ($v3Data['items'] as $record) {
                $out[] = $this->convertRecordV3ToLegacy($function, $record);
            }
            return $out;
        }

        // .get: одиночная запись
        if (isset($v3Data['item']) && is_array($v3Data['item'])) {
            return $this->convertRecordV3ToLegacy($function, $v3Data['item']);
        }

        // .add: легаси возвращает скалярный ID, v3 - объект {id: N}
        if (str_ends_with($function, '.add') && isset($v3Data['id'])) {
            return (int) $v3Data['id'];
        }

        return $v3Data;
    }

    /**
     * Преобразует запись v3 в легаси-форму (этапы 2-3).
     *
     * - money-ветка (коммит 6f723cf): v3-структура {sum, currencyId} ->
     *   строка легаси "сумма|валюта"; null (пустое money) остаётся null
     *   (известное ограничение, факт чтения).
     * - utm: объект v3 разворачивается в 5 легаси-полей (сущностно-независимо).
     * - для сущностей с конфигом (crm.contact, crm.deal, crm.company):
     *   мультиполя, объекты-пользователи, нерегулярные переименования,
     *   справочные поля (refObject: объект {id,name,sort} -> код),
     *   нормализация bool/пустот UF, money-числа ("0.00"),
     *   date-only ("YYYY-MM-DD" -> "YYYY-MM-DDT00:00:00+00:00"),
     *   пустота Y/N-поля -> "N" (IS_NEW).
     * - прочие ключи — регулярная конвертация toLegacyKey().
     */
    private function convertRecordV3ToLegacy(string $function, array $item): array
    {
        $entity    = self::v3EntityOf($function);
        $hasConfig = isset(self::$v3FieldRename[$entity]);
        $rename     = self::$v3FieldRename[$entity] ?? [];
        $multipoly  = self::$v3Multipoly[$entity] ?? [];
        $userRef    = self::$v3UserRef[$entity] ?? [];
        // в шапке метода, рядом с остальными картами:
        $addrFlat = self::$v3AddressFlat[$entity] ?? [];

        $refObject  = self::$v3RefObject[$entity] ?? [];
        $numMoney   = self::$v3NumberToMoney[$entity] ?? [];


        $out = [];

        foreach ($item as $k => $value) {
            $k = (string) $k;

            // 1) money: v3-структура -> строка легаси (не для null — пустое money не трогаем)
            if (is_array($value) && array_key_exists('sum', $value) && array_key_exists('currencyId', $value)) {
                $out[$this->toLegacyKey($k)] = $value['sum'] . '|' . $value['currencyId'];
                continue;
            }

            // 2) мультиполя (конфиг)
            if (isset($multipoly[$k])) {
                [$legName, $typeId] = $multipoly[$k];
                $out[$legName] = $this->convertMultipolyV3ToLegacy($value, $typeId);
                continue;
            }

            // 3) объект utm -> 5 легаси-полей
            if ($k === 'utm') {
                foreach (self::$v3UtmMap as $uk => $legName) {
                    $out[$legName] = is_array($value) ? ($value[$uk] ?? null) : null;
                }
                continue;
            }

            // 4) lastCommunication -> LAST_COMMUNICATION_TIME (конфиг);
            //    легаси-формат времени: "24.12.2026 14:03:54"
            if ($k === 'lastCommunication' && is_array($value)) {
                $t = $value['communicationTime'] ?? null;
                if (is_string($t) && $t !== '') {
                    $dt = \DateTime::createFromFormat(\DateTimeInterface::ATOM, $t);
                    $out['LAST_COMMUNICATION_TIME'] = $dt ? $dt->format('d.m.Y H:i:s') : $t;
                } else {
                    $out['LAST_COMMUNICATION_TIME'] = null;
                }
                continue;
            }

            // 4b) развёртка адреса (этап 4): v3-объект -> плоские легаси-поля.
            // Пустые значения (null/'') -> null, как отдаёт легаси ADDRESS.
            if (isset($addrFlat[$k]) && is_array($value)) {
                foreach ($addrFlat[$k] as $sub => $legKey) {
                    $v = $value[$sub] ?? null;
                    $out[$legKey] = ($v === null || $v === '') ? null : (string) $v;
                }
                continue;
            }

            // 5) объекты-пользователи (конфиг): id -> строка
            if (isset($userRef[$k]) && is_array($value)) {
                $legName = $userRef[$k];
                if (!array_key_exists($legName, $out)) {
                    $out[$legName] = isset($value['id']) ? (string) $value['id'] : null;
                }
                continue;
            }

            // 6) нерегулярные переименования (конфиг)
            if (isset($rename[$k])) {
                $out[$rename[$k]] = is_int($value) && str_ends_with($k, 'ById') ? (string) $value : $value;
                continue;
            }

            // 6b) справочные поля (конфиг): объект {id,name,sort} -> код легаси
            if (in_array($k, $refObject, true) && is_array($value)) {
                $out[$this->toLegacyKey($k)] = isset($value['id']) ? (string) $value['id'] : null;
                continue;
            }

            // 7) регулярные ключи
            $out[$this->toLegacyKey($k)] = $value;
        }

        // 8) нормализация значений — только для сущностей с конфигом
        //    (поведение deal не меняется до сравнительного прогона)
        if ($hasConfig) {
            $bools         = self::$v3BoolLegacy[$entity] ?? [];
            $nullToEmpty   = self::$v3NullToEmpty[$entity] ?? [];
            $emptyToNull   = self::$v3EmptyToNull[$entity] ?? [];
            $ufListToFalse = self::$v3UfListToFalse[$entity] ?? [];
            $numMoney      = self::$v3NumberToMoney[$entity] ?? [];
            $dateOnlyIso = self::$v3DateOnlyToIso[$entity] ?? [];

            foreach ($out as $k => $v) {
                if (is_bool($v)) {
                    if (in_array($k, $bools, true)) {
                        $out[$k] = $v ? 'Y' : 'N';
                    } elseif (str_starts_with($k, 'UF_')) {
                        $out[$k] = $v ? '1' : '0';
                    }
                } elseif (in_array($k, $bools, true) && ($v === null || $v === '')) {
                    // Пустота Y/N-поля (IS_NEW: v3 отдаёт null/'') -> легаси 'N'
                    $out[$k] = 'N';
                } elseif (in_array($k, $dateOnlyIso, true) && is_string($v)
                          && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                    // v3 date-only -> полный ISO; момент совпадает с легаси
                    // (легаси кодирует полночь UTC в смещении портала)
                    $out[$k] = $v . 'T00:00:00+00:00';
                } elseif (str_starts_with($k, 'UF_')) {
                    if ($v === null) {
                        $out[$k] = '';
                    } elseif ($v === []) {
                        // Пустой списковый UF: легаси обычно отдаёт [] (мульти),
                        // но у отдельных портальных полей (булев UF) — false
                        $out[$k] = in_array($k, $ufListToFalse, true) ? false : [];
                    }
                } elseif ($v === null && in_array($k, $nullToEmpty, true)) {
                    $out[$k] = '';
                } elseif ($v === '' && in_array($k, $emptyToNull, true)) {
                    $out[$k] = null;
                } elseif (in_array($k, $numMoney, true) && is_numeric($v)) {
                    // REVENUE и т. п.: число v3 -> легаси-формат "0.00"
                    $out[$k] = number_format((float) $v, 2, '.', '');
                }
            }
        }

        return $out;
    }

    /** Мультиполе v3 [{id, valueTypeId, value, valueType?}] -> легаси [{ID, VALUE_TYPE, VALUE, TYPE_ID}] либо null. */
    private function convertMultipolyV3ToLegacy($value, string $typeId)
    {
        if (!is_array($value) || $value === []) {
            return null;
        }
        $out = [];
        foreach ($value as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out[] = [
                'ID'         => (string) ($row['id'] ?? ''),
                'VALUE_TYPE' => (string) ($row['valueTypeId'] ?? ''),
                'VALUE'      => (string) ($row['value'] ?? ''),
                'TYPE_ID'    => $typeId,
            ];
        }
        return $out;
    }

    /** Сущность из имени метода: 'crm.contact.get' -> 'crm.contact'. */
/*
    private static function v3EntityOf(string $function): string
    {
        $dot = strpos($function, '.');
        return $dot === false ? $function : substr($function, 0, $dot + 1 + (int) strpos(substr($function, $dot + 1), '.') + $dot);
    }
*/
    private static function v3EntityOf(string $function): string
    {
        $parts = explode('.', $function);
        return count($parts) >= 2 ? $parts[0] . '.' . $parts[1] : $function;
    }

    /**
     * camelCase -> UPPER_SNAKE; ключи UF_* не меняем
     */
    private function toLegacyKey(string $key): string
    {
        if (str_starts_with($key, 'UF_')) {
            return $key;
        }

        // Вставляем подчёркивание перед каждой заглавной буквой и поднимаем регистр
        $snake = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key);

        return strtoupper($snake);
    }

       /**
     * Преобразует легаси-параметры запроса к v3-формату (для шлюза)
     *
     * - ключ сущности: ID -> id;
     * - select: UPPER_SNAKE -> camelCase (UF_* без изменений);
     *   ЯВНЫЙ select фильтруется по перечню field.list (кандидат №2)
     *   только для .list; для .get select в легаси не поддерживается —
     *   подставляется полный перечень (v3FullSelect), как легаси;
     *   методам записи select не назначается вовсе.
     *
     * - filter: легаси ['>ID' => N] / ['ID' => N] -> v3 [['id', '>', N]] / [['id', '=', N]];
     *   строки из цифр в id-подобных полях (id, *Id; кроме UF_*) -> int (v3 строго типизирован);
     * 
     * - start >= 0 -> pagination {limit: 50, page: start/50 + 1};
     *   start = -1 (режим fetchList) удаляется — фильтр по id уже задаёт окно;
     * - order: ключ через $toV3Name ($v3FieldMapLegacy / toV3Key), значение
     *   в верхний регистр; легаси-соглашение -1/'-1' -> 'DESC' (в v3 не поддержано);
     * 
     * - имена полей: сначала $v3FieldMapLegacy (нерегулярные: BIRTHDATE -> birthdayTime, UTM_* -> utm...), затем toV3Key().
     *
     * @param  string $function Имя метода без ".json"
     * @param  array  $params   Легаси-параметры
     * @return array Параметры в формате v3
     */
    public function toLegacyParams(string $function, array $params): array
    {
        $out = [];
        
        // Карта нерегулярных имён легаси -> v3 (этап 2, сущность-конфиг)
        $entity = self::v3EntityOf($function);
        $legacyMap = self::$v3FieldMapLegacy[$entity] ?? [];
        $toV3Name = function (string $f) use ($legacyMap): string {
            return $legacyMap[$f] ?? $this->toV3Key($f);
        };

        // Ключ сущности
        if (array_key_exists('ID', $params)) {
            $out['id'] = $params['ID'];
        } elseif (array_key_exists('id', $params)) {
            $out['id'] = $params['id'];
        }

        // select
        // Легаси-контракт (прогон 2026-12-25): .get не принимает select —
        // легаси всегда отдаёт полный набор полей. Поэтому для .get явный
        // select игнорируется и подставляется полный перечень, как в легаси.
        // Фильтрация ЯВНОГО select (кандидат №2) — только для .list.
        if (isset($params['select']) && is_array($params['select']) && str_ends_with($function, '.list')) {
            $select = array_map($toV3Name, $params['select']);
            // UTM_* схлопываются в один объект utm — дубли убираем
            $select = array_values(array_unique($select));

            // Кандидат №2: фильтрация ЯВНОГО select по перечню field.list.
            // Контрактные поля v3 (адресный блок, PARENT_ID_*, UF вне перечня)
            // вычитаются вместо 400 — легаси-семантика «поля нет — не
            // вернулось». Перечень недоступен — select идёт как есть
            // (фильтрация не добавляет новых точек отказа).
            try {
                $known = $this->v3FullSelect($function); // кэш или field.list
            } catch (\Throwable $e) {
                $known = null;
            }
            if ($known !== null) {
                $knownF = array_flip($known);
                $keep = []; $drop = [];
                foreach ($select as $f) {
                    // 'utm' — объект UTM (факты 30, 36): принимается select'ом,
                    // в перечне может отсутствовать — не вычитаем
                    if (isset($knownF[$f]) || $f === 'utm') {
                        $keep[] = $f;
                    } else {
                        $drop[] = $f;
                    }
                }
                if ($drop !== []) {
                    self::$v3SelectDropped[$entity] = array_values(array_unique(
                        array_merge(self::$v3SelectDropped[$entity] ?? [], $drop)
                    ));
                }
                if ($keep === []) {
                    // Вычли всё — честный отказ лучше молчаливого «только id»
                    throw new Bitrix24APIException(
                        "select для {$function}: все поля отвергнуты v3 ("
                        . implode(', ', $drop) . ')'
                    );
                }
                $select = $keep;
            }
            $out['select'] = $select;
        } else {
            // Без select ИЛИ .get (select в легаси не поддерживается):
            // подставляем полный перечень (легаси-семантика «без select =
            // все поля»); при недоступности перечня — фолбэк на ручной
            // дефолт. Только для методов чтения (.get/.list): методам
            // записи select не назначается (иначе после кандидата №1
            // update получал бы select с полным перечнем — риск 400).
            if (str_ends_with($function, '.get') || str_ends_with($function, '.list')) {
                try {
                    $full = $this->v3FullSelect($function);
                } catch (\Throwable $e) {
                    $full = null;
                }
                if ($full !== null) {
                    $out['select'] = $full;
                } elseif (isset(self::$v3DefaultSelect[$function])) {
                    $out['select'] = self::$v3DefaultSelect[$function];
                    if (isset(self::$v3SelectExtra[$function])) {
                        $out['select'] = array_merge($out['select'], self::$v3SelectExtra[$function]);
                    }
                }
            }
        }

        // filter: легаси-ассоциативный массив -> v3-список троек
        if (isset($params['filter']) && is_array($params['filter'])) {
            $out['filter'] = [];
            foreach ($params['filter'] as $legacyKey => $value) {
                // Разбираем оператор из начала ключа: >ID, >=ID, <ID, <=ID, !ID, ID
                if (preg_match('/^(>=|<=|>|<|!|%)?(.+)$/', (string) $legacyKey, $m)) {
                    $op       = $m[1] === '' ? '=' : $m[1];
                    $field    = $toV3Name($m[2]);

                    // v3-валидатор строго типизирован (V3-MIGRATION.md, факт 27):
                    // значения id-подобных фильтров требуют int; легаси-код
                    // (fetchList и обработчики) передаёт ID строками.
                    // Строки из одних цифр -> int. UF_* не трогаются;
                    // нечисловые значения (stageId и пр.) не проходят ctype_digit.
                    if (
                        is_string($value)
                        && ctype_digit($value)
                        && !str_starts_with($m[2], 'UF_')
                        && ($field === 'id' || str_ends_with($field, 'Id'))
                    ) {
                        $value = (int) $value;
                    }

                    $out['filter'][] = [ $field, $op, $value ];
                }
            }
        }

        // start -> pagination
        if (array_key_exists('start', $params)) {
            $start = (int) $params['start'];
            if ($start >= 0) {
                $out['pagination'] = [ 'limit' => 50, 'page' => intdiv($start, 50) + 1 ];
            }
            // start = -1 (fetchList) — фильтр по id уже задаёт окно, pagination не нужен
        }

        // order: легаси ['ID' => 'DESC'] -> v3 ['id' => 'DESC'].
        // Контракт подтверждён (см. V3-MIGRATION.md): ключ — v3-вид (400 на 'ID'),
        // значение нечувствительно к регистру ('DESC' и 'desc' равнозначны),
        // легаси-соглашение -1 = DESC в v3 не поддержано (400) — нормализуем.
        if (isset($params['order']) && is_array($params['order'])) {
            $out['order'] = [];
            foreach ($params['order'] as $key => $dir) {
                $key = $toV3Name((string) $key);
                if ($dir === -1 || $dir === '-1') {
                    $dir = 'DESC';
                }
                $out['order'][$key] = is_string($dir) ? strtoupper($dir) : $dir;
            }
        }

        // Остальное — UF-поля и прочее — передаём как есть
        foreach ($params as $key => $value) {
            if (str_starts_with($key, 'UF_')) {
                $out[$key] = $value;
            }
        }

        if (isset($params['fields']) && is_array($params['fields'])) {
            $out['fields'] = $this->convertFieldsV3($params['fields'], $entity);
        }


        return $out;
    }


    /**
     * UPPER_SNAKE -> camelCase; ключи UF_* не меняем; уже-camelCase не трогаем
     */
    private function toV3Key(string $key): string
    {
        if (str_starts_with($key, 'UF_')) {
            return $key;
        }

        if (str_contains($key, '_') === false) {
            // Целиком верхний регистр без подчёркиваний (TITLE, ID, OPPORTUNITY) — легаси-ключ
            if (ctype_upper($key)) {
                return strtolower($key);
            }
            // Уже camelCase (нет подчёркиваний, есть строчные) — не трогаем
            return $key;
        }

        // UPPER_SNAKE (STAGE_ID, COMPANY_ID) -> camelCase (stageId, companyId):
        // каждое слово с заглавной, подчёркивания удаляются
        $camel = lcfirst(str_replace('_', '', ucwords(strtolower($key), '_')));

        return $camel;
    }

    /**
     * Отправляет пакет запросов в API системы Битрикс24
     *
     * @param  array $commands Пакет
     *                         команд
     * @param  bool  $halt     Определяет прерывать
     *                         ли последовательность
     *                         запросов в случае
     *                         ошибки (0|1, true|false)
     * @return array|null
     * @see    https://dev.1c-bitrix.ru/rest_help/general/batch.php
     */
    public function batchRequest(array $commands, $halt = true)
    {
        // До 50 штук на 1 запрос
        $result = $this->request(
            'batch',
            [
                'halt' => (int) $halt,
                'cmd'  => $commands
            ]
        );

        // Проверка наличия ошибок в ответе от запроса batch
        if (! empty($result['result_error'])) {
            $jsonCommands = $this->toJSON($commands);
            $jsonResponse = $this->toJSON($this->lastResponse);
            throw new Bitrix24APIException("Ошибка при запросе batch ({$jsonCommands}): {$jsonResponse}");
        }

        return $result['result'];
    }

    /**
     * Формирует массив одинаковых команд для метода пакетных запросов batchRequest()
     *
     * @param  string $function Имя метода (функции) запроса
     * @param  array  $items    Массив
     *                          полей
     *                          запросов
     * @return array
     */
    public function buildCommands(string $function, array $items): array
    {
        $commands = [];
        foreach ($items as $fields) {
            $commands[] = $this->buildCommand($function, $fields);
        }

        return $commands;
    }

    /**
     * Формирует строку одной команды для пакета запросов
     *
     * @param  string $function Имя метода (функции) запроса
     * @param  array  $params   Массив
     *                          параметров
     *                          команды
     * @return string
     * @see    https://dev.1c-bitrix.ru/rest_help/general/batch.php
     */
    public function buildCommand(string $function, array $params): string
    {
        return $function . '?' . http_build_query($params);
    }

    /**
     * Создает и возвращает результат со связанными сущностями
     *
     * @param  array  $result Результат
     * @param  string $base   Имя базовой сущности
     * @param  array  $with   Имена связанных сущностей
     * @return array
     */
    protected function createResultWith(array $result, string $base, array $with): array
    {
        $resultWith = $result[ $base ];
        foreach ($with as $name) {
            $resultWith[ $name ] = $result[ $name ];
        }
        return $resultWith;
    }

    /**
     * Преобразует данные в строку JSON для сообщений об ошибке или лога
     *
     * @param  mixed $data        Данные для
     *                            преобразования
     * @param  bool  $prettyPrint Включает pretty print
     *                            для JSON
     * @return string
     */
    protected function toJSON($data, bool $prettyPrint = false): string
    {
        $encodeOptions = JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR;

        if ($prettyPrint) {
            $encodeOptions |= JSON_PRETTY_PRINT;
        }

        $jsonParams = json_encode($data, $encodeOptions);
        if ($jsonParams === false) {
            $jsonParams = print_r($data, true);
        }

        return $jsonParams;
    }
}
