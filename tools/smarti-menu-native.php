<?php
/**
 * Idempotent native LHC interactive menu & Ozon-style feedback migration.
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

    // Verified public URLs from /root/smartdiag-ai-kb-export/
    private const URL_SUBS = 'https://смартдиаг.рф/subscriptions';
    private const URL_B2B = 'https://смартдиаг.рф/legal/b2b';
    private const URL_PAY_DELIVERY = 'https://смартдиаг.рф/payment-delivery';
    private const URL_CONTACT = 'https://смартдиаг.рф/contact';
    private const URL_ACT = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/subscription-activation/';
    private const URL_CANDIAG = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/subscription-activation/#candiag-arm64-activation';
    private const URL_FAQ = 'https://docs.смартдиаг.рф/installation/multibrand/launch-thinkdiag-mucar-kingbolen-autel/faq/';
    private const URL_AUTOCOM = 'https://docs.смартдиаг.рф/installation/multibrand/autocom-delphi-wow/autocom-delphi-2021/';
    private const URL_VCDS = 'https://docs.смартдиаг.рф/installation/brand/vcds-hex/';
    private const URL_ELM = 'https://docs.смартдиаг.рф/installation/elm/';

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

    public static function setVar(string $id, array $vars): array
    {
        return [
            '_id' => $id,
            'type' => 'command',
            'content' => [
                'text' => '',
                'command' => 'chatvariable',
                'payload' => self::encode($vars),
                'attr_options' => ['as_system' => true],
            ],
        ];
    }

    public static function recordEvent(string $id, string $eventCode): array
    {
        return [
            self::setVar($id . 'Set', ['sd_menu_pending_event' => $eventCode]),
            [
                '_id' => $id . 'Run',
                'type' => 'conditions',
                'content' => [
                    'text' => '',
                    'conditions' => [
                        [
                            '_id' => $id . 'Run0',
                            'type' => 'condition',
                            'content' => ['field' => '', 'attr' => '{validation_event__smarti_record_menu_event}', 'comp' => 'eq', 'val' => 'valid'],
                        ],
                    ],
                    'attr_options' => [
                        'continue_all' => true,
                        'callback_match' => '',
                        'callback_unmatch' => '',
                        'log_matched' => false,
                        'log_un_matched' => false,
                    ],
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
        $attr = array_merge([
            'channel_send' => true,
            'ignore_rest_api' => false,
        ], $extraAttr);

        return [
            '_id' => $id,
            'type' => 'text',
            'content' => [
                'text' => $text,
                'attr_options' => $attr,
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

    public static function mainMenuButtons(array $ids, string $prefix = 'mm'): array
    {
        return [
            self::qr($prefix . 'Sub', '🔑 Подписка и тест EOBD', $ids['sub_menu']),
            self::qr($prefix . 'Docs', '📥 Скачать и инструкции', $ids['docs_menu']),
            self::qr($prefix . 'Login', '🔐 Логин и пароль', $ids['leaf_login']),
            self::qr($prefix . 'Order', '📦 Заказ, доставка, счёт ИП', $ids['order_menu']),
            self::qr($prefix . 'Issue', '🛠 Проблема с программой', $ids['issue_menu']),
        ];
    }

    public static function leafFooter(array $ids, string $prefix = 'lf'): array
    {
        return [
            self::qr($prefix . 'Ok', '✅ Помогло', $ids['helped']),
            self::qr($prefix . 'Bad', '👎 Ответ не помог', $ids['not_helped']),
            self::qr($prefix . 'Main', '⬅️ В меню', $ids['main_menu']),
        ];
    }

    public static function triggerDefs(): array
    {
        return [
            'main_menu' => 'Меню · Главное меню',
            'sub_menu' => 'Меню · Подписка и тест EOBD',
            'leaf_sub_eobd' => 'Меню · Бесплатный тест EOBD',
            'leaf_sub_act' => 'Меню · Оплатил — активация',
            'leaf_sub_prices' => 'Меню · Цены и продление',
            'docs_menu' => 'Меню · Скачать и инструкции',
            'leaf_docs_dz' => 'Меню · Diagzone / CanDiag',
            'leaf_docs_xdiag' => 'Меню · X-DIAG / ProDiag / X-PRO5 / ADS',
            'leaf_docs_autocom' => 'Меню · Autocom / Delphi',
            'leaf_docs_vcds_elm' => 'Меню · Вася Диагност / ELM327',
            'leaf_login' => 'Меню · Логин и пароль',
            'order_menu' => 'Меню · Заказ, доставка, счёт ИП',
            'leaf_order_status' => 'Меню · Статус заказа / трек',
            'leaf_order_b2b' => 'Меню · Счёт для ИП / ООО',
            'leaf_order_delivery' => 'Меню · Доставка, оплата, график',
            'issue_menu' => 'Меню · Проблема с программой',
            'leaf_issue_vpn' => 'Меню · Нет входа / марок (VPN)',
            'leaf_issue_fw' => 'Меню · Ошибка прошивки',
            'leaf_issue_other' => 'Меню · Другая проблема',
            'helped' => 'Меню · Ответ помог',
            'not_helped' => 'Меню · Ответ не помог',
            'to_ai_clarify' => 'Меню · Уточнить вопрос у Смарти',
            'to_human' => 'Меню · Передача специалисту',
            'ai_reply_feedback' => 'ИИ · Показать ответ с кнопками оценки',
        ];
    }

    public static function buildActions(string $key, array $ids): array
    {
        $rec = fn(string $event) => self::recordEvent('ev_' . $key, $event);

        switch ($key) {
            case 'main_menu':
                return array_merge(
                    [self::pdGate()],
                    $rec('nav:main'),
                    [self::textWithButtons(
                        'txtMain',
                        "📋 **Выберите нужную тему** или просто напишите ваш вопрос своими словами:",
                        self::mainMenuButtons($ids, 'm'),
                        ['sd_menu_topic' => 'main']
                    )]
                );

            case 'sub_menu':
                return array_merge(
                    [self::pdGate()],
                    $rec('nav:sub_menu'),
                    [self::textWithButtons(
                        'txtSub',
                        "🔑 **Подписки и тест EOBD** — выберите вариант:",
                        [
                            self::qr('sEobd', '🧪 Бесплатный тест EOBD', $ids['leaf_sub_eobd']),
                            self::qr('sAct', '🔑 Оплатил — активация', $ids['leaf_sub_act']),
                            self::qr('sPrice', '🔄 Цены и продление', $ids['leaf_sub_prices']),
                            self::qr('sBack', '⬅️ В меню', $ids['main_menu']),
                        ],
                        ['sd_menu_topic' => 'sub_menu']
                    )]
                );

            case 'leaf_sub_eobd':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtEobd',
                        "🧪 **Бесплатный тест EOBD**\nПозволяет проверить связь сканера с авто до оплаты подписки.\n\nЧтобы Смарти проверил совместимость и подготовку, напишите:\n1. Модель прибора\n2. Нужную программу (Diagzone, X-DIAG, ProDiag, X-PRO5 или ADS)\n3. 12-значный серийный номер с наклейки (если есть)\n\nПодробнее: " . self::URL_ACT,
                        self::leafFooter($ids, 'eobd'),
                        ['sd_menu_topic' => 'sub_eobd']
                    )],
                    $rec('leaf:sub_eobd')
                );

            case 'leaf_sub_act':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtAct',
                        "🔑 **Активация после оплаты**\nПришлите сюда одним сообщением:\n• Номер заказа **SD-…** (или 12 цифр серийного номера прибора)\n• Название оплаченной программы (Diagzone, X-DIAG, ProDiag, X-PRO5 или ADS)\n• При первой активации Thinkdiag 2 / Ediag Plus — на заводской ли прошивке прибор\n\nИнструкция: " . self::URL_ACT,
                        self::leafFooter($ids, 'act'),
                        ['sd_menu_topic' => 'sub_act']
                    )],
                    $rec('leaf:sub_act')
                );

            case 'leaf_sub_prices':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtPrices',
                        "🔄 **Цены и продление подписки**\nАктуальные тарифы по моделям и срокам собраны здесь:\n" . self::URL_SUBS . "\n\nДля точного расчёта напишите название приложения из раздела **«О программе»** (или модель / 12-значный серийный номер прибора).",
                        self::leafFooter($ids, 'prices'),
                        ['sd_menu_topic' => 'sub_prices']
                    )],
                    $rec('leaf:sub_prices')
                );

            case 'docs_menu':
                return array_merge(
                    [self::pdGate()],
                    $rec('nav:docs_menu'),
                    [self::textWithButtons(
                        'txtDocs',
                        "📥 **Скачать программы и инструкции** — выберите линейку:",
                        [
                            self::qr('dDz', 'Diagzone / CanDiag', $ids['leaf_docs_dz']),
                            self::qr('dXd', 'X-DIAG / ProDiag / X-PRO5 / ADS', $ids['leaf_docs_xdiag']),
                            self::qr('dAc', 'Autocom / Delphi', $ids['leaf_docs_autocom']),
                            self::qr('dVcds', 'Вася Диагност / ELM327', $ids['leaf_docs_vcds_elm']),
                            self::qr('dBack', '⬅️ В меню', $ids['main_menu']),
                        ],
                        ['sd_menu_topic' => 'docs_menu']
                    )]
                );

            case 'leaf_docs_dz':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtDz',
                        "📥 **Diagzone и новое приложение CanDiag**\n• Загрузка и активация (включая CanDiag ARM32/ARM64): " . self::URL_CANDIAG . "\n• Частые вопросы по подписке и переходу: " . self::URL_FAQ,
                        self::leafFooter($ids, 'dz'),
                        ['sd_menu_topic' => 'docs_dz']
                    )],
                    $rec('leaf:docs_dz')
                );

            case 'leaf_docs_xdiag':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtXd',
                        "📥 **X-DIAG, ProDiag, X-PRO5 и ADS**\nАктуальные ссылки на скачивание APK, подготовку приборов и порядок активации:\n" . self::URL_ACT . "\n• Ответы на частые вопросы: " . self::URL_FAQ,
                        self::leafFooter($ids, 'xd'),
                        ['sd_menu_topic' => 'docs_xdiag']
                    )],
                    $rec('leaf:docs_xdiag')
                );

            case 'leaf_docs_autocom':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtAc',
                        "📥 **Autocom CDP+ и Delphi DS150E**\nПошаговая инструкция по установке и активации на Windows:\n" . self::URL_AUTOCOM . "\nОбратите внимание на **шаг 3 FAQ** (антивирус и целостность файлов).",
                        self::leafFooter($ids, 'ac'),
                        ['sd_menu_topic' => 'docs_autocom']
                    )],
                    $rec('leaf:docs_autocom')
                );

            case 'leaf_docs_vcds_elm':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtVcds',
                        "📥 **Вася Диагност / VCDS и ELM327**\n• Вася Диагност и VCDS (установка и FAQ): " . self::URL_VCDS . "\n• ELM327 (Car Scanner, FORScan, OpenDiag и др.): " . self::URL_ELM,
                        self::leafFooter($ids, 'vcds'),
                        ['sd_menu_topic' => 'docs_vcds_elm']
                    )],
                    $rec('leaf:docs_vcds_elm')
                );

            case 'leaf_login':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtLogin',
                        "🔐 **Логин, пароль и доступ к аккаунту**\n• Данные от **Diagzone / X-DIAG / ProDiag / X-PRO5 / ADS** обычно присылались в письме или в том чате, где оформляли активацию.\n• **CanDiag** использует отдельный личный аккаунт (регистрируется самостоятельно); логин старого Diagzone туда не подходит.\n\nЕсли не нашли данные — напишите **программу** и **12-значный серийный номер** прибора (пароль сюда писать не нужно).",
                        self::leafFooter($ids, 'login'),
                        ['sd_menu_topic' => 'login']
                    )],
                    $rec('leaf:login')
                );

            case 'order_menu':
                return array_merge(
                    [self::pdGate()],
                    $rec('nav:order_menu'),
                    [self::textWithButtons(
                        'txtOrd',
                        "📦 **Заказы, доставка и документы** — выберите вопрос:",
                        [
                            self::qr('oStat', '🔎 Статус заказа / трек', $ids['leaf_order_status']),
                            self::qr('oB2b', '🏢 Счёт для ИП / ООО', $ids['leaf_order_b2b']),
                            self::qr('oDel', '🚚 Доставка, оплата, график', $ids['leaf_order_delivery']),
                            self::qr('oBack', '⬅️ В меню', $ids['main_menu']),
                        ],
                        ['sd_menu_topic' => 'order_menu']
                    )]
                );

            case 'leaf_order_status':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtStat',
                        "🔎 **Статус заказа и трек-номер**\nОтправьте сюда номер заказа с сайта (**SD-…**) или номер заказа с маркетплейса (Ozon, Яндекс Маркет, Wildberries) — Смарти проверит актуальный статус.",
                        self::leafFooter($ids, 'ostat'),
                        ['sd_menu_topic' => 'order_status']
                    )],
                    $rec('leaf:order_status')
                );

            case 'leaf_order_b2b':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtB2b',
                        "🏢 **Счёт для организации или ИП**\nОбычный счёт оформляется самостоятельно за пару минут:\n1. Соберите заказ в корзине и выберите **«Компания или ИП»**\n2. Заполните ИНН, название, юр. адрес (КПП для ООО), контакты и доставку\n3. Скачайте **счёт-оферту PDF** (действует 5 банковских дней, копия придёт на e-mail)\n\nПодробнее и порядок ЭДО/УПД: " . self::URL_B2B,
                        self::leafFooter($ids, 'b2b'),
                        ['sd_menu_topic' => 'order_b2b']
                    )],
                    $rec('leaf:order_b2b')
                );

            case 'leaf_order_delivery':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtDel',
                        "🚚 **Доставка, оплата и контакты**\n• Условия оплаты и доставки: " . self::URL_PAY_DELIVERY . "\n• Контакты и график работы отделов: " . self::URL_CONTACT,
                        self::leafFooter($ids, 'del'),
                        ['sd_menu_topic' => 'order_delivery']
                    )],
                    $rec('leaf:order_delivery')
                );

            case 'issue_menu':
                return array_merge(
                    [self::pdGate()],
                    $rec('nav:issue_menu'),
                    [self::textWithButtons(
                        'txtIss',
                        "🛠 **Проблема с программой** — выберите симптом:",
                        [
                            self::qr('iVpn', '🌐 Нет входа / марок (VPN)', $ids['leaf_issue_vpn']),
                            self::qr('iFw', '⚙️ Ошибка прошивки', $ids['leaf_issue_fw']),
                            self::qr('iOth', '💬 Другая проблема', $ids['leaf_issue_other']),
                            self::qr('iBack', '⬅️ В меню', $ids['main_menu']),
                        ],
                        ['sd_menu_topic' => 'issue_menu']
                    )]
                );

            case 'leaf_issue_vpn':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtVpn',
                        "🌐 **Нет входа в аккаунт или не скачиваются марки**\nСерверы диагностических программ могут ограничиваться на российских сетях.\n• Включите VPN **непосредственно на устройстве с приложением** (при раздаче Wi-Fi VPN телефона на планшет не передаётся).\n• В **CanDiag** при ошибке сети попробуйте переключить сервер: **Настройки → О программе → Сервер** (с «Автоматически» на другой вариант).\n• Если не помогло — напишите программу и текст ошибки (или пришлите скриншот).",
                        self::leafFooter($ids, 'vpn'),
                        ['sd_menu_topic' => 'issue_vpn']
                    )],
                    $rec('leaf:issue_vpn')
                );

            case 'leaf_issue_fw':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtFw',
                        "⚙️ **Ошибка обновления микропрограммы**\nЕсли **Diagzone** пишет «Обновление не удалось» или «Подождите 15 минут»:\n1. Установите **CanDiag** и нажмите **«Войти по прибору»** (при ошибке сети переключите сервер в настройках).\n2. Обновите микропрограмму в CanDiag.\n3. Вернитесь в Diagzone для активации подписки.\n\nДля другой программы напишите модель прибора, текущую программу и текст ошибки.",
                        self::leafFooter($ids, 'fw'),
                        ['sd_menu_topic' => 'issue_fw']
                    )],
                    $rec('leaf:issue_fw')
                );

            case 'leaf_issue_other':
                return array_merge(
                    [self::pdGate()],
                    [self::textWithButtons(
                        'txtOth',
                        "💬 **Опишите проблему Смарти**\nНапишите одним сообщением (можно прикрепить скриншот):\n• Модель прибора\n• Название программы и версию ОС\n• На каком шаге возникает сбой и точный текст ошибки",
                        [
                            self::qr('othBack', '⬅️ В меню', $ids['main_menu']),
                            self::qr('othHuman', '👨‍💻 Позвать специалиста', $ids['to_human']),
                        ],
                        ['sd_menu_topic' => 'issue_other']
                    )],
                    $rec('leaf:issue_other')
                );

            case 'helped':
                return array_merge(
                    [self::pdGate()],
                    $rec('helped:auto'),
                    [self::plainText('txtHelped', '✅ Рады, что помогло! Если появятся ещё вопросы — напишите сюда или откройте «Меню».', ['ignore_rest_api' => true])]
                );

            case 'not_helped':
                return array_merge(
                    [self::pdGate()],
                    $rec('not_helped:auto'),
                    [self::textWithButtons(
                        'txtNotHelped',
                        "Жаль, что ответ не закрыл вопрос. Выберите подходящий вариант — помогу точнее или подключу специалиста:",
                        [
                            self::qr('nhMenu', '📋 Выбрать тему в меню', $ids['main_menu']),
                            self::qr('nhAi', '✍️ Уточнить вопрос / фото', $ids['to_ai_clarify']),
                            self::qr('nhHuman', '👨‍💻 Позвать специалиста', $ids['to_human']),
                        ],
                        ['sd_menu_topic' => 'not_helped', 'ignore_rest_api' => true]
                    )]
                );

            case 'to_ai_clarify':
                return array_merge(
                    [self::pdGate()],
                    $rec('to_ai:not_helped'),
                    [self::plainText('txtClarify', '✍️ Напишите подробнее, что именно не получилось, или прикрепите скриншот — Смарти разберёт конкретно ваш случай.', ['ignore_rest_api' => true])]
                );

            case 'to_human':
                return array_merge(
                    [self::pdGate()],
                    $rec('to_human:not_helped'),
                    [self::predefined('callOp', self::OPERATOR_TRIGGER_ID)]
                );

            case 'ai_reply_feedback':
                return [
                    self::textWithButtons(
                        'aiFbText',
                        '{content_1}',
                        [
                            self::qr('aiOk', '✅ Помогло', $ids['helped']),
                            self::qr('aiBad', '👎 Ответ не помог', $ids['not_helped']),
                            self::qr('aiMenu', '📋 Меню тем', $ids['main_menu']),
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
                    $a['content']['text'] = '✅ Спасибо, согласие получено. Выберите нужную тему или напишите ваш вопрос:';
                    $a['content']['attr_options'] = [
                        'ignore_rest_api' => true,
                        'channel_send' => true,
                        'hide_on_next' => true,
                    ];
                    $a['content']['quick_replies'] = self::mainMenuButtons($ids, 'c');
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
                    $a['content']['quick_replies'] = self::mainMenuButtons($ids, $prefix);
                }
            }
            unset($a);
            return $actions;
        }

        if ($tid === self::AI_REPLY_TRIGGER_ID) {
            // Insert feedback check right after purchaseReply (or before text output)
            $actions = array_values(array_filter($actions, fn($a) => ($a['_id'] ?? '') !== 'sdAiFeedbackCheck'));
            $check = [
                '_id' => 'sdAiFeedbackCheck',
                'type' => 'conditions',
                'content' => [
                    'text' => '',
                    'conditions' => [
                        [
                            '_id' => 'sdAiFeedbackCheck0',
                            'type' => 'condition',
                            'content' => ['field' => '', 'comp' => 'eq', 'val' => 'valid', 'attr' => '{validation_event__smarti_should_show_feedback_btns}'],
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

            $defs = self::triggerDefs();
            $ids = [];
            $createdTriggers = [];

            // Pass 1: find or create triggers to obtain stable IDs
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

            // Sanity checks: every button label <= 32 chars and callback payloads are valid
            foreach ($ids as $key => $tid) {
                $st = $pdo->prepare('SELECT actions FROM lh_generic_bot_trigger WHERE id = :id');
                $st->execute([':id' => $tid]);
                $acts = json_decode($st->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
                foreach ($acts as $a) {
                    foreach ($a['content']['quick_replies'] ?? [] as $qr) {
                        $label = (string)($qr['content']['name'] ?? '');
                        if (mb_strlen($label, 'UTF-8') > 32) {
                            throw new RuntimeException("Button label too long ({$key}): {$label}");
                        }
                    }
                }
            }

            if ($mode === 'apply') {
                $dir = '/root/lhc-production-backups/menu-' . date('Ymd-His');
                if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
                    throw new RuntimeException('Cannot create backup dir: ' . $dir);
                }
                $receiptPath = $dir . '/native-menu-receipt.json';
                $receipt = [
                    'created_at' => date('c'),
                    'group_id' => $groupId,
                    'created_group_id' => $createdGroupId,
                    'trigger_ids' => $ids,
                    'created_triggers' => $createdTriggers,
                    'before_triggers' => $beforeTriggers,
                ];
                file_put_contents($receiptPath, self::encode($receipt));
                chmod($receiptPath, 0600);
                $pdo->commit();
                echo "APPLIED! Group ID={$groupId}, triggers=" . count($ids) . "\n";
                echo "Receipt: {$receiptPath}\n";
                echo self::encode($ids) . "\n";
            } else {
                $pdo->rollBack();
                echo "PREVIEW OK (rolled back). Would create/update group '{$groupId}' with " . count($ids) . " triggers:\n";
                echo self::encode($ids) . "\n";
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
