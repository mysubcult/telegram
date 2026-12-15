<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Provider-only integration checks. All messages are synthetic and rolled back;
// no sender, native outgoing trigger, HTTP client or queue runner is executed.
chdir(getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3));
require 'lib/vendor/autoload.php';
require 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once 'extension/lhctelegram/bootstrap/bootstrap.php';
require_once __DIR__.'/../providers/SmartiFeedback.php';

use LiveHelperChatExtension\lhctelegram\providers\SmartiFeedback;

function checkFeedback($passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

function feedbackVars($chat): array
{
    $chat->syncAndLock();
    unset($chat->chat_variables_array);
    return (array)$chat->chat_variables_array;
}

function saveFeedbackVars($chat, array $vars): void
{
    $chat->chat_variables = json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $chat->chat_variables_array = $vars;
    $chat->updateThis(['update' => ['chat_variables']]);
}

function feedbackMessage($chat, int $user, string $text, int $age = 0, array $meta = [])
{
    $msg = new erLhcoreClassModelmsg();
    $msg->chat_id = $chat->id;
    $msg->user_id = $user;
    $msg->msg = $text;
    $msg->time = time() - $age;
    $msg->meta_msg = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $msg->saveThis();
    return $msg;
}

function feedbackFixture(int $status = 5, int $age = 46800, string $answer = 'Откройте настройки приложения, выберите ваш адаптер и повторите подключение.')
{
    $chat = new erLhcoreClassModelChat();
    $chat->gbot_id = 121;
    $chat->dep_id = 4;
    $chat->status = $status;
    $chat->user_id = $status === 1 ? 1 : 0;
    $chat->nick = 'Synthetic feedback guard';
    $chat->hash = sha1(random_bytes(24));
    $chat->time = time() - $age - 100;
    $chat->chat_variables = '{"pd_consent":"1"}';
    $chat->saveThis();
    feedbackMessage($chat, 0, 'Как подключить адаптер?', $age + 60);
    feedbackMessage($chat, $status === 1 ? 1 : -2, $answer, $age);
    return $chat;
}

function feedbackRun($chat, string $event): string
{
    return SmartiFeedback::handle(['chat' => $chat, 'render' => 'smarti_feedback_' . $event])['validation_result'];
}

function feedbackInvite($chat): void
{
    checkFeedback(feedbackRun($chat, 'claim_invite') === 'invite', 'Eligible chat must reserve an invitation');
    $chat->status = 1;
    $chat->updateThis(['update' => ['status']]);
    feedbackMessage($chat, -2, 'Синтетическое приглашение оставить отзыв.', 0, ['content' => ['attr_options' => [
        'smarti_feedback_notice' => 'invite', 'sd_feedback_notice' => 'invite',
    ]]]);
    checkFeedback(feedbackRun($chat, 'mark_invite') === 'marked', 'Native invitation must be finalized');
}

function feedbackResult($chat, string $kind = 'feedback_only', bool $help = false, bool $asArray = false): void
{
    $vars = feedbackVars($chat);
    $result = ['request_id' => $vars['sd_feedback']['request_id'], 'kind' => $kind, 'sentiment' => 'suggestion', 'needs_help' => $help];
    $vars['sd_feedback_result'] = $asArray ? $result : json_encode($result);
    saveFeedbackVars($chat, $vars);
}

function feedbackEvent($chat, int $messageId, string $method = 'feedbackClassify')
{
    $event = new erLhcoreClassModelGenericBotChatEvent();
    $event->chat_id = $chat->id;
    $event->ctime = time();
    $event->content = json_encode(['callback_list' => [['content' => [
        'type' => 'rest_api', 'msg_id' => $messageId,
        'action' => ['content' => ['rest_api_method' => $method]],
    ]]]]);
    $event->saveThis();
    return $event;
}

function feedbackMeta($msg): array
{
    $stmt = ezcDbInstance::get()->prepare('SELECT meta_msg FROM lh_msg WHERE id=:id');
    $stmt->execute([':id' => $msg->id]);
    return json_decode($stmt->fetchColumn(), true);
}

$db = ezcDbInstance::get();
$db->beginTransaction();
try {
    foreach ([
        ['status', 0], ['dep_id', 6], ['theme_id', 21], ['iwh_id', 99], ['gbot_id', 3], ['status_sub', 8],
    ] as [$column, $value]) {
        $chat = feedbackFixture();
        $chat->$column = $value;
        $chat->updateThis(['update' => [$column]]);
        checkFeedback(feedbackRun($chat, 'claim_invite') === 'continue', 'Scope/pending guard failed for ' . $column);
    }
    foreach (['smarty_ai_busy', 'smarty_ai_pending', 'sd_order_pending'] as $flag) {
        $chat = feedbackFixture();
        saveFeedbackVars($chat, ['pd_consent' => '1', $flag => '1']);
        checkFeedback(feedbackRun($chat, 'claim_invite') === 'continue', 'Pending work must block invitation: ' . $flag);
    }
    $chat = feedbackFixture();
    saveFeedbackVars($chat, ['pd_consent' => '']);
    checkFeedback(feedbackRun($chat, 'claim_invite') === 'continue', 'Missing consent blocks invitation');
    checkFeedback(feedbackRun(feedbackFixture(5, 3600), 'claim_invite') === 'continue', 'A recent answer blocks invitation');
    checkFeedback(feedbackRun(feedbackFixture(1, 46800, 'Проверю ваш файл и вернусь с ответом.'), 'claim_invite') === 'continue', 'An outstanding operator promise blocks invitation');
    checkFeedback(feedbackRun(feedbackFixture(1, 46800, 'Можете направить нам документ? Мы подпишем его в ответ.'), 'claim_invite') === 'continue', 'An outstanding document signature blocks invitation');
    checkFeedback(feedbackRun(feedbackFixture(5, 46800, 'Уточните, пожалуйста, в каких именно полях стоят знаки вопроса — тогда подскажу точнее.'), 'claim_invite') === 'continue', 'A requested diagnostic detail blocks invitation');
    $chat = feedbackFixture(1);
    saveFeedbackVars($chat, ['pd_consent' => '1', 'sd_activation_task' => 'test_access']);
    feedbackMessage($chat, 1, 'Если вас попросили подтвердить тест EOBD, пришлите экран результатов сканирования или меню функций EOBD.', 47000);
    feedbackMessage($chat, 1, 'Данные тестового аккаунта выданы.', 46800);
    checkFeedback(feedbackRun($chat, 'claim_invite') === 'continue', 'Credentials after test instructions do not mean the test was completed');
    $chat = feedbackFixture();
    feedbackMessage($chat, 0, 'Спасибо', 0);
    checkFeedback(feedbackRun($chat, 'claim_invite') === 'continue', 'A fresh visitor acknowledgement resets the quiet period');
    $chat = feedbackFixture();
    feedbackMessage($chat, 0, 'Всё ещё не работает', 45000);
    checkFeedback(feedbackRun($chat, 'claim_invite') === 'continue', 'An unanswered visitor request blocks invitation');
    $chat = feedbackFixture();
    feedbackEvent($chat, 0, 'ordinaryAi');
    checkFeedback(feedbackRun($chat, 'claim_invite') === 'continue', 'Other queued workflow blocks invitation');

    foreach ([5 => 'resume_bot', 1 => 'resume_human'] as $status => $route) {
        $chat = feedbackFixture($status);
        feedbackInvite($chat);
        $waiting = feedbackMessage($chat, 0, 'Всё понятно. Я просто жду рабочее время чтобы оформить подписку.');
        checkFeedback(feedbackRun($chat, 'claim') === $route, 'Waiting for business hours must resume ordinary routing');
        checkFeedback(!isset(feedbackMeta($waiting)['content']['smarti_feedback']), 'A pending purchase is not a review');
        checkFeedback(feedbackRun($chat, 'close') === 'continue', 'Feedback guard must not close a continuing request');
        $chat = feedbackFixture($status);
        feedbackInvite($chat);
        $result = feedbackMessage($chat, 0, 'Подключение по EOBD успешно');
        checkFeedback(feedbackRun($chat, 'claim') === $route, 'Successful EOBD checkpoint must resume ordinary routing');
        checkFeedback(!isset(feedbackMeta($result)['content']['smarti_feedback']), 'A diagnostic checkpoint is not a review');
        checkFeedback(feedbackRun($chat, 'close') === 'continue', 'A diagnostic checkpoint must not close the request');
    }

    $chat = feedbackFixture(5, 200000);
    feedbackInvite($chat);
    $state = feedbackVars($chat)['sd_feedback'];
    checkFeedback($state['silent_close_at'] === $state['invited_at'] + 43200, 'Old chats get a full 12 hours after the invitation');
    checkFeedback(feedbackRun($chat, 'claim_invite') === 'continue', 'Only one invitation is reserved per chat');
    checkFeedback(feedbackRun($chat, 'close') === 'continue', 'Silence cannot close an invitation immediately');
    $vars = feedbackVars($chat);
    $vars['sd_feedback']['silent_close_at'] = time() - 1;
    saveFeedbackVars($chat, $vars);
    checkFeedback(feedbackRun($chat, 'close') === 'close', 'Expired silence closes through the native action');
    checkFeedback(feedbackRun($chat, 'close') === 'continue', 'Closure cannot be reserved twice');

    $chat = feedbackFixture();
    feedbackInvite($chat);
    $first = feedbackMessage($chat, 0, 'Второй пункт инструкции был непонятен, но теперь разобрался.', 0, ['content' => ['existing' => 'keep'], 'tg_topic_msg_contexts' => ['old' => ['ids' => [11]]]]);
    $second = feedbackMessage($chat, 0, 'Добавьте, пожалуйста, пример с картинкой.');
    checkFeedback(feedbackRun($chat, 'claim') === 'classify', 'Feedback batch must be claimed');
    $vars = feedbackVars($chat);
    $input = json_decode($vars['sd_feedback_input'], true);
    checkFeedback(strpos($input['message'], $first->msg) !== false && strpos($input['message'], $second->msg) !== false, 'Classifier input contains the complete visitor burst');
    checkFeedback($vars['sd_feedback']['attempts'] === 1 && $vars['sd_feedback_result'] === '', 'Claim atomically reserves quota and clears old result');
    $event = feedbackEvent($chat, (int)$first->id);
    checkFeedback(feedbackRun($chat, 'claim') === 'wait', 'Own queued REST and duplicate incoming webhook must wait');
    checkFeedback(feedbackVars($chat)['sd_feedback']['attempts'] === 1, 'Duplicate webhook cannot consume quota');
    // Telegram can append routing metadata after the classification snapshot.
    $meta = feedbackMeta($first);
    $meta['tg_topic_msg_contexts']['new'] = ['ids' => [22]];
    $meta['content']['other'] = 'also keep';
    $stmt = $db->prepare('UPDATE lh_msg SET meta_msg=:meta WHERE id=:id');
    $stmt->execute([':meta' => json_encode($meta), ':id' => $first->id]);
    feedbackResult($chat, 'feedback_only', false, true);
    checkFeedback(feedbackRun($chat, 'apply') === 'feedback_only', 'Array result applies despite transport metadata changes');
    $meta = feedbackMeta($first);
    checkFeedback(isset($meta['tg_topic_msg_contexts']['old'], $meta['tg_topic_msg_contexts']['new']) && $meta['content']['existing'] === 'keep' && $meta['content']['other'] === 'also keep', 'Metadata merge preserves concurrent routing and existing content');
    checkFeedback($meta['content']['smarti_feedback']['kind'] === 'feedback_only' && isset(feedbackMeta($second)['content']['smarti_feedback']), 'Every original burst message is tagged');
    checkFeedback(feedbackRun($chat, 'apply') === 'ignore', 'Duplicate callback never re-enters normal human routing');
    checkFeedback(feedbackRun($chat, 'close') === 'continue', 'Thanked feedback waits 60 seconds');
    $event->removeThis();
    $vars = feedbackVars($chat);
    $vars['sd_feedback']['close_after'] = time() - 1;
    saveFeedbackVars($chat, $vars);
    checkFeedback(feedbackRun($chat, 'close') === 'close', 'Pure feedback closes after the quiet period');

    $chat = feedbackFixture();
    feedbackInvite($chat);
    $first = feedbackMessage($chat, 0, 'Инструкция была непонятной.');
    checkFeedback(feedbackRun($chat, 'claim') === 'classify', 'First burst starts classification');
    feedbackResult($chat);
    feedbackMessage($chat, 0, 'И как теперь подключить адаптер?');
    checkFeedback(feedbackRun($chat, 'claim') === 'wait', 'A new message waits for the in-flight classification');
    checkFeedback(feedbackRun($chat, 'apply') === 'stale', 'Older pure-feedback result cannot close a newer question');
    checkFeedback(!isset(feedbackMeta($first)['content']['smarti_feedback']), 'Stale results do not tag a partial burst');
    checkFeedback(feedbackRun($chat, 'claim') === 'classify', 'The complete updated burst is classified once');
    checkFeedback(strpos(json_decode(feedbackVars($chat)['sd_feedback_input'], true)['message'], $first->msg) !== false, 'Reclassification preserves earlier feedback context');
    feedbackResult($chat, 'mixed', true);
    checkFeedback(feedbackRun($chat, 'apply') === 'resume_bot', 'Mixed feedback resumes ordinary bot help');
    checkFeedback((int)$chat->status === 5, 'Bot status is atomically restored before native continuation');
    checkFeedback(feedbackMeta($first)['content']['smarti_feedback']['kind'] === 'mixed', 'Mixed feedback is preserved for the digest');
    checkFeedback(feedbackRun($chat, 'claim') === 'continue', 'Continued state cannot recurse through feedback routing');
    checkFeedback(feedbackRun($chat, 'close') === 'continue', 'Mixed feedback cannot be closed by the feedback timer');

    foreach ([5 => 'resume_bot', 1 => 'resume_human'] as $status => $route) {
        foreach (['', '{broken', '{"request_id":1,"kind":"feedback_only"}'] as $bad) {
            $chat = feedbackFixture($status);
            feedbackInvite($chat);
            feedbackMessage($chat, 0, 'Спасибо за подробные инструкции');
            checkFeedback(feedbackRun($chat, 'claim') === 'classify', 'Failure fixture claims request');
            $vars = feedbackVars($chat);
            $vars['sd_feedback_result'] = $bad;
            // A result for another request must be ignored, not treated as this failure.
            if (strpos($bad, '"request_id":1') !== false) {
                $bad = json_encode(['request_id' => $vars['sd_feedback']['request_id'], 'kind' => 'feedback_only']);
                $vars['sd_feedback_result'] = $bad;
            }
            saveFeedbackVars($chat, $vars);
            checkFeedback(feedbackRun($chat, 'apply') === $route, 'Malformed/empty result safely resumes original assistance');
        }
    }
    $chat = feedbackFixture();
    feedbackInvite($chat);
    feedbackMessage($chat, 0, 'Отзыв: инструкция плохая, ничего не работает');
    feedbackRun($chat, 'claim');
    feedbackResult($chat, 'feedback_only', true);
    checkFeedback(feedbackRun($chat, 'apply') === 'resume_bot', 'Needs-help overrides an unsafe feedback-only label');

    $chat = feedbackFixture();
    feedbackInvite($chat);
    feedbackMessage($chat, 0, '[file=123_test.jpg]');
    checkFeedback(feedbackRun($chat, 'claim') === 'resume_bot', 'Media returns to ordinary help without a classifier call');
    checkFeedback(feedbackVars($chat)['sd_feedback']['attempts'] === 0, 'Media does not consume classifier quota');

    $chat = feedbackFixture();
    feedbackInvite($chat);
    feedbackMessage($chat, 0, 'Замечание');
    feedbackRun($chat, 'claim');
    feedbackResult($chat);
    $chat->status = 0;
    $chat->updateThis(['update' => ['status']]);
    checkFeedback(feedbackRun($chat, 'claim') === 'continue', 'Pending-human webhook cancels feedback and keeps normal waiting flow');
    checkFeedback(feedbackRun($chat, 'apply') === 'ignore', 'A delayed callback cannot take back a human handoff');

    $chat = feedbackFixture();
    feedbackInvite($chat);
    feedbackMessage($chat, 0, 'Замечание');
    feedbackRun($chat, 'claim');
    feedbackResult($chat);
    feedbackMessage($chat, 1, 'Я уточнил детали, сейчас помогу.');
    checkFeedback(feedbackRun($chat, 'apply') === 'resume_human', 'An operator response cancels automated classification');

    $chat = feedbackFixture();
    feedbackInvite($chat);
    feedbackMessage($chat, 0, 'Первое замечание');
    for ($i = 0; $i < 3; $i++) {
        checkFeedback(feedbackRun($chat, 'claim') === 'classify', 'Each new batch can use an available request');
        feedbackResult($chat);
        feedbackMessage($chat, 0, 'Дополнение ' . $i);
        checkFeedback(feedbackRun($chat, 'apply') === 'stale', 'Each newer visitor message invalidates an older result');
    }
    checkFeedback(feedbackRun($chat, 'claim') === 'resume_bot', 'A fourth classifier request is prevented');
    checkFeedback(feedbackVars($chat)['sd_feedback']['attempts'] === 3, 'Classifier quota is capped at three');

    foreach (['inviting', 'classifying'] as $phase) {
        $chat = feedbackFixture();
        if ($phase === 'inviting') {
            feedbackRun($chat, 'claim_invite');
            $chat->status = 1;
            $chat->updateThis(['update' => ['status']]);
        } else {
            feedbackInvite($chat);
            feedbackMessage($chat, 0, 'Замечание');
            feedbackRun($chat, 'claim');
        }
        $vars = feedbackVars($chat);
        $vars['sd_feedback'][$phase === 'inviting' ? 'reserved_at' : 'claimed_at'] = time() - 120;
        saveFeedbackVars($chat, $vars);
        $expected = $phase === 'inviting' ? 'restore_bot' : 'resume_bot';
        checkFeedback(feedbackRun($chat, 'close') === $expected, 'Timer recovers a lost ' . $phase . ' operation');
        checkFeedback(feedbackVars($chat)['sd_feedback_close_route'] === $expected, 'Recovery stores one native routing result');
        checkFeedback((int)$chat->status === 5, 'Recovery restores status atomically');
    }

    $chat = feedbackFixture();
    feedbackInvite($chat);
    feedbackMessage($chat, 0, 'Замечание');
    feedbackRun($chat, 'claim');
    feedbackResult($chat);
    $chat->status = 2;
    $chat->updateThis(['update' => ['status']]);
    checkFeedback(feedbackRun($chat, 'apply') === 'ignore' && (int)$chat->status === 2, 'A closed chat cannot be reopened or routed through human triggers by a delayed result');

    $chat = feedbackFixture();
    feedbackInvite($chat);
    $msg = feedbackMessage($chat, 0, 'Хорошая инструкция, спасибо.', 0, ['content' => ['existing' => 'keep'], 'tg_topic_msg_contexts' => ['test' => ['ids' => [33]]]]);
    feedbackRun($chat, 'claim');
    feedbackResult($chat);
    feedbackRun($chat, 'apply');
    $stmt = $db->prepare('UPDATE lh_msg SET msg=:text WHERE id=:id');
    $stmt->execute([':text' => 'Инструкция непонятна, как подключить адаптер?', ':id' => $msg->id]);
    checkFeedback(feedbackRun($chat, 'close') === 'resume_bot', 'An edited pure-feedback message resumes help instead of closing');
    $meta = feedbackMeta($msg);
    checkFeedback(!isset($meta['content']['smarti_feedback']) && $meta['content']['existing'] === 'keep' && isset($meta['tg_topic_msg_contexts']['test']), 'Semantic edits remove only the stale feedback tag for correct digest accounting');

    $chat = feedbackFixture();
    feedbackInvite($chat);
    feedbackMessage($chat, 0, 'Замечание');
    feedbackRun($chat, 'claim');
    feedbackResult($chat);
    feedbackRun($chat, 'apply');
    $vars = feedbackVars($chat);
    $vars['sd_feedback']['close_after'] = time() - 1;
    saveFeedbackVars($chat, $vars);
    feedbackMessage($chat, 0, 'А как подключить адаптер?');
    checkFeedback(feedbackRun($chat, 'close') === 'continue', 'A visitor message arriving before its webhook prevents closure');

    $chat = feedbackFixture(1);
    feedbackInvite($chat);
    $vars = feedbackVars($chat);
    $vars['sd_feedback']['silent_close_at'] = time() - 1;
    saveFeedbackVars($chat, $vars);
    $chat->user_id = 2;
    $chat->updateThis(['update' => ['user_id']]);
    checkFeedback(feedbackRun($chat, 'close') === 'continue', 'An operator takeover prevents closure');

    $chat = feedbackFixture();
    feedbackInvite($chat);
    feedbackMessage($chat, 0, 'Замечание');
    feedbackRun($chat, 'claim');
    $vars = feedbackVars($chat);
    $vars['sd_feedback']['claimed_at'] = time() - 120;
    $vars['sd_order_pending'] = '1';
    saveFeedbackVars($chat, $vars);
    checkFeedback(feedbackRun($chat, 'close') === 'continue' && (int)$chat->status === 1, 'Recovery cannot override another pending workflow');

    $chat = feedbackFixture();
    feedbackInvite($chat);
    feedbackMessage($chat, 0, 'Замечание');
    feedbackRun($chat, 'claim');
    $vars = feedbackVars($chat);
    $vars['sd_feedback_result'] = ['request_id' => $vars['sd_feedback']['request_id'] - 1, 'kind' => 'feedback_only', 'sentiment' => 'neutral', 'needs_help' => false];
    saveFeedbackVars($chat, $vars);
    checkFeedback(feedbackRun($chat, 'apply') === 'ignore', 'A callback for another request is a no-op');
    checkFeedback(feedbackVars($chat)['sd_feedback']['phase'] === 'classifying', 'An old callback does not invalidate a newer request');
    echo "Smarti feedback guards: all rollback checks passed.\n";
} finally {
    $db->rollback();
}
