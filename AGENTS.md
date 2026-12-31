# lhctelegram — SmartDiag fork

Fork of [LiveHelperChat/telegram](https://github.com/LiveHelperChat/telegram) running in production at
`/var/www/html/livehelperchat/lhc_web/extension/lhctelegram`. This directory **is** the live code: an edited file
is served on the next request (opcache validates timestamps), there is no build or deploy step.

## Repositories and branches

- `origin` = upstream LiveHelperChat/telegram (`master`). `fork` = mysubcult/telegram.
- `mod-production` — what runs here. Upstream + our patches (topic replies/quotes, dedupe of topic messages,
  oversized files, stickers, reply suggestions). Commit here.
- Upstream PRs go from a `fix/…` or `feat/…` branch cut from `origin/master`, never from `mod-production`
  (it carries fork-only helpers such as `getStoredTopicMessageId` and `tg_topic_msg_contexts` that upstream lacks).
  Accepted PRs then exist twice — as our commit and as upstream's merge; resolve that on the next upstream sync.
- Sync with upstream = merge `origin/master` into `mod-production` (precedent: `34a623a`), then run the tests and
  check a topic chat by hand. Upstream changes touching group/supergroup or callback handling need extra care:
  the operator group (supergroup with forum topics) is exactly what this fork relies on.
- Keep LHC core, `lhcphpresque`, `nodejshelper`, `lhcmax`, `chatgpt` identical to upstream: changes go upstream as
  PRs, not as local edits. This fork is the place for Telegram-specific behaviour.

## How it is wired on this server

- Operator bot `lhcsmartdiag_bot` (lhc_telegram_bot id 1, `bot_client` = 1) posts every chat into a forum topic of
  group `-1001946886605`; operators answer inside the topic. Departments → bot mapping: `lhc_telegram_bot_dep`.
- Visitors on Telegram talk to `smartdiag_robot` (bot id 2, `bot_client` = 0) through LHC's REST/incoming-webhook
  transport, not through this extension's operator flow. Delivery of operator messages to visitors is done by LHC
  webhooks on `chat.web_add_msg_admin` (204 → Telegram bot 110 trigger 1609, 207 → Max bot 109 trigger 1607).
- `ozreply_bot` (id 3) serves partner department 6. The manual SmartDiag `/digest` includes the SmartDiag test
  department and excludes OzReply. Operators can keep adding `/fix` notes between exports.
- `/pay` is the operator topic command for both website payments and direct СБП transfers. Update the shared LHC template in bot 121,
  trigger 2167. See [topic commands](agent-docs/suggestions.md#topic-commands-file-captions-fix).
- E-mail: bot 1 has `mail_topics = 1` and the mail departments 9–11 (sales/support/service). Mail sync runs in resque
  (`lhc_mailconv` queue, 4 workers) — restart `lhc-resque` after changing `TelegramMailTopics.php`. Auto-reply to direct
  e-mails is core LHC, not this fork: webhook 222 `mail.conversation_started` → bot 123 trigger 2169 (action «mail»), skipped
  for our own domain (form letters come from `site@`, the site confirms them itself) and noreply senders.
  LHC `mail->attachments` returns arrays, not file objects. Mail topic cards display the count and names (at most
  three names) and link to the authenticated conversation. Per owner decision 04.12.2026, permitted incoming mail
  attachments are uploaded as documents in the same topic after the message is acknowledged. Keep LHC restrictions,
  authenticated fallback and no automatic replay of ambiguous uploads; see [mail attachments](agent-docs/mail-attachments.md).

## Code map

| Path | What |
|---|---|
| `bootstrap/bootstrap.php` | Extension class, autoload (`LiveHelperChatExtension\lhctelegram\…` → file path), reply/quote helpers |
| `providers/TelegramLiveHelperChatOperator.php` | Operator flow: listeners (`registerListeners`), topic message id mapping, locks. Every chat message goes into its topic through `forwardMessageToTopic()` (text or files, failed files as links, deleted topic re-created); chat text is raw in LHC — escape it (`escapeTelegramHtml`, `formatTopicLine`) before Telegram HTML. `triggerClicked()` defers operator-topic mirroring to `register_shutdown_function()` during `genericbot/buttonclicked` and `webhooks/incoming` (deduplicated per chat ID) so visitor clicks do not wait on Telegram API calls |
| `TelegramLiveHelperChatOperator::buildChatCard()` | First message of a new chat topic: department, visitor (name, @username, phone, messenger language from `lh_chat_incoming.payload` — shown only when not the site language; Telegram name links to `tg://user?id` without a username), location from the LHC MaxMind City mmdb (`formatChatLocation`: names in the default site access language, city only with accuracy radius < 200 km, then region) + IP, page. The mmdb is refreshed monthly by `/root/lhc-geoip-update.sh` (cron `/etc/cron.d/lhc-geoip`) |
| `providers/TelegramApiClient.php` | Guzzle client for every Bot API call (installed in `bootstrap.php` `run()`): waits and repeats on `429` (retry_after ≤ 10 s, 2 retries). For operator text, new topics and wholly rejected chat cards, a remaining 429 is deferred in Redis until retry_after; chat.workflow resumes the topic from its saved cursor. The client logs refused calls to `lh_audits` (category `telegram_api_error`, no token) |
| `providers/TelegramIncomingRichMessage.php` | Private Telegram messages and edits with `rich_message.blocks` go through the native text parser. The webhook template reads scalar paths, so the listener joins nested text and captions before matching. Embedded media is labelled in the text. |
| `providers/TelegramSuggest.php` | Reply suggestions (see below) |
| `providers/SmartiMediaContext.php` | REST 104 main/follow-up: masked OCR from up to eight visitor attachments in the same history window; missing current/recent photos recovered as originals (up to four, bounded payload, exact chat/hash and consent, deduplication). Native media action handles only its first attachment. Test `SmartiMediaContextTest.php` uses rollback fixtures without outbound traffic. |
| `providers/SmartiFeedback.php` | Atomic feedback guards; explicit waiting for business hours or a specialist resumes normal routing before classification and again before applying a result, without tagging a review or reserving feedback closure. |
| `providers/TelegramTopicIcons.php` | Topic icon per department: `lhc_telegram_bot_dep.topic_icon` (custom emoji id from Telegram's free set `getForumTopicIconStickers` or `color:<value>`), chosen next to each department in «Edit bot departments»; icon set cached a day in `cache/telegram_topic_icons_<bot>.json`. Department names are not touched; `topic_label` — start of topic names instead of «<Department> ·» («TG · Nick #id …», the letter a coloured icon shows); preview in the form |
| `providers/TelegramMailTopics.php` | E-mails in topics (bot option `mail_topics`): new mail conversation → topic (`lhc_telegram_chat.type = 2`, `chat_id` = conversation id), next e-mails posted into it, operator text in the topic → reply e-mail via `erLhcoreClassMailconvValidator::sendReply` |
| `classes/Commands/GenericmessageCommand.php` | Text/media written by an operator in a topic → LHC message; `!` commands; `!?` interception |
| `classes/Commands/CallbackqueryCommand.php` | Inline buttons in the group (take over / accept chat, online status, suggestion buttons) |
| `modules/lhtelegram/` | Admin UI and the webhook endpoint (`callback.php`) |
| `settings/settings.ini.php` | Live settings, **gitignored**. Template: `settings.ini.default.php` (CRLF line endings — keep them) |
| `tests/` | Plain PHP scripts, no PHPUnit |

A topic deleted in Telegram answers sends with "message thread not found" (rarely TOPIC_DELETED): every send path calls
`reopenDeletedTopic()` (Operator provider), which resets `tchat_id` and re-posts the chat via `chatStarted` into a new
topic. Keep both texts when merging upstream — checking only TOPIC_DELETED lost messages (fixed 26.10.2026).

Topic message mapping lives in `lh_msg.meta_msg`: `tg_topic_msg_contexts.<namespace>.ids` (namespace
`bot_<id>_chat_n_<group id>`) plus legacy `tg_topic_msg_id` / `tg_topic_msg_ids`. A message that already has an id
there is not forwarded again (`isTopicMessageAlreadySent`) — that is how operator messages avoid echoing back.

## Working rules

- Configure conversation business rules with native LHC actions first: collection, regex, files, retries and routing belong in bot triggers. Add a custom provider only when native actions lack a required capability, and document that gap.

- LHC compiles module files (`settings.ini.php` → `modulecompile`): after editing anything under `modules/`
  (e.g. `callback.php`) run `sudo -u www-data php cron.php -s site_admin -c cron/util/clear_cache` in `lhc_web/`,
  otherwise the old code keeps running. Classes in `providers/`, `classes/` are picked up without it.

- Back up before touching live data: `/root/lhc-production-backups/<what>-<date>/`.
- Resque workers keep settings and loaded classes in memory: after changing `settings.ini.php` or code used by a
  job, run `systemctl restart lhc-resque lhc-resque-webhooks` (`lhc-resque-webhooks` runs 3 dedicated `BLOCKING=1`
  workers for `lhc_rest_webhook`; `lhc-resque` runs 4 `BLOCKING=1` workers for all other queues).
- Operator topic delivery retains the last acknowledged message cursor on transport failures. A cURL DNS failure
  (6) or connection refusal (7) defers the drain for at least 60 seconds via `TelegramTopicRetry`; the workflow
  can recover even if the chat is quiet. Timeouts (28) and unknown outcomes are not automatically replayed,
  because Telegram may have accepted the message. Audit entries retain the numeric cURL code without request URLs.
- Tests (from `lhc_web/`):
  - `sudo -u www-data php extension/lhctelegram/tests/TelegramSuggestTest.php`
  - `php extension/lhctelegram/tests/TelegramReplyContractTest.php`
  - `sudo -u www-data php extension/lhctelegram/tests/TelegramDeduplicationTest.php`
- End-to-end checks: create a chat in department 4 «Test» (it has an operator topic), never experiment on real
  customers' chats. Telegram API calls from CLI need `new \Longman\TelegramBot\Telegram($bot->bot_api, $bot->bot_username)` first.
- Bot API fields: `reply_parameters` (not `reply_to_message_id`), `link_preview_options` (not `disable_web_page_preview`) — the old ones are deprecated since Bot API 7.0. The internal `$params['reply_to_message_id']` of the file helpers is our own key, not a Telegram field.
- Telegram limits worth remembering: `callback_data` ≤ 64 bytes; bots cannot delete messages older than 48 h;
  in forum topics every message «replies» to the topic-created message — use `extractTelegramReplyData()['is_explicit_reply']`.
- Commit messages: conventional prefix (`feat(scope):`, `fix(scope):`), Russian description is fine.

## More details

| File | What |
|---|---|
| `agent-docs/suggestions.md` | Operator reply suggestions (`!?`), "/" topic menu, file captions, `/fix` requests |
| `agent-docs/business-routing.md` | Incoming channels, waiting reminders, native handoffs, MAX forwarded photos and operator warnings |
| `agent-docs/order-gate.md` | Native LHC purchase collection and routing. `SmartiPurchaseReference` reuses a visitor's explicit order number or unambiguous serial in paid activation or `call_operator` support, as unverified evidence. Paid activation requires a matching serial argument. |
| `agent-docs/mail-attachments.md` | Incoming e-mail documents in operator Telegram topics, download restrictions and fallback. |
| `agent-docs/upstream.md` | Webhook secret token, open upstream PRs, how to build PR branches and sync with upstream |

Server map: `/root/AGENTS.md`. LHC core notes: `/var/www/html/livehelperchat/AGENTS.md`.

Topic channel labels are independent of business routing; see `agent-docs/topic-sources.md`.

Order cards use the existing operator webhook for bot 1. `TelegramOrderBridge` forwards `ord:` callbacks,
direct replies to its order prompts, and `/order` and `/orders` from confirmed, active operators in the
configured group to the shop at `127.0.0.1:3000/api/telegram/orders`. The webhook must have a secret token;
the bridge signs the exact body and timestamp using the bot credential. The shop separately checks its
numeric order-operator allowlist, current order topic, original card and action. Order commands in other
topics fall through to LHC. Keep the customer bot's incoming webhook and Telegram polling configuration
unchanged. After deploying the bridge, clear the LHC module cache as described above.

## Обновления сайта

После проверки секрета вебхука бота 1 TelegramUpdatesBridge направляет только события отдельной темы «Обновления сайта» в локальный smartdiag-updates-editor.socket. ID хранится в /var/lib/smartdiag-updates/topic. Другие темы, заказы, почта, посетители и прочие боты не участвуют. Личный кабинет не нужен. Редактор /root/smarti-ai/update_editor.py проверяет роль участника при каждом действии. Панель в закреплённом сообщении или /updates в этой теме. Проверки — php -d zend.assertions=1 -d assert.exception=1 tests/TelegramUpdatesBridgeTest.php и python3 /root/smarti-ai/test_updates.py.

После изменений modules/lhtelegram/callback.php обязательно очищать modulecompile командой из Working rules. Старый скомпилированный модуль отправит незнакомый callback в общий обработчик с личным сообщением «Chat accepted». В текущем модуле префикс su: зарезервирован, даже просроченные кнопки не должны попадать в команды чатов. Алиас /update работает в той же теме. Проверять реальный вход события по журналу smartdiag-updates-editor@*.service без публикации тестовых данных и содержимого сообщений.

В списке редактора откройте новость и выберите «Редактировать». Сервер выдаст единый копируемый блок для ответа с заголовком, разделом, меткой, тегами, описанием и кнопками [название](адрес). Проверка идёт в /root/smarti-ai/composer.py. До трёх HTTPS-кнопок на магазин, инструкции и публичные ссылки Яндекс Диска. Фото передаётся отдельно. До подтверждения черновик не попадает на сайт или в поиск. Команда /updates закрывает текущий черновик.

Создание с нуля доступно через «Открыть список» → «Создать новость» или `/newpost` в той же теме. Мост передаёт команды и кнопки с префиксом su: в существующий редактор. Для ответов нужны reply_to_message.message_id и file_id наибольшего фото. Бот не должен пересылать их в чаты покупателей. Отдельный черновик каждого администратора доступен 24 часа после правки. Возврат через `/newpost` или «Продолжить черновик». Текст с кнопками и фото проверяются до подтверждения. Публикация только кнопкой «Опубликовать на сайте» из актуального предпросмотра автора. Старый закреп со входом через список работает, повторно создавать тему и выполнять --setup не нужно. Формат блока, доступ, хранилище manual.json, ограничения и проверки описаны в `/root/smarti-ai/AGENTS.md`.

## Заметки операторов · 24.12.2026

- TelegramFix::route запускается до пересылки текста в чат и почту, для бота 1 в его группе. Команды /fix текст, /fix@имя_бота текст и /фикс принимаются от подтверждённых операторов. В теме почты сохраняется mail_conversation_id в target_text, chat_id остаётся нулём. Контекст ответа ограничен, адреса и ссылки в почтовой цитате маскируются. Свободная заметка в теме «Заметки к сводке» попадает в следующую внутреннюю /digest. Публичная лента не связана с этими заметками.
- /fix без текста просит ответить. Ближайшее обычное сообщение этого оператора в той же теме в течение 10 минут считается заметкой. /cancel снимает ожидание. Явный ответ на служебный запрос перехватывать и позже. В теме сводки /fix сохраняет старую функцию списка. Проверка повторных доставок перед почтовой отправкой обязательна.
- Голосовое сообщение до 60 секунд в теме заметок или при вводе /fix проходит локальную расшифровку. Файлы установки описаны в /root/smartdiag-fix/AGENTS.md. Проверять TelegramFixRoutesTest.php, TelegramFixNumberingTest.php и TelegramMailTopicsTest.php под www-data. Тест маршрутизации использует отдельные временные таблицы и заглушку Telegram. Отдельно проверять ReplyContract, Suggest, Deduplication, OrderBridge и UpdatesBridge.

## 24.12.2026 — письма с заголовком квитанции

- Темы привязаны к переписке LHC. У одного клиента могут быть независимые обращения в продажи и в заказы. Не объединять по одному адресу, имени или номеру заказа. Перед ответом проверять тему и ящик отправки.
- В TelegramMailTopics::buildBody для входящих ящика заказов SmartDiag (mailbox_id 7) показываем оператору пояснение, если полное содержимое письма сводится к заголовку квитанции, номеру SD и дате. Проверяем обе части до удаления цитат, признаки ссылок, изображений и вложений. Исходное письмо, отправка вложений и ответы клиенту не меняются. Текст заголовка сам по себе не подтверждает оплату.
- Для разбора спорного случая сопоставить направление, время и цепочку писем, MIME-части исходника и вложения LHC. Почту читать без смены флага прочтения. Не сохранять данные клиента в тестах и логах. Проверка — tests/TelegramMailTopicsTest.php.
