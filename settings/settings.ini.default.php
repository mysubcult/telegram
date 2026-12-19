<?php

return array(
    // Optional: bot id => departments eligible for channel-based topic labels.
    // scopes maps native incoming scope (empty = web widget) to a bot department.
    'topic_sources' => array(),

    'disable_op_flow' => false,
    'disable_leads' => false,
    'convert_ogg' => false,
    'convert_to' => 'wav',
    'convert_command' => 'avconv -i {file_orig} {file_dest}',
    // Reply suggestions in operator topics, see providers/TelegramSuggest.php
    'suggest' => array(
        'enabled' => false,
        'mode' => 'command', // 'command' = only «!?» in the topic, 'button' = «💡 Ответ» under visitor messages, 'auto' = after every visitor message
        'rest_api_id' => 0,
        'dep_ids' => array(), // empty = all departments
        'delay' => 4, // auto mode: seconds to wait for operator's own reply
        'captions' => false // describe every visitor file once (caption_ocr), see providers/TelegramFileCaption.php
    ),
    // Voice messages recorded in the widget (record.mp3) go to operator topics as Telegram voice messages.
    // convert_command makes an OGG/Opus copy for Telegram ({file_orig}, {file_dest}); empty = send the MP3 as it is.
    'voice_record' => array(
        'send_as_voice' => true,
        'convert_command' => ''
    ),
    'elastic_search' => array(
        'search_attr' => 'attr_int_1'
    ),
    'smarti' => array(
        'bot_id' => 121,
        'rest_api_id' => 104,
        'dep_ids' => array(1, 2, 4, 8, 13, 14, 15),
        'excluded_theme_ids' => array(15, 21, 22),
        'consent_trigger_id' => '2087',
        'order_bridge_endpoint' => 'http://127.0.0.1:3000/api/telegram/orders',
        'max_dns_retry' => array(
            'enabled' => true,
            'rest_api_id' => 85,
            'method_id' => 'temp1767254647970',
            'host' => 'platform-api2.max.ru',
        ),
    )
);

?>