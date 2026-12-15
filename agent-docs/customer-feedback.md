# Обратная связь СМАРТДИАГ в LHC

Бизнес-сценарий работает штатными средствами LHC: один continuous webhook, восемь триггеров бота 121 и отдельный REST API классификации. Провайдер `SmartiFeedback` выполняет атомарные проверки состояния, квот и результата, сохраняет метаданные исходных сообщений и восстанавливает статус исходного BOT-чата под блокировкой. Последнее необходимо, поскольку callback асинхронного REST в ядре не держит общую транзакцию между проверкой и отдельной штатной командой смены статуса; иначе можно перезаписать одновременное вмешательство оператора. Провайдер не отправляет сообщения и не вызывает модель.

## Поведение

- Через 12 часов после содержательного ответа можно отправить приглашение. Сообщения очереди, шаблонные уведомления, ожидание оператора, отложенные события, занятый ассистент и явные обещания продолжить работу исключаются проверками провайдера.
- Приглашение отдельно направляет отзывы о товаре/покупке в личный кабинет маркетплейса, а замечания к инструкциям, ответам и общению — в этот чат. Посетителю предлагается ещё 12 часов на ответ.
- На время ожидания обратной связи чат ассистента переходит из BOT(5) в ACTIVE(1). Бот 121 и владелец сохраняются; обычный AI-вход не запускается параллельно с классификатором. Чат человека остаётся ACTIVE с прежним владельцем.
- Ответ классифицируется отдельным native REST. Только чистый отзыв получает одно «Спасибо…». Через 60 секунд тишины штатная команда `closechat` завершает чат. Финальная проверка под блокировкой отменяет закрытие при новом сообщении или вмешательстве оператора.
- Вопрос, смешанный отзыв, неопределённость, ошибка API, невалидный JSON и превышение квоты возвращают исходный сценарий помощи. Провайдер атомарно восстанавливает BOT(5), затем штатный триггер повторно проверяет актуальный статус и продолжает исходный 2033; чат человека при сохранённом ACTIVE(1) продолжает 2057. Устаревший callback повторяет классификацию только в фазе `waiting`, а после закрытия или уже завершённой классификации ничего не отправляет.
- При отсутствии ответа закрытие наступает не раньше максимума из «содержательный ответ + 24 часа» и «реально отправленное приглашение + 12 часов». Сбой приглашения или потерянный запрос классификации восстанавливают помощь после 90 секунд. Если посетитель после приглашения ничего не писал, восстановление BOT-статуса не запускает старый вопрос повторно.
- Не более одного приглашения на чат и трёх запросов классификации. В запрос попадает до восьми новых сообщений посетителя, до 8000 символов суммарно и ограниченный контекст ответа. Медиа и слишком большой пакет возвращаются обычной поддержке.

## Область действия

Отделы 1, 2, 8, 13, 14, 15, сайт и штатные Telegram/MAX incoming-каналы. Партнёрский отдел 6 и темы 15/21/22 исключены. В провайдере отдел 4 разрешён исключительно для синтетических проверок; штатный timer webhook его не выбирает.

Входящие вебхуки не дублируются: в 2057 добавлен префикс проверки обратной связи, затем полностью сохранены исходные продажи/график/уведомления. В pending-триггере 2056 добавлена отмена старого состояния обратной связи, после чего выполняется прежнее уведомление ожидания.

В автоответчиках 15/16/21 отключается только `wait_timeout_reply_1` — прежнее напоминание отвеченному посетителю через сутки. Ожидание оператора, его напоминания и все остальные поля сохраняются. Общие таймеры ядра не меняются: BOT 24 часа от последнего посетителя, ACTIVE 48 часов, PENDING 7 дней остаются резервной политикой. До отправки нового приглашения резервный таймер ядра может сработать раньше; точной гарантии 24 часов от ответа для таких старых чатов нет.

## Контракт провайдера

| Validation render | Результат |
|---|---|
| `smarti_feedback_claim_invite` | `invite` / `continue` |
| `smarti_feedback_mark_invite` | `marked` / `continue` |
| `smarti_feedback_claim` | `classify` / `wait` / `continue` / `resume_bot` / `resume_human` |
| `smarti_feedback_apply` | `feedback_only` / `resume_bot` / `resume_human` / `stale` / `ignore` |
| `smarti_feedback_close` | `close` / `continue` / `resume_bot` / `resume_human` / `restore_bot` |

