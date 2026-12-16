<?php
declare(strict_types=1);

// Integration test using only connection-local MySQL temporary tables.
// No Telegram calls, real fix rows or live counters are changed.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3));
require 'lib/vendor/autoload.php';
require 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once __DIR__ . '/../providers/TelegramFix.php';

use LiveHelperChatExtension\lhctelegram\providers\TelegramFix;

function expectNumber($actual, $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected note number: ' . var_export($actual, true) . ' instead of ' . var_export($expected, true));
    }
}

$db = ezcDbInstance::get();
$db->exec("CREATE TEMPORARY TABLE lhc_telegram_fix_note_sequence (
    bot_id BIGINT UNSIGNED PRIMARY KEY, next_no BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_closed_msg_id BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB");
$db->exec("CREATE TEMPORARY TABLE lhc_telegram_fix (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, bot_id BIGINT UNSIGNED,
    status VARCHAR(20), display_no BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB");
$method = new ReflectionMethod(TelegramFix::class, 'allocateNoteNumber');
$createNote = static function(int $expected, bool $commit = true) use ($db, $method): int {
    $db->beginTransaction();
    try {
        $number = $method->invoke(null, $db, 1);
        expectNumber($number, $expected);
        $stmt = $db->prepare("INSERT INTO lhc_telegram_fix (bot_id, status, display_no) VALUES (1, 'note', :number)");
        $stmt->execute([':number' => $number]);
        $id = (int)$db->lastInsertId();
        $commit ? $db->commit() : $db->rollBack();
        return $id;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
};

// Existing notes use their original ID before the first closure.
$db->exec("INSERT INTO lhc_telegram_fix (id,bot_id,status) VALUES (234,1,'note')");
expectNumber($createNote(0), 235);
$db->exec("UPDATE lhc_telegram_fix SET status='applied' WHERE bot_id=1");
$db->exec("UPDATE lhc_telegram_fix_note_sequence SET next_no=1,last_closed_msg_id=900 WHERE bot_id=1");
expectNumber($createNote(1), 236);
expectNumber($createNote(2), 237);
// A carry-over note keeps #1; closed #2 can be used again in a new digest.
$db->exec("UPDATE lhc_telegram_fix SET status='applied' WHERE id=237");
$db->exec("UPDATE lhc_telegram_fix_note_sequence SET next_no=1,last_closed_msg_id=901 WHERE bot_id=1");
expectNumber($createNote(2), 238);
$createNote(3, false);
$createNote(3);

// Old callback identifiers remain separate from the displayed number.
$label = new ReflectionMethod(TelegramFix::class, 'noteText');
if (!str_contains($label->invoke(null, 1, 'Оператор', 'Проверить'), 'Заметка #1')) {
    throw new RuntimeException('Visible label is not rendered');
}
$closed = new ReflectionMethod(TelegramFix::class, 'isClosedManualNote');
$manual = ['engine' => '', 'status' => 'applied', 'result' => 'разобрано по выгрузке 16.12 #900 (тест)'];
expectNumber($closed->invoke(null, $manual), true);
expectNumber($closed->invoke(null, array_replace($manual, ['status' => 'note'])), false);
expectNumber($closed->invoke(null, array_replace($manual, ['engine' => 'deepseek'])), false);
echo "Telegram fix numbering: legacy IDs, reset, carry-over, rollback and label passed.\n";
