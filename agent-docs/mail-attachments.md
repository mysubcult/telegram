# Incoming e-mail attachments in Telegram

The owner approved forwarding attachments to the operator's mail topic on 04.12.2026.
The existing department-to-bot mapping and `mail_topics` option still determine the destination.
After Telegram acknowledges the incoming e-mail text, the bot uploads the actual files as documents
in the same topic, replying to that text. Embedded signature images excluded by LHC's attachment
descriptor list are not forwarded separately.

The original files remain in LHC. Only files of the current mail and conversation, stored in
`var/storagemail`, are eligible. The bot does not generate public download URLs or fetch missing
files from IMAP. Native file rows can have `conversation_id=0`; in this case require the exact
parent `message_id` and the already validated parent mail conversation. Reject a conflicting
nonzero conversation ID. When LHC restricts downloads, the shared group has no individual restricted
download privilege: only publicly permitted extensions may be uploaded. Configured suspicious
PDF and image verification restrictions also apply. Uploads must be nonempty and no larger than
50 MiB; each document is staged under a private temporary directory, removed after the attempt.

A per-bot/conversation lock serializes mail topic creation and delivery. The acknowledged text
cursor is saved before uploading documents, so repeated mail events cannot resend already
attempted files. A process interruption can leave documents unsent; there is deliberately no
automatic replay of ambiguous uploads. Blocked, missing, oversized or failed documents generate
a warning in the topic and an audit entry; the authenticated LHC conversation link remains on
the original text. Operators can obtain eligible missing files in LHC.

Run `php tests/TelegramMailTopicsTest.php` in the extension directory. The test uses synthetic
temporary files and injected send callbacks; it does not contact Telegram or the mailbox.
Restart the LHC resque workers after changing the provider.
