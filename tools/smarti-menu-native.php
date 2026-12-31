<?php
/**
 * 100% native LHC interactive menu & Ozon-style feedback migration (NO custom PHP provider).
 * Replaces any previous triggers inside group "12. 📋 Интерактивное меню и оценка ответов".
 * Modes: --preview (default, rolled back) | --apply | --rollback=<receipt.json>
 */

final class SmartiMenuNativeMigration
{
    public const BOT_ID = 121;
    public const GROUP_NAME = '12. 📋 Интерактивное меню и оценка ответов';
    public const CONSENT_TRIGGER_ID = 2086;
    public const OPERATOR_TRIGGER_ID = 2049;
    public const FOLLOWUP_TRIGGER_ID = 2161;
    public const AI_REPLY_TRIGGER_ID = 2031;
    public const CONSENT_OK_TRIGGER_ID = 2087;
    public const GREETING_TRIGGER_ID = 2038;
    public const WIDGET_GREETING_TRIGGER_ID = 2166;

    // Native LHC PCRE patterns (_com_ is replaced with ',' inside checkPresence)
    public const AI_SUBSTANTIVE_REGEX = '/[\s\S]{110_com_}|https?:|смартдиаг\.рф|Подробнее:/iu';
    public const AI_SHORT_QUESTION_REGEX = '/^[\s\S]{0_com_179}\?\s*$/u';

    // Verified public URLs from /root/smartdiag-ai-kb-export/
    private const U_CATALOG = 'https://смартдиаг.рф/catalog';
    private const U_SUBS = 'https://смартдиаг.рф/subscriptions';
    private const U_PAY_DELIVERY = 'https://смартдиаг.рф/payment-delivery';
    private const U_B2B = 'https://смартдиаг.рф/legal/b2b';
    private const U_WARRANTY = 'https://смартдиаг.рф/legal/warranty';
    private const U_CONTACT = 'https://смартдиаг.рф/contact';

    private const D_ACT = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/subscription-activation/';
    private const D_CANDIAG = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/subscription-activation/#candiag-arm64-activation';
    private const D_FAQ = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/faq/';
    private const D_UNBIND = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/faq/#candiag-unbind-device';
    private const D_WORKFLOW = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/manuals/diagzone-workflow/';
    private const D_PC = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/pc-installation/';
    private const D_FW = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/firmware-downloads/';
    private const D_TD2_FW = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/thinkdiag-2-firmware/';
    private const D_MUCAR_FW = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/mucar-thinkdiag-mini-firmware/';
    private const D_ORIG_LAUNCH = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/original-launch-activation/';
    private const D_ANDROID_REC = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/thinkdiag-2-android-recovery/';
    private const D_AUTOCOM = 'https://docs.смартдиаг.рф/installation/multibrand/autocom-delphi-wow/autocom-delphi-2021/';
    private const D_VCDS = 'https://docs.смартдиаг.рф/installation/brand/vcds-hex/';
    private const D_ELM = 'https://docs.смартдиаг.рф/installation/elm/';
    private const D_BRAND = 'https://docs.смартдиаг.рф/installation/brand/';
    private const D_PROG = 'https://docs.смартдиаг.рф/installation/programmers/';