Скалярные маршруты: `sd_feedback_route`, `sd_feedback_apply_route`, `sd_feedback_close_route`. Состояние: `sd_feedback`.

`sd_feedback_input` — JSON-строка `{request_id: int, message: string, context: string}`. REST возвращает `choices[0].message.content` с JSON `{request_id: int, kind: feedback_only|question|mixed|uncertain, sentiment: positive|negative|neutral|suggestion, needs_help: bool}`. Native action `chatvariable` использует экранированный `{content_1_json}` и сохраняет ответ строкой в `sd_feedback_result`; удалённый текст не может изменить соседние переменные чата. Провайдер принимает строку или объект. Перед каждым запросом результат очищается; callback ошибки применяет пустой результат и возвращает помощь. Маршрут `ignore` ничего не отправляет; `restore_bot` восстанавливает статус без повторного запуска старого вопроса.

У приглашения и благодарности есть серверный маркер `meta_msg.content.attr_options.smarti_feedback_notice = invite|thanks`, дополнительно `sd_feedback_notice` для распознавания провайдером. Они исключаются из содержательных ответов и анализируемых отзывов. Исходные сообщения отзыва получают `meta_msg.content.smarti_feedback` с `kind`, `sentiment`, `needs_help`, `invite_msg_id`, `requested_at`, `classified_at`; сводка использует `classified_at`, чтобы учесть позднюю классификацию.

## REST и квоты

Native raw JSON mode сам добавляет `Content-Type: application/json`. Не задавать этот заголовок второй раз в REST 116: DeepSeek возвращает HTTP 415, и штатный callback безопасно продолжает поддержку с `kind=uncertain` без метки отзыва. Исправлено 02.12.2026 в действующей конфигурации и шаблоне миграции. Пять прежних неуспешных классификаций не переобрабатываются по решению владельца. REST-конфигурация загружается из БД при выполнении фонового задания; для этой правки перезапуск Resque или сброс кэша не требуется.

Прямой `https://api.deepseek.com/chat/completions`, модель `deepseek-flash`, `thinking.type=disabled`, `response_format.type=json_object`, `max_tokens=400`, `temperature=0`, timeout 20 секунд. Поиск, tools и изменение основного Worker отсутствуют. Секрет берётся при запуске миграции из защищённого `/root/.secrets-smarti-test.env`, ключ `DEEPSEEK_API_KEY`; не печатается и не попадает в manifest. Логирование сырых запросов и ответов выключено.

## Миграция и откат

Continuous webhook требует штатного запуска `cron/webhook`: сам `cron/workflow` его не вызывает. Канонический wrapper — `tools/run-workflow.sh`, рабочая копия — `/var/www/html/livehelperchat/cronjobs/workflow.sh` (www-data:www-data, 0755), вызывается прежним www-data cron раз в минуту. Он сохраняет прежний цикл workflow с паузой 5 секунд; под тем же `var/lhc-workflow.lock` перед workflow примерно каждые 20 секунд запускает `php cron.php -s site_admin -c cron/webhook`. Время последнего запуска хранится в `var/lhc-webhook-last-run` под той же блокировкой, поэтому соседние минутные процессы не запускают webhook одновременно. Новый сервис или отдельный cron не нужны.

Из `lhc_web/`:

```sh
php extension/lhctelegram/tools/smarti-feedback-native.php --preview
php extension/lhctelegram/tools/smarti-feedback-native.php --preview --verify=extension/lhctelegram/tests/SmartiFeedbackNativeTest.php
php extension/lhctelegram/tools/smarti-feedback-native.php --apply
php extension/lhctelegram/tools/smarti-feedback-native.php --rollback=/root/lhc-production-backups/feedback-YYYYMMDD-HHMMSS-ID/native-config-rollback.json
```

Без флага выполняется preview: записи создаются внутри транзакции и откатываются, сообщения не отправляются. Проверка `--verify` вызывает `smarti_feedback_verify_native(array $manifest)` внутри той же транзакции, до отката. Library-режим: определить `SMARTI_FEEDBACK_MIGRATION_LIBRARY`, подключить файл и вызвать `SmartiFeedbackNativeMigration::install('preview', $callback)`.

