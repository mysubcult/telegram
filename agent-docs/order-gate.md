# Unified native purchase collection before handoff

Bot 121 uses LHC triggers and its existing AI REST/vision transport. LHC core
and the AI worker are unchanged. There is one intake prompt, not separate
collectors per marketplace. This replaces the 2026-11-14 source-menu flow.

## Editor map

| Trigger | Purpose |
|---|---|
| 2045, 2046 | Consent, purchase readiness, support hours and handoff |
| 2082, 2185, 2184 | Existing activation/free-test routing, paid-purchase guard and queue |
| 2035 → 2194 → 2183 | While consented purchase intake is pending, a visitor message containing only 12 digits is stored directly and resumes the saved route |
| 2176 | One prompt accepting order number, serial or purchase screenshot; Return on the same message |
| 2176 → 2195 → 2183 | Reuse a single SmartDiag order number or an unambiguous serial already supplied by the visitor for paid activation or an ordinary support handoff in the same chat, as unverified evidence |
| 2068 → 2183 | Dispatch `submit_purchase_details` before normal AI action/summary reset |
| 2183 | Native consent/state/type/reference/file guards, save attributes, restore original handoff |
| 2031 → 2189 | AI clarification while pending, with Return on that latest message |
| 2190 | Invalid input: short retry and Return, without example order numbers |
| 2174 | Cancel intake and return to assistant |

Historical source menus in closed chats retain the original message and the Return button.
Recorded selections appear in the operator’s view of the original card. SmartiIncomingButtons
checks Telegram and MAX callbacks against the original closed Smarti card before a new chat opens.
A removed button is ignored. A valid button continues through the normal LHC flow.

REST API 104 (initial and follow-up methods) exposes `submit_purchase_details`
with `kind` (`order`, `serial`, `screenshot`), `reference` and `details`. Existing
2033/2034 media processing supplies image/PDF content to the existing vision
path. The model must read only visible information, reject random text and
unreadable images, clarify another seller, and never invent or reuse an example
number. No order-format examples are shown in the initial prompt.

Both REST methods send an explicit final system text part with `sd_order_pending=1` or
`sd_order_pending=0`. Native conditional blocks read `args.chat.chat_variables_array.sd_order_pending`.
During collection, a repeat handoff in 2045, 2185 or 2176 goes to 2190 before it can overwrite
the saved route or summary. The Return button still cancels through 2174. The collection actions
save the operator-facing purchase attributes without queuing client-side panel refreshes in
`operation_admin`, which can fill up when operators use Telegram.

Once consent is recorded and paid activation or `call_operator` support intake is pending, the `smarti_visitor_order` condition in
`providers/SmartiPurchaseReference.php` searches the visitor’s own messages in this chat up to and including
the triggering message. This includes messages sent before consent. One explicitly supplied SmartDiag order
number takes precedence. Otherwise a 12-digit serial can be reused only when it was supplied explicitly by the visitor (alone, with a serial label, or with an unambiguous shell label). In paid activation it must also match the current tool call. Support has no serial argument, so an explicit unique visitor number is sufficient as unverified evidence. Quotes, forwarded serials and numbers embedded in links are not evidence. Conflicting serials or order references leave the normal intake prompt in place.
Native conditions see the current turn. The provider supplies the missing lookup by message author.
Trigger 2195 passes the request-local kind, reference and details to 2183, which records the evidence as unverified and resumes the saved route. No additional confirmation of payment or ownership is implied.

## Native guards and state

- Require consent and pending intake before accepting the tool result.
- Order: 4–80 allowed letters/digits/separators, at least one digit. This is a
  permissive input guard, not order ownership verification.
- Serial: exactly 12 digits.
- Screenshot: requires a real file on the current message. A tool declaration
  alone cannot mark a nonexistent upload as collected.
- `sd_purchase_number` and `sd_purchase_context` are native additional attributes.
  Context explicitly says the information has not been checked against an order DB.
- Preserve `sd_purchase_task`, `sd_purchase_handoff_summary` and
  `sd_purchase_handoff_function`; restore `ai_function_name`, summary and task
  after extraction, then resume support (2045) or activation (2082).
- `sd_purchase_ready=1` and cleared `sd_order_pending` finish collection.
- Human review remains necessary; collecting evidence does not authorize payment,
  activation or an ownership claim. Presales/free EOBD tests do not require an order.

LHC condition PCRE uses `_com_` inside repetition ranges (`{3_com_79}`), because
the native condition parser otherwise splits comma-separated values. Command
chat-variable payloads translated with `as_json` require unquoted placeholders:
the native translator already emits JSON string quotes. Additional-attribute
values use their action's normal nested argument translation instead.

## Checks and rollback

Run `php extension/lhctelegram/tests/SmartiPurchaseReferenceTest.php` from `lhc_web` to check the visitor-history
condition, unverified evidence and restored activation route in a rolled-back transaction.

2026-11-17: real LHC actions tested under a rolled-back transaction, with no
outbound calls. Checks cover order/random text, complete/incomplete serial,
screenshot with/without a real file, attribute interpolation, preserved handoff
summary containing quotes/newlines, and both REST pending-state substitutions.
The existing business audit covers 12 channel/direction routes, hours, operator
aliases, consent and 66 condition references. Live model OCR quality was not
tested by these isolated checks.

Backups: `/root/lhc-production-backups/order-delivery-2026-11-17/` (`config.sql`); serial reuse 04.12.2026: `/root/lhc-production-backups/digest-serial-20261204/` (trigger rows and original provider/test).
Restore individual trigger/REST rows selectively; preserve unrelated later edits.
Clear LHC cache and restart `lhc-resque` after configuration changes.

The former custom `SmartiOrder.php` collector stays removed. Hint drafts,
Telegram transport, public-summary sanitization and answered-only mail auto-close
serve separate capabilities and must not be removed as unused collection code.

A message starting with «Подписка оплачена заказ …» qualifies for the same unverified
order lookup as «Оплатил подписку …». For `test_access`, the handoff can use the separate
`software` enum to retain the selected program even when the sensitive sentence is dropped.
No free text from that field is rendered.

2026-12-15: an explicit order preceded by a greeting and a payment statement with
an optional supported software name is also recognized, e.g. «Здравствуйте! Оплатил
подписку Diagzone, заказ № …». URLs are excluded, and all existing visitor-only,
ambiguity and unverified-evidence checks still apply. The test handoff requires a
valid `software` enum in native 2078 (before clearing pending) and in 2082 for the
explicit test task button; clarification retains the pending turn and the serial.
The handoff renderer retains only the allowlisted program even on the explicit
button path with an invalidated free-text summary.