    public static function encode($value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function pdGate(string $id = 'pdGate'): array
    {
        return [
            '_id' => $id,
            'type' => 'conditions',
            'content' => [
                'text' => '',
                'conditions' => [
                    [
                        '_id' => $id . '1',
                        'type' => 'condition',
                        'content' => ['field' => '', 'comp' => 'isempty', 'val' => '', 'attr' => 'pd_consent'],
                    ],
                    [
                        '_id' => $id . '2',
                        'type' => 'condition',
                        'content' => ['field' => '', 'comp' => 'neq', 'val' => 'valid', 'attr' => '{validation_event__smarti_prior_consent}'],
                    ],
                ],
                'attr_options' => [
                    'continue_all' => false,
                    'callback_match' => (string)self::CONSENT_TRIGGER_ID,
                    'callback_unmatch' => '',
                    'log_matched' => false,
                    'log_un_matched' => false,
                ],
            ],
        ];
    }

    public static function qr(string $id, string $name, int $triggerId): array
    {
        return [
            '_id' => $id,
            'type' => 'trigger',
            'content' => [
                'name' => $name,
                'payload' => (string)$triggerId,
                'no_name' => false,
            ],
        ];
    }

    public static function textWithButtons(string $id, string $text, array $buttons, array $extraAttr = []): array
    {
        $attr = array_merge([
            'hide_on_next' => true,
            'channel_send' => true,
            'ignore_rest_api' => false,
            'as_json' => false,
        ], $extraAttr);

        return [
            '_id' => $id,
            'type' => 'text',
            'content' => [
                'text' => $text,
                'attr_options' => $attr,
                'quick_replies' => $buttons,
            ],
        ];
    }

    public static function plainText(string $id, string $text, array $extraAttr = []): array
    {
        return [
            '_id' => $id,
            'type' => 'text',
            'content' => [
                'text' => $text,
                'attr_options' => array_merge([
                    'channel_send' => true,
                    'ignore_rest_api' => false,
                ], $extraAttr),
            ],
        ];
    }

    public static function predefined(string $id, int $target): array
    {
        return [
            '_id' => $id,
            'type' => 'predefined',
            'content' => ['text' => '', 'payload' => (string)$target],
        ];
    }

    public static function mainMenuPage1Buttons(array $ids, string $prefix = 'm1'): array
    {
        return [
            self::qr($prefix . 'Sub', '🔑 Подписка, тест, активация', $ids['sub_menu']),
            self::qr($prefix . 'Docs', '📥 Скачать программы и гайды', $ids['docs_menu_p1']),
            self::qr($prefix . 'Fw', '🔧 Прошивка и подготовка', $ids['fw_menu']),
            self::qr($prefix . 'Acc', '🔐 Логин, пароль и перенос', $ids['acc_menu']),
            self::qr($prefix . 'Iss', '🛠 Ошибки и сбои в работе', $ids['issue_menu']),
            self::qr($prefix . 'Next', '➡️ Ещё темы (стр. 2)', $ids['main_menu_p2']),
        ];
    }

    public static function leafFooter(array $ids, string $prefix = 'lf'): array
    {
        return [
            self::qr($prefix . 'Ok', '✅ Помогло', $ids['helped']),
            self::qr($prefix . 'Bad', '👎 Ответ не помог', $ids['not_helped']),
            self::qr($prefix . 'Main', '⬅️ В меню', $ids['main_menu_p1']),
        ];
    }

    public static function triggerDefs(): array
    {
        return [
            // Main menu (2 pages, 6 buttons each)
            'main_menu_p1' => 'Меню · Главное меню (стр. 1)',
            'main_menu_p2' => 'Меню · Главное меню (стр. 2)',

            // Main menu p2 leaves
            'leaf_pick_scanner' => 'Меню · Подбор сканера и HD 24 В',
            'leaf_order_status' => 'Меню · Статус заказа и доставка',
            'leaf_payment' => 'Меню · Оплата и зарубежные карты',
            'leaf_b2b' => 'Меню · Счёт ИП/ООО, УПД и ЭДО',
            'leaf_warranty' => 'Меню · Гарантия, возврат, ремонт',

            // Subscriptions & activation submenu
            'sub_menu' => 'Меню · Подписка, тест, активация',
            'leaf_sub_eobd' => 'Меню · Бесплатный тест EOBD',
            'leaf_sub_act' => 'Меню · Оплатил — активация',
            'leaf_sub_prices' => 'Меню · Цены и продление',
            'leaf_sub_candiag' => 'Меню · CanDiag и переход с DZ',
            'leaf_sub_expiry' => 'Меню · После срока / докупка',

            // Downloads & guides submenu (2 pages)
            'docs_menu_p1' => 'Меню · Скачать и гайды (стр. 1)',
            'docs_menu_p2' => 'Меню · Скачать и гайды (стр. 2)',
            'leaf_docs_dz' => 'Меню · Diagzone / CanDiag',
            'leaf_docs_xdiag' => 'Меню · X-DIAG/ProDiag/X-PRO5/ADS',
            'leaf_docs_autocom' => 'Меню · Autocom / Delphi / WoW',
            'leaf_docs_vcds' => 'Меню · Вася Диагност / VCDS',
            'leaf_docs_elm' => 'Меню · ELM327 (FORScan/CarScan)',
            'leaf_docs_pc' => 'Меню · Установка на Windows / ПК',
            'leaf_docs_brand' => 'Меню · BMW / PSA / Toyota / Opel',
            'leaf_docs_prog' => 'Меню · Kess / K-Tag / Openport',
            'leaf_docs_apk' => 'Меню · Не ставится APK / Android',

            // Firmware & preparation submenu
            'fw_menu' => 'Меню · Прошивка и подготовка',
            'leaf_fw_td2' => 'Меню · Thinkdiag 2 / Ediag Plus',
            'leaf_fw_mucar' => 'Меню · Mucar BT200 / Mini',
            'leaf_fw_launch' => 'Меню · Оригинальный Launch / ZIP',
            'leaf_fw_otg' => 'Меню · Восстановление OTG',
            'leaf_fw_switch' => 'Меню · Смена программы',

            // Account & transfer submenu
            'acc_menu' => 'Меню · Логин, пароль и перенос',
            'leaf_acc_lost' => 'Меню · Забыл логин или пароль',
            'leaf_acc_unbind' => 'Меню · Б/у сканер / отвязка',
            'leaf_acc_move' => 'Меню · Перенос на другой телефон',

            // Issues & troubleshooting submenu
            'issue_menu' => 'Меню · Ошибки и сбои в работе',
            'leaf_issue_vpn' => 'Меню · Сбой сети / марки / VPN',
            'leaf_issue_fw' => 'Меню · Ошибка прошивки (15 мин)',
            'leaf_issue_haynes' => 'Меню · Белый экран HaynesPro',
            'leaf_issue_disacc' => 'Меню · Disaccording / вылет',
            'leaf_issue_other' => 'Меню · Другая проблема (Смарти)',

            // Ozon-style answer feedback & AI reply wrapper
            'helped' => 'Меню · Ответ помог',
            'not_helped' => 'Меню · Ответ не помог',
            'to_ai_clarify' => 'Меню · Уточнить вопрос у Смарти',
            'to_human' => 'Меню · Передача специалисту',
            'ai_reply_feedback' => 'ИИ · Показать ответ с кнопками оценки',
        ];
    }

    public static function buildActions(string $key, array $ids): array
    {
        $leaf = fn(string $text, string $prefix) => [
            self::pdGate(),
            self::textWithButtons('txt_' . $key, $text, self::leafFooter($ids, $prefix)),
        ];

        switch ($key) {
            case 'main_menu_p1':
                return [
                    self::pdGate(),
                    self::textWithButtons(
                        'txtMain1',
                        "📋 **Выберите нужную тему (стр. 1/2)** или просто напишите ваш вопрос своими словами:",
                        self::mainMenuPage1Buttons($ids, 'm1')
                    ),
                ];

            case 'main_menu_p2':
                return [
                    self::pdGate(),
                    self::textWithButtons(
                        'txtMain2',
                        "📋 **Ещё темы (стр. 2/2)** — выбор сканера, заказы, оплата, документы и гарантия:",
                        [
                            self::qr('m2Pick', '🛒 Подбор сканера и HD 24 В', $ids['leaf_pick_scanner']),
                            self::qr('m2Ord', '📦 Статус заказа и доставка', $ids['leaf_order_status']),
                            self::qr('m2Pay', '💳 Оплата и зарубежные карты', $ids['leaf_payment']),
                            self::qr('m2B2b', '🏢 Счёт ИП / ООО, УПД и ЭДО', $ids['leaf_b2b']),
                            self::qr('m2War', '🛡️ Гарантия, возврат, ремонт', $ids['leaf_warranty']),
                            self::qr('m2Back', '⬅️ Назад (стр. 1)', $ids['main_menu_p1']),
                        ]
                    ),
                ];

            // --- Main menu page 2 leaves ---
            case 'leaf_pick_scanner':
                return $leaf(
                    "🛒 **Подбор автосканера и грузового оборудования (24 В)**\n"
                    . "• Для легковых авто и работы с телефона/планшета (Android) обычно выбирают мультимарочный адаптер (Thinkdiag 2, Ediag Plus, Mucar BT200) с одной из оболочек.\n"
                    . "• Для Windows чаще подходят доработанные одноплатные **Autocom CDP+** или **Delphi DS150E** (а для VAG — VCDS / «Вася Диагност»).\n"
                    . "• Для кодирования и грузовых 24 В (HD) напишите сюда **марку, год, двигатель/ЭБУ и нужные операции** — Смарти подберёт 1–2 варианта в наличии с ценами.\n\n"
                    . "Подробнее: [Каталог автосканеров](" . self::U_CATALOG . ")",
                    'pk'
                );

            case 'leaf_order_status':
                return $leaf(
                    "📦 **Статус заказа, трек-номер и доставка**\n"
                    . "• Чтобы проверить оплату, сборку или трек-номер, отправьте сюда номер заказа сайта (**SD-…**) или номер заказа с маркетплейса (**Ozon, Яндекс Маркет, Wildberries**) — Смарти посмотрит актуальный статус.\n"
                    . "• Доставка выполняется **СДЭК** и **Почтой России**; город и точные сроки можно проверить на странице доставки или уточнить в чате.\n\n"
                    . "Подробнее: [Оплата и доставка](" . self::U_PAY_DELIVERY . ")",
                    'os'
                );

            case 'leaf_payment':
                return $leaf(
                    "💳 **Способы оплаты и зарубежные карты**\n"
                    . "• Основные способы оплаты на сайте: **банковская карта РФ, СБП, Mir Pay** и **счёт для компаний/ИП**.\n"
                    . "• Если **не проходит платёж**, нужна оплата **картой Беларуси/зарубежного банка**, наличными или переводом — напишите об этом прямо здесь, и мы подключим менеджера продаж для индивидуального согласования.\n"
                    . "• Перед оплатой подписки обязательно убедитесь, что проверены модель прибора и нужная программа.\n\n"
                    . "Подробнее: [Оплата и доставка](" . self::U_PAY_DELIVERY . ")",
                    'py'
                );

            case 'leaf_b2b':
                return $leaf(
                    "🏢 **Счёт для организации/ИП, УПД и ЭДО**\n"
                    . "• **Обычный счёт** оформляется самостоятельно без ожидания менеджера: соберите заказ в корзине → выберите **«Компания или ИП»** → заполните ИНН, название, юр. адрес (КПП для ООО), контакты и доставку → скачайте **счёт-оферту PDF** (действует **5 банковских дней**, копия придёт на e-mail).\n"
                    . "• **УПД / ЭДО:** выдаём **PDF** из выполненного заказа. Покупатель направляет его через **Диадок** как неформализованный документ со своей КЭП и запросом ответной подписи — мы сверяем и подписываем. Формализованный УПД XML для обычных заказов не предоставляем.\n"
                    . "• Если нужен отдельный договор, опт или индивидуальные условия — напишите в чат.\n\n"
                    . "Подробнее: [Покупка для юрлиц и ИП](" . self::U_B2B . ")",
                    'b2'
                );

            case 'leaf_warranty':
                return $leaf(
                    "🛡️ **Гарантия, возврат и сервисный центр**\n"
                    . "• **Гарантийная проверка и ремонт:** напишите модель прибора, где и когда покупали (номер заказа SD-… или маркетплейса) и подробно опишите неисправность (можно фото/видео).\n"
                    . "• **Возврат или обмен:** напишите номер заказа и причину обращения — подключим менеджера продаж.\n"
                    . "• Контакты и актуальный график работы всех отделов (МСК): " . self::U_CONTACT . "\n\n"
                    . "Подробнее: [Гарантия и возврат](" . self::U_WARRANTY . ")",
                    'wr'
                );

            // --- Subscriptions submenu ---
            case 'sub_menu':
                return [
                    self::pdGate(),
                    self::textWithButtons(
                        'txtSub',
                        "🔑 **Подписка, бесплатный тест и активация** — выберите нужный раздел:",
                        [
                            self::qr('sEobd', '🧪 Бесплатный тест EOBD', $ids['leaf_sub_eobd']),
                            self::qr('sAct', '🔑 Оплатил — активация', $ids['leaf_sub_act']),
                            self::qr('sPrice', '🔄 Цены и продление', $ids['leaf_sub_prices']),
                            self::qr('sCd', '✨ CanDiag и переход с DZ', $ids['leaf_sub_candiag']),
                            self::qr('sExp', '📆 После срока / докупка марки', $ids['leaf_sub_expiry']),
                            self::qr('sBack', '⬅️ В меню', $ids['main_menu_p1']),
                        ]
                    ),
                ];

            case 'leaf_sub_eobd':
                return $leaf(
                    "🧪 **Бесплатный тест EOBD (проверка до оплаты)**\n"
                    . "• Позволяет проверить связь сканера с автомобилем до покупки подписки (марки и грузовые функции тест не открывает).\n"
                    . "• Правильный порядок: **подготовка прибора → выдача тестового профиля специалистом → вход → проверка EOBD на авто с зажиганием**.\n"
                    . "• Чтобы Смарти проверил совместимость, напишите: **модель прибора**, **нужную программу** (Diagzone, X-DIAG, ProDiag, X-PRO5 или ADS), **12-значный серийник** с наклейки и прошивался ли прибор раньше.\n\n"
                    . "Подробнее: [Активация и продление подписок](" . self::D_ACT . ")",
                    'se'
                );

            case 'leaf_sub_act':
                return $leaf(
                    "🔑 **Активация после оплаты**\n"
                    . "• Пришлите одним сообщением: **номер заказа SD-…** (или **12 цифр серийного номера** прибора) и **название оплаченной программы** (Diagzone, X-DIAG, ProDiag, X-PRO5 или ADS).\n"
                    . "• Для первой активации **Thinkdiag 2 / Ediag Plus** уточните, на заводской ли прошивке прибор или уже прошит под выбранную оболочку.\n"
                    . "• Для полной активации любой оболочки нужен **успешный тест EOBD** (если в программе пока видно только «демо» — возможно, активация ещё не завершена). Если тест с этим прибором в этой программе уже проходили, повторять его не нужно.\n\n"
                    . "Подробнее: [Активация и продление подписок](" . self::D_ACT . ")",
                    'sa'
                );

            case 'leaf_sub_prices':
                return $leaf(
                    "🔄 **Цены и продление подписки**\n"
                    . "• У **X-PRO5, X-DIAG, ProDiag и ADS** тарифы общие; у **Diagzone** — своя сетка по группам приборов и срокам.\n"
                    . "• Новый срок подписки отсчитывается **с даты новой активации** (остаток предыдущего срока автоматически не прибавляется).\n"
                    . "• Для **продления уже работающей программы** напишите название приложения из раздела **«О программе»** (и при неизвестной группе — модель или 12 цифр серийника). Официальные подписки THINKVIP / Launch / Thinkcar / Mucar / Autel мы не продаём и не продлеваем.\n\n"
                    . "Подробнее: [Актуальные тарифы подписок](" . self::U_SUBS . ")",
                    'sp'
                );

            case 'leaf_sub_candiag':
                return $leaf(
                    "✨ **CanDiag и переход со старого Diagzone**\n"
                    . "• **CanDiag** — новое приложение Diagzone (ребрендинг) для Android **ARM32 и ARM64**. Старый Diagzone больше не обновляется — все обновления выходят только в CanDiag.\n"
                    . "• В **CanDiag** вы регистрируете **собственный личный аккаунт** и привязываете прибор (логин старого Diagzone туда не вводится).\n"
                    . "• Чтобы подписка Diagzone подтянулась, входите в CanDiag **после подтверждения активации в Diagzone**. Если ставили приложение раньше — заново выполните проверку прибора (при необходимости очистив данные CanDiag).\n\n"
                    . "Подробнее: [CanDiag (ARM32/ARM64) и активация](" . self::D_CANDIAG . ")",
                    'sc'
                );

            case 'leaf_sub_expiry':
                return $leaf(
                    "📆 **После окончания подписки и докупка отдельной марки**\n"
                    . "• **Diagzone:** после окончания срока сохраняется вход и скачивание версий марок на последний день подписки.\n"
                    . "• **CanDiag:** после окончания подписки Diagzone также доступны скачивание ранее доступных версий марок и часть базовой диагностики (точный перечень функций без активной подписки пока неизвестен).\n"
                    . "• **X-DIAG, ProDiag, X-PRO5 и ADS:** вход закрывается, остаются только уже скачанные марки — до конца срока лучше сделать резервную копию.\n"
                    . "• В **Diagzone** можно докупить отдельную марку, а позже перейти на полный пакет по **полной цене** (стоимость марки не возвращается и не засчитывается).\n\n"
                    . "Подробнее: [FAQ по подпискам](" . self::D_FAQ . ")",
                    'sx'
                );

            // --- Downloads & guides submenu (2 pages) ---
            case 'docs_menu_p1':
                return [
                    self::pdGate(),
                    self::textWithButtons(
                        'txtDocs1',
                        "📥 **Скачать программы и инструкции (стр. 1/2)** — выберите линейку:",
                        [
                            self::qr('d1Dz', 'Diagzone / CanDiag', $ids['leaf_docs_dz']),
                            self::qr('d1Xd', 'X-DIAG/ProDiag/X-PRO5/ADS', $ids['leaf_docs_xdiag']),
                            self::qr('d1Ac', 'Autocom / Delphi / WoW', $ids['leaf_docs_autocom']),
                            self::qr('d1Vc', 'Вася Диагност / VCDS', $ids['leaf_docs_vcds']),
                            self::qr('d1El', 'ELM327 (FORScan, CarScan)', $ids['leaf_docs_elm']),
                            self::qr('d1Nx', '➡️ Ещё программы (стр. 2)', $ids['docs_menu_p2']),
                            self::qr('d1Bk', '⬅️ В меню', $ids['main_menu_p1']),
                        ]
                    ),
                ];

            case 'docs_menu_p2':
                return [
                    self::pdGate(),
                    self::textWithButtons(
                        'txtDocs2',
                        "📥 **Скачать программы и инструкции (стр. 2/2)** — Windows, марочные, программаторы, Android:",
                        [
                            self::qr('d2Pc', '💻 Установка на Windows / ПК', $ids['leaf_docs_pc']),
                            self::qr('d2Br', '🚗 BMW / PSA / Toyota / Opel', $ids['leaf_docs_brand']),
                            self::qr('d2Pr', '⚙️ Kess / K-Tag / Openport', $ids['leaf_docs_prog']),
                            self::qr('d2Ap', '📱 Не ставится APK / Android 16', $ids['leaf_docs_apk']),
                            self::qr('d2Bk', '⬅️ Назад (стр. 1)', $ids['docs_menu_p1']),
                            self::qr('d2Hm', '⬅️ В меню', $ids['main_menu_p1']),
                        ]
                    ),
                ];

            case 'leaf_docs_dz':
                return $leaf(
                    "📥 **Diagzone и новое приложение CanDiag**\n"
                    . "• Основной установочный APK **Diagzone Pro** и новое приложение **CanDiag (ARM32/ARM64)** находятся в нашем облачном хранилище — прямые кнопки скачивания собраны в инструкции.\n"
                    . "• Если на Яндекс Диске не видна кнопка скачивания, используйте меню **«⋮»** (подробнее в инструкции).\n"
                    . "• Для CanDiag нельзя ставить сборку от ProDiag или других оболочек.\n\n"
                    . "Подробнее: [Установка DiagZone и CanDiag](" . self::D_CANDIAG . ")",
                    'dz'
                );

            case 'leaf_docs_xdiag':
                return $leaf(
                    "📥 **X-DIAG, ProDiag, X-PRO5 и ADS**\n"
                    . "• В инструкции собраны прямые ссылки на актуальные APK для каждой оболочки, порядок подготовки адаптера и активации.\n"
                    . "• **64-бит (ARM64):** поддерживается в **CANDIAG**, **ADS** (основная версия), а также в бета-версиях **X-DIAG** и **X-PRO5**. Пока без 64-бит остаётся только **ProDiag** (32-бит), но разработчики уже активно тестируют 64-битную сборку — в ближайшее время она появится.\n"
                    . "• **HaynesPro** уже включён внутрь полного тарифа ProDiag; грузовые марки в Diagzone и похожих оболочках ищите во вкладке **HD** (прокрутите вкладки горизонтально).\n\n"
                    . "Подробнее: [Активация и загрузка оболочек](" . self::D_ACT . ")",
                    'xd'
                );

            case 'leaf_docs_autocom':
                return $leaf(
                    "📥 **Autocom CDP+, Delphi DS150E и Würth WoW**\n"
                    . "• Программы устанавливаются на **Windows 10/11**; активация выполняется самостоятельно по инструкции (файл **«Активатор»**, серийный номер из 12 цифр не нужен).\n"
                    . "• Обязательно сверьте **шаг 3 FAQ** (антивирус и проверка целостности файлов после распаковки).\n"
                    . "• Если вместо русских букв отображаются кракозябры — напишите версию Windows, масштаб экрана и язык системы, Смарти подскажет точный шаг.\n\n"
                    . "Подробнее: [Установка Autocom и Delphi 2021](" . self::D_AUTOCOM . ")",
                    'ac'
                );

            case 'leaf_docs_vcds':
                return $leaf(
                    "📥 **Вася Диагност и VCDS (кабели VCDS-V2 и HEX)**\n"
                    . "• В разделе собраны пошаговые руководства по установке «Вася Диагност» и VCDS, настройке драйверов, изменению EEPROM-профиля адаптера и разбору частых ошибок.\n"
                    . "• Если при запуске возникает ошибка **vdApp**, иероглифы/кракозябры или проблема с драйвером — откройте FAQ по «Васе Диагносту» или пришлите скриншот ошибки Смарти.\n\n"
                    . "Подробнее: [VCDS и «Вася Диагност»](" . self::D_VCDS . ")",
                    'vc'
                );

            case 'leaf_docs_elm':
                return $leaf(
                    "📥 **ELM327: Car Scanner, FORScan, OpenDiag, Carista, Torque**\n"
                    . "• Выберите нужное приложение под **Android, iOS или Windows**: в разделе есть инструкции по подключению по Bluetooth/Wi-Fi, кодированию VAG/Hyundai/Kia и решению проблем со связью.\n"
                    . "• Обратите внимание: работа неуказанных сторонних BLE-адаптеров (в том числе **vLinker MS**) в **FORScan Lite для iOS** не гарантируется — сверяйте совместимость в документации.\n\n"
                    . "Подробнее: [Адаптеры ELM327: приложения и настройка](" . self::D_ELM . ")",
                    'el'
                );

            case 'leaf_docs_pc':
                return $leaf(
                    "💻 **Установка на Windows / ПК**\n"
                    . "• **Diagzone (CanDiag), X-DIAG, ProDiag, X-PRO5 и ADS** — приложения для **Android**. Нативных версий для Windows у них нет: на ПК их запускают только через виртуальную машину или эмулятор с Android.\n"
                    . "• Работа Bluetooth-адаптеров на ПК или внутри виртуальной машины **не гарантируется**.\n"
                    . "• Нативные программы для Windows — **Autocom/Delphi**, **VCDS / «Вася Диагност»**, **DiagBox**, **ISTA**, **Techstream**.\n\n"
                    . "Подробнее: [Оболочки Launch на Windows](" . self::D_PC . ")",
                    'pc'
                );

            case 'leaf_docs_brand':
                return $leaf(
                    "🚗 **Марочные сканеры (BMW, PSA, Toyota, Opel, JLR)**\n"
                    . "• В разделе собраны отдельные инструкции по установке:\n"
                    . "  — **BMW** (K+DCAN / E-NET): ISTA, E-Sys, Standard Tools\n"
                    . "  — **Peugeot / Citroen** (XS Evolution): DiagBox 9.186, FAQ по Lexia 3 / PP2000\n"
                    . "  — **Toyota / Lexus:** Techstream v18 и кастомизация\n"
                    . "  — **Opel** (OP-COM) и **Jaguar / Land Rover** (JLR SDD)\n\n"
                    . "Подробнее: [Марочные сканеры: установка программ](" . self::D_BRAND . ")",
                    'br'
                );

            case 'leaf_docs_prog':
                return $leaf(
                    "⚙️ **Программаторы ЭБУ (Kess, K-Tag, Openport 2.0, Galletto)**\n"
                    . "• В разделе есть руководства по установке **K-Suite**, восстановлению SD-карты, настройке **Openport 2.0 (Tactrix)** для EcuFlash/J2534 и **Galletto 1260**.\n"
                    . "• Если нужен подбор программатора под конкретный автомобиль — напишите **марку, год, двигатель/ЭБУ и задачу** (чтение/запись).\n\n"
                    . "Подробнее: [Программаторы ЭБУ: установка и настройка](" . self::D_PROG . ")",
                    'pr'
                );

            case 'leaf_docs_apk':
                return $leaf(
                    "📱 **Не ставится APK / несовместимо с телефоном / Android 16**\n"
                    . "• Выдайте приложению из нашего комплекта **все запрошенные разрешения**, включая геолокацию и **«Изменение системных настроек»**.\n"
                    . "• Ошибка **`NO_MATCHING_ABIS`** означает несовместимость разрядности процессора (ABI ARM32/ARM64) — простая переустановка не поможет. Для новых Android 14–16 и 64-битных устройств используйте **CanDiag (ARM32/ARM64)** (только с подпиской Diagzone).\n"
                    . "• Пришлите скриншот ошибки и модель телефона/планшета — Смарти проверит подходящую сборку.\n\n"
                    . "Подробнее: [FAQ по подпискам и совместимости Android](" . self::D_FAQ . ")",
                    'ap'
                );

            // --- Firmware & preparation submenu ---
            case 'fw_menu':
                return [
                    self::pdGate(),
                    self::textWithButtons(
                        'txtFwMenu',
                        "🔧 **Прошивка и подготовка прибора** — выберите ваш сканер или задачу:",
                        [
                            self::qr('fTd2', 'Thinkdiag 2 / Ediag Plus / DB7', $ids['leaf_fw_td2']),
                            self::qr('fMuc', 'Mucar BT200 / Thinkdiag Mini', $ids['leaf_fw_mucar']),
                            self::qr('fLch', 'Оригинальный Launch / ZIP', $ids['leaf_fw_launch']),
                            self::qr('fOtg', 'Восстановление Android OTG', $ids['leaf_fw_otg']),
                            self::qr('fSw', 'Смена программы / оболочки', $ids['leaf_fw_switch']),
                            self::qr('fBk', '⬅️ В меню', $ids['main_menu_p1']),
                        ]
                    ),
                ];

            case 'leaf_fw_td2':
                return $leaf(
                    "🔧 **Подготовка Thinkdiag 2, Ediag Plus и DBScar 7**\n"
                    . "• На **заводской прошивке** **ProDiag** активируется без ручной перепрошивки, **Diagzone** обновляет микропрограмму по Bluetooth при первом EOBD.\n"
                    . "• Для **X-PRO5, X-DIAG и ADS** требуется предварительная прошивка: для каждой оболочки есть свой файл прошивки, либо можно прошить прибор под **X-DIAG**, выгрузить марку и по ней активировать **X-PRO5**, **ADS** или **ProDiag**.\n"
                    . "• Доступные способы записи зависят от ревизии платы: **Windows / SAM-BA (USB-C)**, **Android / OTG** и **J-Link**. По серийнику ревизию платы не определяем — сверьте по инструкции и маркировке.\n\n"
                    . "Подробнее: [Прошивка Thinkdiag 2 / Ediag Plus / DBScar 7](" . self::D_TD2_FW . ")",
                    'ft'
                );

            case 'leaf_fw_mucar':
                return $leaf(
                    "🔧 **Подготовка Mucar BT200, Thinkdiag Mini и Ediag Mini**\n"
                    . "• Для **Mucar BT200, Thinkdiag Mini, Ediag Mini, Thinkcar Pro и Thinksafe** при первой подготовке под Diagzone требуется программатор **ST-Link / GD-Link** и файл прошивки своей серии (независимо от возраста платы).\n"
                    . "• Важно: **Aidtools** и **Thinkdiag Mini 3 (TKD08)** серии **96064** относятся к тарифу **Thinkdiag 1 (TD1)** в Diagzone — файл от Mucar для них **не подходит**.\n"
                    . "• Не начинайте запись и не стирайте чип до сверки точной модели, ревизии и файла.\n\n"
                    . "Подробнее: [Прошивка Mucar BT200 / Thinkdiag Mini](" . self::D_MUCAR_FW . ")",
                    'fm'
                );

            case 'leaf_fw_launch':
                return $leaf(
                    "🔧 **Оригинальный Launch и ZIP-архив марки EOBD**\n"
                    . "• При активации оригинального сканера Launch на заводской прошивке под **X-DIAG, ProDiag, X-PRO5 или ADS** требуется выгрузить **ZIP-архив одной штатной марки** (папка одной марки, а не вся папка серийника) — до выдачи тестового профиля.\n"
                    . "• Если оригинальный Launch/Golo **уже работал именно в целевой оболочке** (даже если истекла лицензия), повторно выгружать ZIP-архив не нужно.\n\n"
                    . "Подробнее: [Активация оригинальных Launch по марке EOBD](" . self::D_ORIG_LAUNCH . ")",
                    'fl'
                );

            case 'leaf_fw_otg':
                return $leaf(
                    "🔧 **Восстановление Thinkdiag 2 / Ediag Plus / DBScar 7 через Android и OTG**\n"
                    . "• Если под рукой нет Windows-ПК, подготовку или восстановление совместимых адаптеров можно выполнить напрямую со смартфона Android через кабель **OTG**.\n"
                    . "• Перед записью обязательно сверьте модель, ревизию платы, источник, имя файла в ZIP и эталонный хеш из инструкции.\n\n"
                    . "Подробнее: [Восстановление через Android и OTG](" . self::D_ANDROID_REC . ")",
                    'fo'
                );

            case 'leaf_fw_switch':
                return $leaf(
                    "🔄 **Смена программы / оболочки**\n"
                    . "• **С работающего X-DIAG на ProDiag, X-PRO5 или ADS** с сохранением прошивки: сделайте архив **одной марки** после успешной диагностики прямо из X-DIAG — без возврата к заводскому приложению и без перепрошивки.\n"
                    . "• Если прибор уже подготовлен под нужную программу — заново шить его не нужно. Смена после **Diagzone** тоже возможна (зависит от модели и целевой оболочки).\n"
                    . "• При переходе от другого продавца Diagzone понадобится новый аккаунт Diagzone (новый аккаунт CanDiag при этом не нужен).\n\n"
                    . "Подробнее: [Прошивки Thinkdiag 2, Mucar и Launch](" . self::D_FW . ")",
                    'fs'
                );

            // --- Account & transfer submenu ---
            case 'acc_menu':
                return [
                    self::pdGate(),
                    self::textWithButtons(
                        'txtAccMenu',
                        "🔐 **Логин, пароль, б/у сканеры и перенос** — выберите вопрос:",
                        [
                            self::qr('aLost', '🔎 Забыл логин или пароль', $ids['leaf_acc_lost']),
                            self::qr('aUnb', '📱 Б/у сканер / отвязка CanDiag', $ids['leaf_acc_unbind']),
                            self::qr('aMove', '📲 Перенос на новый телефон', $ids['leaf_acc_move']),
                            self::qr('aBk', '⬅️ В меню', $ids['main_menu_p1']),
                        ]
                    ),
                ];

            case 'leaf_acc_lost':
                return $leaf(
                    "🔎 **Забыл логин или пароль / восстановление доступа**\n"
                    . "• Проверьте письмо на почте или тот чат, в котором оформляли активацию.\n"
                    . "• У **Diagzone** логином может быть **серийный номер с суффиксом**, а не e-mail. У **CanDiag** — отдельный личный аккаунт (отказ входа в CanDiag под данными Diagzone не означает, что пароль Diagzone неверный).\n"
                    . "• Если данные от выданного нами аккаунта не нашлись — напишите **программу** и **12-значный серийный номер** прибора (**пароль в чат писать не нужно**).\n\n"
                    . "Подробнее: [FAQ по подпискам и аккаунту](" . self::D_FAQ . ")",
                    'al'
                );

            case 'leaf_acc_unbind':
                return $leaf(
                    "📱 **Б/у сканер и отвязка адаптера в CanDiag**\n"
                    . "• Заводские аккаунты **Launch / Thinkcar / Mucar / Autel** мы не восстанавливаем и не отвязываем — при желании на совместимый сканер можно оформить стороннюю оболочку.\n"
                    . "• Если продаёте или передаёте прибор новому владельцу, в **CanDiag** нужно предварительно отвязать адаптер от своей учётной записи по инструкции ниже.\n\n"
                    . "Подробнее: [Как отвязать адаптер CanDiag](" . self::D_UNBIND . ")",
                    'au'
                );

            case 'leaf_acc_move':
                return $leaf(
                    "📲 **Перенос на новый телефон или планшет**\n"
                    . "• Установите ту же программу (для Diagzone — можно сразу CanDiag) и войдите под **теми же учётными данными**; заново покупать подписку не требуется, пока она действует.\n"
                    . "• Проверить срок подписки можно в приложении: **Настройки → Профиль → «Период бесплатных обновлений»**.\n"
                    . "• Для **X-DIAG, ProDiag, X-PRO5 и ADS** при истёкшей подписке вход на новом устройстве будет закрыт — заранее сохраняйте резервную копию скачанных марок.\n\n"
                    . "Подробнее: [Как пользоваться DiagZone и оболочками](" . self::D_WORKFLOW . ")",
                    'am'
                );

            // --- Issues submenu ---
            case 'issue_menu':
                return [
                    self::pdGate(),
                    self::textWithButtons(
                        'txtIssMenu',
                        "🛠 **Ошибки и сбои в работе** — выберите симптом:",
                        [
                            self::qr('iVpn', '🌐 Сбой сети / марки / VPN', $ids['leaf_issue_vpn']),
                            self::qr('iFw', '⚙️ Ошибка прошивки (15 мин)', $ids['leaf_issue_fw']),
                            self::qr('iHay', '📄 Белый экран HaynesPro', $ids['leaf_issue_haynes']),
                            self::qr('iDis', '⚠️ Disaccording / вылет / связь', $ids['leaf_issue_disacc']),
                            self::qr('iOth', '💬 Другая проблема (Смарти)', $ids['leaf_issue_other']),
                            self::qr('iBk', '⬅️ В меню', $ids['main_menu_p1']),
                        ]
                    ),
                ];

            case 'leaf_issue_vpn':
                return $leaf(
                    "🌐 **Сбой сети / нет входа / не скачиваются марки (VPN)**\n"
                    . "• Серверы диагностических программ могут ограничиваться российскими провайдерами. Включите **VPN непосредственно на самом устройстве с приложением** (при обычной раздаче Wi-Fi VPN телефона на планшет не передаётся).\n"
                    . "• В **CanDiag** при ошибке сети переключите сервер: **Настройки → О программе → Сервер** (с «Автоматически» на другой вариант).\n"
                    . "• Для **X-DIAG / ProDiag / X-PRO5 / ADS** также проверьте, не истёк ли срок подписки в профиле.\n\n"
                    . "Подробнее: [FAQ по подпискам и ошибкам сети](" . self::D_FAQ . ")",
                    'iv'
                );

            case 'leaf_issue_fw':
                return $leaf(
                    "⚙️ **Ошибка обновления микропрограммы («Подождите 15 минут»)**\n"
                    . "• Если **Diagzone** пишет «Обновление не удалось» или «Подождите 15 минут»:\n"
                    . "  1. Установите **CanDiag** и нажмите **«Войти по прибору»** (при ошибке сети переключите сервер в «Настройки → О программе → Сервер»).\n"
                    . "  2. Обновите микропрограмму внутри CanDiag.\n"
                    . "  3. Вернитесь в **Diagzone** для активации подписки — повторная прошивка не понадобится.\n"
                    . "• Для других программ (ProDiag, X-PRO5, X-DIAG, ADS) опишите модель прибора и текст ошибки — порядок отличается.\n\n"
                    . "Подробнее: [CanDiag и обновление микропрограммы](" . self::D_CANDIAG . ")",
                    'if'
                );

            case 'leaf_issue_haynes':
                return $leaf(
                    "📄 **Белый экран или зависание HaynesPro в ProDiag**\n"
                    . "• База **HaynesPro** уже входит в полный тариф **ProDiag** (дополнительно покупать её не нужно). Для загрузки схем и картинок требуется **постоянный интернет**.\n"
                    . "• При белом экране включите **VPN непосредственно на самом устройстве** с приложением: смена Wi-Fi на мобильную сеть сама по себе не исключает ограничение доступа к серверам базы.\n"
                    . "• Если и с VPN на устройстве экран остаётся пустым — напишите сюда, проверим дальше.\n\n"
                    . "Подробнее: [FAQ: доступ к HaynesPro](" . self::D_FAQ . ")",
                    'ih'
                );

            case 'leaf_issue_disacc':
                return $leaf(
                    "⚠️ **Ошибка Disaccording, вылет справочника или сбой связи**\n"
                    . "• **Disaccording:** сверьте серийный номер и привязку аккаунта → проверьте VPN/другую сеть → повторно скачайте **именно проблемную марку** (и отдельно **EOBD** для сравнения) → при необходимости очистите данные приложения.\n"
                    . "• **Вылет справочника (DTC Info, Technology Handbook) или отчёта:** сначала проверьте приложение и сеть — без признаков сбоя связи микропрограмму не восстанавливайте.\n"
                    . "• Пришлите скриншот ошибки, модель прибора и программу — Смарти подскажет точный следующий шаг.\n\n"
                    . "Подробнее: [FAQ по подпискам и ошибкам](" . self::D_FAQ . ")",
                    'id'
                );

            case 'leaf_issue_other':
                return [
                    self::pdGate(),
                    self::textWithButtons(
                        'txtOth',
                        "💬 **Опишите проблему Смарти**\nНапишите одним сообщением (можно прикрепить скриншот):\n• Модель прибора и 12-значный серийник (если нужен)\n• Название программы и версию ОС\n• На каком шаге возникает сбой и точный текст ошибки",
                        [
                            self::qr('othBack', '⬅️ В меню', $ids['main_menu_p1']),
                            self::qr('othHuman', '👨‍💻 Позвать специалиста', $ids['to_human']),
                        ]
                    ),
                ];

            // --- Ozon-style feedback & AI reply wrapper (100% native) ---
            case 'helped':
                return [
                    self::pdGate(),
                    self::plainText(
                        'txtHelped',
                        '✅ Рады, что помогло! Если появятся новые вопросы — просто напишите сюда или отправьте слово «Меню».',
                        ['ignore_rest_api' => true]
                    ),
                ];

            case 'not_helped':
                return [
                    self::pdGate(),
                    self::textWithButtons(
                        'txtNotHelped',
                        'Жаль, что ответ не закрыл вопрос. Выберите подходящий вариант — помогу точнее или подключу специалиста:',
                        [
                            self::qr('nhMenu', '📋 Выбрать тему в меню', $ids['main_menu_p1']),
                            self::qr('nhAi', '✍️ Уточнить вопрос / фото', $ids['to_ai_clarify']),
                            self::qr('nhHuman', '👨‍💻 Позвать специалиста', $ids['to_human']),
                        ],
                        ['ignore_rest_api' => true]
                    ),
                ];

            case 'to_ai_clarify':
                return [
                    self::pdGate(),
                    self::plainText(
                        'txtClarify',
                        '✍️ Напишите подробнее, что именно не получилось, или прикрепите скриншот — Смарти разберёт конкретно ваш случай.',
                        ['ignore_rest_api' => true]
                    ),
                ];

            case 'to_human':
                return [
                    self::pdGate(),
                    self::predefined('callOp', self::OPERATOR_TRIGGER_ID),
                ];

            case 'ai_reply_feedback':
                return [
                    self::textWithButtons(
                        'aiFbText',
                        '{content_1}',
                        [
                            self::qr('aiOk', '✅ Помогло', $ids['helped']),
                            self::qr('aiBad', '👎 Ответ не помог', $ids['not_helped']),
                            self::qr('aiMenu', '📋 Меню тем', $ids['main_menu_p1']),
                        ],
                        ['hide_on_next' => true, 'channel_send' => true, 'ignore_rest_api' => false]
                    ),
                    [
                        '_id' => 'followupCheck',
                        'type' => 'conditions',
                        'content' => [
                            'text' => '',
                            'conditions' => [
                                [
                                    '_id' => 'followupCheck0',
                                    'type' => 'condition',
                                    'content' => ['field' => '', 'comp' => 'eq', 'val' => '1', 'attr' => 'smarty_ai_pending'],
                                ],
                            ],
                            'attr_options' => [
                                'continue_all' => false,
                                'callback_match' => (string)self::FOLLOWUP_TRIGGER_ID,
                                'callback_unmatch' => '',
                                'log_matched' => false,
                                'log_un_matched' => false,
                            ],
                        ],
                    ],
                ];
        }

        throw new RuntimeException('Unknown trigger key: ' . $key);
    }

    public static function patchEntryTrigger(int $tid, array $actions, array $ids): array
    {
        if ($tid === self::CONSENT_OK_TRIGGER_ID) {
            foreach ($actions as &$a) {
                if (($a['_id'] ?? '') === 'pdAgreeText' && ($a['type'] ?? '') === 'text') {
                    $a['content']['text'] = '✅ Спасибо, согласие получено. Выберите нужную тему (стр. 1/2) или напишите ваш вопрос:';
                    $a['content']['attr_options'] = [
                        'ignore_rest_api' => true,
                        'channel_send' => true,
                        'hide_on_next' => true,
                    ];
                    $a['content']['quick_replies'] = self::mainMenuPage1Buttons($ids, 'c');
                }
            }
            unset($a);
            return $actions;
        }

        if ($tid === self::GREETING_TRIGGER_ID || $tid === self::WIDGET_GREETING_TRIGGER_ID) {
            $prefix = $tid === self::GREETING_TRIGGER_ID ? 'g' : 'wg';
            foreach ($actions as &$a) {
                if (($a['type'] ?? '') === 'text') {
                    $a['content']['attr_options'] = array_merge(
                        is_array($a['content']['attr_options'] ?? null) ? $a['content']['attr_options'] : [],
                        ['channel_send' => true, 'hide_on_next' => true, 'ignore_rest_api' => false]
                    );
                    $a['content']['quick_replies'] = self::mainMenuPage1Buttons($ids, $prefix);
                }
            }
            unset($a);
            return $actions;
        }

        if ($tid === self::AI_REPLY_TRIGGER_ID) {
            // Pure native conditions — zero custom PHP provider calls.
            $actions = array_values(array_filter($actions, fn($a) => ($a['_id'] ?? '') !== 'sdAiFeedbackCheck'));
            $check = [
                '_id' => 'sdAiFeedbackCheck',
                'type' => 'conditions',
                'content' => [
                    'text' => '',
                    'conditions' => [
                        [
                            '_id' => 'sdAiFbNoOrder',
                            'type' => 'condition',
                            'content' => ['field' => '', 'attr' => 'sd_order_pending', 'comp' => 'neq', 'val' => '1'],
                        ],
                        [
                            '_id' => 'sdAiFbNoPending',
                            'type' => 'condition',
                            'content' => ['field' => '', 'attr' => 'smarty_ai_pending', 'comp' => 'neq', 'val' => '1'],
                        ],
                        [
                            '_id' => 'sdAiFbSubstantive',
                            'type' => 'condition',
                            'content' => ['field' => '', 'attr' => '{content_1}', 'comp' => 'like', 'val' => self::AI_SUBSTANTIVE_REGEX],
                        ],
                        [
                            '_id' => 'sdAiFbNotShortQ',
                            'type' => 'condition',
                            'content' => ['field' => '', 'attr' => '{content_1}', 'comp' => 'notlike', 'val' => self::AI_SHORT_QUESTION_REGEX],
                        ],
                    ],
                    'attr_options' => [
                        'continue_all' => false,
                        'callback_match' => (string)$ids['ai_reply_feedback'],
                        'callback_unmatch' => '',
                        'log_matched' => false,
                        'log_un_matched' => false,
                    ],
                ],
            ];
            $out = [];
            $inserted = false;
            foreach ($actions as $a) {
                if (!$inserted && ($a['type'] ?? '') === 'text') {
                    $out[] = $check;
                    $inserted = true;
                }
                $out[] = $a;
            }
            if (!$inserted) {
                $out[] = $check;
            }
            return $out;
        }

        throw new RuntimeException('Unexpected entry trigger id: ' . $tid);
    }

    public static function connectDb(): PDO
    {
        $settings = include dirname(__DIR__, 3) . '/settings/settings.ini.php';
        $db = $settings['settings']['db'];
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $db['host'], $db['port'] ?? 3306, $db['database']);
        return new PDO($dsn, $db['user'], $db['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    public static function run(string $mode, ?string $rollbackPath = null): void
    {
        $pdo = self::connectDb();

        if ($mode === 'rollback') {
            if (!$rollbackPath || !is_file($rollbackPath)) {
                throw new RuntimeException('Missing rollback receipt file');
            }
            $receipt = json_decode(file_get_contents($rollbackPath), true, 512, JSON_THROW_ON_ERROR);
            $pdo->beginTransaction();
            try {
                foreach ($receipt['before_triggers'] as $tid => $row) {
                    $st = $pdo->prepare('UPDATE lh_generic_bot_trigger SET actions = :actions WHERE id = :id AND bot_id = :bot');
                    $st->execute([':actions' => $row['actions'], ':id' => (int)$tid, ':bot' => self::BOT_ID]);
                }
                $createdIds = array_values($receipt['created_triggers'] ?? []);
                if ($createdIds) {
                    $ph = implode(',', array_fill(0, count($createdIds), '?'));
                    $st = $pdo->prepare("DELETE FROM lh_generic_bot_trigger WHERE bot_id = ? AND id IN ($ph)");
                    $st->execute(array_merge([self::BOT_ID], $createdIds));
                }
                if (!empty($receipt['created_group_id'])) {
                    $st = $pdo->prepare('DELETE FROM lh_generic_bot_group WHERE bot_id = ? AND id = ?');
                    $st->execute([self::BOT_ID, (int)$receipt['created_group_id']]);
                }
                $pdo->commit();
                echo "Rollback complete from {$rollbackPath}\n";
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            return;
        }

        $pdo->beginTransaction();
        try {
            // Find or create group
            $st = $pdo->prepare('SELECT id FROM lh_generic_bot_group WHERE bot_id = :bot AND name = :name LIMIT 1');
            $st->execute([':bot' => self::BOT_ID, ':name' => self::GROUP_NAME]);
            $groupId = (int)($st->fetchColumn() ?: 0);
            $createdGroupId = 0;
            if ($groupId === 0) {
                $ins = $pdo->prepare('INSERT INTO lh_generic_bot_group (name, bot_id, pos, is_collapsed) VALUES (:name, :bot, 120, 0)');
                $ins->execute([':name' => self::GROUP_NAME, ':bot' => self::BOT_ID]);
                $groupId = (int)$pdo->lastInsertId();
                $createdGroupId = $groupId;
            }

            // Snapshot previous group triggers before cleanup
            $st = $pdo->prepare('SELECT id, name, actions FROM lh_generic_bot_trigger WHERE bot_id = :bot AND group_id = :gid ORDER BY id');
            $st->execute([':bot' => self::BOT_ID, ':gid' => $groupId]);
            $prevGroupTriggers = $st->fetchAll();

            $defs = self::triggerDefs();
            $ids = [];
            $createdTriggers = [];
            $keepNames = array_flip(array_values($defs));

            // Remove stale triggers inside this group that are no longer in triggerDefs
            $removedTriggers = [];
            foreach ($prevGroupTriggers as $row) {
                if (!isset($keepNames[$row['name']])) {
                    $del = $pdo->prepare('DELETE FROM lh_generic_bot_trigger WHERE id = :id AND bot_id = :bot AND group_id = :gid');
                    $del->execute([':id' => (int)$row['id'], ':bot' => self::BOT_ID, ':gid' => $groupId]);
                    $removedTriggers[] = ['id' => (int)$row['id'], 'name' => $row['name']];
                }
            }

            // Pass 1: reuse existing trigger IDs by exact name or insert new ones
            foreach ($defs as $key => $name) {
                $st = $pdo->prepare('SELECT id FROM lh_generic_bot_trigger WHERE bot_id = :bot AND group_id = :gid AND name = :name LIMIT 1');
                $st->execute([':bot' => self::BOT_ID, ':gid' => $groupId, ':name' => $name]);
                $tid = (int)($st->fetchColumn() ?: 0);
                if ($tid === 0) {
                    $ins = $pdo->prepare('INSERT INTO lh_generic_bot_trigger (name, actions, group_id, bot_id, `default`, default_unknown, default_always, as_argument, in_progress, default_unknown_btn, pos) VALUES (:name, :actions, :gid, :bot, 0, 0, 0, 0, 0, 0, 0)');
                    $ins->execute([':name' => $name, ':actions' => '[]', ':gid' => $groupId, ':bot' => self::BOT_ID]);
                    $tid = (int)$pdo->lastInsertId();
                    $createdTriggers[$key] = $tid;
                }
                $ids[$key] = $tid;
            }

            // Pass 2: populate trigger actions
            foreach ($defs as $key => $name) {
                $actions = self::buildActions($key, $ids);
                $upd = $pdo->prepare('UPDATE lh_generic_bot_trigger SET actions = :actions WHERE id = :id');
                $upd->execute([':actions' => self::encode($actions), ':id' => $ids[$key]]);
            }

            // Backup & patch entry triggers (#2087, #2038, #2166, #2031)
            $entryIds = [
                self::CONSENT_OK_TRIGGER_ID,
                self::GREETING_TRIGGER_ID,
                self::WIDGET_GREETING_TRIGGER_ID,
                self::AI_REPLY_TRIGGER_ID,
            ];
            $beforeTriggers = [];
            foreach ($entryIds as $tid) {
                $st = $pdo->prepare('SELECT id, name, actions FROM lh_generic_bot_trigger WHERE id = :id AND bot_id = :bot FOR UPDATE');
                $st->execute([':id' => $tid, ':bot' => self::BOT_ID]);
                $row = $st->fetch();
                if (!$row) {
                    throw new RuntimeException("Missing entry trigger #{$tid}");
                }
                $beforeTriggers[(string)$tid] = ['name' => $row['name'], 'actions' => $row['actions']];
                $decoded = json_decode($row['actions'], true, 512, JSON_THROW_ON_ERROR);
                $patched = self::patchEntryTrigger($tid, $decoded, $ids);
                $upd = $pdo->prepare('UPDATE lh_generic_bot_trigger SET actions = :actions WHERE id = :id AND bot_id = :bot');
                $upd->execute([':actions' => self::encode($patched), ':id' => $tid, ':bot' => self::BOT_ID]);
            }

            // Strict sanity checks: label <= 32, buttons per screen <= 7, no forbidden words, no SmartiMenu PHP refs
            foreach ($ids as $key => $tid) {
                $st = $pdo->prepare('SELECT actions FROM lh_generic_bot_trigger WHERE id = :id');
                $st->execute([':id' => $tid]);
                $raw = (string)$st->fetchColumn();
                if (str_contains($raw, 'smarti_record_menu_event') || str_contains($raw, 'smarti_should_show_feedback_btns')) {
                    throw new RuntimeException("Forbidden PHP validation_event in {$key}");
                }
                $acts = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                foreach ($acts as $a) {
                    $qrs = $a['content']['quick_replies'] ?? [];
                    if (count($qrs) > 7) {
                        throw new RuntimeException("Too many buttons on one screen ({$key}): " . count($qrs));
                    }
                    foreach ($qrs as $qr) {
                        $label = (string)($qr['content']['name'] ?? '');
                        if (mb_strlen($label, 'UTF-8') > 32) {
                            throw new RuntimeException("Button label too long ({$key}): {$label} (" . mb_strlen($label, 'UTF-8') . ")");
                        }
                    }
                    $txt = (string)($a['content']['text'] ?? '');
                    if (preg_match('/\b(?:взлом|кряк|crack|keygen|кейген|генератор ключей)\b/iu', $txt)) {
                        throw new RuntimeException("Forbidden word in text ({$key})");
                    }
                }
            }

            if ($mode === 'apply') {
                $dir = '/root/lhc-production-backups/menu-native-' . date('Ymd-His');
                if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
                    throw new RuntimeException('Cannot create backup dir: ' . $dir);
                }
                $receiptPath = $dir . '/native-menu-receipt.json';
                $receipt = [
                    'created_at' => date('c'),
                    'group_id' => $groupId,
                    'created_group_id' => $createdGroupId,
                    'removed_triggers' => $removedTriggers,
                    'trigger_ids' => $ids,
                    'created_triggers' => $createdTriggers,
                    'before_triggers' => $beforeTriggers,
                ];
                file_put_contents($receiptPath, self::encode($receipt));
                chmod($receiptPath, 0600);
                $pdo->commit();
                echo "APPLIED! Group ID={$groupId}, triggers=" . count($ids) . ", removed=" . count($removedTriggers) . "\n";
                echo "Receipt: {$receiptPath}\n";
            } else {
                $pdo->rollBack();
                echo "PREVIEW OK (rolled back). Group ID={$groupId}, triggers=" . count($ids) . ", would remove=" . count($removedTriggers) . "\n";
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (php_sapi_name() === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    $mode = 'preview';
    $rollback = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') {
            $mode = 'apply';
        } elseif ($arg === '--preview') {
            $mode = 'preview';
        } elseif (str_starts_with($arg, '--rollback=')) {
            $mode = 'rollback';
            $rollback = substr($arg, strlen('--rollback='));
        }
    }
    SmartiMenuNativeMigration::run($mode, $rollback);
}