Manifest содержит символические ID `group`, `rest_api`, `timer`, `invite`, `classify`, `result`, `apply`, `thanks`, `resume_bot`, `close`, `webhook`. ID при preview не являются зарезервированными: auto-increment продвигается даже после отката. Использовать ID из результата фактического apply.

Рабочая конфигурация установлена 30.11.2026: group 278, REST 116, continuous webhook 232; timer 2279, invite 2280, classify 2281, result 2282, apply 2283, thanks 2284, resume_bot 2285, close 2286. Webhook 232 включён. Защищённый receipt фактической установки: `/root/lhc-production-backups/feedback-20261130-082106-6b60a7/native-config-rollback.json`.

Перед apply создаются приватные backup/receipt (каталог 0700, файлы 0600) в `/root/lhc-production-backups/feedback-.../`. Откат проверяет хеши созданных объектов и точные изменённые поля существующих объектов под блокировками; при последующих правках останавливается. Перед удалением конфигурации он возвращает паузу открытых BOT-чатов в BOT(5), только если сохранились исходный владелец и допустимое состояние, нет более нового ответа человека. Закрытые чаты, переданные другому владельцу и продолженные оператором не меняются. Состояние помечается `continued`, временные поля классификатора очищаются, метаданные самих отзывов сохраняются.

Триггер закрытия не содержит дополнительного текста: штатная команда вызывает существующий close-auto-responder и его финальное сообщение. Отдельное дублирующее уведомление не добавляется.

У чатов без назначенного оператора ядро отправляет финальный auto-responder через `chat.before_auto_responder_msg_saved` (Telegram/MAX hooks 205/206). Continuous dispatcher затем повторно публикует те же сообщения как `chat.web_add_msg_admin`. Поэтому outgoing hooks 204/207 дополнены условием `(auto_responder_cl_msg != 1 OR sd_feedback.phase != closing)` в каждой существующей OR-группе. При закрытии обратной связи остаётся единственная отправка через 205/206; остальные сообщения и сценарии используют прежние условия. Миграция сохраняет и восстанавливает configuration/updated_at этих двух hooks вместе с остальной конфигурацией.

## Проверка

`tests/SmartiFeedbackAsyncTest.php` проверяет реальный native enqueue и `erLhcoreClassLHCBotWorker::perform()` с рабочей REST-конфигурацией, изолированными временными таблицами и перехваченными исходящими событиями. По умолчанию HTTP подменён; явный флаг `--live-synthetic` разрешает один запрос к классификатору только с фиксированным синтетическим текстом. Проверяет единственный Content-Type, успешную маршрутизацию, JSON и метку исходного сообщения. Запуск из `lhc_web/`: `sudo -u www-data php extension/lhctelegram/tests/SmartiFeedbackAsyncTest.php`. Реальный синтетический прогон после исправления 02.12.2026 получил HTTP 200 и `feedback_only`.

`tests/SmartiFeedbackTest.php` проверяет провайдер и безопасное восстановление чатов при откате. Выполнять также от `www-data`, чтобы проверить реальную доступность файлов и автозагрузку.

`tests/SmartiFeedbackNativeTest.php` запускает native preview с изолированным dispatcher и подменённым HTTP: приглашение, классификация, благодарность, закрытие, продолжение помощи, повторные/устаревшие события, ошибки и попытки изменить соседние chat variables. Тест откатывает синтетические данные и не отправляет сообщения. Он предназначен для запуска до установки; на рабочей конфигурации защита миграции отклонит повторное создание группы.

Перед включением проверены оба PHP-сценария, пять синтетических запросов реальному классификатору и 2160 комбинаций штатных условий Telegram/MAX. В сводке отдельно проверяются поздние метки, контекст и исключение служебных сообщений (`/root/smartdiag-fix/tests/test_digest_feedback.py`). Проверка живой установки ограничена состоянием очередей, таймера и конфигурации; обращения клиентов для тестов не создаются.

2026-12-15: explicit requests for missing diagnostic facts, outstanding signing
promises, and an EOBD test still awaiting confirmation block the feedback
invitation and silent closure in the native feedback workflow. A standalone
EOBD result such as «Подключение по EOBD успешно» returns directly to assistance
instead of being labelled an opinion on support. The global LHC inactivity
fallback remains unchanged: the core has no scoped pre-close veto for these
business chats. Do not disable global timers to alter this single workflow.
