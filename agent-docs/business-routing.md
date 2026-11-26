# SmartDiag business routing

Incoming channels 1 site / 2 Telegram / 8 MAX are named «Входящие». They are
entry points, not business roles. Native bot actions transfer human handoffs
to 13 sales / 14 support / 15 service using `setdepartment`. Source transport
stays in `incoming.scope`; outgoing webhooks 204/207 select it, not dep_id.
Operator bot 1 covers all three business departments. Native waiting reminders follow the chat’s
current department. Each time is measured from the start of the same wait.

| Current department | LHC autoresponder | Reminder times |
|---|---|---|
| 1, website intake | 15 | 5, 15 and 45 minutes |
| 2, Telegram intake | 16 | 2, 6 and 12 hours |
| 8, MAX intake | 21 | 2, 6 and 12 hours |
| 13 sales, 14 support or 15 service, from any channel | 15 | 5, 15 and 45 minutes |

Native `stopchat` pins user 1 (Артём). Native `lh_userdep_alias` supplies
department-specific nick/job title. `GenericmessageCommand` applies this alias
to Telegram-written operator messages via the native `UserDepAlias` helper.
No duplicate user accounts and no name concatenation in custom templates.

Smarti bot 121 stays 24/7 (`bot_foh=false`) on channels and directions.
Native business hours: sales Mon–Fri 10–19, weekends 10–18 Moscow;
support/service Mon–Fri 10–19. Server uses Samara (+1 hour). Manual Telegram
acceptance and topic takeover have no hours prerequisite. The launcher
reflects published hours only, not active admin sessions.

`call_service` is declared in both REST 104 request methods. Native event `call_service` invokes entry trigger
2191, which checks service_work_hours and invokes 2192/2193. Online -> department 15
and user 1; offline -> information only. Consent and software support purchase
checks retained. Service requests need no purchase gate before a human can
clarify a repair. `SmartiHandoff` accepts sanitized service summary using the
same contract as other handoff tools. Worker dynamically forwards declarations,
so no Worker code/deploy is needed for this tool.

The closed-chat warning in `GenericmessageCommand` is intentional: an operator
topic message is delivered through the normal outgoing webhook, then the
operator is warned that the LHC chat remains closed. It is not an autoresponder
or a failed delivery report. Do not silently reopen customer chats or suppress
the warning. Reopen using native LHC controls before continuing a closed chat.
Case 25977: inactivity autoclose preceded the next-day operator message; it
used SmartDiag Telegram department 2, unrelated to OzReply department 6.

Tests: SmartiHandoffTest.php, TelegramReplyContractTest.php,
TelegramDeduplicationTest.php, TelegramSuggestTest.php. Native routing audit
covers 12 channel/direction cases in a rolled-back transaction; no real
messages sent. Model transport mocked for both call_service round trips.
After changing providers used by jobs, restart `lhc-resque`.
Backup: `/root/lhc-production-backups/business-routing-2026-11-16/`.

## A second message during serial-number validation

Bot 121 may receive another visitor message while REST 104 is working. Trigger
2162 marks it pending. Trigger 2068 stores the tool name before applying the
named condition `smarti_serial_tool_call` (the chat variable `ai_function_name`
equals `handoff_serial_operator`). Trigger 2078 keeps the pending message for
the clarification branches and clears it on the valid handoff to 2082.

After replying, triggers 2080, 2081 and 2085 check
`{validation_event__smarti_claim_serial_followup}`. The extension claims the
pending flag under a row lock and reserves the existing follow-up 2161 only
when the chat is still with Smarti, consent is recorded, and no newer request
is running. This prevents two callbacks from consuming the same pending turn.

The named condition and the five trigger definitions live in the LHC database.
Verify them together with the extension using
`php extension/lhctelegram/tests/SmartiSerialFollowupTest.php` from `lhc_web`.
The test uses a rolled-back synthetic chat and exercises local state actions.

## MAX forwarded photos and delivery warnings

Incoming webhook 12 (`max`) handles forwarded messages with an image as the first linked attachment through
`img_4`, before the generic forwarded-text rule. The native image downloader reads
`message.link.message.attachments`. The message template keeps the visitor’s comment and the original caption.

MAX may return the same `403 chat.denied` for a reminder and the subsequent automatic closure.
`TelegramLiveHelperChatOperator::isRepeatedMaxAutoCloseFailure` omits the second warning from the operator
topic only when the first has a delivery receipt in that topic and no visitor or operator message intervened.
Both errors remain in LHC history. A different error or a failed manual reply gets its own warning.

## Ogg audio attachments

Smarti accepts both `.ogg` and `.oga` as `audio/ogg`. Trigger 2033 sends an
attachment to 2034 when consent is present. Without consent 2086 sends it to
2164 for local storage until 2087 records consent and 2090 resumes processing.
The widget checks the content and the extension using fileinfo and
`erLhcoreClassChatWebhookIncoming::getExtensionByMime`. Keep the `oga` alias
after `ogg` so the reverse lookup continues to return `ogg`. The operator
Telegram bridge has a MIME fallback for attachments without a supplied type.

After a core or trigger update, run `php extension/lhctelegram/tests/SmartiOgaTest.php`
from `lhc_web`. It exercises both consent flows and expands the REST history
into a local payload using a real Ogg Opus fixture.
